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

namespace Milpa\AppRuntime\Tests\Fixtures\Plugins\Probe;

use Milpa\AppRuntime\Agent\DeclaresWorkState;
use Milpa\Command\CommandProvider;
use Milpa\Command\Operation;

/**
 * Minimal domain-work plugin fixture under a `\Plugins\Probe\` namespace for {@see \Milpa\AppRuntime\Agent\HouseWork}.
 */
final class ProbeWorkPlugin implements CommandProvider, DeclaresWorkState
{
    public function __construct(private readonly Operation $operation)
    {
    }

    /**
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [$this->operation];
    }

    /**
     * @return array<string, list<string>>
     */
    public function workState(): array
    {
        return [$this->operation->name => ['marks.txt']];
    }
}
