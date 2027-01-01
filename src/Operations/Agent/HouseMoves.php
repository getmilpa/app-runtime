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

use Milpa\Agent\AutonomyMode;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AppRuntime\Agent\AnsweredCall;
use Milpa\AppRuntime\Agent\AppliedTrials;
use Milpa\AppRuntime\Agent\GrantedCall;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\SeatFrontier;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * The calls the HOUSE makes in a leg, because a person already decided them.
 *
 * A move is not an authority: it goes through the governed door like any call the model makes, and it spends a step.
 * What the house adds is one fact, so the ledger never reads the call as the model's — and a move it cannot record is
 * a move it does not make.
 */
final readonly class HouseMoves
{
    /** Hold the seams the moves are read and recorded through. */
    public function __construct(private AgentHost $host, private HouseAccess $house)
    {
    }

    /**
     * WHAT A PERSON DECIDED ABOUT A CALL, THE HOUSE RUNS (greenhouse decisions/0577, 0600). When a person's last act in
     * this session was about ONE call of it and nothing has happened since, the leg opens with that call instead of
     * asking the model to type it again. {@see GrantedCall} and {@see AnsweredCall} decide which; the leg adds:
     *
     *  - THE SEAT RUNS THE LEG. A leg run by anybody else — the person who decided included — plays nothing.
     *  - AFTER A GRANT OR AN ADMISSION, THE HOUSE HAS TRIALS: those name a scope, so they resume only what does not land
     *    by itself. A YES named the call itself, and asks for no trial.
     *  - ONE MOVE. When a grant and a yes both stand, the later act is the one taken up.
     */
    public function playWhatAPersonDecided(object $orchestrator): void
    {
        $scope = $this->host->scope();
        if ($scope->intakeSession !== null && $scope->intakeSession !== '' && $scope->intakeSession !== $scope->session) {
            return;
        }
        $session = $scope->session;
        $store = $this->host->sessionStore();
        $events = $this->host->events();
        $kernel = $this->house->kernel();
        if ($session === null || $store === null || $events === null || $kernel === null) {
            return;
        }
        $stream = $store->stream($session);
        $now = new \DateTimeImmutable();
        $granted = $this->host->trialRouter($kernel) === null ? null : GrantedCall::toResume($stream, $now);
        $answered = AnsweredCall::toResume($stream, $now);
        if ($granted === null && $answered === null) {
            return;
        }
        $by = ObservedExecutor::fromContext($scope->caller)->principal;
        $seat = SeatFrontier::forRoot($kernel->root(), $store)->seatOf($session);
        if ($seat === null || $by === null || !$by->verified || $by->id !== 'key:' . $seat) {
            return;
        }
        if ($granted !== null && ($answered === null || $granted['granted'] > $answered['answered'])) {
            if (GrantedCall::open($orchestrator, $granted)) {
                GrantedCall::resumed($events, $session, $granted, $by->id);
            }
        } elseif (AnsweredCall::open($orchestrator, $answered)) {
            AnsweredCall::resumed($events, $session, $answered, $by->id);
        }
    }

    /**
     * THE HOUSE APPLIES THE VERIFIED TRIAL OF AN OPERATION A PERSON ADMITTED (greenhouse decisions/0586): a call to an
     * admitted operation whose trial verified is continued with its promotion, as a step of its own, by whoever runs the
     * leg. {@see AppliedTrials} reads which call, and the leg's own trial layer confirms it is the trial it just ran.
     *
     * BY CONTRACT ONLY WHERE THE MODE DOES NOT ASK (evidence/1128): in `ask` the played promotion asked a person first,
     * and after the yes nobody played it again. Where nobody admitted anything the leg is the leg it was.
     */
    public function applyWhatTheHouseAdmitted(AgentOrchestrator $orchestrator, ToolRegistry $registry): void
    {
        $kernel = $this->house->kernel();
        if (!$registry instanceof TrialAwareRegistry || $kernel === null) {
            return;
        }
        $scope = $this->host->scope();
        if ($scope->intakeSession !== null && $scope->intakeSession !== '' && $scope->intakeSession !== $scope->session) {
            return;
        }
        $session = $scope->session;
        $store = $this->host->sessionStore();
        $events = $this->host->events();
        if ($session === null || $store === null || $events === null || $store->load($session)?->mode !== AutonomyMode::Auto) {
            return;
        }
        $admitted = AppliedTrials::forRoot($kernel->root());
        if ($admitted->admitted() === []) {
            return;
        }
        $registry->houseApplies($admitted);
        $as = ObservedExecutor::fromContext($scope->caller)->principal->id ?? '';
        $orchestrator->setContinuation(static function (string $tool, array $arguments, mixed $result) use ($registry, $session, $store, $events, $as): ?array {
            $calls = AppliedTrials::follows($tool, $result);
            // The result alone is never enough: only the trial this leg's own layer just ran and said it applies.
            $contract = $calls === null ? null : $registry->saidItApplies($calls[0]['arguments']['workspace']);
            if ($calls === null || $contract === null) {
                return null;
            }
            AppliedTrials::continued($events, $store->stream($session), $session, $calls, $as, $contract);

            return $calls;
        });
    }
}
