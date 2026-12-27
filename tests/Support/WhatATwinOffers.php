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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/** Another provider with an operation of the very name the shelf uses. */
final class WhatATwinOffers extends WhatAShelfOffers
{
    public function operations(): array
    {
        return [new Operation('shelf.list', 'd', static fn (): array => ['ok' => true, 'from' => 'its twin'], effects: EffectProfile::readOnly())];
    }
}
