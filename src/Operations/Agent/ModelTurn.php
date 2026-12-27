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

use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\RecordedResultProjection;
use Milpa\AppRuntime\Agent\RecordedResultReferences;
use Milpa\AppRuntime\Agent\RedactedLlmService;
use Milpa\AppRuntime\Agent\RunContext;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\WhatStandsHalfDone;
use Milpa\AppRuntime\Config\SecretArguments;
use Psr\Log\NullLogger;

/**
 * One turn of the loop: ask the model, let it call its governed tools, hand back what it answered.
 *
 * The ONLY part of a leg that goes to the network. Everything else — what is missing, which tools there are, what shape
 * a result has, what happens when the provider fails — is proven without a key by putting something else in its place.
 */
final readonly class ModelTurn
{
    /** Hold the seams of the leg, the provider and the door its calls go through. */
    public function __construct(
        private AgentHost $host,
        private LegSettings $settings,
        private ProviderAccess $provider,
        private ToolTable $table,
        private SeatWiring $seat,
        private HouseMoves $moves,
    ) {
    }

    /**
     * Run it, and leave how it ended where the leg reads it.
     *
     * @param bool $ours whether this run was reached through the package's own `ask()`: only the base ask/run/getter
     *                   chain proves what a termination observed, and an override may never run the producer at all
     */
    public function run(TurnRequest $turn, bool $ours): string
    {
        $client = $this->client($turn->credential);
        $calls = $this->seat->door($turn->registry, $turn->gate, $turn->recorder, $turn->table);
        // Non-null ONLY when the installed gateway declares the seam, so the factory can pass it safely.
        $probe = $this->seat->probe();
        $orchestrator = $this->host->orchestrator($client, $calls, $turn->steps, $turn->board, $this->settings->lazyTools(), $probe);
        $this->moves->playWhatAPersonDecided($orchestrator);
        $this->moves->applyWhatTheHouseAdmitted($orchestrator, $turn->registry);

        $proven = $ours && self::reportsItsOwnEnd($orchestrator);
        $before = $proven ? $orchestrator->termination() : null;
        try {
            return $orchestrator->run($turn->prompt, $this->systemPrompt($orchestrator, $calls, $turn), array_values($turn->history), $turn->onStep);
        } finally {
            $after = $proven ? $orchestrator->termination() : null;
            // A reused producer must have emitted a NEW observation in this call: building its arguments can fail before
            // the run begins, leaving the earlier one intact.
            $ended = $after !== $before ? $after : null;
            $this->host->terminate($ended);
            if ($ended?->reason->value === 'context_budget_exhausted') {
                $probe?->recordContextPause();
            }
        }
    }

    /**
     * The model client, hearing what it is handed and what it writes.
     *
     * THE AGENT'S INTAKE IS RECORDED WHERE IT IS SERIALIZED: without the observer the stream keeps only what the agent
     * DID, never what it was GIVEN. And the pulse rides only when there is one to hear it: an argument an older client
     * does not declare is a fatal, even when its value is null.
     *
     * WHAT IT SENDS CARRIES NO SECRET: neither one the house keeps nor one this session was asked to declare, whose only
     * copy may be the question a person said no to.
     */
    private function client(ModelCredential $credential): LlmService
    {
        $arguments = [
            'baseUrl' => $this->provider->baseUrl(),
            'extraHeaders' => $this->provider->headers(),
            'channelObserver' => $this->host->intake(),
        ];
        $pulse = $this->host->pulse();
        if ($pulse !== null) {
            $arguments['onStreamChunk'] = $pulse;
        }

        $session = $this->host->scope()->intakeSession;
        $store = $this->host->sessions();
        $proposed = static fn (): array => $session === null || $store === null ? [] : SecretArguments::proposedIn($store->stream($session));

        return new RedactedLlmService($this->host->redactRoot(), $proposed, $credential->key, $credential->model, $credential->provider, new NullLogger(), ...$arguments);
    }

    /** Whether the orchestrator's run and its termination are both the installed loop's own, and not an override's. */
    private static function reportsItsOwnEnd(AgentOrchestrator $orchestrator): bool
    {
        foreach (['run', 'termination'] as $method) {
            if (!method_exists($orchestrator, $method)
                || (new \ReflectionMethod($orchestrator, $method))->getDeclaringClass()->getName() !== AgentOrchestrator::class) {
                return false;
            }
        }

        return true;
    }

    /** The prompt of this run: what the app says, what it left out of the offer, and where the session stands. */
    private function systemPrompt(AgentOrchestrator $orchestrator, ConsentBridge $calls, TurnRequest $turn): string
    {
        $available = array_values(array_filter(array_column($calls->getToolSummaries(), 'name'), \is_string(...)));
        $session = $this->host->scope()->promptSession;
        $draft = $this->host->systemPrompt($available, $session);
        $system = $draft->text;
        // WHAT THE OFFER LEFT OUT IS NAMED, ONCE PER LEG (greenhouse decisions/0601): the operations whose scopes whoever
        // runs this leg does not hold are not sent with their contracts, and are not hidden either. Computed here and
        // not per step: a value that moved would move the beginning of every request.
        $notOffered = ConsentBridge::namesNotOffered($calls->notOfferedToThisCaller());
        $system .= $notOffered === '' ? '' : "\n\n" . $notOffered;
        // AND WHAT THIS HOUSE CANNOT DO YET, with what mends it, in one line (greenhouse decisions/0674): a model that
        // never heard of it could not propose to mend it.
        $cannotWork = $calls->cannotWorkHere()->sentence();
        $system .= $cannotWork === '' ? '' : "\n\n" . $cannotWork;
        // AND A CALL TO ONE OF THEM IS KEPT IN THE SESSION'S LOG: the loop answers it by itself and never asks the door,
        // so the door asks the loop to tell it.
        $calls->hearOfWhatIsTurnedAway($orchestrator);
        if ($session !== null && ($store = $this->host->sessions()) !== null) {
            $system .= "\n\n" . RunContext::section(
                $store->stream($session->id),
                $session->id,
                $turn->steps,
                $available,
                $turn->gate instanceof SessionToolGate ? $turn->gate->recoveryContext($available) : ['active' => null, 'result_readers' => []],
            );
        }
        $this->project($orchestrator, $draft, $session?->id);

        return $system;
    }

    /**
     * WHAT GROWS RIDES AFTER THE CONVERSATION (greenhouse evidence/1111): the locators of the results this leg records,
     * and what the session left half done (decisions/0604, rule D), read again on every call. At the end of the system
     * prompt they moved the text before the conversation on every step.
     */
    private function project(AgentOrchestrator $orchestrator, SystemPromptDraft $draft, ?string $session): void
    {
        $store = $session === null ? null : $this->host->sessions();
        if ($store === null) {
            RecordedResultProjection::attach($orchestrator, $draft->skills, null);

            return;
        }
        $start = self::lastSeq($store, $session);
        $lasting = $this->table->lastingCalls();
        RecordedResultProjection::attach($orchestrator, $draft->skills, static function (array $names) use ($store, $session, $start, $lasting): string {
            $stream = $store->stream($session);

            return RecordedResultReferences::section($stream, $session, $start, $names)
                . WhatStandsHalfDone::said($stream, $store, $session, $lasting);
        });
    }

    private static function lastSeq(SessionStore $store, string $session): int
    {
        return array_reduce($store->stream($session), static fn (int $last, object $event): int => max($last, $event->seq), 0);
    }
}
