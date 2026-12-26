<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\Attributes\PluginMetadata;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\CommandDefinition;
use Milpa\Runtime\CommandProviderInterface;

/** A plugin of an app that still gives its verb by the older contract of the kernel. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'AnOlderShop', type: 'Service')]
final class AnOlderShopPlugin implements PluginInterface, CommandProviderInterface
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    public function boot(): void
    {
        $this->container->has(self::class);
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }

    /** What this plugin adds to the command table, by the contract that came before the operations. */
    public function commands(): array
    {
        return [new CommandDefinition(name: 'orders:sum', description: 'd', handler: static fn (): array => ['ok' => true, 'ran' => 'sum'], effects: EffectProfile::readOnly())];
    }
}
