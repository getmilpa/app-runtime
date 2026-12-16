<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Support;

use Milpa\Support\ShellArgument as CoreShellArgument;

/**
 * One argument for a POSIX shell, quoted byte for byte, delegating to
 * {@see \Milpa\Support\ShellArgument} (greenhouse decisions/0624, 0650).
 *
 * @deprecated Since 0.238.0 (greenhouse decisions/0650): use {@see \Milpa\Support\ShellArgument} directly.
 */
final class ShellArgument
{
    /**
     * The argument between single quotes, every byte kept.
     *
     * @throws \ValueError when the value holds a NUL byte, which no shell argument can carry
     */
    public static function quote(string $value): string
    {
        return CoreShellArgument::quote($value);
    }
}
