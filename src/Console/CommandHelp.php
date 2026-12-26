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
use Milpa\Command\Operation;
use Milpa\Console\CliProjector;
use Milpa\Console\Consent;

/**
 * The help of ONE command: how it is typed, what it does, its flags, and whether it asks for a signature.
 *
 * For an operation all of it is DERIVED from what the operation declares, by the same rules the call is judged with
 * ({@see RunnerInput}, {@see UnsignedTerminal}): a help written apart is the first thing that lies when a schema changes.
 *
 * @phpstan-import-type ConsoleCommand from ConsoleCommands
 *
 * @phpstan-type Facts array{command: string, operation?: string, description: string, usage: string, flags: list<array<string, mixed>>, signature?: bool, unsigned_dry_run?: true, enable?: string}
 */
final class CommandHelp
{
    /** Every sentence under a key, with its English default, as {@see ConsoleHelp} keeps its own. */
    private const WORDS = [
        'help.usage' => 'Usage: %s',
        'help.flags' => 'Flags:',
        'help.no_flags' => 'It declares no flags.',
        'help.required' => 'Required.',
        'help.one_of' => 'One of: %s.',
        'help.default' => 'Default: %s.',
        'help.on_by_default' => 'Default: true (%s=false turns it off).',
        'help.a_list' => 'Once for each element, or one JSON list.',
        'help.an_object' => 'One JSON object.',
        'help.unsigned' => 'It runs without a signature.',
        'help.signed' => 'It needs your signature: --sign.',
        'help.unsigned_dry_run' => ' A --dry-run does not.',
        'help.json' => ' --json answers in one line, for a program.',
        'help.not_here' => 'This app does not have it yet: %s',
    ];

    /**
     * Whether a bare call of this operation is sent back for a signature: it demands consent, or it changes something
     * that lasts ({@see UnsignedTerminal}).
     *
     * @param array<string, mixed> $input
     */
    public static function signs(Operation $operation, array $input = []): bool
    {
        return Consent::demanded($operation, $input) || UnsignedTerminal::lasts($operation, $input);
    }

    /**
     * What an operation declares about being called from the terminal.
     *
     * @return Facts
     */
    public static function operation(Operation $operation): array
    {
        $flags = $words = [];
        $optional = false;
        foreach ((new CliProjector())->project($operation)->flags as $name => $flag) {
            $declared = (array) ($operation->inputSchema['properties'][$name] ?? []);
            $flags[] = [
                'name' => RunnerInput::flag($name),
                'type' => implode('|', RunnerInput::types($operation, $name)) ?: $flag['type'],
                'required' => $flag['required'],
                ...(isset($declared['default']) ? ['default' => $declared['default']] : []),
                ...(\is_array($declared['enum'] ?? null) ? ['enum' => array_values($declared['enum'])] : []),
                'description' => $flag['description'],
            ];
            $flag['required'] ? $words[] = ' <' . substr(RunnerInput::flag($name), 2) . '>' : $optional = true;
        }
        $signs = self::signs($operation);
        $command = CommandName::of($operation->name);

        return [
            'command' => $command,
            'operation' => $operation->name,
            'description' => $operation->description,
            'usage' => Capabilities::cli() . $command . implode('', $words) . ($optional ? ' [flags]' : '') . ($signs ? ' --sign' : ''),
            'flags' => $flags,
            'signature' => $signs,
            ...($signs && isset($operation->inputSchema['properties']['dry_run']) && !self::signs($operation, ['dry_run' => true]) ? ['unsigned_dry_run' => true] : []),
        ];
    }

    /**
     * The same about a command of the console itself, and the line that switches it on when it is not here.
     *
     * @param ConsoleCommand $command
     *
     * @return Facts
     */
    public static function console(string $name, array $command): array
    {
        $missing = ConsoleCommands::missing($command);

        return [
            'command' => $name,
            'description' => $command['description'],
            'usage' => Capabilities::cli() . $name . $command['words'] . ($command['flags'] === [] ? '' : ' [flags]'),
            'flags' => $command['flags'],
            ...($missing === null ? [] : ['enable' => Capabilities::enableCommand() . $missing . ' --sign']),
        ];
    }

    /**
     * What a person reads.
     *
     * @param Facts $facts
     *
     * @return list<string>
     */
    public static function lines(array $facts): array
    {
        $written = array_map(self::written(...), $facts['flags']);
        $width = max([0, ...array_map(mb_strlen(...), array_column($written, 0))]);

        return [
            self::words('help.usage', $facts['usage']),
            '',
            ...array_map(static fn (string $line): string => rtrim('  ' . $line), explode("\n", $facts['description'])),
            '',
            ...($written === [] ? [self::words('help.no_flags')] : [
                self::words('help.flags'),
                ...array_map(static fn (array $flag): string => rtrim('  ' . $flag[0] . str_repeat(' ', $width - mb_strlen($flag[0])) . '  ' . $flag[1]), $written),
            ]),
            ...(isset($facts['signature']) ? ['', self::words($facts['signature'] ? 'help.signed' : 'help.unsigned')
                . (isset($facts['unsigned_dry_run']) ? self::words('help.unsigned_dry_run') : '') . self::words('help.json')] : []),
            ...(isset($facts['enable']) ? ['', self::words('help.not_here', $facts['enable'])] : []),
        ];
    }

    /**
     * One flag as it is typed, and what there is to know about it.
     *
     * @param array<string, mixed> $flag
     *
     * @return array{0: string, 1: string}
     */
    private static function written(array $flag): array
    {
        $name = \is_string($flag['name'] ?? null) ? $flag['name'] : '';
        $type = \is_string($flag['type'] ?? null) ? $flag['type'] : null;
        $value = $flag['value'] ?? ($type === 'boolean' ? null : $type);
        $says = array_filter([
            ($flag['required'] ?? false) === true ? self::words('help.required') : '',
            \is_array($flag['enum'] ?? null) ? self::words('help.one_of', implode(', ', array_map(ConsoleOutput::value(...), $flag['enum']))) : '',
            match (true) {
                !isset($flag['default']) || $flag['default'] === false => '',
                $type === 'boolean' => self::words('help.on_by_default', $name),
                default => self::words('help.default', ConsoleOutput::value($flag['default'])),
            },
            match ($type) {
                'array' => self::words('help.a_list'),
                'object' => self::words('help.an_object'),
                default => '',
            },
            \is_string($flag['description'] ?? null) ? $flag['description'] : '',
        ], static fn (string $said): bool => $said !== '');

        return [$name . (\is_string($value) ? '=<' . $value . '>' : ''), implode(' ', $says)];
    }

    private static function words(string $key, string ...$with): string
    {
        return $with === [] ? self::WORDS[$key] : \sprintf(self::WORDS[$key], ...$with);
    }
}
