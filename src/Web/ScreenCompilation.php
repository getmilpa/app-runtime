<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Web;

/**
 * One compilation of a screen: the tree somebody wrote, or the one the house kept, for the readers it was asked for
 * (greenhouse decisions/0675). {@see ScreenCompiler} starts each with what the house has at that moment; everything it
 * expands is spent from one {@see RenderBudget}.
 *
 * A node of the result is a registered component. The one a word stood in for says which word it was, which version and
 * with which inputs, so the same tree can be compiled again for another reader — or refused, once the word is another.
 *
 * @internal of {@see ScreenCompiler}
 *
 * @phpstan-type Node array{type: string, props: array<string, mixed>, word?: array{name: string, version: int, inputs?: array<string, mixed>}, visibleWhen?: array<string, mixed>}
 */
final class ScreenCompilation
{
    /** What a word leaves to the screen that uses it. Its inputs are scalars, so a list or an object under these is data. */
    public const DATA = ['source', 'columns', 'rows'];

    private readonly RenderBudget $budget;

    /** @var array<string, array{name: string, summary: string, inputs: array<string, array<string, mixed>>, composition: array<string, mixed>, version: int}> */
    private readonly array $words;

    /**
     * @param list<string>                                                   $types      the types a node may name; none, with no registry: any
     * @param list<string>                                                   $components the registered components: each wins over a word of its name
     * @param list<string>|null                                              $scopes     what the reader holds; null: every part that some reader could see
     * @param (\Closure(array<array-key, mixed>): array<string, mixed>)|null $read       what a reading gives; null: nothing is read, and a stand-in takes its place
     */
    public function __construct(
        private readonly ?ScreenComponents $registry,
        private readonly array $types,
        private readonly array $components,
        private readonly ?ComponentWords $language,
        private readonly ?HouseReadings $readings,
        private readonly ?array $scopes = [],
        private readonly ?\Closure $read = null,
    ) {
        $this->budget = new RenderBudget();
        $this->words = $language?->all() ?? [];
    }

    /**
     * Compile what somebody wrote. A word may be the root or any part of a container, and every part is judged where it
     * was written.
     *
     * @param array<string, mixed> $props
     * @param array<string, mixed> $data  the data given beside the props, which only a root has
     *
     * @return Node
     */
    public function written(string $type, array $props, array $data = [], string $at = '', int $depth = 1): array
    {
        if (($this->registry !== null || $this->types !== []) && !\in_array($type, $this->types, true)) {
            throw new InvalidScreenTree($at . 'type', 'unknown component type: ' . $type);
        }
        if (isset($this->words[$type]) && !\in_array($type, $this->components, true)) {
            $own = array_filter(
                array_intersect_key($props, array_flip(self::DATA)),
                fn (mixed $value, string $key): bool => \is_array($value) && !isset($this->words[$type]['inputs'][$key]),
                \ARRAY_FILTER_USE_BOTH,
            );

            return $this->expanded($type, null, array_diff_key($props, $own), [...$own, ...$data], $at, $depth);
        }

        $this->budget->enter($depth, $at . 'props');
        foreach (ScreenTree::children($type, $props, $at) as $index => $child) {
            $part = $at . 'props.children.' . $index . '.';
            if (\array_key_exists('word', $child)) {
                throw new InvalidScreenTree($part . 'word', 'a part names a word as its type, and the house writes which version it was compiled with; it is not written by hand');
            }
            ScreenTree::judgeWhenItIsSeen($child, $part);
            $compiled = $this->written($child['type'], $child['props'] ?? [], at: $part, depth: $depth + 1);
            if ($compiled['props'] === [] && !isset($child['props'])) {
                unset($compiled['props']);
            }
            $props['children'][$index] = $compiled + $child;
        }
        if (\array_key_exists('repeat', $props)) {
            RepeatExpander::validate($type, $props['repeat'], $this->types, $at);
        }

        return ['type' => $type, 'props' => $this->bound($type, [...$props, ...$data], $at, strict: $at === '')];
    }

    /**
     * Compile again what the house kept: each word with the inputs it was given, for this reader, and only while it is
     * the version the tree was compiled with. The rest of the tree is what it says.
     *
     * @param Node $node
     *
     * @return Node
     */
    public function kept(array $node, string $at = '', int $depth = 1): array
    {
        $source = $node['props']['source'] ?? null;
        // A word filled by a reading keeps, beside the binding, the inputs that were not read.
        $use = ReadingSource::is($source) && \is_array($source['word'] ?? null) ? $source['word'] : $node['word'] ?? null;
        // Kept without its inputs — as the first versions did — there is nothing to compile it with again.
        if (\is_array($use) && \is_array($use['inputs'] ?? null)) {
            $data = array_intersect_key($node['props'], array_flip([...self::DATA, 'name']));
            if (isset($data['source']['word'])) {
                unset($data['source']['word']);
            }

            return $this->expanded((string) ($use['name'] ?? ''), (int) ($use['version'] ?? 0), $use['inputs'], $data, $at, $depth) + $node;
        }
        $this->budget->enter($depth, $at . 'props');
        foreach (\is_array($node['props']['children'] ?? null) ? $node['props']['children'] : [] as $index => $child) {
            if (\is_array($child) && \is_string($child['type'] ?? null)) {
                $hadProps = \is_array($child['props'] ?? null);
                /** @var Node $normalized */
                $normalized = $hadProps ? $child : $child + ['props' => []];
                $recompiled = $this->kept($normalized, $at . 'props.children.' . $index . '.', $depth + 1);
                if (!$hadProps && $recompiled['props'] === [] && !isset($recompiled['word'])) {
                    unset($recompiled['props']);
                }
                $node['props']['children'][$index] = $recompiled;
            }
        }

        return $node;
    }

    /**
     * The props a binding fills in the component that has it. A word that is filled was compiled with them.
     *
     * @return list<string>
     */
    public function fills(mixed $source): array
    {
        if (!\is_array($source)) {
            return [];
        }
        if (ReadingSource::is($source)) {
            return isset($source['word']) || !\is_string($source['reading']) ? [] : $this->readings?->get($source['reading'])?->fills() ?? [];
        }

        return [($source['count'] ?? null) === true ? 'value' : 'rows'];
    }

    /**
     * The props a component's contract declares — with no registry, the `rows` and `columns` of the default table, the one
     * shape a caller on its own can rely on.
     *
     * @return array<string, mixed>
     */
    public function declares(string $type): array
    {
        if ($this->registry === null) {
            return $type === ScreenStore::DEFAULT_TYPE ? ['rows' => [], 'columns' => []] : [];
        }

        return $this->registry->has($type) ? $this->registry->get($type)::contract()->propsSchema : [];
    }

    /**
     * What a type is given by name: the props its contract declares, or the inputs of a word.
     *
     * @return array<string, mixed>
     */
    public function takes(string $type): array
    {
        return isset($this->words[$type]) && !\in_array($type, $this->components, true) ? $this->words[$type]['inputs'] : $this->declares($type);
    }

    /**
     * The tree a word stands for, with the data of the screen that uses it and the word it came from.
     *
     * @param int|null             $version the one it was kept with; null: somebody just wrote it, so what it is given is judged too
     * @param array<string, mixed> $inputs
     * @param array<string, mixed> $data
     *
     * @return Node
     */
    private function expanded(string $name, ?int $version, array $inputs, array $data, string $at, int $depth): array
    {
        $binding = ReadingSource::is($data['source'] ?? null) ? $data['source'] : null;
        if ($binding !== null && $this->read !== null) {
            // Its audience is judged before anything else is said, also that the word is another now.
            $inputs = [...$inputs, ...self::located($at . ($at === '' ? '' : 'props.'), fn (): array => ($this->read)($binding))];
            $binding = null;
            unset($data['source']);
        }
        $word = $this->words[$name] ?? null;
        if ($word === null || ($version !== null && (int) $word['version'] !== $version)) {
            throw new InvalidScreenTree($at . 'type', "the word «{$name}» this screen was declared with has changed or is gone; declare the screen again");
        }

        $given = $inputs;
        if ($binding !== null) {
            $binding = self::located($at . ($at === '' ? '' : 'props.'), fn (): array => ReadingSource::validate($binding, $this->readings));
            $given += $this->standIns($name, $word['inputs'], $binding['reading'], $inputs, $at);
            unset($data['source']);
        }
        $words = [$name => $word] + array_diff_key($this->words, array_flip($this->components));
        $madeOf = ComponentWordGraph::madeOf($name, $words);
        try {
            ComponentWordGraph::assertAcyclicAndBounded($madeOf);
        } catch (InvalidScreenTree $error) {
            throw new InvalidScreenTree($at . 'type', $error->getMessage());
        }
        // A word may have been taught before its parts were judged like this.
        foreach ($version === null ? $madeOf : [] as $part => $taught) {
            try {
                ScreenTree::validate($taught['composition']['type'], $taught['composition']['props'] ?? [], [], 'composition.');
                ScreenTree::refuseWhatNothingReads($taught['composition'], $this->takes(...), 'composition.');
            } catch (InvalidScreenTree $error) {
                throw new InvalidScreenTree($at . 'type', "define the word «{$part}» again: {$error->path}: {$error->getMessage()}");
            }
        }
        $compiled = $this->language?->compileFromGraph($name, $given, $words, $this->scopes, $this->budget, $depth, $at . 'props')
            ?? throw new \LogicException('a word was compiled with no words');
        if ($version === null) {
            $this->judgeWhatItIsGiven($name, $compiled['props'], $data + ($binding === null ? [] : ['source' => $binding]), $at);
            ScreenTree::validate($compiled['type'], $compiled['props'], $this->types, $at);
        }

        $props = $this->partsBound($compiled['type'], $compiled['props'] + $data, $at);
        if ($binding !== null) {
            $binding['word'] = ['name' => $name, 'version' => $compiled['word']['version'], 'inputs' => $inputs];

            return ['type' => $compiled['type'], 'props' => ['source' => $binding] + $props, 'word' => $compiled['word']];
        }

        return ['type' => $compiled['type'], 'props' => $this->bound($compiled['type'], $props, $at, strict: $version === null), 'word' => $compiled['word']];
    }

    /**
     * A word binds where its root can (greenhouse evidence/1002), and what it already gives is not given twice.
     *
     * @param array<string, mixed> $props what the word gives
     * @param array<string, mixed> $data  what the screen gives it
     */
    private function judgeWhatItIsGiven(string $name, array $props, array $data, string $at): void
    {
        foreach (self::DATA as $key) {
            if (\array_key_exists($key, $data) && \array_key_exists($key, $props)) {
                throw new InvalidScreenTree($at . ($at === '' ? '' : 'props.') . $key, $key === 'source' ? "«{$name}» already binds its own source" : "«{$name}» already gives its own {$key}");
            }
        }
    }

    /**
     * A value of the type of each input a reading fills, so a word is compiled — and judged — without reading anything
     * (greenhouse decisions/0484).
     *
     * @param array<string, array<string, mixed>> $specs
     * @param array<string, mixed>                $inputs
     *
     * @return array<string, mixed>
     */
    private function standIns(string $name, array $specs, string $reading, array $inputs, string $at): array
    {
        $standIns = [];
        foreach ($this->readings?->get($reading)?->fills() ?? [] as $fill) {
            if (!\array_key_exists($fill, $specs)) {
                throw new InvalidScreenTree($at . ($at === '' ? '' : 'props.') . 'source.reading', "«{$reading}» fills «{$fill}», which «{$name}» has no input for; its inputs are: " . implode(', ', array_keys($specs)));
            }
            if (\array_key_exists($fill, $inputs)) {
                throw new InvalidScreenTree($at . 'props.' . $fill, "«{$fill}» is read from «{$reading}»; declare either the value or its source");
            }
            $standIns[$fill] = self::standIn((string) ($specs[$fill]['type'] ?? 'string'));
        }

        return $standIns;
    }

    /**
     * The bindings inside the tree of a word, each as the house reads it.
     *
     * @param array<string, mixed> $props
     *
     * @return array<string, mixed>
     */
    private function partsBound(string $type, array $props, string $at): array
    {
        foreach (ScreenTree::children($type, $props, $at) as $index => $child) {
            $part = $at . 'props.children.' . $index . '.';
            if (isset($child['props'])) {
                $props['children'][$index]['props'] = $this->bound($child['type'], $this->partsBound($child['type'], $child['props'], $part), $part, strict: false);
            }
        }

        return $props;
    }

    /**
     * The props of a component whose data the house reads (greenhouse decisions/0462, 0478, 0484): its binding, checked and
     * normalised, and the columns it reads when the contract shows columns and nobody labelled them.
     *
     * A BINDING IS AN OBJECT. A string `source` is the component's own prop — the data source an `autocomplete` names —
     * and stays as it is (greenhouse decisions/0464).
     *
     * @param array<string, mixed> $props
     * @param bool                 $strict whether the contract must declare what the binding fills, and nobody else give it
     *
     * @return array<string, mixed>
     */
    private function bound(string $type, array $props, string $at, bool $strict): array
    {
        $source = $props['source'] ?? null;
        if (!\is_array($source)) {
            return $props;
        }
        $at .= $at === '' ? '' : 'props.';
        $schema = $this->declares($type);
        if (ReadingSource::is($source)) {
            $binding = self::located($at, fn (): array => ReadingSource::validate($source, $this->readings));
            foreach ($strict ? $this->fills($binding) : [] as $fill) {
                if (!\array_key_exists($fill, $schema)) {
                    throw new InvalidScreenTree($at . 'source.reading', "«{$binding['reading']}» fills «{$fill}», which «{$type}» does not declare");
                }
                if (\array_key_exists($fill, $props)) {
                    throw new InvalidScreenTree($at . $fill, "«{$fill}» is read from «{$binding['reading']}»; declare either the value or its source");
                }
            }

            return ['source' => $binding] + $props;
        }

        // WHO MAY BIND IS THE CONTRACT'S, NOT THE NAME'S (greenhouse decisions/0464): it declares the prop a binding fills.
        [$fill, $undeclared, $twice] = \array_key_exists('count', $source)
            ? ['value', 'declares no value prop, so it cannot show a count', 'a counted screen reads its value from its source; declare either value or a count source']
            : ['rows', 'declares no rows prop, so it cannot bind to an entity', 'a bound screen reads its rows from its source; declare either rows or source'];
        if ($strict && !\array_key_exists($fill, $schema)) {
            throw new InvalidScreenTree($at . 'source', "«{$type}» {$undeclared}");
        }
        if ($strict && \array_key_exists($fill, $props)) {
            throw new InvalidScreenTree($at . $fill, $twice);
        }
        $binding = self::located($at, static fn (): array => PublicSource::validate($source));
        if (isset($binding['columns']) && \array_key_exists('columns', $schema) && !\array_key_exists('columns', $props)) {
            $props['columns'] = array_map(
                static fn (string $key): array => ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key))],
                $binding['columns'],
            );
        }

        return ['source' => $binding] + $props;
    }

    /**
     * Do it, and say of what is refused where in the tree it is.
     *
     * @param \Closure(): array<string, mixed> $do
     *
     * @return array<string, mixed>
     */
    private static function located(string $at, \Closure $do): array
    {
        try {
            return $do();
        } catch (InvalidScreenTree $error) {
            throw new InvalidScreenTree($at . $error->path, $error->getMessage());
        }
    }

    private static function standIn(string $type): mixed
    {
        return match ($type) {
            'integer', 'number' => 0,
            'boolean' => false,
            'array', 'object', 'list' => [],
            default => '',
        };
    }
}
