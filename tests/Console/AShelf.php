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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\Attributes\PluginMetadata;
use Milpa\Console\State\SectionStateProvider;
use Milpa\Console\State\SectionStateSource;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;

/** A plugin that shows two sections of state — what `coa panel` navigates. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'AShelf', type: 'Service')]
final class AShelf implements PluginInterface, SectionStateSource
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

    public function sectionStates(): array
    {
        return ['books' => self::section(['lent' => 3, 'path' => 'a/ñ']), 'tools' => self::section(['broken' => 1])];
    }

    /** @param array<string, mixed> $state */
    private static function section(array $state): SectionStateProvider
    {
        return new class ($state) implements SectionStateProvider {
            /** @param array<string, mixed> $state */
            public function __construct(private readonly array $state)
            {
            }

            public function state(): array
            {
                return $this->state;
            }
        };
    }
}
