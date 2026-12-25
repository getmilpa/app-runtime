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

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Interfaces\Tooling\ToolProviderInterface;
use Milpa\Interfaces\Tooling\ToolRegistryInterface;

/**
 * One operation of each kind an agent can be offered: one that says it only reads, one that says it mutates, and one
 * whose author never classified it. Its prompt sections come with the blanks a real manager interleaves.
 */
#[PluginMetadata(version: '1.2.0', author: 'Milpa', site: 'https://example.test', name: 'AgentTools', type: 'Service', provides: ['fixture.tools', 'fixture.tools'], suggests: ['fixture.more'])]
final class AgentToolsPlugin implements PluginInterface, CommandProvider, ToolProviderInterface
{
    public function __construct(DIContainerInterface $container)
    {
    }

    public function boot(): void
    {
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

    public function registerTools(ToolRegistryInterface $registry): void
    {
    }

    /** @return list<string> */
    public function getPromptSections(): array
    {
        return ["  Lend one at a time.  ", '', "\n"];
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        $answer = static fn (array $input): array => ['ok' => true, 'given' => $input];

        return [
            new Operation(name: 'shelf:read', description: 'Read the shelf.', handler: $answer, effects: EffectProfile::readOnly()),
            new Operation(name: 'shelf:write', description: 'Write on the shelf.', handler: $answer, mutating: true),
            new Operation(name: 'shelf:mystery', description: 'Nobody classified this one.', handler: $answer),
        ];
    }
}
