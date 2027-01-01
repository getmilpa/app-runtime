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

use Milpa\AppRuntime\Config\SecretFiles;

/**
 * Discovers the default house-local JSON state files a plugin uses when no explicit `storage` block is configured.
 *
 * Combines the conventional entity-derived `var/<entity>s.json` paths with safe static token inspection of
 * `src/Plugins/<Plugin>/<Plugin>.php` so custom file-backed tables (e.g. `var/training_sessions.json`) are
 * mounted writable under confinement without executing plugin code. Every discovered path is validated fail-closed.
 *
 * @internal
 */
final class PluginStoreScanner
{
    /** Upper bound on plugin class file bytes tokenized during static store discovery (512 KiB). */
    private const MAX_PLUGIN_BYTES = 524_288;

    /** Strict relative `var/*.json` path pattern: no leading slash, traversal, dotfiles, backslashes, or control bytes. */
    private const VALID_STORE_PATTERN = '/\Avar\/(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*\/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.json\z/';

    /** @var array<int, true> */
    private const TRIVIA_TOKENS = [
        \T_WHITESPACE => true,
        \T_COMMENT => true,
        \T_DOC_COMMENT => true,
    ];

    /**
     * Returns the sorted, deduplicated default relative `var/*.json` store paths for `$plugin`.
     *
     * @return list<string>
     */
    public static function defaultPaths(string $root, string $plugin): array
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $plugin) !== 1) {
            return [];
        }

        $derived = array_map(
            static fn (string $file): string => 'var/' . strtolower(basename($file, '.php')) . 's.json',
            glob(rtrim($root, '/') . '/src/Plugins/' . $plugin . '/Entities/*.php') ?: [],
        );
        $discovered = self::scanPluginClass($root, $plugin);
        $paths = array_values(array_unique([...$derived, ...$discovered]));
        sort($paths, \SORT_STRING);

        return $paths;
    }

    /**
     * Tokenizes `src/Plugins/<Plugin>/<Plugin>.php` without executing it and returns validated relative `var/*.json` paths.
     *
     * @return list<string>
     */
    private static function scanPluginClass(string $root, string $plugin): array
    {
        $source = self::readPluginSource($root, $plugin);
        if ($source === null) {
            return [];
        }

        $tokens = token_get_all($source);
        $count = \count($tokens);
        $found = [];
        $prev1 = null;
        $prev2 = null;

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (\is_array($token) && isset(self::TRIVIA_TOKENS[$token[0]])) {
                continue;
            }

            $candidate = self::extractCandidate($token, $prev1, $prev2, $tokens[$i + 1] ?? null);
            if ($candidate !== null && self::isValidStorePath($root, $candidate)) {
                $found[$candidate] = true;
            }

            $prev2 = $prev1;
            $prev1 = $token;
        }

        $paths = array_keys($found);
        sort($paths, \SORT_STRING);

        return $paths;
    }

    private static function readPluginSource(string $root, string $plugin): ?string
    {
        $base = rtrim($root, '/');
        $segments = ['src', 'Plugins', $plugin, $plugin . '.php'];
        $walked = $base;
        foreach ($segments as $segment) {
            $walked .= '/' . $segment;
            if (is_link($walked)) {
                return null;
            }
        }
        if (!is_file($walked)) {
            return null;
        }

        $realRoot = realpath($base);
        $realFile = realpath($walked);
        if ($realRoot === false || $realFile === false || !str_starts_with($realFile, rtrim($realRoot, '/') . '/src/Plugins/' . $plugin . '/')) {
            return null;
        }

        $size = filesize($realFile);
        if ($size === false || $size === 0 || $size > self::MAX_PLUGIN_BYTES) {
            return null;
        }

        $contents = file_get_contents($realFile);

        return \is_string($contents) ? $contents : null;
    }

    /**
     * @param array{int, string, int}|string      $token
     * @param array{int, string, int}|string|null $prev1
     * @param array{int, string, int}|string|null $prev2
     * @param array{int, string, int}|string|null $next
     */
    private static function extractCandidate(array|string $token, array|string|null $prev1, array|string|null $prev2, array|string|null $next): ?string
    {
        if (!\is_array($token)) {
            return null;
        }

        if ($token[0] === \T_CONSTANT_ENCAPSED_STRING) {
            $value = self::unquoteLiteral($token[1]);
            if ($value === null) {
                return null;
            }
            if (str_starts_with($value, 'var/')) {
                return $value;
            }
            if (str_starts_with($value, '/var/') && $prev1 === '.' && !(\is_array($prev2) && $prev2[0] === \T_CONSTANT_ENCAPSED_STRING)) {
                return substr($value, 1);
            }

            return null;
        }

        if (
            $token[0] === \T_ENCAPSED_AND_WHITESPACE
            && $next === '"'
            && ($prev1 === '}' || (\is_array($prev1) && $prev1[0] === \T_VARIABLE))
        ) {
            $value = self::decodeDoubleQuoted($token[1]);

            return $value !== null && str_starts_with($value, '/var/') ? substr($value, 1) : null;
        }

        return null;
    }

    private static function unquoteLiteral(string $literal): ?string
    {
        if (\strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            return preg_replace('/\\\\([\\\\\'])/', '$1', $inner);
        }
        if ($quote === '"') {
            return self::decodeDoubleQuoted($inner);
        }

        return null;
    }

    private static function decodeDoubleQuoted(string $inner): ?string
    {
        if (str_contains($inner, "\0") || preg_match('/(?:^|[^\\\\])(?:\\\\\\\\)*\\\\(?:0|x00|u\{0+\})/i', $inner) === 1) {
            return null;
        }

        return preg_replace('/\\\\([\\\\"$])/', '$1', $inner);
    }

    private static function isValidStorePath(string $root, string $candidate): bool
    {
        if (
            preg_match(self::VALID_STORE_PATTERN, $candidate) !== 1
            || HouseWork::notAPlaceForState($root, $candidate) !== null
            || SecretFiles::isSecret($candidate)
            || SecretFiles::withheldFromCopy($candidate)
        ) {
            return false;
        }

        $realRoot = realpath(rtrim($root, '/'));
        if ($realRoot === false) {
            return false;
        }

        $expectedVar = rtrim($realRoot, '/') . '/var';
        $realVar = realpath($expectedVar);
        if ($realVar !== false && $realVar !== $expectedVar) {
            return false;
        }

        $walked = rtrim($root, '/');
        foreach (explode('/', $candidate) as $segment) {
            $walked .= '/' . $segment;
            if (is_link($walked)) {
                return false;
            }
            $realWalked = realpath($walked);
            if ($realWalked !== false && $realWalked !== $expectedVar && !str_starts_with($realWalked, $expectedVar . '/')) {
                return false;
            }
        }

        return true;
    }
}
