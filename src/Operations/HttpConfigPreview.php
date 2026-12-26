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

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * A change of `config/http.php` that is said and not made: the lines it would replace, and whether the house boots.
 *
 * It asks the SAME witness the change asks, so a preview never promises what the change would then refuse. What it
 * hands the witness to write is nothing at all.
 *
 * @internal
 */
final class HttpConfigPreview
{
    /**
     * Ask the witness about the file as it would be.
     *
     * The house's own witness takes a judge, which it asks only about a copy that boots, and whatever a judge answers
     * keeps the change out: so the answer is known without going on to the live house. A witness of the host has no
     * such door, and is given a commit that does nothing.
     *
     * @param array<string, string> $writes the file as it would be, by its path
     *
     * @return array{refused: ?string, said: array<string, mixed>}
     */
    public static function ask(BootWitnessInterface $witness, array $writes, bool $recovery): array
    {
        $nothing = static function (): void {
        };
        if (!$witness instanceof HouseBootWitness) {
            return $witness->writeIfItBoots($writes, $nothing, $recovery);
        }
        $boots = false;
        $answer = $witness->writeIfItBoots($writes, $nothing, $recovery, judge: static function () use (&$boots): string {
            $boots = true;

            return 'a preview';
        });

        return $boots
            ? ['refused' => null, 'said' => ['would_boot' => true] + array_diff_key($answer['said'], ['unwritten' => 0, 'judged' => 0])]
            : $answer;
    }

    /**
     * The one run of lines in which two texts differ, and where it begins.
     *
     * @return array{line: int, removes: list<string>, adds: list<string>}
     */
    public static function difference(string $before, string $after): array
    {
        [$old, $new] = [explode("\n", $before), explode("\n", $after)];
        $shorter = min(\count($old), \count($new));
        $same = 0;
        while ($same < $shorter && $old[$same] === $new[$same]) {
            ++$same;
        }
        $tail = 0;
        while ($tail < $shorter - $same && $old[\count($old) - 1 - $tail] === $new[\count($new) - 1 - $tail]) {
            ++$tail;
        }

        return [
            'line' => $same + 1,
            'removes' => \array_slice($old, $same, \count($old) - $same - $tail),
            'adds' => \array_slice($new, $same, \count($new) - $same - $tail),
        ];
    }
}
