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
use Milpa\AppRuntime\Agent\ConfinementResolver;
use Milpa\AppRuntime\Agent\ContractProducer;
use Milpa\AppRuntime\Agent\DebtSignal;
use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\PrerequisiteGate;
use Milpa\AppRuntime\Agent\SessionIdentity;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Policy\PolicyProvider;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Runtime\Kernel;

/**
 * The ONE place a session's gate is built (greenhouse decisions/0059).
 *
 * The main session and a sub-agent both pass through here, so no collaborator — the composed-ceiling producers most of
 * all — can be wired into one gate and forgotten in the other. A gate built any other way could omit a producer and
 * pass a green suite, which is exactly the wiring that was once caught (evidence/0259).
 */
final readonly class SeatGates
{
    /**
     * Hold the producers every gate gets.
     *
     * @param \Closure(string): array{0: PolicyProvider|null, 1: SessionIdentity|null} $identity the policy and the admission of the house at a root
     */
    public function __construct(
        private AgentHost $host,
        private HouseAccess $house,
        private LegSettings $settings,
        private SessionNotebooks $notebooks,
        private TurnMemo $memo,
        private \Closure $identity,
    ) {
    }

    /**
     * The gate of one session. Only the session, what was asked of it and its ordering obligation vary.
     *
     * @param string       $petition what was asked: of the main session by a person, of a sub-agent by its parent
     * @param list<string> $runFirst the standing ordering obligation for THIS turn, or [] for none
     */
    public function gate(SessionStore $store, Kernel $kernel, Session $session, string $petition, array $runFirst): SessionToolGate
    {
        [$policy, $admission] = ($this->identity)($kernel->root());

        return new SessionToolGate(
            $store,
            $session,
            Operations::all($kernel, $kernel->root()),
            permissionWindow: $this->settings->permissionWindow(),
            petition: $petition,
            vigiaDeBucle: $this->host->sterileLoopGuard(),
            compuertaPrevia: $runFirst === [] ? null : new PrerequisiteGate($runFirst),
            arrow: $this->settings->foundationArrow(),
            policyProvider: $policy,
            identity: $admission,
            trialRouter: $this->host->trialRouter($kernel),
            houseWork: $this->houseWork($kernel),
            contractProducers: $this->contractProducers($store, $session->id, $kernel->root()),
            // THE DEBT-SIGNAL SEAM (greenhouse decisions/0183, primitive #5) writes through the SAME log the closure
            // verdict uses. With no reachable log it degrades to silence: an observation never breaks the run.
            debtSignals: new DebtSignal($this->host->events(), $session->id),
            houseRoot: $kernel->root(),
        );
    }

    /**
     * The house's work layer for this invocation, or null when this house runs no work in itself (greenhouse
     * decisions/0588): confinement was switched off, or its session store cannot say where an execution ran.
     */
    public function houseWork(Kernel $kernel): ?HouseWork
    {
        if ($this->memo->houseWork !== false) {
            return $this->memo->houseWork;
        }

        return $this->memo->houseWork = ConfinementResolver::houseWork(
            $this->house->container,
            $kernel,
            $this->host->sessionStore(),
            $this->host->trialRouter($kernel),
        );
    }

    /**
     * The producers whose tools reach a gate outside the app's catalogue: the session's own notebook and delegation.
     *
     * The gate consults them to RESOLVE a tool's contract and judge it by what it declares, instead of allowing it by
     * name (greenhouse decisions/0078). Built from THIS session's id, so a child governs its own. The runner throws by
     * construction: a gate resolves contracts, it never runs a child. It knows the roles of the app because it refuses a
     * delegation to one that is not there (greenhouse decisions/0571): without them it would refuse those that are.
     *
     * @return list<ContractProducer>
     */
    private function contractProducers(SessionStore $store, string $sessionId, string $root): array
    {
        $producers = [$this->notebooks->of($store, $sessionId)];
        if (class_exists(SubAgentSpawner::class)) {
            $producers[] = new SubAgentSpawner(
                $store,
                $sessionId,
                static fn (): array => throw new \LogicException('a gate resolves contracts; it does not run a child'),
                roles: RoleShelf::at($root),
                root: $root,
            );
        }

        return $producers;
    }
}
