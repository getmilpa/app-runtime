<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Console;

use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Console\CliProjector;
use Milpa\Console\CliRunner;
use Milpa\Console\SequenceReceipts;

/**
 * The input the terminal's runner hands an operation for the tokens it was typed with — derived HERE the way the
 * runner derives it, for whoever has to judge the call before the runner makes it.
 *
 * A standing grant lends to the call it names, so the house is told which call a signed process is about to make
 * before its runner asks the gate (greenhouse decisions/0615). For an operation that declares a schema the runner
 * says how it derives — {@see CliRunner::deriveInput()}, where `--sign` controls the surface and is not input. For
 * one that declares NONE it hands the handler every `--flag` it was typed with, `--sign` among them, and the house
 * used to tell its judge that such a call carried nothing: the two did not mean the same call («Lo que la tercera
 * revisión encontró», M2; decided by Rod 2026-10-12).
 *
 * This does not change what the runner does — that is milpa/console's. It makes the house's reading of the call the
 * runner's own, and a test holds the two together.
 */
final class RunnerInput
{
    /** The console's own switches, and what each is written for. */
    private const CONSOLE_SWITCHES = ['sign' => 'to sign this call', 'json' => 'for one line of JSON'];

    /**
     * The input a run of this operation is handed for these tokens.
     *
     * @param list<string> $tokens the tokens after the command name, as they were typed
     *
     * @return array<string, mixed>
     *
     * @throws \Milpa\Console\SchemaCoercionException when the tokens do not fit the schema the operation declares
     */
    public static function of(Operation $operation, array $tokens): array
    {
        if ($operation->inputSchema !== null) {
            return (new CliRunner())->deriveInput($operation, $tokens);
        }
        // No schema: every `--key=value` is an argument, a bare `--key` is `"1"`, the last one said wins, and what
        // does not start with `--` is not input.
        $bag = [];
        foreach ($tokens as $token) {
            if (!str_starts_with($token, '--')) {
                continue;
            }
            $body = substr($token, 2);
            [$key, $value] = str_contains($body, '=') ? explode('=', $body, 2) : [$body, '1'];
            $bag[$key] = $value;
        }

        return $bag;
    }

    /**
     * Translate what was typed after a command into the runner's tokens, or say why the call is not heard.
     *
     * The value of a flag may follow it (`--port 8770`) or its equals sign (`--port=8770`); the rest of a value,
     * further equals signs included, stays intact. A word with no flag fills the next required field that no flag
     * names, in schema order. `--` ends the flags: whatever follows is a word. Only flag names are normalized.
     *
     * NOTHING IS GUESSED AND NOTHING IS DROPPED. A flag with no value used to be read as «yes» and the word after it
     * as something else, so `serve --port 8770` listened on port 1. A flag nobody declared and a word with no place
     * were left out of the call in silence, unless the schema was closed. Each of them ends the call here, before
     * anything runs: a default never grants more than was asked for (greenhouse decisions/0616).
     *
     * `--sign` and `--json` are the console's, whatever the operation declares, and they take no value.
     *
     * An operation that declares no input keeps receiving every flag as typed ({@see self::of()}), and one whose
     * schema opens the door to other fields (`additionalProperties`) keeps receiving those.
     *
     * @param list<string> $argv words following the operation name
     *
     * @return array{list<string>, ?string} runner tokens, or the refusal of a call that was not heard
     */
    public static function terminal(Operation $operation, array $argv): array
    {
        $schema = $operation->inputSchema;
        $flags = (new CliProjector())->project($operation)->flags;
        $open = $schema === null || !\in_array($schema['additionalProperties'] ?? false, [false, null], true);
        $flag = $schema === null ? '/\A--/' : '/\A-(?:-|[A-Za-z])/';
        $tokens = $words = $named = [];
        $ended = false;
        for ($i = 0, $count = \count($argv); $i < $count; ++$i) {
            $word = $argv[$i];
            if ($ended || preg_match($flag, $word) !== 1) {
                $words[\count($tokens)] = $word;
                $tokens[] = '';
                continue;
            }
            if ($word === '--') {
                $ended = $schema !== null;
                continue;
            }
            $parts = explode('=', ltrim($word, '-'), 2);
            $name = str_replace('-', '_', $parts[0]);
            $long = str_starts_with($word, '--');
            if ($long && isset(self::CONSOLE_SWITCHES[$name])) {
                $next = \in_array($argv[$i + 1] ?? null, ['true', 'false'], true) ? $argv[$i + 1] : null;
                if (isset($parts[1]) || $next !== null) {
                    return [[], self::valued($name, isset($parts[1]) ? null : $next)];
                }
                $tokens = $name === 'sign' ? [...$tokens, '--sign'] : $tokens;
                continue;
            }
            if (!$long || !isset($flags[$name])) {
                if (!$long || !$open) {
                    return [[], self::unknown($operation, $name, explode('=', $word, 2)[0], array_keys($flags))];
                }
            } elseif (!isset($parts[1])) {
                $next = $argv[$i + 1] ?? null;
                if (!self::isSwitch($operation, $name)) {
                    if ($next === null || !self::isValue($next, self::types($operation, $name))) {
                        return [[], self::missing($operation, $name, $next)];
                    }
                    $parts[1] = $next;
                    ++$i;
                } elseif ($next === 'true' || $next === 'false') {
                    return [[], self::flag($name) . " is a switch, and «{$next}» does not reach it that way. Nothing ran. Write " . self::flag($name) . "={$next}."];
                }
            }
            $named[$name] = true;
            $tokens[] = '--' . $name . (isset($parts[1]) ? '=' . $parts[1] : '');
        }

        $required = array_keys(array_filter($flags, static fn (array $flag): bool => $flag['required']));
        $places = array_values(array_diff($required, array_keys($named)));
        foreach (array_keys($words) as $position => $at) {
            if (isset($places[$position])) {
                $tokens[$at] = '--' . $places[$position] . '=' . $words[$at];
            } elseif ($schema !== null) {
                return [[], self::surplus($operation, $words[$at], \count($places), $required !== [], array_keys($flags))];
            }
        }

        return [array_values(array_filter($tokens, static fn (string $token): bool => $token !== '')), null];
    }

    /** Whether a flag says something by being there: its field is a yes or a no, and nothing else. */
    public static function isSwitch(Operation $operation, string $name): bool
    {
        return self::types($operation, $name) === ['boolean'];
    }

    /** Whether the schema declares one field. `properties` may be an object, as JSON Schema writes an empty one. */
    public static function declares(Operation $operation, string $name): bool
    {
        return isset(((array) ($operation->inputSchema['properties'] ?? []))[$name]);
    }

    /**
     * The types the schema declares for one field, without the one that says «nothing».
     *
     * @return list<string>
     */
    public static function types(Operation $operation, string $name): array
    {
        $field = (array) (((array) ($operation->inputSchema['properties'] ?? []))[$name] ?? []);

        return array_values(array_filter((array) ($field['type'] ?? []), static fn (mixed $type): bool => \is_string($type) && $type !== 'null'));
    }

    /**
     * Whether the word after a flag is its value rather than the next flag. One that begins with a dash is a value only
     * where a number is expected, or when the dash is not the start of a flag at all.
     *
     * @param list<string> $types
     */
    private static function isValue(string $word, array $types): bool
    {
        return preg_match('/\A(?!-)|\A-(?:\s|\z)/', $word) === 1
            || (is_numeric($word) && array_intersect($types, ['integer', 'number']) !== []);
    }

    /** A field as the terminal writes its flag. */
    public static function flag(string $name): string
    {
        return '--' . str_replace('_', '-', $name);
    }

    private static function missing(Operation $operation, string $name, ?string $next): string
    {
        $flag = self::flag($name);
        $type = implode(' or ', self::types($operation, $name)) ?: 'value';

        return "{$flag} needs a value ({$type}) and got none. Nothing ran. Write {$flag}=<{$type}> or {$flag} <{$type}>."
            . (str_starts_with((string) $next, '-') ? ' A value that begins with «-» goes after the «=».' : '');
    }

    /**
     * A value given to `--sign` or `--json`. `--sign=false` used to sign, and `--sign false` signed a call whose first
     * argument was «false». A value after «=» is not repeated: whoever takes the flag for a passphrase writes it there.
     */
    private static function valued(string $name, ?string $next): string
    {
        return "--{$name} takes no value: it is there or it is not. Nothing ran. Write --{$name} " . self::CONSOLE_SWITCHES[$name] . ', or leave it out.'
            . ($next === null ? '' : " If «{$next}» is an argument, write it before --{$name}.");
    }

    /**
     * A flag this operation does not have. Its value is not repeated: a misspelled name may carry a credential.
     *
     * @param list<string> $names
     */
    private static function unknown(Operation $operation, string $name, string $typed, array $names): string
    {
        return "unknown field '{$name}': «" . CommandName::of($operation->name) . "» has no flag {$typed}. Nothing ran. "
            . ($names === [] ? 'It declares no flags.' : 'Its flags: ' . implode(', ', array_map(self::flag(...), $names)) . '.');
    }

    /** A word as a refusal repeats it: whole when it is short, cut when it is long enough to be a credential. */
    public static function shown(string $word): string
    {
        $word = mb_scrub($word, 'UTF-8');

        return mb_strlen($word) > 20 ? mb_substr($word, 0, 16) . '…' : $word;
    }

    /** @param list<string> $names */
    private static function surplus(Operation $operation, string $word, int $places, bool $takesWords, array $names): string
    {
        return '«' . self::shown($word) . '» was given without a flag, and «' . CommandName::of($operation->name) . '» takes '
            . ($places > 0 ? "only {$places}" : ($takesWords ? 'no other argument' : 'no argument')) . ' that way. Nothing ran. '
            . ($names === [] ? 'It declares no flags.' : 'Name what it is: ' . implode(', ', array_map(self::flag(...), $names)) . '.');
    }

    /**
     * A stale plan should cost neither a signature nor a replay-ledger entry.
     * Leave malformed tokens to the CLI's normal schema refusal.
     *
     * @param list<string> $tokens
     *
     * @return array<string, mixed>|null
     */
    public static function planRefusal(Operation $operation, array $tokens, DIContainerInterface $container): ?array
    {
        if ($operation->name !== 'recipe:apply' || !\in_array('--sign', $tokens, true)) {
            return null;
        }
        try {
            $input = self::of($operation, $tokens);
        } catch (\Milpa\Console\SchemaCoercionException) {
            return null;
        }

        return \array_key_exists('plan', $input) ? (new RecipeOperations($container))->planFor($input, true) : null;
    }

    /**
     * Let the runner explain invalid arguments. An unsigned terminal may cite a standing
     * sequence only where this door actually has a receipt book (0522).
     *
     * @param list<string> $tokens
     */
    public static function unsignedRefusal(Operation $operation, array $tokens, ?SequenceReceipts $receipts): ?string
    {
        if (\in_array('--sign', $tokens, true)) {
            return null;
        }
        try {
            $input = $operation->inputSchema === null ? [] : self::of($operation, $tokens);
        } catch (\Throwable) {
            return null;
        }
        $refusal = UnsignedTerminal::refusal($operation, $input, $receipts);

        return $refusal === null ? null : implode("\n", $refusal);
    }
}
