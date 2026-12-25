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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\ToolRuntime\ToolRegistry;

/**
 * The registry a leg calls through, and how to give its policy back when the leg ends.
 */
final readonly class SeatedTools
{
    /** @param \Closure(): void $giveBack puts the registry's own policy back */
    public function __construct(public ToolRegistry $registry, public \Closure $giveBack)
    {
    }
}
