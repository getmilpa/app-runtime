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
 * THE ONE PLACE WHERE A SCREEN IS COMPILED (greenhouse decisions/0675).
 *
 * A screen is written as a tree of components and words of the house, and served as a tree of components. That step was
 * taken apart in the declaration, the draft, its preview, its promotion and the page, each with rules of its own: a word
 * inside a literal tree was accepted by one and was a 422 behind another. Now each of them asks here and none decides.
 * {@see ScreenStore} and {@see ScreenDrafts} only keep what this gives them.
 *
 * What it asks of the house it asks when it compiles: a plugin may register a component, a preview or a reading after
 * this was made. With nothing to ask — a store used on its own — every type is taken as it is written.
 *
 * @phpstan-type Definition array{type: string, props: array<string, mixed>, word?: array{name: string, version: int, inputs?: array<string, mixed>}}
 */
final readonly class ScreenCompiler
{
    /**
     * @param (\Closure(): ?ScreenComponents)|null $registry the components and words this house renders
     * @param (\Closure(): ?HouseReadings)|null    $readings the readings it lends to its screens
     * @param ScreenPreviewRegistry|null           $previews what a proposal can be looked at with; null: nobody proposes here
     * @param list<string>                         $types    the types a caller without a registry takes; none: any
     */
    public function __construct(
        private ?\Closure $registry = null,
        private ?ComponentWords $words = null,
        private ?\Closure $readings = null,
        private ?ScreenPreviewRegistry $previews = null,
        private array $types = [],
    ) {
    }

    /**
     * Compile what somebody wrote, or refuse it by the path of what is wrong. Nothing is read to do it.
     *
     * An undeclared prop is not refused: contracts are not complete (greenhouse decisions/0479). It is named in `ignored`,
     * beside what the root component `declares`.
     *
     * @param mixed                $props what the caller gave as props
     * @param array<string, mixed> $data  the `columns`, `rows` and `source` given beside the props
     *
     * @return array{definition: Definition, ignored: list<string>, declares: list<string>}
     *
     * @throws InvalidScreenTree
     */
    public function compile(string $name, string $type, mixed $props, array $data = []): array
    {
        $compilation = $this->compilation([]);
        $this->refuseATakenName($name, $type);
        if (!\is_array($props) || ($props !== [] && array_is_list($props))) {
            throw new InvalidScreenTree('props', 'props must be an object');
        }
        if (isset($data['source']) && !\is_array($data['source'])) {
            throw new InvalidScreenTree('source', 'source must be an object: {entity, columns} or {reading, arguments}');
        }

        $definition = $compilation->written($type, $props, $data);
        ScreenTree::refuseWhatNothingReads(['type' => $type, 'props' => $props], $compilation->takes(...));
        $ignored = $this->judged($definition, $compilation, array_keys($data));
        $definition['props']['name'] ??= $name;

        return ['definition' => $definition, 'ignored' => $ignored, 'declares' => array_keys($compilation->declares($definition['type']))];
    }

    /**
     * What a kept definition shows a reader. Its words are compiled again for the scopes that reader holds, and refused
     * once they are not the version it was compiled with; for a reader with none, it is the definition itself.
     *
     * @param Definition                                                     $definition
     * @param list<string>|null                                              $scopes     null: every part that some reader could see
     * @param (\Closure(array<array-key, mixed>): array<string, mixed>)|null $read       reads what fills a word; null: a stand-in takes its place
     *
     * @return Definition
     *
     * @throws InvalidScreenTree
     */
    public function forReader(array $definition, ?array $scopes, ?\Closure $read = null): array
    {
        return $this->words === null || !self::hasWords($definition) ? $definition : $this->compilation($scopes, $read)->kept($definition);
    }

    /**
     * Refuse a proposal that could not be looked at, or that is not what its own words say: a component this house does not
     * have, a word that changed, or a part without a preview — also one only some readers see, whoever looks at it now.
     *
     * @param Definition $definition
     *
     * @throws InvalidScreenTree
     * @throws \DomainException  `preview_not_configured`, or `revision_changed` for a tree that is not the one its words give
     */
    public function admit(string $name, array $definition): void
    {
        $this->refuseATakenName($name, $definition['word']['name'] ?? $definition['type']);
        $shown = $this->proposed($definition, []);
        if (ScreenDrafts::hash($shown) !== ScreenDrafts::hash($definition)) {
            throw new \DomainException('revision_changed');
        }
        foreach ([$shown, ...(self::hasWords($definition) ? [$this->proposed($definition, null)] : [])] as $tree) {
            try {
                $this->previews === null || ScreenTree::validate($tree['type'], $tree['props'], $this->previews->types() ?: ['']);
            } catch (InvalidScreenTree) {
                throw new \DomainException('preview_not_configured');
            }
        }
    }

    /**
     * What a proposal shows a reader: {@see self::forReader()}, of components this house has, given what they need.
     *
     * @param Definition        $definition
     * @param list<string>|null $scopes
     *
     * @return Definition
     *
     * @throws InvalidScreenTree
     */
    public function proposed(array $definition, ?array $scopes): array
    {
        $shown = $this->words !== null && self::hasWords($definition)
            ? $this->forReader($definition, $scopes)
            : $this->compilation($scopes)->kept($definition);
        ScreenTree::validate($shown['type'], $shown['props'], $this->registered()?->types() ?? $this->types);
        $this->judged($shown, $this->compilation([]));

        return $shown;
    }

    /**
     * What somebody would write to get a kept definition: each word by its name, with its inputs and its data.
     *
     * @param Definition $definition
     *
     * @return array{type: string, props: array<string, mixed>}
     */
    public function asWritten(array $definition): array
    {
        $props = $definition['props'];
        $word = $props['source']['word'] ?? $definition['word'] ?? null;
        if (\is_array($word['inputs'] ?? null)) {
            try {
                $gives = $this->forReader(['type' => $definition['type'], 'props' => [], 'word' => $definition['word'] ?? $word], [])['props'];
            } catch (InvalidScreenTree) {
                $gives = []; // the word is another now: all the data that is there is offered back
            }
            $data = array_diff_key(array_intersect_key($props, array_flip(ScreenCompilation::DATA)), $gives);
            if (isset($data['source']['word'])) {
                unset($data['source']['word']);
            }

            return ['type' => $word['name'], 'props' => [...array_filter($word['inputs'], static fn (mixed $value): bool => $value !== null), ...$data]];
        }
        foreach (\is_array($props['children'] ?? null) ? $props['children'] : [] as $index => $child) {
            if (\is_array($child) && \is_string($child['type'] ?? null) && \is_array($child['props'] ?? null)) {
                $props['children'][$index] = $this->asWritten($child) + array_diff_key($child, ['word' => true]);
            }
        }

        return ['type' => $definition['type'], 'props' => $props];
    }

    /**
     * Every word a kept definition names, at any depth.
     *
     * @param array<array-key, mixed> $definition
     *
     * @return list<string>
     */
    public static function wordsIn(array $definition): array
    {
        $names = array_filter([$definition['word']['name'] ?? null, $definition['props']['source']['word']['name'] ?? null], \is_string(...));
        foreach (\is_array($definition['props']['children'] ?? null) ? $definition['props']['children'] : [] as $child) {
            $names = [...$names, ...(\is_array($child) ? self::wordsIn($child) : [])];
        }

        return array_values(array_unique($names));
    }

    /**
     * Judge a compiled tree against the contracts of its components, and name what none of them declares.
     *
     * @param Definition   $definition
     * @param list<string> $given      the props of the root that came as data
     *
     * @return list<string>
     */
    private function judged(array $definition, ScreenCompilation $compilation, array $given = []): array
    {
        $registry = $this->registered();
        $components = $registry?->primitives() ?? [];
        RepeatExpander::refuseWhatIsNeverDone($definition['type'], $definition['props'], array_values(array_diff($registry?->types() ?? [], $components)));
        if ($registry === null) {
            return [];
        }
        $schemas = [];
        foreach ($components as $component) {
            $schemas[$component] = $compilation->declares($component);
        }

        return ContractJudge::judge($definition, $schemas, [...$given, ...$compilation->fills($definition['props']['source'] ?? null)], filledBy: $compilation->fills(...));
    }

    /** @param Definition $definition */
    private static function hasWords(array $definition): bool
    {
        return self::wordsIn($definition) !== [];
    }

    /** A stored screen cannot take the name of a registered component with another contract. */
    private function refuseATakenName(string $name, string $type): void
    {
        if ($this->registered()?->conflicts(trim($name), $type)) {
            throw new InvalidScreenTree('name', 'screen name conflicts with a registered component');
        }
    }

    private function registered(): ?ScreenComponents
    {
        return $this->registry === null ? null : ($this->registry)();
    }

    /**
     * @param list<string>|null                                              $scopes
     * @param (\Closure(array<array-key, mixed>): array<string, mixed>)|null $read
     */
    private function compilation(?array $scopes, ?\Closure $read = null): ScreenCompilation
    {
        $registry = $this->registered();

        return new ScreenCompilation($registry, $registry?->types() ?? $this->types, $registry?->primitives() ?? [], $this->words, $this->readings === null ? null : ($this->readings)(), $scopes, $read);
    }
}
