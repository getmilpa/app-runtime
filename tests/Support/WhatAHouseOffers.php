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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/** What a house declares in `config/operations.php`, beside its plugins — one of them under a name the shelf also uses. */
final class WhatAHouseOffers extends WhatAShelfOffers
{
    public function operations(): array
    {
        return [
            new Operation('house.report', 'd', static fn (): array => ['ok' => true, 'from' => 'the house'], effects: EffectProfile::readOnly()),
            new Operation('shelf:put', 'd', static fn (): array => ['ok' => true, 'from' => 'the house'], mutating: true),
        ];
    }
}
