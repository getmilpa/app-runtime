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

use Milpa\AppRuntime\Support\CatalogueBorrower;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/** A plugin whose ceiling is borrowed from whatever else the app can do: with half the catalogue it borrows half. */
final class WhatALenderOffers extends WhatAShelfOffers implements CatalogueBorrower
{
    /** @var list<Operation> */
    private array $lent = [];

    public function operations(): array
    {
        $ceiling = EffectProfile::readOnly();
        foreach ($this->lent as $operation) {
            $ceiling = $ceiling->join($operation->effectCeiling());
        }

        return [new Operation('shelf.any', 'd', static fn (): array => ['ok' => true], effects: $ceiling)];
    }

    public function operationsAtTheFloor(): array
    {
        return $this->withCatalogue([])->operations();
    }

    public function withCatalogue(array $catalogue): self
    {
        $copy = clone $this;
        $copy->lent = $catalogue;

        return $copy;
    }
}
