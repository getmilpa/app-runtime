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

use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\OfferedTools;
use Milpa\AppRuntime\Agent\RunLease;
use Milpa\AppRuntime\Agent\SessionHouseDebt;

/**
 * What one invocation reads once and shares between its collaborators.
 *
 * The collaborators themselves are built per use and keep nothing, so there is one place to look for what outlives a
 * call. `false` means «not read yet»; `null` means «read, and there is none».
 */
final class TurnMemo
{
    /** @var (\Closure(string, array<string, mixed>): ?bool)|false|null which recorded calls changed the house in a way that lasts */
    public \Closure|false|null $lastingCalls = false;

    /** @var (\Closure(string, ?string): ?bool)|false|null whether a person admitted an operation for a principal */
    public \Closure|false|null $admittedWork = false;

    /** The house's work layer, shared by the gate and the registry so both judge and run the same plan. */
    public HouseWork|false|null $houseWork = false;

    /** The tool names this leg's session is offered (greenhouse decisions/0550). */
    public ?OfferedTools $offered = null;

    /** The lease this invocation holds on the session it runs (greenhouse decisions/0513 §3). */
    public ?RunLease $lease = null;

    /** @var array<string, SessionHouseDebt>|null shared only while one run composes its catalogue and its gates */
    public ?array $debtProducers = null;
}
