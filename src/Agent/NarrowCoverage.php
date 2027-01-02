<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\Evidence;
use Milpa\Agent\EvidenceKind;
use Milpa\EventStore\Event;

/**
 * Classifies whether a closed todo's receipts cover only a single narrow target
 * (one observed route/screen or one `tests/Plugins/<Plugin>` subtree).
 *
 * @internal
 */
final class NarrowCoverage
{
    /**
     * Returns `[targetKey, label]` when every receipt on a todo covers only one observed route/screen
     * or one narrow plugin test / route; otherwise null.
     *
     * @param non-empty-list<Evidence>                   $evidence
     * @param array{subject: string, seq: int, ...}|null $observation
     * @param list<Event>|null                           $stream
     *
     * @return array{0: string, 1: string}|null
     */
    public static function of(array $evidence, ?array $observation, ?array $stream): ?array
    {
        if ($observation !== null && !isset($observation['capability'])) {
            $subjectKey = strtolower(trim($observation['subject'], '/'));

            return array_filter($evidence, static fn ($e): bool => $e->kind !== EvidenceKind::ScreenServed || strtolower(trim($e->reference, '/')) !== $subjectKey) !== []
                ? null
                : ['screen:' . $subjectKey, 'the observed ' . (str_starts_with($observation['subject'], '/') ? 'route' : 'screen') . " «{$observation['subject']}» (seq {$observation['seq']})"];
        }
        $key = $label = null;
        foreach ($evidence as $entry) {
            $ref = trim($entry->reference);
            $current = match ($entry->kind) {
                EvidenceKind::ScreenServed => $ref === '' ? null
                    : ['screen:' . strtolower(trim($ref, '/')), (str_starts_with($ref, '/') ? 'route' : 'screen') . " «{$ref}»"],
                EvidenceKind::TestPassed => self::narrowPluginTest($ref, $stream !== null ? LastTestRun::resolvedPath($stream, $ref) : null),
                default => null,
            };
            if ($current === null || ($key !== null && $key !== $current[0])) {
                return null;
            }
            [$key, $label] = $current;
        }

        return [$key, $label];
    }

    /**
     * Classifies whether a `test-passed` reference targets only a single `tests/Plugins/<Plugin>`
     * subtree, preferring the executor-resolved house-relative path from the stream when recorded
     * and falling back to lexical path canonicalization.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function narrowPluginTest(string $ref, ?string $resolvedPath = null): ?array
    {
        if ($resolvedPath !== null) {
            $plugin = $resolvedPath === '' ? null : self::pluginFromPath($resolvedPath, relativeOnly: true);

            return $plugin === null ? null : ['plugin:' . strtolower($plugin), "plugin «{$plugin}» ({$ref})"];
        }
        $target = self::extractTestTarget($ref);
        if ($target === null) {
            return null;
        }
        $plugin = self::pluginFromPath($target, relativeOnly: false);

        return $plugin === null ? null : ['plugin:' . strtolower($plugin), "plugin «{$plugin}» ({$ref})"];
    }

    /** Strips an optional PHPUnit CLI prefix while preserving spaces inside plain filesystem paths. */
    private static function extractTestTarget(string $ref): ?string
    {
        if (preg_match('~^(?:php\s+)?(?:\.?/?vendor/bin/)?phpunit(?:\s+(.*))?\z~', $ref, $cli) === 1) {
            $target = trim($cli[1] ?? '');
            if ($target === '') {
                return null;
            }
            if (\strlen($target) >= 2 && (($target[0] === '"' && str_ends_with($target, '"')) || ($target[0] === "'" && str_ends_with($target, "'")))) {
                $target = substr($target, 1, -1);
            } elseif (preg_match('/\s/', $target) === 1 || str_starts_with($target, '-')) {
                return null;
            }
        } else {
            $target = $ref;
        }

        return $target === '' || preg_match('/[\r\n\0]/', $target) === 1 ? null : $target;
    }

    /** Canonicalizes lexical path segments and returns the single plugin name under `tests/Plugins/<Plugin>`, or null. */
    private static function pluginFromPath(string $path, bool $relativeOnly): ?string
    {
        $normalized = str_replace('\\', '/', $path);
        $drive = preg_match('~^[A-Za-z]:/~', $normalized) === 1;
        $absolute = $drive || str_starts_with($normalized, '/');
        if ($drive) {
            $normalized = substr($normalized, 2);
        }
        $segments = [];
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments !== [] && end($segments) !== '..') {
                    array_pop($segments);
                } elseif (!$absolute) {
                    $segments[] = '..';
                }
                continue;
            }
            $segments[] = $segment;
        }
        if ($relativeOnly || (!$absolute && ($segments[0] ?? null) !== '..')) {
            return ($segments[0] ?? null) === 'tests' && ($segments[1] ?? null) === 'Plugins'
                && isset($segments[2]) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segments[2]) === 1
                ? $segments[2] : null;
        }
        if ($segments === [] || end($segments) === 'tests' || \array_slice($segments, -2) === ['tests', 'Plugins']) {
            return null;
        }
        for ($i = \count($segments) - 3; $i >= 0; --$i) {
            if ($segments[$i] === 'tests' && $segments[$i + 1] === 'Plugins'
                && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segments[$i + 2]) === 1) {
                return $segments[$i + 2];
            }
        }

        return null;
    }
}
