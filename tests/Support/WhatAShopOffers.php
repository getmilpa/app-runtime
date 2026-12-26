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

use Milpa\Command\Operation;

/** What an app writes for itself and lists in its own configuration. */
final class WhatAShopOffers extends WhatAShelfOffers
{
    public function operations(): array
    {
        return [new Operation('shop.count', 'Count what is left', static fn (): array => ['ok' => true])];
    }
}
