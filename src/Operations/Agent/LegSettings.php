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
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Agent\SessionPlanBoard;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\TransitionGate;
use Milpa\AppRuntime\Agent\TreeBudget;

/**
 * The knobs an app declares under `agent.*`, each read into the thing it governs.
 *
 * Read again on every call: a host may bind its configuration late. An absent key is always the behaviour of the app
 * that never heard of it, and a value that cannot be read is never turned into an invented one.
 */
final readonly class LegSettings
{
    /** The step ceiling when nobody says one. */
    public const DEFAULT_STEPS = 12;

    /** Hold the way to the app's configuration. */
    public function __construct(private HouseAccess $house)
    {
    }

    /**
     * When this session's window is compacted, and to what size (`agent.compaction`).
     *
     * The thresholds depend on the model — an 8k window and a 200k one are not compacted alike — so they are the
     * app's. The defaults suit a medium model and leave room for the catalogue, the system prompt and the answer; a
     * token ceiling is there because counting turns alone let a window burst mid-shift (greenhouse evidence/0436).
     *
     * `keepLast` IS THE CONTRACT'S NAME and the only one read: `keepRecent` is the library's parameter, and reading it
     * here left the documented key doing nothing (evidence/0218, decisions/0038). The summary is written to the LEG'S
     * share of the window, not to the whole of it (decisions/0538 §2, evidence/0443); no declared context bounds
     * nothing.
     */
    public function compactor(): Compactor
    {
        $config = $this->house->config();
        $declared = $config?->get('agent.compaction');
        $declared = \is_array($declared) ? $declared : [];

        return new Compactor(
            maxTurns: \is_int($declared['maxTurns'] ?? null) ? $declared['maxTurns'] : 40,
            keepRecent: \is_int($declared['keepLast'] ?? null) ? $declared['keepLast'] : 12,
            maxTokens: \is_int($declared['maxTokens'] ?? null) ? $declared['maxTokens'] : 16000,
            windowBudget: LegWindow::of($config)?->inheritedContext(),
        );
    }

    /**
     * What the system re-arms a standing obligation with (`agent.renewalTool`): one tool, or nothing when an operator
     * disabled renewal with `false`. The two measurements behind the default are told in {@see StandingObligation}.
     *
     * @return list<string>
     */
    public function renewalTool(): array
    {
        $declared = $this->get('agent.renewalTool');
        if ($declared === false) {
            return [];
        }

        return [\is_string($declared) && trim($declared) !== '' ? trim($declared) : 'agent_show'];
    }

    /**
     * The first arrow, if this host declares it (`agent.transitions.foundation`, greenhouse evidence/0009): the tools
     * held closed until this app adjudicates `founded`.
     *
     * No default: WHICH tools founding precedes is a product decision. The gate adjudicates durable state on every
     * check — executing the rite opens nothing; producing the state it was meant to demonstrate does.
     */
    public function foundationArrow(): ?TransitionGate
    {
        $declared = $this->get('agent.transitions.foundation');
        if (!\is_array($declared)) {
            return null;
        }
        $held = array_values(array_filter($declared, static fn (mixed $t): bool => \is_string($t) && trim($t) !== ''));

        return $held === [] ? null : TransitionGate::untilFounded($held);
    }

    /**
     * Whether what the arrow holds is also left off the table (`agent.transitions.frontier`, greenhouse decisions/0006).
     *
     * MEASURED AND REFUTED AS A DEFAULT (evidence/0012): removing the held tools silenced the teaching their refusal
     * carries — 0/3 founded against the arrow's 2/3. So it only runs where a lab declares it.
     */
    public function hidesWhatTheArrowHolds(): bool
    {
        return $this->get('agent.transitions.frontier') === true;
    }

    /**
     * How long a person has to answer before the session is declared dead (`agent.permissionWindow`, an ISO interval).
     *
     * No default, on purpose: an invented number would kill the sessions of people who never chose it. An unreadable
     * one is ignored for the same reason — a typo in a config file kills nothing.
     */
    public function permissionWindow(): ?\DateInterval
    {
        $declared = $this->get('agent.permissionWindow');
        if (!\is_string($declared) || $declared === '') {
            return null;
        }

        try {
            return new \DateInterval($declared);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The steps a tree of sub-agents shares in this turn (`agent.treeBudget`), or null to run without a ceiling.
     *
     * The default is THREE TIMES the parent's ceiling, a proportion rather than a loose constant. A declared zero or
     * negative is «do not delegate», never «no ceiling»: reading it as unlimited would turn a typo into open spending.
     */
    public function treeBudget(int $steps): ?TreeBudget
    {
        $declared = $this->get('agent.treeBudget');
        if (\is_int($declared)) {
            return new TreeBudget(max(0, $declared));
        }

        return $declared === false ? null : new TreeBudget($steps * 3);
    }

    /**
     * Whether a call that already failed twice identically is refused (`agent.sterileLoopGuard`) — on by default.
     *
     * The churn-signal measurement closed its question: at its home tolerance it would have refused 81 of a sick run's
     * 89 calls and ZERO of the healthy runs'. It never cuts a call that worked, and changed arguments start over.
     * `false` or `0` turns it off; an integer sets the tolerance.
     */
    public function sterileLoopGuard(): ?SterileLoopGuard
    {
        $declared = $this->get('agent.sterileLoopGuard');
        if ($declared === false || $declared === 0) {
            return null;
        }

        return \is_int($declared) && $declared > 0 ? new SterileLoopGuard($declared) : new SterileLoopGuard();
    }

    /**
     * The session's plan, put back in front of the agent on every step (`agent.reprojectPlan`), or null.
     *
     * Off by default while its question (Q-P20-B) is open. Without a session there is nothing to reproject. The
     * interface is asked for first: against a gateway older than 0.8, loading the adapter would be a fatal.
     */
    public function planBoard(string $sessionId, ?SessionStore $store): ?PlanBoard
    {
        if ($sessionId === '' || $store === null || $this->get('agent.reprojectPlan') !== true || !interface_exists(PlanBoard::class)) {
            return null;
        }

        return new SessionPlanBoard($store, $sessionId);
    }

    /**
     * Whether the prompt asks the agent to write and move its plan (`agent.planInstruction`) — on by default.
     *
     * DO NOT ORDER WHAT YOU DID NOT HAND OVER: where `plan` and `todo` do not travel, the instruction is an impossible
     * order, and the measurement read the agent as disobedient (greenhouse evidence/0172).
     *
     * @param list<string> $tools the tool names that really travel in this run
     */
    public function tellsAboutThePlan(array $tools): bool
    {
        return $this->get('agent.planInstruction') !== false
            && \in_array('plan', $tools, true) && \in_array('todo', $tools, true);
    }

    /**
     * Whether a refused option also leaves the table (`agent.removeRefusedOptions`), independent of what an operator
     * withdrew. `record-only` is a LABORATORY value: it records the withdrawal and keeps offering the tool.
     */
    public function withdrawsRefusedOptions(): bool|string
    {
        $declared = $this->get('agent.removeRefusedOptions');

        return $declared === 'record-only' ? 'record-only' : $declared === true;
    }

    /**
     * The tools a second reader reviews (`agent.secondOpinion`). A list and not a flag: asking about every read would
     * double the requests to confirm the obvious.
     *
     * @return list<string>
     */
    public function secondOpinion(): array
    {
        $declared = $this->get('agent.secondOpinion');

        return \is_array($declared) ? array_values(array_filter($declared, \is_string(...))) : [];
    }

    /**
     * The tool that OBSERVES what each one changes (`agent.observableAlternatives`). The app declares it and the model
     * does not guess it: a refusal without one switches the agent off (Q-P19-D, 0 of 32 runs called a tool again).
     *
     * @return array<string, string>
     */
    public function observableAlternatives(): array
    {
        $declared = $this->get('agent.observableAlternatives');
        $clean = [];
        foreach (\is_array($declared) ? $declared : [] as $changes => $observes) {
            if (\is_string($changes) && \is_string($observes)) {
                $clean[$changes] = $observes;
            }
        }

        return $clean;
    }

    /** Whether the request is classified first, and a read is offered only what reads (`agent.conditionalCatalog`). */
    public function classifiesTheRequest(): bool
    {
        return $this->get('agent.conditionalCatalog') === true;
    }

    /** Whether tool schemas are served on demand instead of inlined (`agent.lazyTools`) — worth it for a small context. */
    public function lazyTools(): bool
    {
        return $this->get('agent.lazyTools') === true;
    }

    /** The derived architecture the prompt carries (`agent.architectureSummary`): `true`, `'pointer'`, `'state'` or nothing. */
    public function architectureSummary(): mixed
    {
        return $this->get('agent.architectureSummary');
    }

    /** What this app in particular wants its agent to know (`agent.instructions`), or an empty string. */
    public function instructions(): string
    {
        $declared = $this->get('agent.instructions');

        return \is_string($declared) ? trim($declared) : '';
    }

    private function get(string $key): mixed
    {
        return $this->house->config()?->get($key);
    }
}
