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

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Operations\DryRunOperation;
use Milpa\Command\CommandProvider;
use Milpa\Command\Operation;

/**
 * The `capabilities:enable` this package publishes, declared exactly as it declares it, with a handler that counts its
 * calls instead of running Composer.
 */
final class CountedCapabilityOperations implements CommandProvider
{
    /** @var list<array<string, mixed>> the input of every call that reached the handler */
    public static array $ran = [];

    /** @return list<Operation> */
    public function operations(): array
    {
        $published = array_column((new CapabilityOperations())->operations(), null, 'name')['capabilities:enable'];

        return [new DryRunOperation(...['handler' => static function (array $input): array {
            self::$ran[] = $input;

            return ['ok' => true];
        }] + get_object_vars($published))];
    }
}
