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

namespace Milpa\AppRuntime\Support;

use Milpa\Attributes\PluginMetadata;
use Milpa\Runtime\Kernel;

/**
 * Iterate providers in boot order, excluding plugins vetoed by a plugin.booting listener.
 * Kernel::plugins() includes configured instances even when their boot() never ran.
 *
 * @internal
 */
final class BootedPlugins
{
    /**
     * Select booted plugins implementing the requested contract.
     *
     * @template T of object
     *
     * @param class-string<T> $contract
     *
     * @return \Generator<int, T>
     */
    public static function providing(Kernel $kernel, string $contract): \Generator
    {
        $booted = $kernel->bootedPluginNames();
        foreach ($kernel->plugins() as $plugin) {
            if ($plugin instanceof $contract && self::metadata($plugin, $booted) !== null) {
                yield $plugin;
            }
        }
    }

    /**
     * List the plugins and capabilities the house can actually use. Keep optional fields
     * absent when empty and accept both a capability id and a descriptor carrying that id.
     *
     * @return list<array{class: class-string, name: string, provides?: list<string>, aliases?: list<string>}>
     */
    public static function catalogue(Kernel $kernel): array
    {
        $rows = [];
        $booted = $kernel->bootedPluginNames();
        foreach ($kernel->plugins() as $plugin) {
            $meta = self::metadata($plugin, $booted);
            if ($meta === null) {
                continue;
            }

            $ids = array_map(static fn (mixed $entry): mixed => \is_string($entry) ? $entry : ($entry['id'] ?? null), $meta->provides);
            $provides = array_values(array_filter($ids, static fn (mixed $id): bool => \is_string($id) && $id !== ''));
            $rows[] = [
                'class' => $plugin::class,
                'name' => $meta->name,
                ...($provides === [] ? [] : ['provides' => $provides]),
                ...($meta->aliases === [] ? [] : ['aliases' => $meta->aliases]),
            ];
        }

        return $rows;
    }

    /**
     * Kernel::plugins() includes configured instances even when boot() never ran.
     * The catalogue and the routes table must agree about which plugins survived a veto.
     *
     * @param list<string> $booted
     */
    private static function metadata(object $plugin, array $booted): ?PluginMetadata
    {
        $attributes = (new \ReflectionClass($plugin))->getAttributes(PluginMetadata::class);
        $meta = $attributes === [] ? null : $attributes[0]->newInstance();

        return $meta !== null && \in_array($meta->name, $booted, true) ? $meta : null;
    }
}
