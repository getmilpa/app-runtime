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
 * Discovers the default house-local JSON and SQLite state stores a plugin uses when no explicit `storage` block is configured.
 *
 * Combines the conventional entity-derived `var/<entity>s.json` paths with safe static token inspection of
 * `src/Plugins/<Plugin>/<Plugin>.php` ({@see PluginStoreExpression}), accepting `var/` store literals ONLY in
 * explicit store-declaration positions. Every discovered path is validated fail-closed against traversal, symlinks,
 * secrets, house-internal runtime files, and SQLite parent-directory safety.
 *
 * @internal
 */
final class PluginStoreScanner
{
    /** Upper bound on plugin class file bytes tokenized during static store discovery (512 KiB). */
    private const MAX_PLUGIN_BYTES = 524_288;

    /** Strict relative `var/*.json` path pattern: no leading slash, traversal, dotfiles, backslashes, or control bytes. */
    private const VALID_JSON_PATTERN = '/\Avar\/(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*\/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.json\z/';

    /** Strict relative `var/*.{sqlite,sqlite3,db}` pattern: same containment rules as JSON, case-insensitive extension. */
    private const VALID_SQLITE_PATTERN = '/\Avar\/(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*\/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:sqlite3?|db)\z/i';

    /** Runtime/house files under `var/` that auto-discovery must never mount writable (lowercased). */
    private const DENIED_FILES = [
        'var/live-nonces.json',
        'var/layout-state.json',
        'var/presentation-overrides.json',
        'var/screens.json',
    ];

    /** Runtime/house subtrees under `var/` that auto-discovery must never mount writable (lowercased). */
    private const DENIED_SUBTREES = [
        'var/screen-review',
        'var/screen-drafts',
        'var/seeds',
    ];

    /**
     * Returns the sorted, deduplicated default relative `var/*.json` store paths for `$plugin`.
     *
     * @return list<string>
     */
    public static function defaultPaths(string $root, string $plugin): array
    {
        return self::defaultStores($root, $plugin)['json'];
    }

    /**
     * Returns sorted, deduplicated default JSON files and plugin-declared SQLite database files for `$plugin`.
     *
     * @return array{json: list<string>, sqlite: list<string>}
     */
    public static function defaultStores(string $root, string $plugin): array
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $plugin) !== 1) {
            return ['json' => [], 'sqlite' => []];
        }

        $derived = array_map(
            static fn (string $file): string => 'var/' . strtolower(basename($file, '.php')) . 's.json',
            glob(rtrim($root, '/') . '/src/Plugins/' . $plugin . '/Entities/*.php') ?: [],
        );
        $discovered = self::scanPluginClass($root, $plugin);
        $json = array_values(array_unique([...$derived, ...$discovered['json']]));
        $sqlite = array_values(array_unique($discovered['sqlite']));
        sort($json, \SORT_STRING);
        sort($sqlite, \SORT_STRING);

        return ['json' => $json, 'sqlite' => $sqlite];
    }

    /**
     * Tokenizes `src/Plugins/<Plugin>/<Plugin>.php` without executing it and returns validated relative store paths.
     *
     * @return array{json: list<string>, sqlite: list<string>}
     */
    private static function scanPluginClass(string $root, string $plugin): array
    {
        $source = self::readPluginSource($root, $plugin);
        if ($source === null) {
            return ['json' => [], 'sqlite' => []];
        }

        $json = [];
        $sqlite = [];
        foreach (PluginStoreExpression::candidates($source) as [$kind, $candidate]) {
            if (($kind === 'any' || $kind === 'json') && self::isValidStorePath($root, $candidate, self::VALID_JSON_PATTERN)) {
                $json[$candidate] = true;
            } elseif (($kind === 'any' || $kind === 'sqlite' || $kind === 'dsn') && self::isValidSqlitePath($root, $candidate)) {
                $sqlite[$candidate] = true;
            }
        }

        return ['json' => array_keys($json), 'sqlite' => array_keys($sqlite)];
    }

    private static function readPluginSource(string $root, string $plugin): ?string
    {
        $base = rtrim($root, '/');
        $walked = $base;
        foreach (['src', 'Plugins', $plugin, $plugin . '.php'] as $segment) {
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

    private static function isDeniedRuntimeStore(string $candidate): bool
    {
        $low = strtolower($candidate);
        if (\in_array($low, self::DENIED_FILES, true)) {
            return true;
        }
        foreach (self::DENIED_SUBTREES as $subtree) {
            if ($low === $subtree || str_starts_with($low, $subtree . '/')) {
                return true;
            }
        }

        return false;
    }

    private static function isValidSqlitePath(string $root, string $candidate): bool
    {
        if (!self::isValidStorePath($root, $candidate, self::VALID_SQLITE_PATTERN)) {
            return false;
        }
        $dir = \dirname($candidate);
        if ($dir === 'var') {
            // Retain bare `var/<file>.sqlite` so HouseWork::sqliteDirectory() asks a person instead of mounting `var/`.
            return true;
        }

        return !self::isDeniedRuntimeStore($dir)
            && HouseWork::notAPlaceForState($root, $dir) === null
            && !SecretFiles::isSecret($dir)
            && !SecretFiles::withheldFromCopy($dir)
            && !is_file(rtrim($root, '/') . '/' . $dir);
    }

    private static function isValidStorePath(string $root, string $candidate, string $pattern): bool
    {
        if (
            preg_match($pattern, $candidate) !== 1
            || self::isDeniedRuntimeStore($candidate)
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
