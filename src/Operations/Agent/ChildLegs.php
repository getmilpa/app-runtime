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
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\SessionOptionTable;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\EventStore\Event;
use Milpa\Runtime\Kernel;

/**
 * Delegation (Q-P19-P): the child is a session with a parent, running on the SAME rails — orchestrator, gate, store.
 *
 * Delegation is not a tunnel: the child's gate comes from the one builder, its catalogue has no `agent_spawn` — depth 1
 * by construction — and its steps come from the tree's budget.
 */
final readonly class ChildLegs
{
    /** Hold what a child is built from. */
    public function __construct(
        private AgentHost $host,
        private LegSettings $settings,
        private SeatWiring $seat,
        private SeatConfinement $confinement,
        private SessionNotebooks $notebooks,
        private ToolTable $table,
        private RoleShelf $roles,
        private SkillShelf $skills,
    ) {
    }

    /**
     * The delegation of one session: the operations its agent delegates, resumes and talks with.
     *
     * @param int $steps the parent's step ceiling, which is also the child's unless the tree has less left
     */
    public function spawner(SessionStore $store, Kernel $kernel, string $parent, ModelCredential $credential, int $steps): SubAgentSpawner
    {
        $budget = $this->settings->treeBudget($steps);

        return new SubAgentSpawner(
            $store,
            $parent,
            fn (string $brief, string $child, array $history, array $first = [], array $window = []): array => $this->run(
                new ChildErrand($brief, $child, $history, $first, $window),
                $store,
                $kernel,
                $credential,
                $budget?->techoParaElSiguiente($steps) ?? $steps,
            ),
            $budget,
            // THE CHILD IS BORN KNOWING (greenhouse decisions/0007): the unearned transition's teaching, derived when it is
            // spawned from the same judge as the refusal, and prepended where its goal is composed.
            prologue: fn (): ?string => $this->settings->foundationArrow()?->teaching(),
            roles: $this->roles->registry(),
            skills: $this->skills->forSpawn(),
            // The child's own prompt says which packages are installed but not wired; offered the tool that wires them, it
            // called it and stopped to ask a person nobody was going to bring to its session.
            parentActs: SubAgentSpawner::PARENT_ACTS,
            root: $kernel->root(),
        );
    }

    /**
     * Run one child turn, and say how it ended beside what it said: the spawner keeps a runtime outcome out of the
     * assistant channel exactly as the parent does.
     *
     * @return array{answer: string, steps: int, termination?: string|null}
     */
    private function run(ChildErrand $errand, SessionStore $store, Kernel $kernel, ModelCredential $credential, int $steps): array
    {
        $child = $store->load($errand->session);
        if ($child === null) {
            return ['answer' => 'the child session could not be opened', 'steps' => 0, 'termination' => RunEnd::Blocked->value];
        }
        $gate = $this->seat->gate($store, $kernel, $child, $errand->brief, $errand->first);
        $registry = $this->seat->tools(
            [
                ...$this->notebooks->of($store, $errand->session, $this->table->lastingCalls())->operations(),
                self::channel($store, $errand->session)->messageOperation(),
            ],
            ownRegistry: true,
        );
        if ($registry === null) {
            return ['answer' => 'this app exposed no operation as a tool', 'steps' => 0, 'termination' => RunEnd::Blocked->value];
        }

        // Seat the house's call policy and confine the child registry through the same seam as a parent leg
        // so trial-eligible mutations never bypass confinement onto the live house.
        $tools = $this->confinement->seat($registry, $store, $errand->session, $kernel);

        // The intake observer is created inside the nested run, so the child's session, window and voice follow it and then
        // return to the parent: left behind, they would append the child's intake to the wrong stream.
        $taken = 0;
        $parent = $this->host->scope();
        try {
            $this->host->enter($parent->speakingFor($errand->session, $errand->declaredWindow, $store->load($errand->session)));
            $answer = $this->host->ask(new TurnRequest(
                $errand->brief,
                $steps,
                $tools->registry,
                $credential,
                static function () use (&$taken): void {
                    ++$taken;
                },
                $errand->history,
                $gate,
                // The child's own table is what makes the `deny` of a spawn enforceable instead of one more sentence.
                new SessionOptionTable($store, $errand->session),
                $gate,
                $this->host->planBoard($errand->session, $store),
            ));
        } finally {
            ($tools->giveBack)();
            $this->host->enter($this->host->scope()->speakingFor($parent->intakeSession, $parent->declaredWindow, $parent->promptSession));
            $this->recordHowItEnded($errand->session);
        }

        return ['answer' => $answer, 'steps' => $taken, 'termination' => $this->host->termination()?->reason->value];
    }

    /**
     * THE CHILD GETS THE CHANNEL AND NOTHING ELSE of delegation: without it a scout that found the answer on step two had
     * to run to the end for anyone to hear. Who may talk to whom is decided by the operation, reading filiation.
     */
    private static function channel(SessionStore $store, string $child): SubAgentSpawner
    {
        return new SubAgentSpawner(
            $store,
            $child,
            static fn (): array => throw new \LogicException('a sub-agent does not delegate: depth 1 by construction'),
        );
    }

    /** THE CHILD'S OWN TERMINATION FACT, for every attempt that reached the model: a child never passes through a leg's end. */
    private function recordHowItEnded(string $child): void
    {
        $events = $this->host->events();
        $events?->append(new Event(
            streamId: SessionStore::PREFIX . $child,
            type: 'session.run_terminated',
            payload: $this->host->observedTermination(),
            seq: $events->nextSeq(),
        ));
    }
}
