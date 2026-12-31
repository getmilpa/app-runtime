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

namespace Milpa\AppRuntime\Agent;

/**
 * A {@see ContractProducer} that can tell, by reading a call of its own, that the call cannot run.
 *
 * {@see SessionToolGate} asks it before it asks a person, so a yes is never spent on a call that was going to be refused
 * after it (greenhouse decisions/0571). It decides nothing else: a call it does not refuse keeps every question and
 * every judgement its contract declares.
 *
 * @internal
 */
interface ForeknowsRefusals
{
    /**
     * Why this call cannot run, said to the model, or `null` when nothing in the call itself forbids it.
     *
     * @param array<string, mixed> $arguments
     */
    public function foreknownRefusal(string $tool, array $arguments): ?string;
}
