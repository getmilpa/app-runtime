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

use Milpa\Agent\Compactor;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AiGateway\RunTermination;
use Milpa\AppRuntime\Agent\CallerReportTask;
use Milpa\AppRuntime\Agent\IntakeObserver;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\EventStore\EventStoreInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Gate\GatedToolCalls;

/**
 * What the agent operation lends its collaborators: the seams a host may override, and the state of the leg in progress.
 *
 * A collaborator that called its own copy of `sessions()` or `compactor()` would answer for the package and not for the
 * app that replaced it. So each one asks here, and here the operation answers — with whatever its host overrode. It is
 * built per use and kept by nobody, so an operation never holds itself alive through it.
 */
final readonly class AgentHost
{
    /**
     * @param \Closure(): ?SessionStore                                                                             $sessions           the session store, composed for this invocation
     * @param \Closure(): ?SessionStore                                                                             $sessionStore       the same, through the public door a host may replace
     * @param \Closure(): ?EventStoreInterface                                                                      $events             the log that store writes to, when it is reachable
     * @param \Closure(): LegScope                                                                                  $scope              what the leg in progress carries
     * @param \Closure(LegScope): void                                                                              $enter              replaces it
     * @param \Closure(): ?RunTermination                                                                           $termination        how the last attempt ended, when its producer said so
     * @param \Closure(?RunTermination): mixed                                                                      $terminate          replaces it
     * @param \Closure(): ?CallerReportTask                                                                         $reportTask         the finite task a trusted host is running
     * @param \Closure(Kernel): ?TrialRouter                                                                        $trialRouter        the one trial router of this invocation
     * @param \Closure(): ?string                                                                                   $redactRoot         the root whose secret values redaction matches
     * @param \Closure(string): string                                                                              $redactedAnswer     an answer without the house's secret values
     * @param \Closure(): ?SterileLoopGuard                                                                         $sterileLoopGuard   the guard against repeating a failed call
     * @param \Closure(mixed, string, ?SessionStore): list<string>                                                  $standingObligation the tools that must run first
     * @param \Closure(): Compactor                                                                                 $compactor          when a session's window is compacted
     * @param \Closure(string, ?SessionStore): ?PlanBoard                                                           $planBoard          the plan put back in front of the agent
     * @param \Closure(): ?LlmService                                                                               $judge              the model, for whoever judges it
     * @param \Closure(GatewayFeature): bool                                                                        $admits             whether this app's gateway can carry something
     * @param \Closure(): ?ModelCredential                                                                          $credential         whom to ask, and with which key
     * @param \Closure(string, PendingQuestion): array<string, mixed>                                               $parked             how a question that holds a session is told
     * @param \Closure(TurnRequest): string                                                                         $ask                one run of the model
     * @param \Closure(): ?IntakeObserver                                                                           $intake             who records what the model is handed
     * @param \Closure(): ?\Closure                                                                                 $pulse              who hears what the model writes, when the installed client can say it
     * @param \Closure(list<string>, ?Session): SystemPromptDraft                                                   $systemPrompt       the prompt of one run
     * @param \Closure(LlmService, GatedToolCalls, int, ?PlanBoard, bool, ?SessionProgressProbe): AgentOrchestrator $orchestrator       the loop of one run
     */
    public function __construct(
        private \Closure $sessions,
        private \Closure $sessionStore,
        private \Closure $events,
        private \Closure $scope,
        private \Closure $enter,
        private \Closure $termination,
        private \Closure $terminate,
        private \Closure $reportTask,
        private \Closure $trialRouter,
        private \Closure $redactRoot,
        private \Closure $redactedAnswer,
        private \Closure $sterileLoopGuard,
        private \Closure $standingObligation,
        private \Closure $compactor,
        private \Closure $planBoard,
        private \Closure $judge,
        private \Closure $admits,
        private \Closure $credential,
        private \Closure $parked,
        private \Closure $ask,
        private \Closure $intake,
        private \Closure $pulse,
        private \Closure $systemPrompt,
        private \Closure $orchestrator,
    ) {
    }

    /** Resolve the session store and its log together, for this invocation. */
    public function sessions(): ?SessionStore
    {
        return ($this->sessions)();
    }

    /** The session store through the operation's public door. */
    public function sessionStore(): ?SessionStore
    {
        return ($this->sessionStore)();
    }

    /** The log the resolved store writes to, or null when it was composed without one. */
    public function events(): ?EventStoreInterface
    {
        return ($this->events)();
    }

    /** What the leg in progress carries, read now. */
    public function scope(): LegScope
    {
        return ($this->scope)();
    }

    /** Let the leg carry something else from here on. */
    public function enter(LegScope $scope): void
    {
        ($this->enter)($scope);
    }

    /** How the last attempt ended, or null when no producer observed it. */
    public function termination(): ?RunTermination
    {
        return ($this->termination)();
    }

    /** Keep how an attempt ended — or forget the previous one before a new attempt. */
    public function terminate(?RunTermination $termination): void
    {
        ($this->terminate)($termination);
    }

    /**
     * The current observation of how the loop ended, or the explicit absence of proven provenance.
     *
     * @return array{reason: string, receipt: array<string, mixed>|null, answerVerdict?: array<string, mixed>}
     */
    public function observedTermination(): array
    {
        return $this->termination()?->toArray() ?? ['reason' => 'unknown', 'receipt' => null];
    }

    /** The report task a trusted host is running, never populated from model or command arguments. */
    public function reportTask(): ?CallerReportTask
    {
        return ($this->reportTask)();
    }

    /** The trial router the gate and the registry share, or null when this house rehearses nothing. */
    public function trialRouter(Kernel $kernel): ?TrialRouter
    {
        return ($this->trialRouter)($kernel);
    }

    /** The root whose secret values redaction matches, or null when there is none. */
    public function redactRoot(): ?string
    {
        return ($this->redactRoot)();
    }

    /** The model's own answer with the house's secret values taken out (greenhouse decisions/0608). */
    public function redactedAnswer(string $answer): string
    {
        return ($this->redactedAnswer)($answer);
    }

    /** The guard against repeating a call that already failed twice, or null when the app turned it off. */
    public function sterileLoopGuard(): ?SterileLoopGuard
    {
        return ($this->sterileLoopGuard)();
    }

    /**
     * The tools that must run before anything else this turn.
     *
     * @return list<string>
     */
    public function standingObligation(mixed $requested, string $sessionId, ?SessionStore $store): array
    {
        return ($this->standingObligation)($requested, $sessionId, $store);
    }

    /** When a session's window is compacted, and to what size. */
    public function compactor(): Compactor
    {
        return ($this->compactor)();
    }

    /** The plan put back in front of the agent on each step, or null. */
    public function planBoard(string $sessionId, ?SessionStore $store): ?PlanBoard
    {
        return ($this->planBoard)($sessionId, $store);
    }

    /** The model that runs the agent, for whoever judges it. */
    public function judge(): ?LlmService
    {
        return ($this->judge)();
    }

    /** Whether this app's gateway can carry something, as its host answers. */
    public function admits(GatewayFeature $feature): bool
    {
        return ($this->admits)($feature);
    }

    /** Whom to ask, and with which key — or null when there is no one. */
    public function credential(): ?ModelCredential
    {
        return ($this->credential)();
    }

    /**
     * How a question that holds a session is told: to a terminal, and to a surface with somewhere to answer.
     *
     * @return array<string, mixed>
     */
    public function parked(string $session, PendingQuestion $question): array
    {
        return ($this->parked)($session, $question);
    }

    /**
     * Run the model with its governed tools, and leave how it ended in {@see self::termination()}.
     *
     * @phpstan-impure
     */
    public function ask(TurnRequest $turn): string
    {
        return ($this->ask)($turn);
    }

    /** Who records what the model is handed, or null without a session. */
    public function intake(): ?IntakeObserver
    {
        return ($this->intake)();
    }

    /** Who hears what the model writes, or null when no surface is watching. */
    public function pulse(): ?\Closure
    {
        return ($this->pulse)();
    }

    /**
     * The system prompt of one run, and how its skills follow the offer.
     *
     * @param list<string> $tools
     */
    public function systemPrompt(array $tools, ?Session $session): SystemPromptDraft
    {
        return ($this->systemPrompt)($tools, $session);
    }

    /** The loop of one run. */
    public function orchestrator(LlmService $client, GatedToolCalls $calls, int $steps, ?PlanBoard $board, bool $lazyTools, ?SessionProgressProbe $probe): AgentOrchestrator
    {
        return ($this->orchestrator)($client, $calls, $steps, $board, $lazyTools, $probe);
    }
}
