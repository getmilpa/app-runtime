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

use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\OptionTable;
use Milpa\AiGateway\ProgressProbe;
use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\CapabilityAdmissions;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\DebtSignal;
use Milpa\AppRuntime\Agent\ExecutionRecorder;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\OwnVerbRehearsal;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SeatFrontier;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\AppRuntime\Sequence\GovernedDoor;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Operation;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * The governed door every tool call of a leg goes through, and what the house says at it.
 *
 * What happens when a call is REFUSED — who could grant it, whether its author may rehearse it — is decided at that
 * moment and not when the leg opened: a verb promoted during this leg must already be visible.
 */
final readonly class SeatDoor
{
    /** Hold the seams, the knobs and the readers the door asks. */
    public function __construct(
        private AgentHost $host,
        private HouseAccess $house,
        private LegSettings $settings,
        private SeatRefusals $refusals,
        private TurnMemo $memo,
    ) {
    }

    /**
     * The one construction of the bridge that gates and records every tool call a run originates.
     *
     * @param list<ConsentGrant>                                              $grants    the consent this session already collected
     * @param \Closure|null                                                   $grown     what to do when the model names a tool the registry does not know
     * @param (\Closure(string, array<string, mixed>): ?string)|null          $waits     the scope a person could grant for a call just refused
     * @param (\Closure(string, array<string, mixed>, ?string): ?string)|null $rehearses what a rehearsal of the session's own verb answered
     */
    public function open(
        ToolRegistry $registry,
        ?ToolCallGate $gate,
        ?ToolCallRecorder $recorder,
        ?OptionTable $table,
        array $grants,
        ?\Closure $grown,
        ?\Closure $waits,
        ?\Closure $rehearses,
    ): ConsentBridge {
        $scope = $this->host->scope();
        $readiness = (new LegReadiness($this->host, $this->house))->asTheLegStarts();

        return new ConsentBridge(
            $registry,
            $grants,
            $gate,
            $recorder ?? ($gate instanceof ToolCallRecorder ? $gate : null),
            $table,
            executions: $gate instanceof ExecutionRecorder ? $gate : null,
            // WHO IS RUNNING, read from the invocation that called the turn and not from the environment: a turn over
            // HTTP used to write the process user as the executor of every tool (greenhouse evidence/0561).
            executor: ObservedExecutor::fromContext($scope->caller),
            // THE IDENTITY THE CALLER PRESENTED, so the scope judge on this path has someone to judge. None presented:
            // the wildcard stays, and every tool that runs today still runs (greenhouse decisions/0311).
            identity: $scope->authority === null ? PresentedToken::identity($this->house->container) : null,
            authority: $scope->authority,
            // The bridge observes the consent frontier, so its signals land in the session whose grants it holds; without
            // a session there is no stream to observe into (greenhouse decisions/0183).
            debtSignals: $scope->session === null ? null : new DebtSignal($this->host->events(), $scope->session),
            grown: $grown,
            // THE HOUSE ROOT, so every tool result is stripped of the house's own secret values before it reaches the
            // model (greenhouse decisions/0569).
            root: $this->house->root(),
            waitsOnAPerson: $waits,
            rehearses: $rehearses,
            chat: true,
            // The receipt of a work call carries what the layer that ran it saw of its state — asked of that layer, never
            // read out of a result (greenhouse decisions/0588).
            landed: $registry instanceof TrialAwareRegistry ? $registry->landedWork(...) : null,
            readiness: $readiness,
        );
    }

    /**
     * What the seat's frontier would offer a person for one call this leg was just refused — its scope, or null
     * (greenhouse evidence/1113). Null without a session, a house or a store: then no refusal ends a leg for it.
     *
     * @return (\Closure(string, array<string, mixed>): ?string)|null
     */
    public function frontier(): ?\Closure
    {
        return $this->forTheSeat(static fn (Kernel $kernel, SessionStore $store, string $session): \Closure =>
            static fn (string $tool, array $arguments): ?string => SeatFrontier::forRoot(
                $kernel->root(),
                $store,
                BuiltCapabilities::of($kernel),
            )->wouldOffer($session, $tool, $arguments)['permission'] ?? null);
    }

    /**
     * What the house says, after a refusal, to the session that WROTE the verb it was refused — what the call answered in
     * a rehearsal — or null ({@see OwnVerbRehearsal}, greenhouse decisions/0605, R2). That it happened is appended to the
     * session's stream; what was answered is not.
     *
     * @return (\Closure(string, array<string, mixed>, ?string): ?string)|null
     */
    public function rehearsal(): ?\Closure
    {
        return $this->forTheSeat(fn (Kernel $kernel, SessionStore $store, string $session): \Closure =>
            fn (string $tool, array $arguments, ?string $principal): ?string => $this->rehearse($kernel, $store, $session, $tool, $arguments, $principal));
    }

    /** @param array<string, mixed> $arguments */
    private function rehearse(Kernel $kernel, SessionStore $store, string $session, string $tool, array $arguments, ?string $principal): ?string
    {
        // NO LEDGER TO WRITE THAT IT HAPPENED, NO REHEARSAL: the fact is the one trace a rehearsal leaves, so this is
        // decided before anything runs.
        $events = $this->host->events();
        if ($events === null) {
            return null;
        }
        $root = $kernel->root();
        $built = BuiltCapabilities::of($kernel);
        $verb = OwnVerbRehearsal::mayRehearse($root, $store->stream($session), CapabilityAdmissions::forRoot($root, $built), $built, $principal, $tool);
        $router = $verb === null ? null : $this->host->trialRouter($kernel);
        $rehearsal = $verb === null || $router === null
            ? null : OwnVerbRehearsal::run($root, $verb, $arguments, $router->runner(), HouseAccess::resource('trial-run.php'));
        if ($verb === null || $rehearsal === null) {
            return null;
        }
        // The fact comes after the run, because how it ended is in it. If it cannot be appended this throws, the door
        // hears no rehearsal and the refusal ends the leg as it did.
        OwnVerbRehearsal::record($events, $session, $verb, OwnVerbRehearsal::refusalOf($store->stream($session), $tool), $rehearsal);

        return OwnVerbRehearsal::said($rehearsal);
    }

    /**
     * What this door does when the model names a tool the registry does not know: the re-fold the sequence door makes
     * (greenhouse decisions/0226). A step that switched a capability on wrote a provider into the app's configuration;
     * the catalogue is folded again and the gate is told — reading the app as it is now, never inventing.
     */
    public function grown(ToolRegistry $registry, ?ToolCallGate $gate): ?\Closure
    {
        if (($kernel = $this->house->kernel()) === null) {
            return null;
        }
        $host = $this->host;
        $memo = $this->memo;

        return GovernedDoor::whenGrown(
            $kernel,
            $kernel->root(),
            $registry,
            $gate instanceof SessionToolGate ? $gate : null,
            readOnly: $host->scope()->readOnly,
            frontier: $this->settings->hidesWhatTheArrowHolds() ? $this->settings->foundationArrow() : null,
            onGrown: static function (array $all) use ($host, $memo): void {
                /** @var list<Operation> $all */
                $host->enter($host->scope()->over($all));
                $memo->lastingCalls = null;
                $memo->admittedWork = false;
            },
        );
    }

    /**
     * The semantic-progress probe over THIS session's live stream, or null when it cannot exist: no session, no log, or
     * packages too old to declare the seam. Every guard falls to the run without a probe.
     *
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting which recorded calls changed the house in a way that lasts
     */
    public function probe(?\Closure $lasting): ?SessionProgressProbe
    {
        $scope = $this->host->scope();
        $session = $scope->intakeSession !== null && $scope->intakeSession !== ''
            ? $scope->intakeSession
            : $scope->session;
        $events = $this->host->events();
        if ($session === null || $session === '' || $events === null || !interface_exists(ProgressProbe::class) || !class_exists(ProgressReceipt::class)) {
            return null;
        }

        return new SessionProgressProbe(
            $events,
            $session,
            $lasting,
            fn (): array => $this->refusals->grantable($session),
            $this->house->admittedWorkResolver($this->memo),
        );
    }

    /**
     * Put the house's authoring policy on the registry's gate as it answers inside this session, and return how to put
     * the original back (greenhouse decisions/0543). Nothing changes when the gate holds another policy.
     *
     * @return \Closure(): void
     */
    public static function seatThePolicy(ToolRegistry $registry, ?SessionStore $store, string $session): \Closure
    {
        $gate = $registry->getPolicyGate();
        $policy = $gate->getCallPolicy();
        if (!$policy instanceof PluginAuthoringPolicy || $store === null || $session === '') {
            return static function (): void {
            };
        }
        $gate->setCallPolicy($policy->withSeatSession($store, $session));

        return static function () use ($gate, $policy): void {
            $gate->setCallPolicy($policy);
        };
    }

    /**
     * Capture this leg's seat for one refusal handler — or null without a session, a house or a store.
     *
     * @template T of \Closure
     *
     * @param \Closure(Kernel, SessionStore, string): T $factory
     *
     * @return T|null
     */
    private function forTheSeat(\Closure $factory): ?\Closure
    {
        $session = $this->host->scope()->session;
        $kernel = $this->house->kernel();
        $store = $this->host->sessionStore();

        return $session === null || $session === '' || $kernel === null || $store === null ? null : $factory($kernel, $store, $session);
    }
}
