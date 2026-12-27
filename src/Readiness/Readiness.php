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

/** The state of one operation, and what it lacks: the condition by name, why it does not hold, and what mends it. */
final readonly class Readiness
{
    /** @param list<array{condition: string, reason: string, remedy: ?string}> $missing */
    public function __construct(public ReadinessState $state, public array $missing = [])
    {
    }

    /**
     * The two fields a row of a catalogue carries for it.
     *
     * @return array{availability: string, missing?: list<array{condition: string, reason: string, remedy: ?string}>}
     */
    public function row(): array
    {
        return ['availability' => $this->state->value] + ($this->missing === [] ? [] : ['missing' => $this->missing]);
    }
}
