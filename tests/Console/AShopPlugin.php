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
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Interfaces\Tooling\ToolProviderInterface;
use Milpa\Interfaces\Tooling\ToolRegistryInterface;

/** A plugin of an app: two verbs of its domain, one that is for the terminal alone, and a tool it registers by itself. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'AShop', type: 'Service')]
final class AShopPlugin implements PluginInterface, CommandProvider, ToolProviderInterface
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

    public function operations(): array
    {
        $says = static fn (string $what): \Closure => static fn (): array => ['ok' => true, 'ran' => $what];

        return [
            new Operation(name: 'orders:list', description: 'd', handler: $says('orders'), effects: EffectProfile::readOnly()),
            new Operation(name: 'stock.count', description: 'd', handler: $says('stock'), effects: EffectProfile::readOnly()),
            new Operation(name: 'orders:print', description: 'd', handler: $says('paper'), surfaces: ['cli'], effects: EffectProfile::readOnly()),
        ];
    }

    public function registerTools(ToolRegistryInterface $registry): void
    {
        $registry->register('shop_hours', 'd', [], static fn (): array => ['ok' => true, 'ran' => 'hours']);
    }

    public function getPromptSections(): array
    {
        return [];
    }
}
