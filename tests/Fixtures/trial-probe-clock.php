<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/** Observe hashing across the age boundary without waiting for the wall clock. */
final class TrialProbeClock
{
    public static int $now;

    public static ?string $advanceAfter = null;

    /** @var list<string> */
    public static array $hashed = [];
}

/** Use the controlled clock only in this test process. */
function time(): int
{
    return TrialProbeClock::$now;
}

/** Count actual reads of an executable independently of how many probes launch. */
function hash_file(string $algorithm, string $path, bool $binary = false): string|false
{
    TrialProbeClock::$hashed[] = $path;
    if ($path === TrialProbeClock::$advanceAfter) {
        ++TrialProbeClock::$now;
        TrialProbeClock::$advanceAfter = null;
    }

    return \hash_file($algorithm, $path, $binary);
}
