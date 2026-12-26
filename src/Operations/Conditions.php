<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Operations;

use Milpa\Command\DeclaredCondition;

/**
 * The conditions an operation declares, written as a name and what must hold.
 *
 * It only shortens the writing. A condition declared here is owed a test that breaks it and reads the refusal, or
 * that runs the operation and looks (greenhouse decisions/0183).
 */
final class Conditions
{
    /**
     * The conditions these names and sentences declare, in this order.
     *
     * @param array<string, string> $said each condition's stable name, and what must hold
     *
     * @return list<DeclaredCondition>
     */
    public static function of(array $said): array
    {
        return array_map(static fn (string $name, string $holds): DeclaredCondition => new DeclaredCondition($name, $holds), array_keys($said), array_values($said));
    }
}
