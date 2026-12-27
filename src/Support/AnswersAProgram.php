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

namespace Milpa\AppRuntime\Support;

/**
 * WHETHER THE CALL THE CONSOLE IS MAKING NOW WAS ASKED FOR WITH `--json`.
 *
 * An operation returns what it knows and the console writes it, in prose or in one line of JSON, so no operation has to
 * ask this. The exception is one that becomes something else and never returns: `serve` has to write its own answer
 * before it does ({@see \Milpa\AppRuntime\Operations\Agent\HouseServer}). It is held for that one call and forgotten
 * when it ends, like {@see AcceptedOnTheConsole}.
 */
final class AnswersAProgram
{
    private static bool $asked = false;

    /**
     * Holds the answer while `$call` runs and forgets it when it ends, however it ends.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    public static function during(bool $asked, callable $call): mixed
    {
        self::$asked = $asked;

        try {
            return $call();
        } finally {
            self::$asked = false;
        }
    }

    /** True while the console makes a call that was typed with `--json`. */
    public static function asked(): bool
    {
        return self::$asked;
    }
}
