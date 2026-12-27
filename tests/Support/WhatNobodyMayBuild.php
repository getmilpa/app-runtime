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

/** A provider of the framework that says so when it is built, for the calls that must leave it alone. */
final class WhatNobodyMayBuild extends WhatAShelfOffers
{
    public function __construct()
    {
        throw new \LogicException('the provider nobody asked for was built');
    }
}
