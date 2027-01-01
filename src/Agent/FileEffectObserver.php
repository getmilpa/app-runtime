<?php

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\EffectObservation;

/**
 * Host-side observation of promotable file effects; failed observation never means an empty diff.
 * Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency
 */
final class FileEffectObserver
{
    /** Who says what a call did to its tree. */
    private const PRODUCER = 'app-runtime/file-effects/v1';

    /**
     * The same observation when the judge's finding is all it carries: it is news, and it binds no proposal that a
     * recorded edit may start from ({@see RecordedEdit}).
     */
    public const FINDING_ONLY = 'app-runtime/file-effects-finding-only/v1';

    /** Canonical bare PHP identifier pattern for a plugin name. */
    private const PLUGIN_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /** Snapshot the current copy using the same manifest/diff vocabulary as promotion.
     * @return array<string, string>|null
     */
    public static function trialSnapshot(TrialWorkspace $workspace): ?array
    {
        try {
            $state = $workspace->manifest();
            foreach ($workspace->diff() as $path => $change) {
                if ($change['status'] === 'deleted') {
                    unset($state[$path]);
                } else {
                    $state[$path] = (string) $change['sha256'];
                }
            }
            foreach ($state as $digest) {
                if (preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
                    return null;
                }
            }
            ksort($state);
            return $state;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Capture only the paths the pending promotion can touch.
     * @param list<string> $paths
     *
     * @return array<string, string>|null
     */
    public static function hostSnapshot(string $root, array $paths): ?array
    {
        try {
            $state = [];
            foreach ($paths as $path) {
                $file = $root . '/' . $path;
                if (is_link($file)) {
                    return null;
                }
                if (!file_exists($file)) {
                    continue;
                }
                $digest = hash_file('sha256', $file);
                if ($digest === false) {
                    return null;
                }
                $state[$path] = $digest;
            }
            ksort($state);
            return $state;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Digest of the trial workspace's materialized host baseline manifest, or null if unreadable.
     */
    public static function baseDigest(TrialWorkspace $workspace): ?string
    {
        try {
            $manifest = $workspace->manifest();
            ksort($manifest);

            return hash('sha256', json_encode($manifest, \JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Separate proposal and application identities; another workspace never creates novelty.
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     * @param list<string>               $evidence
     * @param list<string>               $diagnostics
     * @param bool                       $findingOnly whether the diagnostics come from a proposal nobody may edit from
     * @param ?string                    $baseDigest  optional digest of the trial's materialized host baseline
     */
    public static function compare(?array $before, ?array $after, string $stage, array $evidence = [], array $diagnostics = [], bool $findingOnly = false, ?string $baseDigest = null): EffectObservation
    {
        if ($before === null || $after === null) {
            return new EffectObservation(self::PRODUCER, false);
        }
        $identities = [];
        $scoped = $baseDigest !== null && $baseDigest !== '';
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $path) {
            if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
                $payload = $scoped ? [$stage, $baseDigest, $path, $after[$path] ?? null] : [$stage, $path, $after[$path] ?? null];
                $identities[] = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            }
        }
        sort($identities);
        return new EffectObservation($findingOnly ? self::FINDING_ONLY : self::PRODUCER, true, $identities, $evidence, $diagnostics);
    }

    /** A structured native test verdict witnesses behavior of this exact copied input tree.
     * @param array<string, mixed>       $arguments
     * @param array<string, string>|null $state
     * @param array<string, mixed>|null  $output
     *
     * @return list<string>
     */
    public static function testEvidence(string $tool, array $arguments, ?array $state, ?array $output): array
    {
        if ($tool !== 'test' || $state === null || ($output['ok'] ?? null) !== true
            || ($output['ran'] ?? null) !== true || !is_int($output['tests'] ?? null) || $output['tests'] < 1
            || !is_int($output['assertions'] ?? null) || $output['assertions'] < 1
            || ($output['errors'] ?? null) !== 0 || ($output['failures'] ?? null) !== 0) {
            return [];
        }
        $scope = ['path' => self::evidencePath($arguments), 'filter' => trim((string) ($arguments['filter'] ?? ''))];

        return [hash('sha256', json_encode(['native-test/v1', EffectObservation::argumentsDigest($scope), $state], JSON_THROW_ON_ERROR))];
    }

    /** A failed executed assertion can inform the next step without certifying behavior.
     * Stable scope and copied bytes consume this diagnostic once; output prose and trial ids do not.
     *
     * @param array<string, mixed>      $arguments
     * @param array<mixed>|null         $state
     * @param array<string, mixed>|null $output
     *
     * @return list<string>
     */
    public static function testDiagnostics(string $tool, array $arguments, ?array $state, ?array $output): array
    {
        if ($tool !== 'test' || $state === null || $state === [] || !self::isExecutedAssertionFailure($output)) {
            return [];
        }
        $scope = self::diagnosticScope($arguments);
        if ($scope === null || !self::hasValidStateDigests($state)) {
            return [];
        }
        ksort($state);

        return [hash('sha256', json_encode(['native-test-diagnostic/v1', EffectObservation::argumentsDigest($scope), $state], JSON_THROW_ON_ERROR))];
    }

    /** @param array<string, mixed>|null $output */
    private static function isExecutedAssertionFailure(?array $output): bool
    {
        return ($output['ok'] ?? null) === false
            && ($output['ran'] ?? null) === true
            && is_int($output['tests'] ?? null) && $output['tests'] >= 1
            && is_int($output['assertions'] ?? null) && $output['assertions'] >= 1
            && ($output['errors'] ?? null) === 0
            && is_int($output['failures'] ?? null) && $output['failures'] >= 1 && $output['failures'] <= $output['tests'];
    }

    /** @param array<string, mixed> $arguments */
    private static function evidencePath(array $arguments): string
    {
        $path = is_string($arguments['path'] ?? null) ? trim($arguments['path']) : '';
        if ($path !== '' || !is_string($arguments['plugin'] ?? null)) {
            return $path;
        }
        $plugin = trim($arguments['plugin']);

        return preg_match(self::PLUGIN_PATTERN, $plugin) === 1 ? 'tests/Plugins/' . $plugin : '';
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{path: string, filter: string}|null
     */
    private static function diagnosticScope(array $arguments): ?array
    {
        if (!self::isOptionalString($arguments, 'path')
            || !self::isOptionalString($arguments, 'plugin')
            || !self::isOptionalString($arguments, 'filter')) {
            return null;
        }

        $rawPath = trim((string) ($arguments['path'] ?? ''));
        $plugin = trim((string) ($arguments['plugin'] ?? ''));
        $filter = trim((string) ($arguments['filter'] ?? ''));

        if ($plugin !== '' && preg_match(self::PLUGIN_PATTERN, $plugin) !== 1) {
            return null;
        }

        $path = '';
        if ($rawPath !== '') {
            $normalized = self::normalizeRelativePath($rawPath);
            if ($normalized === null) {
                return null;
            }
            if ($plugin !== '' && preg_match('~^tests/Plugins/([A-Za-z_][A-Za-z0-9_]*)(?:/|$)~D', $normalized, $match) === 1 && $match[1] !== $plugin) {
                return null;
            }
            $path = $normalized;
        } elseif ($plugin !== '') {
            $path = 'tests/Plugins/' . $plugin;
        }

        return $path === '' && $filter === '' ? null : ['path' => $path, 'filter' => $filter];
    }

    /** @param array<string, mixed> $arguments */
    private static function isOptionalString(array $arguments, string $key): bool
    {
        return !array_key_exists($key, $arguments) || $arguments[$key] === null || is_string($arguments[$key]);
    }

    private static function normalizeRelativePath(string $path): ?string
    {
        if (str_starts_with($path, '/')) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }

        return $parts === [] ? null : implode('/', $parts);
    }

    /** @param array<mixed> $state */
    private static function hasValidStateDigests(array $state): bool
    {
        foreach ($state as $name => $digest) {
            if (!is_string($name) || $name === '' || !is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
                return false;
            }
        }

        return true;
    }
}
