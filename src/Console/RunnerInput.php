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
     * Translate positional values and hyphenated flags once for both ordinary and recovery calls.
     * A positional value fills the next required field, in schema order. A closed schema must
     * report the first surplus word before a default can grant more than was requested (0616).
     * Recovery keeps the pre-existing positional projection for the two offline verbs.
     * Only flag names are normalized. The rest of a value, including any equals signs, stays intact.
     *
     * @param list<string> $argv words following the operation name
     *
     * @return array{list<string>, ?string} runner tokens and any refusal for a closed schema
     */
    public static function terminal(Operation $operation, array $argv, bool $recovery = false): array
    {
        $flags = (new CliProjector())->project($operation)->flags;
        $required = array_keys(array_filter($flags, static fn (array $flag): bool => $flag['required']));
        $tokens = [];
        $position = 0;
        foreach ($argv as $word) {
            if (!str_starts_with($word, '--')) {
                if (isset($required[$position])) {
                    $tokens[] = '--' . $required[$position++] . '=' . $word;
                } elseif (!$recovery && ($operation->inputSchema['additionalProperties'] ?? null) === false) {
                    return [[], self::surplus($operation, $word, $position, array_keys($flags))];
                }
                continue;
            }
            $parts = explode('=', substr($word, 2), 2);
            $name = str_replace('-', '_', $parts[0]);
            if ($name !== 'json') {
                $tokens[] = $name === 'sign' ? '--sign' : '--' . $name . (isset($parts[1]) ? '=' . $parts[1] : '');
            }
        }

        return [$tokens, null];
    }

    /** @param list<string> $names */
    private static function surplus(Operation $operation, string $word, int $required, array $names): string
    {
        $flags = array_map(static fn (string $name): string => '--' . str_replace('_', '-', $name), $names);

        return "«{$word}» was given without a flag, and «" . CommandName::of($operation->name) . '» takes '
            . ($required === 0 ? 'no argument' : "only {$required}") . ' that way. Nothing ran. '
            . ($flags === [] ? 'It declares no flags.' : 'Name what it is: ' . implode(', ', $flags) . '.');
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
