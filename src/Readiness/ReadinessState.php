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

namespace Milpa\AppRuntime\Readiness;

/**
 * Whether an operation this house announces can work in it now (greenhouse decisions/0674).
 *
 * The values are the words of that decision, and every surface writes these and no others.
 */
enum ReadinessState: string
{
    /** Nothing this house can check about it is missing. It says nothing of how one call will end. */
    case Operative = 'operativa';

    /** Something it needs is known to be missing. */
    case Inoperative = 'inoperante';

    /** What would tell could not be asked. It is not read as missing. */
    case Unknown = 'desconocida';
}
