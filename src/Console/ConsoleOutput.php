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
 * A line on the standard output, and the refusal that ends a command.
 *
 * `echo` and not `fwrite(STDOUT, …)`: writing to the constant skips PHP's output buffer, so a test in the same process
 * could not capture it, and the alternative — injecting a stream — is an abstraction this floor does not need to print
 * one line.
 */
final class ConsoleOutput
{
    /** Print one line. */
    public static function line(string $text): void
    {
        echo $text, \PHP_EOL;
    }

    /**
     * Print why nothing ran, and give back the failing exit code.
     *
     * @param list<string> $lines
     */
    public static function refused(array $lines): int
    {
        foreach ($lines as $line) {
            self::line($line);
        }

        return 1;
    }

    /** A value of a report on one line: as it reads when it is a scalar, as JSON when it is not. */
    public static function value(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : (string) json_encode($value);
    }
}
