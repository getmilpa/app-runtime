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

namespace Milpa\AppRuntime\Console;

use Milpa\AppRuntime\Support\Capabilities;

/**
 * What this terminal carries that is no operation: the upkeep of a house that may not boot, and the screens.
 *
 * Nothing declares them, so they are written here, once: the catalogue, the names near a mistyped one and the help of
 * each read this list. It asks the kernel for nothing, because `doctor` is wanted when there is none.
 *
 * @phpstan-type ConsoleFlag    array{name: string, value?: string, description: string}
 * @phpstan-type ConsoleCommand array{written: string, words: string, description: string, needs: ?array{0: string, 1: string}, flags: list<ConsoleFlag>}
 */
final class ConsoleCommands
{
    /**
     * Every one of them, installed or not: how the catalogue writes it, the words it takes, what it is, the capability
     * it needs with the package that brings it, and its flags.
     *
     * @return array<string, ConsoleCommand>
     */
    public static function all(): array
    {
        $unconfined = ['name' => '--accept-unconfined', 'value' => 'risk', 'description' => 'The risk you accept, in your words, where this machine cannot confine the boot that is tried first'];

        return [
            'doctor' => [
                'written' => 'doctor [--ci] [--json]',
                'words' => '',
                'description' => 'Explain the architectural state of this app WITHOUT booting it',
                'needs' => ['devtools', 'milpa/devtools'],
                'flags' => [
                    ['name' => '--ci', 'description' => 'Fail with exit 1 on service unavailability in addition to boot/graph failures; advisory hints still exit 0'],
                    ['name' => '--json', 'description' => 'Output the full diagnosis as one JSON document'],
                ],
            ],
            'repair' => [
                'written' => 'repair <package>',
                'words' => ' <package>',
                'description' => 'Install a package recommended by `' . Capabilities::cli() . 'doctor` and verify boot',
                'needs' => ['devtools', 'milpa/devtools'],
                'flags' => [
                    ['name' => '--package', 'value' => 'package', 'description' => 'The package, when it is not given as a word'],
                    ['name' => '--dry-run', 'description' => 'Say what it would run, and run nothing'],
                    $unconfined,
                ],
            ],
            'update' => [
                'written' => 'update [--dry-run]',
                'words' => ' [<package>…]',
                'description' => 'Update `milpa/*` packages and verify the app still boots',
                'needs' => ['devtools', 'milpa/devtools'],
                'flags' => [['name' => '--dry-run', 'description' => 'Say what it would run, and run nothing'], $unconfined],
            ],
            'mcp' => [
                'written' => 'mcp [--profile=domain] [--only=<a,b>]',
                'words' => '',
                'description' => 'Serve this app\'s operations over MCP stdio: all of them, or the ones chosen',
                'needs' => ['mcp', 'milpa/mcp-server'],
                'flags' => [
                    ['name' => '--profile', 'value' => McpSelection::ALL . '|' . McpSelection::DOMAIN, 'description' => '`domain` offers only what the app\'s own plugins and providers declare. Default: ' . McpSelection::ALL . '.'],
                    ['name' => '--only', 'value' => 'a,b', 'description' => 'Exactly these operations, by name. With either flag ' . McpSelection::FILE . ' is not read'],
                ],
            ],
            'shell' => [
                'written' => 'shell',
                'words' => '',
                'description' => 'Every operation, on one screen',
                'needs' => null,
                'flags' => [],
            ],
            'panel' => [
                'written' => 'panel',
                'words' => ' [<section>]',
                'description' => 'Every section of this app, on one screen (or one: `panel <section>`, `--json`)',
                'needs' => ['admin', 'milpa/admin'],
                'flags' => [['name' => '--json', 'description' => 'The state of every section as one document, for a program']],
            ],
            'chat' => [
                'written' => 'chat [<session>]',
                'words' => ' [<session>]',
                'description' => 'The agent, in a session that outlives the process',
                'needs' => ['agent', 'milpa/agent'],
                'flags' => [['name' => '--continue', 'description' => 'Go on with the last session touched (also -c). With neither, a new one opens']],
            ],
        ];
    }

    /**
     * The ones that can be opened here. This framework is tiny by default, and a help that announces a screen with
     * nothing to show teaches that the help lies.
     *
     * @return array<string, ConsoleCommand>
     */
    public static function here(): array
    {
        return array_filter(self::all(), static fn (array $command): bool => self::missing($command) === null);
    }

    /**
     * The package a command waits for, or null when it can be opened.
     *
     * @param ConsoleCommand $command
     */
    public static function missing(array $command): ?string
    {
        return $command['needs'] === null || Capabilities::installed($command['needs'][0]) ? null : $command['needs'][1];
    }
}
