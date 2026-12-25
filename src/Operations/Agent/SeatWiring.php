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

use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\OptionTable;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\Command\Operation;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * The pieces of a seat the agent operation owns by name — its gate, its tools, its door — reached by ONE path.
 *
 * A leg, a sub-agent and whoever inspects the wiring get the same piece from the same place, so a collaborator cannot be
 * wired into one and forgotten in another (greenhouse decisions/0059): that was caught once, by a session whose owner's
 * authority never descended (evidence/0259).
 */
final readonly class SeatWiring
{
    /**
     * @param \Closure(SessionStore, Kernel, Session, string, list<string>): SessionToolGate        $gate        the gate of one session
     * @param \Closure(list<Operation>, bool, bool): ?ToolRegistry                                  $tools       the registry an agent is handed
     * @param \Closure(ToolRegistry, ?ToolCallGate, ?ToolCallRecorder, ?OptionTable): ConsentBridge $door        the governed door every call goes through
     * @param \Closure(): ?SessionProgressProbe                                                     $probe       the progress probe of the session in flight
     * @param \Closure(?SessionStore, string, list<string>): ?OptionTable                           $optionTable where a withdrawn tool leaves the catalogue
     * @param \Closure(ToolRegistry, ?SessionStore, string): (\Closure(): void)                     $policy      seats the house's call policy and returns how to give it back
     */
    public function __construct(
        private \Closure $gate,
        private \Closure $tools,
        private \Closure $door,
        private \Closure $probe,
        private \Closure $optionTable,
        private \Closure $policy,
    ) {
    }

    /**
     * The gate of one session.
     *
     * @param list<string> $first the tools that must run first in this turn
     */
    public function gate(SessionStore $store, Kernel $kernel, Session $session, string $petition, array $first): SessionToolGate
    {
        return ($this->gate)($store, $kernel, $session, $petition, $first);
    }

    /**
     * The registry an agent is handed, or null when no kernel assembled a catalogue.
     *
     * @param list<Operation> $extra the operations that exist only for this run
     */
    public function tools(array $extra, bool $readOnly = false, bool $ownRegistry = false): ?ToolRegistry
    {
        return ($this->tools)($extra, $readOnly, $ownRegistry);
    }

    /** The governed door every tool call of a run goes through. */
    public function door(ToolRegistry $registry, ?ToolCallGate $gate, ?ToolCallRecorder $recorder, ?OptionTable $table): ConsentBridge
    {
        return ($this->door)($registry, $gate, $recorder, $table);
    }

    /** The semantic-progress probe of the session in flight, or null when it cannot exist. */
    public function probe(): ?SessionProgressProbe
    {
        return ($this->probe)();
    }

    /**
     * The table of one session, or null when nothing withdraws from it.
     *
     * @param list<string> $denied what the operator withdraws in this turn
     */
    public function optionTable(?SessionStore $store, string $session, array $denied): ?OptionTable
    {
        return ($this->optionTable)($store, $session, $denied);
    }

    /**
     * Seat the house's call policy in one session, and return how to give it back.
     *
     * @return \Closure(): void
     */
    public function seatThePolicy(ToolRegistry $registry, ?SessionStore $store, string $session): \Closure
    {
        return ($this->policy)($registry, $store, $session);
    }
}
