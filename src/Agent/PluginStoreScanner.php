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

/**
 * Discovers the default house-local JSON state files a plugin uses when no explicit `storage` block is configured.
 *
 * @internal
 */
final class PluginStoreScanner
{
    /**
     * Returns the sorted default relative `var/*.json` store paths for `$plugin` when no `storage` block is set.
     *
     * @return list<string>
     */
    public static function defaultPaths(string $root, string $plugin): array
    {
        $entities = array_map(
            static fn (string $file): string => basename($file, '.php'),
            glob($root . '/src/Plugins/' . $plugin . '/Entities/*.php') ?: [],
        );
        if ($entities === []) {
            return [];
        }
        sort($entities);

        return array_map(static fn (string $entity): string => 'var/' . strtolower($entity) . 's.json', $entities);
    }
}
