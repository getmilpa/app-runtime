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

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/** A plugin of an app: two verbs of its own, and a count of how many times somebody built it. */
class WhatAShelfOffers implements CommandProvider
{
    /** @var array<class-string, int> */
    public static array $built = [];

    public function __construct()
    {
        self::$built[static::class] = (self::$built[static::class] ?? 0) + 1;
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        return [
            new Operation('shelf.list', 'd', static fn (): array => ['ok' => true, 'from' => 'the shelf'], effects: EffectProfile::readOnly()),
            new Operation('shelf.put', 'd', static fn (): array => ['ok' => true], mutating: true),
        ];
    }
}
