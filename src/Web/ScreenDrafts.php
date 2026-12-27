<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Web;

/**
 * Immutable screen revisions and compare-and-swap activation. Application records never move.
 *
 * @phpstan-type Definition array{type: string, props: array<string, mixed>, word?: array{name: string, version: int, inputs?: array<string, mixed>}}
 */
final readonly class ScreenDrafts
{
    private ScreenCompiler $compiler;

    /** @var (\Closure(Definition): void)|null */
    private ?\Closure $legacyValidate;

    /**
     * @param ScreenCompiler|(\Closure(Definition): void)|null     $compiler      compiles and admits proposals; a Closure is kept only for pre-ScreenCompiler callers
     * @param \Closure(): string                                   $build         what the app is made of now: a revision is of one build
     * @param (\Closure(string, array<string, mixed>): mixed)|null $legacyCompile unused legacy parameter retained only for signature compatibility
     */
    public function __construct(
        private ScreenStore $active,
        private string $directory,
        ScreenCompiler|\Closure|null $compiler,
        private \Closure $build,
        ?\Closure $legacyCompile = null,
    ) {
        $this->compiler = $compiler instanceof ScreenCompiler ? $compiler : new ScreenCompiler();
        $this->legacyValidate = $compiler instanceof \Closure ? $compiler : null;
        unset($legacyCompile);
    }

    /**
     * Current active screens and durable immutable proposals.
     *
     * @return array<string,mixed>
     */
    public function catalogue(): array
    {
        $drafts = [];
        foreach (glob($this->directory . '/*.json') ?: [] as $path) {
            $record = $this->load(basename($path, '.json'));
            $drafts[] = $record;
        }
        $screens = array_map(fn (array $screen): array => $screen + ['definition' => $this->active->definition($screen['name'])], $this->active->catalogue());
        return ['screens' => $screens,'drafts' => $drafts];
    }

    /**
     * Create a new immutable proposal against the current declaration.
     *
     * @param array<string,mixed> $props
     *
     * @return array<string,mixed>
     */
    public function draft(string $name, string $type, array $props): array
    {
        if (!preg_match('/\A[a-z][a-z0-9-]{0,40}\z/', $name)) {
            throw new \DomainException('invalid_name');
        }
        $definition = $this->definitionFor($name, $type, $props);
        if ($this->legacyValidate !== null) {
            ($this->legacyValidate)($definition);
        }
        $this->compiler->admit($name, $definition);
        return $this->save(['kind' => 'draft','name' => $name,'before' => $this->active->definition($name),
            'definition' => $definition,'build' => ($this->build)()]);
    }

    /**
     * What a type and its props propose for a screen, compiled as every door compiles it ({@see ScreenCompiler}): the tree,
     * and the words in it, so what is activated keeps following them.
     *
     * @param array<string,mixed> $props
     *
     * @return Definition
     */
    public function definitionFor(string $name, string $type, array $props): array
    {
        try {
            return $this->compiler->compile($name, $type, $props)['definition'];
        } catch (InvalidScreenTree $error) {
            // The review page knows this refusal by its code, in the language of whoever reads it.
            throw $error->path === 'name' ? new \DomainException('invalid_name', previous: $error) : $error;
        }
    }

    /**
     * What a revision shows a reader who holds these scopes, as its page will once it is active.
     *
     * @param array{definition: Definition} $draft
     * @param list<string>                  $scopes
     *
     * @return Definition
     */
    public function shownTo(array $draft, array $scopes): array
    {
        return $this->compiler->proposed(self::withItsInputs($draft['definition']), $scopes);
    }

    /**
     * What somebody would write to propose a definition again: its words by their name.
     *
     * @param Definition $definition
     *
     * @return array{type: string, props: array<string,mixed>}
     */
    public function asWritten(array $definition): array
    {
        return $this->compiler->asWritten($definition);
    }

    /**
     * A revision always said the inputs of its word: one that does not is asked for them, instead of being taken as it is.
     *
     * @param Definition $definition
     *
     * @return Definition
     */
    private static function withItsInputs(array $definition): array
    {
        if (isset($definition['word'])) {
            $definition['word'] = $definition['word'] + ['inputs' => []];
        }
        if (\is_array($definition['props']['children'] ?? null)) {
            foreach ($definition['props']['children'] as $index => $child) {
                if (\is_array($child) && \is_string($child['type'] ?? null)) {
                    $definition['props']['children'][$index] = self::withItsInputsNode($child);
                }
            }
        }

        return $definition;
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private static function withItsInputsNode(array $node): array
    {
        if (isset($node['word']) && \is_array($node['word'])) {
            $node['word'] = $node['word'] + ['inputs' => []];
        }
        if (\is_array($node['props']['children'] ?? null)) {
            foreach ($node['props']['children'] as $index => $child) {
                if (\is_array($child) && \is_string($child['type'] ?? null)) {
                    $node['props']['children'][$index] = self::withItsInputsNode($child);
                }
            }
        }

        return $node;
    }

    /**
     * Re-read and verify the exact immutable record; malformed presence is never absence.
     *
     * @return array{kind: string, name: string, before: ?Definition, definition: Definition, build: string, createdAt: string, nonce: string, id: string}
     */
    public function load(string $id): array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $id) || !is_file($this->directory . '/' . $id . '.json')) {
            throw new \DomainException('revision_missing');
        }
        try {
            $record = json_decode((string)file_get_contents($this->directory . '/' . $id . '.json'), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \DomainException('revision_changed', previous: $e);
        }
        if (!is_array($record) || !hash_equals($id, self::hash($record))
            || !is_string($record['createdAt'] ?? null) || !is_string($record['nonce'] ?? null)
            || !is_string($record['kind'] ?? null) || !is_string($record['name'] ?? null) || !is_string($record['build'] ?? null)
            || !array_key_exists('before', $record)) {
            throw new \DomainException('revision_changed');
        }
        $draft = [
            'kind' => $record['kind'],
            'name' => $record['name'],
            'before' => $record['before'] === null ? null : self::definition($record['before']),
            'definition' => self::definition($record['definition'] ?? null),
            'build' => $record['build'],
            'createdAt' => $record['createdAt'],
            'nonce' => $record['nonce'],
        ];
        if (array_diff_key($record, $draft) !== []) {
            throw new \DomainException('revision_changed');
        }

        return $draft + ['id' => $id];
    }

    /** @return Definition */
    private static function definition(mixed $value): array
    {
        if (!is_array($value) || !is_string($value['type'] ?? null) || !is_array($value['props'] ?? null)
            || array_diff(array_keys($value), ['type', 'props', 'word']) !== []) {
            throw new \DomainException('revision_changed');
        }

        $props = self::validatedProps($value['props']);

        // A revision of a component, and every one written before words were kept, says no word at all.
        return ['type' => $value['type'], 'props' => $props] + (array_key_exists('word', $value) ? ['word' => self::word($value['word'])] : []);
    }

    /**
     * Validate any nested children carrying a `word` declaration so forged nested words fail on load.
     *
     * @param array<array-key, mixed> $props
     *
     * @return array<string, mixed>
     */
    private static function validatedProps(array $props): array
    {
        if (\is_array($props['children'] ?? null)) {
            foreach ($props['children'] as $index => $child) {
                if (!\is_array($child)) {
                    continue;
                }
                if (array_key_exists('word', $child)) {
                    $child['word'] = self::word($child['word']);
                }
                if (\is_array($child['props'] ?? null)) {
                    $child['props'] = self::validatedProps($child['props']);
                }
                $props['children'][$index] = $child;
            }
        }

        /** @var array<string, mixed> $props */
        return $props;
    }

    /** @return array{name: string, version: int, inputs?: array<string, mixed>} */
    private static function word(mixed $value): array
    {
        if (!is_array($value) || !is_string($value['name'] ?? null) || !is_int($value['version'] ?? null)
            || (array_key_exists('inputs', $value) && !is_array($value['inputs']))
            || array_diff(array_keys($value), ['name', 'version', 'inputs']) !== []) {
            throw new \DomainException('revision_changed');
        }

        return ['name' => $value['name'], 'version' => $value['version']] + (array_key_exists('inputs', $value) ? ['inputs' => $value['inputs']] : []);
    }

    /**
     * A review names the exact proposal and whether its base/build are still current.
     *
     * @return array<string,mixed>
     */
    public function review(string $id): array
    {
        $d = $this->load($id);
        $d['current'] = $this->active->definition($d['name']);
        $d['restorable'] = $d['build'] === ($this->build)() && self::hash($d['definition']) === self::hash($d['current']);
        $d['fresh'] = $d['build'] === ($this->build)() && self::hash($d['before']) === self::hash($d['current']);
        return $d;
    }

    /**
     * Refuse a changed build or base before activating exactly this declaration.
     *
     * @return array<string,mixed>
     */
    public function promote(string $id): array
    {
        $d = $this->load($id);
        if ($d['kind'] !== 'draft') {
            throw new \DomainException('not_a_draft');
        }
        return $this->activate($d, $d['before'], $d['definition'], 'promotion');
    }

    /**
     * Restore the prior declaration only while the promoted declaration remains current.
     *
     * @return array<string,mixed>
     */
    public function rollback(string $id): array
    {
        $r = $this->load($id);
        if ($r['kind'] !== 'draft') {
            throw new \DomainException('not_a_draft');
        }
        return $this->activate($r, $r['definition'], $r['before'], 'rollback');
    }

    /**
     * @param array<string,mixed> $source
     * @param Definition|null     $before
     * @param Definition|null     $after
     *
     * @return array<string,mixed>
     */
    private function activate(array $source, ?array $before, ?array $after, string $action): array
    {
        if ($source['build'] !== ($this->build)()) {
            throw new \DomainException('build_changed');
        }
        // Restoring the recorded baseline does not require that older type to offer a preview factory.
        if ($after !== null && $action === 'promotion') {
            if ($this->legacyValidate !== null) {
                ($this->legacyValidate)($after);
            }
            try {
                $this->compiler->admit($source['name'], self::withItsInputs($after));
            } catch (InvalidScreenTree $error) {
                throw $error->path === 'name' ? new \DomainException('invalid_name', previous: $error) : $error;
            }
        }
        if (!$this->active->compareAndSwap($source['name'], self::hash($before), $after)) {
            throw new \DomainException('base_changed');
        }
        return ['id' => $source['id'],'name' => $source['name'],'action' => $action,'before' => $before,'after' => $after];
    }

    /** Canonical map ordering makes a revision describe values, not object key order. */
    public static function hash(mixed $value): string
    {
        $canonical = function (mixed $v) use (&$canonical): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map($canonical, $v);
        };
        return hash('sha256', json_encode($canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<string,mixed> $record
     *
     * @return array<string,mixed>
     */
    private function save(array $record): array
    {
        $record += ['createdAt' => gmdate(DATE_ATOM),'nonce' => bin2hex(random_bytes(12))];
        $id = self::hash($record);
        if (!is_dir($this->directory)) {
            mkdir($this->directory, 0700, true);
        }
        $temporary = tempnam($this->directory, '.draft-');
        if ($temporary === false) {
            throw new \RuntimeException('Cannot stage immutable revision');
        }
        try {
            $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (file_put_contents($temporary, $json) !== strlen($json)) {
                throw new \RuntimeException('Cannot write immutable revision');
            }
            // Publish the complete file atomically, refusing to replace an existing revision.
            if (!link($temporary, $this->directory . '/' . $id . '.json')) {
                throw new \RuntimeException('Cannot publish immutable revision');
            }
        } finally {
            unlink($temporary);
        }
        return $record + ['id' => $id];
    }
}
