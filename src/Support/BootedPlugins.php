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
            if (!$plugin instanceof $contract) {
                continue;
            }

            $attributes = (new \ReflectionClass($plugin))->getAttributes(PluginMetadata::class);
            if ($attributes !== [] && \in_array($attributes[0]->newInstance()->name, $booted, true)) {
                yield $plugin;
            }
        }
    }
}
