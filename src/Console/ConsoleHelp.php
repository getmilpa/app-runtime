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

use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\ReadinessState;

/**
 * What the terminal tells a person about its commands: all of them, the ones near a name, and the one that is missing.
 *
 * The list is DERIVED from the declared operations, so it cannot fall behind what there really is: a help written by
 * hand is the first file that lies when somebody installs a plugin.
 */
final readonly class ConsoleHelp
{
    /**
     * What the terminal says to a person about a name that is no command: each sentence under a key, with its English
     * default. The dispatcher has no way yet for a host to pass its own words — the panel has one
     * ({@see \Milpa\Console\Tui\ScreenLabels}) — so today these keys only name the sentences; they are where a catalogue
     * would hang.
     */
    private const WORDS = [
        'terminal.no_such_command' => '✗ no such command «%s»',
        'terminal.a_group' => '«%s» is a group of commands, not one — it has',
        'terminal.begin_with' => 'these begin with «%s»',
        'terminal.did_you_mean' => 'did you mean',
        'terminal.everything' => '  `coa` alone lists every command.',
    ];

    /** Hold the house whose catalogue is announced. */
    public function __construct(private ConsoleHouse $house)
    {
    }

    /** Print every command, by whether it changes something. */
    public function all(): int
    {
        ConsoleOutput::line('coa — the runtime of this app. Every command is a declared operation.');
        ConsoleOutput::line('');

        $read = [];
        $change = [];
        foreach ($this->house->operations() as $operation) {
            $row = [CommandName::of($operation->name), $operation->description, $operation->requiresConfirmation];
            $operation->mutating ? $change[] = $row : $read[] = $row;
        }
        $readiness = $this->house->readiness();
        self::section('They read', $read, $readiness);
        self::section('They change something', $change, $readiness);
        self::lacking($readiness);

        // What is no operation is not in the derived list, so it is enumerated here: the one honest exception. A
        // capability that exists and is not announced is found by nobody — and `doctor` is the one a person needs when
        // nothing else runs.
        ConsoleOutput::line('  Also:');
        foreach (ConsoleCommands::here() as $command) {
            ConsoleOutput::line(\sprintf('    %-16s %s', $command['written'], $command['description']));
        }
        ConsoleOutput::line('');
        ConsoleOutput::line('  An operation that demands a signature runs with --sign; --json turns the output');
        ConsoleOutput::line('  into a one-line document, for a program.');

        return 0;
    }

    /** The same catalogue as one document, for a program: every command, whether it asks for a signature, and whether it can work here. */
    public function document(): int
    {
        $rows = ['read' => [], 'change' => []];
        $readiness = $this->house->readiness();
        foreach ($this->house->operations() as $operation) {
            $rows[$operation->mutating ? 'change' : 'read'][] = [
                'command' => CommandName::of($operation->name),
                'operation' => $operation->name,
                'description' => $operation->description,
                'signature' => CommandHelp::signs($operation),
                ...($readiness->of(CommandName::of($operation->name))?->row() ?? []),
            ];
        }
        $by = static fn (array $a, array $b): int => $a['command'] <=> $b['command'];
        usort($rows['read'], $by);
        usort($rows['change'], $by);
        $also = ConsoleCommands::here();
        self::json([...$rows, 'also' => array_map(
            static fn (string $name, array $command): array => ['command' => $name, 'usage' => $command['written'], 'description' => $command['description']],
            array_keys($also),
            array_values($also),
        )]);

        return 0;
    }

    /**
     * What ONE command takes, and nothing about the others. Asking never runs it.
     *
     * A command of the console itself is answered without booting the kernel, so that a house that does not come up can
     * still be asked how `doctor` and `repair` are typed. A name that is no command fails, as when it is typed alone.
     */
    public function of(string $command, bool $json): int
    {
        $console = ConsoleCommands::all()[$command] ?? null;
        $operation = $console === null ? CommandName::find($command, $this->house->operations()) : null;
        $facts = match (true) {
            $console !== null => CommandHelp::console($command, $console),
            $operation !== null => CommandHelp::operation($operation),
            default => null,
        };
        if ($facts === null) {
            return $this->unknown($command, $json);
        }
        if ($json) {
            self::json($facts);
        } else {
            array_map(ConsoleOutput::line(...), CommandHelp::lines($facts));
        }

        return 0;
    }

    /** @param array<string, mixed> $document */
    private static function json(array $document): void
    {
        ConsoleOutput::line(json_encode(['ok' => true, ...$document], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    /**
     * What is missing, how it is switched on, and where the rest is.
     *
     * Said WHEN SOMEBODY TRIES TO USE IT: a message that only said «no such command» would leave whoever asks — a person
     * or an agent — believing they got the name wrong, when the app has simply not grown that far yet.
     */
    public static function missing(string $what, string $command): int
    {
        return ConsoleOutput::refused([
            '  ' . $what,
            '',
            '    ' . $command,
            '',
            '  `php bin/coa capabilities` lists everything this app can switch on.',
        ]);
    }

    /**
     * Answer a name that is no command, and leave a failing status behind it.
     *
     * A NAME THAT IS NO COMMAND IS ANSWERED WITH THE ONES NEAR IT, WHEN THERE ARE ANY: `coa plugins` is what a person
     * types to see what the group has, and a slip of a finger is a name away from a command. Only a name that resembles
     * nothing still gets the whole catalogue. A program that asked with `--json` keeps the answer it always had.
     *
     * AND THE STATUS FAILS: the catalogue is the useful answer, but text is nothing a shell, a Makefile, a CI step or an
     * agent chaining `coa a && coa b` can read. `set -e` does not catch a success.
     */
    public function unknown(string $command, bool $json): int
    {
        ConsoleOutput::line(self::words('terminal.no_such_command', $command));
        ConsoleOutput::line('');
        $near = $json ? null : $this->near($command);
        if ($near === null) {
            $this->all();
        } else {
            self::section(self::words($near['words'], $near['subject']), $near['rows']);
            ConsoleOutput::line(self::words('terminal.everything'));
        }

        return 1;
    }

    private static function words(string $key, string ...$with): string
    {
        return \sprintf(self::WORDS[$key], ...$with);
    }

    /**
     * The commands a name that is no command may have meant, or null when it resembles none.
     *
     * A group without its verb is answered with what the group has; the beginning of a name, with the names that
     * begin so. A name a slip or two away is answered with the ones within reach — and, when it is a group that
     * was mistyped, with what that group has. How far «near» reaches grows with the name and stops at two: past
     * that, two different words start to look alike.
     *
     * @return array{words: string, subject: string, rows: list<array{0: string, 1: string, 2: bool}>}|null
     */
    private function near(string $command): ?array
    {
        $word = rtrim($command, ':');
        if ($word === '') {
            return null;
        }
        $rows = $this->rows();
        $beginning = static fn (string $with): array => array_filter($rows, static fn (array $row): bool => str_starts_with($row[0], $with));
        if (($its = $beginning($word . ':')) !== []) {
            return ['words' => 'terminal.a_group', 'subject' => $word, 'rows' => array_values($its)];
        }
        if (($those = $beginning($word)) !== []) {
            return ['words' => 'terminal.begin_with', 'subject' => $word, 'rows' => array_values($those)];
        }

        $reach = min(2, max(1, intdiv(\strlen($word), 4)));
        $far = static fn (string $name): int => levenshtein(strtolower($word), strtolower($name));
        $within = array_filter($rows, static fn (array $row): bool => $far($row[0]) <= $reach);
        $group = str_contains($word, ':') ? null : self::closest(array_keys($rows), $far, $reach);
        if ($group !== null) {
            $within += $beginning($group . ':');
        }

        return $within === [] ? null : ['words' => 'terminal.did_you_mean', 'subject' => $word, 'rows' => array_values($within)];
    }

    /**
     * Every name this terminal answers to, with what it is.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->house->operations() as $operation) {
            $name = CommandName::of($operation->name);
            $rows[$name] = [$name, $operation->description, $operation->requiresConfirmation];
        }
        foreach (ConsoleCommands::here() as $name => $command) {
            $rows[$name] ??= [$name, $command['description'], false];
        }

        return $rows;
    }

    /**
     * The group whose name is the nearest one within reach, or null when none is.
     *
     * @param list<string>          $names
     * @param \Closure(string): int $far
     */
    private static function closest(array $names, \Closure $far, int $reach): ?string
    {
        $groups = [];
        foreach ($names as $name) {
            if (str_contains($name, ':')) {
                $group = explode(':', $name, 2)[0];
                $groups[$group] = $far($group);
            }
        }
        asort($groups);
        $closest = array_key_first($groups);

        return $closest !== null && $groups[$closest] <= $reach ? $closest : null;
    }

    /**
     * What the commands that were marked lack, each cause once: a mark alone would send its reader to run them all.
     */
    private static function lacking(HouseReadiness $readiness): void
    {
        $causes = [...$readiness->causes(ReadinessState::Inoperative), ...$readiness->causes(ReadinessState::Unknown)];
        if ($causes === []) {
            return;
        }
        ConsoleOutput::line('Listed and not working here now:');
        foreach ($causes as $cause) {
            ConsoleOutput::line('  ' . implode(', ', $cause['operations']));
            ConsoleOutput::line("    {$cause['condition']}: {$cause['reason']}");
            if ($cause['remedy'] !== null) {
                ConsoleOutput::line('    remedy: ' . $cause['remedy']);
            }
        }
        ConsoleOutput::line('');
    }

    /** @param list<array{0: string, 1: string, 2: bool}> $rows */
    private static function section(string $title, array $rows, ?HouseReadiness $readiness = null): void
    {
        if ($rows === []) {
            return;
        }

        usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $width = max(array_map(static fn (array $row): int => mb_strlen($row[0]), $rows));
        ConsoleOutput::line($title . ':');
        foreach ($rows as [$name, $description, $signed]) {
            $state = $readiness?->of($name)->state ?? ReadinessState::Operative;
            ConsoleOutput::line(\sprintf(
                '  %s  %s%s%s',
                $name . str_repeat(' ', $width - mb_strlen($name)),
                $description,
                $signed ? '  [firma]' : '',
                $state === ReadinessState::Operative ? '' : "  [{$state->value}]",
            ));
        }
        ConsoleOutput::line('');
    }
}
