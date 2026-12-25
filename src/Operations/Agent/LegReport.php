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
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\RunEnd;
use Milpa\AiGateway\RunTermination;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\DebtSignal;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * What a leg that ran hands back, and what its session keeps of it.
 *
 * Every state a surface needs is SAID as data — paused, waiting for a grant, out of steps, closed — so nobody has to
 * read it out of a sentence.
 */
final readonly class LegReport
{
    /** Hold the seams of the leg, the app, and the readers of what it was refused and what it closed. */
    public function __construct(
        private AgentHost $host,
        private HouseAccess $house,
        private SeatRefusals $refusals,
        private SessionClosure $closure,
    ) {
    }

    /**
     * Keep the answer, ask what it left asked, and compose the result.
     *
     * @return array<string, mixed>
     */
    public function of(Leg $leg, ToolRegistry $registry): array
    {
        $ended = $this->host->termination();
        $this->keep($leg, $ended);
        // THE QUESTION THE ANSWER PUT IN PROSE, ASKED BY THE HOUSE (greenhouse decisions/0473): a final answer that names a
        // still-living trial of this session is the promotion question, and the gate is asked exactly that.
        if ($ended?->reason === RunEnd::FinalAnswer) {
            $leg->sessionGate?->askWhatTheAnswerNames($leg->answer);
        }

        $result = [
            'ok' => true,
            'answer' => $this->host->redactedAnswer($leg->answer),
            'termination' => $this->host->observedTermination(),
            'steps' => $leg->taken,
            'tools' => \count($registry->getToolDefinitions()),
        ];
        $verdict = $result['termination']['answerVerdict'] ?? null;
        if ($verdict !== null) {
            $result += ['diagnostic' => $verdict, 'answerAccepted' => ($verdict['status'] ?? null) === 'accepted'];
        }
        $result += $this->spent($leg) + $this->window($leg);

        $session = $leg->store?->load($leg->session);
        $result = array_replace($result, $this->whatHoldsIt($leg, $session, $ended));
        $result = array_replace($result, self::howItStopped($ended));
        $result = array_replace($result, $leg->session === '' ? [] : $this->whoCanLiftIt($leg, $ended, $result['answer']));
        if ($leg->store !== null && $session !== null) {
            $result = array_replace($result, $this->closed($leg->store, $session, $ended));
        }

        return $result + ($leg->compacted ? ['compacted' => true] : [])
            // The distinction between a full catalogue and an unavailable classifier is preserved (Q-P19-J).
            + ($leg->classifier === 'off' ? [] : ['classifier' => $leg->classifier]);
    }

    /**
     * Only model-authored prose belongs in the assistant channel.
     *
     * Step exhaustion, a stall, a refusal and a context pause are runtime outcomes the typed fact already records: appended
     * as turns, a resumed model learned them as its own answer and repeated the error. Nor is the house's own voice kept
     * (greenhouse decisions/0475). What is kept is redacted by exact value, as a tool's result is (decisions/0608).
     */
    private function keep(Leg $leg, ?RunTermination $ended): void
    {
        if (\in_array($ended?->reason, [null, RunEnd::FinalAnswer, RunEnd::HouseDebt], true) && !HouseVoice::speaksIn($leg->answer)) {
            $leg->store?->recordTurn($leg->session, 'assistant', $this->host->redactedAnswer($leg->answer));
        }
    }

    /**
     * THE REAL TOKEN COST, from the provider's own numbers and never an estimate (greenhouse decisions/0192): the total is
     * their sum, and the context in play is the last call's.
     *
     * @return array<string, int>
     */
    private function spent(Leg $leg): array
    {
        $spent = [];
        foreach ($leg->session === '' ? [] : ($this->host->events()?->replay(SessionStore::PREFIX . $leg->session) ?? []) as $event) {
            $usage = $event->payload['usage'] ?? null;
            if ($event->type === SessionEvent::ModelReturned->value && \is_array($usage) && $usage !== []) {
                $spent['tokens'] = ($spent['tokens'] ?? 0) + (int) ($usage['total_tokens'] ?? 0);
                $spent['contextTokens'] = (int) ($usage['prompt_tokens'] ?? $spent['contextTokens'] ?? 0);
            }
        }

        return $spent;
    }

    /**
     * The window is reported even without usage, with both of its inputs, so a caller can explain a tighter measured limit
     * (greenhouse decisions/0236), the output reservation (0514) and the memory (0511).
     *
     * @return array<string, mixed>
     */
    private function window(Leg $leg): array
    {
        $config = $this->house->config();
        $window = AgentEndpoint::contextWindow($config);
        $output = AgentEndpoint::effectiveOutputTokens($config);

        return [
            'contextWindow' => $window->tokens,
            'contextWindowSource' => $window->source->value,
            'contextWindowCouldNotAsk' => $window->couldNotAsk(),
            'contextWindowDeclared' => $window->declared,
            'contextWindowMeasured' => $window->measured,
            'outputTokens' => $output['tokens'],
            'outputTokensSource' => $output['source'],
            'memoryLimit' => $leg->memory,
            ...($leg->session === '' ? [] : ['session' => $leg->session]),
        ];
    }

    /**
     * What the session is left waiting on: a question, or an obligation a natural answer walked past.
     *
     * The gate protects other tool calls from an unmet `--first`; this protects the result. The missing action is reported
     * instead of presenting the model's text as completed work — that text is still a recorded turn.
     *
     * @return array<string, mixed>
     */
    private function whatHoldsIt(Leg $leg, ?Session $session, ?RunTermination $ended): array
    {
        if ($session?->question !== null) {
            return $this->host->parked($leg->session, $session->question);
        }

        return $session === null || $session->runFirst === [] || $ended?->reason !== RunEnd::FinalAnswer ? [] : [
            'prerequisitePending' => $session->runFirst,
            'incomplete' => true,
            'answer' => 'The model stopped before running the required first tool: ' . implode(', ', $session->runFirst) . '.',
            'hint' => 'Continue the same session; the first-tool obligation remains in force.',
        ];
    }

    /**
     * The producer's typed stop, projected over the answer. Older gateways lack the context case; its wire value is stable.
     *
     * @return array<string, mixed>
     */
    private static function howItStopped(?RunTermination $ended): array
    {
        if ($ended === null) {
            return [];
        }

        return match ($ended->reason->value) {
            RunEnd::StepsExhausted->value => [
                'exhausted' => true,
                'answer' => 'The run ran out of steps before it finished.',
                'hint' => 'ask it to continue, or give it more steps with `--steps`',
            ],
            'context_budget_exhausted' => [
                'contextExhausted' => true,
                'answer' => 'The leg reached its context budget before another request.',
                'hint' => 'Continue the same session under a finite total request budget; the task remains unfinished.',
            ],
            RunEnd::ProgressStalled->value => [
                'stalled' => true,
                ...($ended->receipt === null ? [] : ['receipt' => $ended->receipt]),
                'answer' => 'The leg ended without semantic progress: the house put the '
                    . 'forced choice in front of the model and it took none of the options.',
                'hint' => 'read the receipt, then re-run with a narrower brief — or take the blocked decision yourself',
            ],
            default => [],
        };
    }

    /**
     * Who can lift what stopped the leg: a person at the panel, nobody, or the house itself.
     *
     * A LEG THE HOUSE ENDED AT THE FRONTIER SAYS WHO IT WAITS FOR (greenhouse decisions/0543, evidence/1113). A PERSON'S
     * SESSION HAS NO FRONTIER, and its surface is told so as data (decisions/0609, I2). And A DECLARED FRAMEWORK GAP BECOMES
     * A DEBT SIGNAL (decisions/0185) — a bounded digest, never the raw prose — unless the panel can grant it: that debt is
     * not the house's.
     *
     * @return array<string, mixed>
     */
    private function whoCanLiftIt(Leg $leg, ?RunTermination $ended, string $answer): array
    {
        $said = [];
        $debt = $ended?->reason === RunEnd::HouseDebt;
        $awaiting = \in_array($ended?->reason, [RunEnd::HouseDebt, RunEnd::ProgressStalled, RunEnd::ToolRefused], true)
            ? $this->refusals->grantable($leg->session) : [];
        if ($awaiting !== []) {
            $scopes = implode('», «', $awaiting);
            $said = [
                'awaiting_grant' => $awaiting,
                'answer' => $debt ? $answer : sprintf('The leg is waiting for a person to grant «%s».', $scopes),
                'hint' => sprintf('the leg is waiting for a grant: whoever enrolled this seat can grant «%s» in the panel (Agent → Decisions); then continue', $scopes),
            ];
        }
        $unseated = $this->refusals->toAPersonInThisTurn($leg->session);
        if ($unseated !== []) {
            $said['no_frontier'] = ['opened_by' => 'person', 'works' => 'seat_a_resident_and_grant', 'refused' => $unseated];
        }
        if ($awaiting === [] && $debt) {
            $declaration = trim(substr(trim($leg->answer), \strlen(AgentOrchestrator::HOUSE_DEBT_MARKER)));
            (new DebtSignal($this->host->events(), $leg->session))->emit(DebtSignal::FRAMEWORK_GAP, [
                'summary' => trim(strtok($declaration, "\n") ?: ''),
            ]);
            $said['houseDebt'] = true;
        }

        return $said;
    }

    /**
     * The verdict on whether the work closed, for a leg that ended naturally with nothing pending.
     *
     * The cause only makes the observation eligible; recorded work decides it. An exhausted epilogue is eligible too
     * (greenhouse decisions/0489): the house opened it BECAUSE it verified closure.
     *
     * @return array{closure?: array<string, mixed>}
     */
    private function closed(SessionStore $store, Session $session, ?RunTermination $ended): array
    {
        if ($session->question !== null || $session->runFirst !== [] || !\in_array($ended?->reason, [RunEnd::FinalAnswer, RunEnd::EpilogueExhausted], true)) {
            return [];
        }
        // Both the closure verdict and the delivery's supply these fields beside their own evidence.
        /** @var array{verified: bool, reasons: list<string>, scope?: string, ...} $closure */
        $closure = $this->closure->atTheEnd($store, $session);
        $events = $this->host->events();
        if ($events !== null) {
            ClosureVerdict::record($events, $session->id, $closure);
        }

        return ['closure' => $closure];
    }
}
