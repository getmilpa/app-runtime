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

/**
 * The risk a person accepts BY NAME with `--accept-unconfined="<the risk>"` — what lets the boot of what Composer would
 * install run unconfined on a machine that cannot confine it (greenhouse decisions/0627, Rod's answer 1).
 *
 * This console is the only door that carries it: no operation carries it in its input (C11 review of 0627, H-1), and
 * `capabilities:enable` receives it from here, beside its input (greenhouse decisions/0630). Whether the words name a
 * risk is the witness's to judge ({@see \Milpa\AppRuntime\Support\HouseBootWitness::acceptance()}).
 */
final class UnconfinedAcceptance
{
    /**
     * Read the words out of what was typed.
     *
     * The flag without `=` is refused, not read: its words would become a package name. Given twice, it is refused
     * too — which of the two was meant is not this parser's to guess (C11 review of 0627, L-2).
     *
     * @param list<string> $typed
     *
     * @return array{0: ?string, 1: ?string} the words given (null when none), and why the flag was refused (null when it was not)
     */
    public static function in(array $typed): array
    {
        $said = [];
        foreach ($typed as $argument) {
            if ($argument === '--accept-unconfined') {
                return [null, '--accept-unconfined takes its words after "=": --accept-unconfined="<the risk you accept>". Nothing ran.'];
            }
            if (str_starts_with($argument, '--accept-unconfined=')) {
                $said[] = substr($argument, \strlen('--accept-unconfined='));
            }
        }

        return \count($said) > 1
            ? [null, '--accept-unconfined was given more than once: say the risk you accept once. Nothing ran.']
            : [$said[0] ?? null, null];
    }
}
