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

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/** Three public reads that a house on disk can declare in `config/operations.php`. */
final class LedgerHttpOperations implements CommandProvider
{
    public function operations(): array
    {
        return array_map(static fn (string $name): Operation => new Operation(
            name: $name,
            description: 'Public read',
            handler: static fn (): array => ['ok' => true],
            effects: EffectProfile::readOnly(),
            surfaces: ['cli', 'http'],
        ), ['ledger:status', 'ledger:close', 'ledger:late']);
    }
}
