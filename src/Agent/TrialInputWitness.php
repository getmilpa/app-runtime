<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/**
 * Bounded evidence of file consultations in one copied-app execution. Known describes this scope,
 * never complete or semantic execution dependencies. Only the trusted observer constructs it.
 */
abstract readonly class TrialInputWitness
{
    public const SCOPE = 'copied-app-file-content-presence-and-directory-members/v1';
    private const EXCLUDED = ['vendor', 'var', '.phpunit.cache', '.env', 'trial-run.php'];

    /** @param array<string, array{facets: list<string>, before: array<string, mixed>}> $inputs
     * @param (\Closure(): ?bool)|null $compareDraft host-only comparison in the selected copy
     */
    final protected function __construct(
        public TrialInputAttempt $attempt,
        public string $status,
        public array $inputs = [],
        private ?\Closure $compareDraft = null,
    ) {
    }

    /** A configured observer that could not establish an input does not erase failure history. */
    public static function unknown(TrialInputAttempt $attempt): static
    {
        return new static($attempt, 'unknown');
    }

    /** Validate correlation and the closed file-state vocabulary before the guard can use it.
     * @param array<string, mixed> $record
     */
    public static function fromObservation(TrialInputAttempt $attempt, array $record): static
    {
        if (!static::supports($attempt) || !self::matchesRecord($attempt, $record)) {
            return static::unknown($attempt);
        }
        if (($record['status'] ?? null) === 'partial') {
            return new static($attempt, 'partial');
        }
        $inputs = $record['inputs'] ?? null;
        if (($record['status'] ?? null) !== 'known' || !is_array($inputs) || $inputs === []
            || count($inputs) > 4096 || !static::covers($attempt, $inputs)) {
            return static::unknown($attempt);
        }
        $normalized = [];
        foreach ($inputs as $path => $entry) {
            if (!is_string($path) || !self::validPath($path)) {
                return static::unknown($attempt);
            }
            $clean = self::normalizeEntry($entry);
            if ($clean === null) {
                return static::unknown($attempt);
            }
            $normalized[$path] = $clean;
        }
        ksort($normalized);

        return new static($attempt, 'known', $normalized);
    }

    /** @param array<string, mixed> $record */
    private static function matchesRecord(TrialInputAttempt $attempt, array $record): bool
    {
        return ($record['id'] ?? null) === $attempt->id
            && ($record['copy'] ?? null) === $attempt->copy
            && ($record['operation'] ?? null) === $attempt->operation
            && ($record['arguments'] ?? null) === $attempt->arguments
            && ($record['scope'] ?? null) === self::SCOPE
            && ($record['complete_execution_inputs'] ?? null) === false;
    }

    /**
     * @return array{facets: list<string>, before: array<string, mixed>}|null
     */
    private static function normalizeEntry(mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }
        $facets = $entry['facets'] ?? null;
        $before = $entry['before'] ?? null;
        if (!is_array($facets) || !array_is_list($facets) || $facets === [] || !is_array($before)) {
            return null;
        }
        $validFacets = [];
        foreach ($facets as $facet) {
            if (!in_array($facet, ['content', 'presence', 'members'], true)) {
                return null;
            }
            $validFacets[] = $facet;
        }
        $state = self::normalizeBeforeState($before, $validFacets);
        if ($state === null) {
            return null;
        }
        sort($validFacets);

        return ['facets' => array_values(array_unique($validFacets)), 'before' => $state];
    }

    /**
     * @param array<array-key, mixed> $before
     * @param list<string>            $facets
     *
     * @return array<string, mixed>|null
     */
    private static function normalizeBeforeState(array $before, array $facets): ?array
    {
        $kind = $before['kind'] ?? null;
        if (!in_array($kind, ['file', 'directory', 'missing'], true)) {
            return null;
        }
        $state = ['kind' => $kind];
        if ($kind === 'file' && in_array('content', $facets, true)) {
            if (!is_string($before['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $before['sha256'])) {
                return null;
            }
            $state['sha256'] = $before['sha256'];
        }
        if ($kind === 'directory' && in_array('members', $facets, true)) {
            $members = $before['members'] ?? null;
            if (!is_array($members) || !array_is_list($members)) {
                return null;
            }
            foreach ($members as $member) {
                if (!is_string($member) || !preg_match('~^[^/\\\\\x00-\x1f]+$~D', $member) || in_array($member, ['.', '..'], true)) {
                    return null;
                }
            }
            sort($members);
            $state['members'] = $members;
        }

        return $state;
    }

    /** Whether this operation belongs to the witness contract. */
    abstract protected static function supports(TrialInputAttempt $attempt): bool;

    /** Whether the observation includes the input required by this operation's contract.
     * @param array<array-key, mixed> $inputs
     */
    abstract protected static function covers(TrialInputAttempt $attempt, array $inputs): bool;

    /** Identity excludes the workspace and attempt, which change even when the input does not. */
    public function identity(): string
    {
        return hash('sha256', (string) json_encode([self::SCOPE, $this->inputs], JSON_UNESCAPED_SLASHES));
    }

    /** True is unchanged, false is changed, null means comparison could not be established. */
    public function matchesCurrent(): ?bool
    {
        if ($this->status !== 'known') {
            return null;
        }
        if ($this->compareDraft !== null) {
            return ($this->compareDraft)();
        }
        $changed = false;
        foreach ($this->inputs as $relative => $entry) {
            $path = $this->attempt->root;
            clearstatcache();
            if (is_link($path) || !is_dir($path)) {
                return null;
            }
            foreach ($relative === '.' ? [] : explode('/', $relative) as $part) {
                $path .= '/' . $part;
                if (is_link($path)) {
                    return null;
                }
            }
            $kind = is_file($path) ? 'file' : (is_dir($path) ? 'directory' : 'missing');
            if ($kind === 'missing' && file_exists($path)) {
                return null;
            }
            // A failed lookup under an unreadable parent is not evidence of absence.
            if ($kind === 'missing') {
                $parent = dirname($path);
                while (!file_exists($parent) && $parent !== dirname($parent)) {
                    $parent = dirname($parent);
                }
                if (!is_dir($parent) || !is_readable($parent) || !is_executable($parent)) {
                    return null;
                }
            }
            $current = ['kind' => $kind];
            if ($kind === 'file' && in_array('content', $entry['facets'], true)) {
                $digest = @hash_file('sha256', $path);
                if ($digest === false) {
                    return null;
                }
                $current['sha256'] = $digest;
            }
            if ($kind === 'directory' && in_array('members', $entry['facets'], true)) {
                $members = @scandir($path);
                if ($members === false) {
                    return null;
                }
                $members = array_values(array_diff($members, ['.', '..'], $relative === '.' ? self::EXCLUDED : []));
                sort($members);
                $current['members'] = $members;
            }
            $changed = $changed || $current !== $entry['before'];
        }

        return !$changed;
    }

    /** Paths are relative to the observed copy, without links or traversal aliases. */
    private static function validPath(string $path): bool
    {
        if ($path === '.') {
            return true;
        }
        if ($path === '' || str_starts_with($path, '/') || preg_match('~[\\\\\x00-\x1f]~', $path)) {
            return false;
        }
        $parts = explode('/', $path);

        return array_intersect($parts, ['', '.', '..']) === [] && !in_array($parts[0], self::EXCLUDED, true);
    }
}
