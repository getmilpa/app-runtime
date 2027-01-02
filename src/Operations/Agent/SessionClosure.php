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
use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\CandidateProjection;
use Milpa\AppRuntime\Agent\CapabilityExercise;
use Milpa\AppRuntime\Agent\ClosedSessionDoor;
use Milpa\AppRuntime\Agent\LegClosure;
use Milpa\AppRuntime\Agent\SiblingPriming;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Effect\Externality;
use Milpa\EventStore\Event;
use Milpa\Runtime\Kernel;

/**
 * Whether the work of a session is closed — read from its own stream, by the function every reader shares.
 */
final readonly class SessionClosure
{
    /** Hold the seams, the table that knows which calls last, and the memo of this invocation. */
    public function __construct(private AgentHost $host, private HouseAccess $house, private ToolTable $table, private TurnMemo $memo)
    {
    }

    /**
     * The house's answer to a leg that asks nothing new of a session it already verified — or null, and the leg runs as
     * always ({@see ClosedSessionDoor}, greenhouse decisions/0529).
     *
     * Three readings must agree: the leg carries a pure continuation, the last verdict the house RECORDED is verified
     * with nothing but quiet events after it, and {@see LegClosure} still says verified on the stream as it stands now.
     * Nothing is recorded but the fact that the door answered.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: true, answer: string, session: string, steps: 0, tools: 0, answeredWithoutModel: true, closureSeq: int, closure: array<string, mixed>}|null
     */
    public function answerWithoutTheModel(array $input): ?array
    {
        $sessionId = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $store = $sessionId !== '' ? $this->host->sessions() : null;
        $events = $this->host->events();
        if ($store === null || $events === null || !ClosedSessionDoor::legAsksNothing($input)) {
            return null;
        }
        $session = $store->load($sessionId);
        if ($session === null || !$session->isRunnable() || !ClosedSessionDoor::keepsTheMode($input, $session)) {
            return null;
        }
        $closureSeq = ClosedSessionDoor::standingVerdict($store->stream($sessionId));
        $closure = $closureSeq === null ? [] : $this->verdict($store, $session);
        if ($closureSeq === null || ($closure['verified'] ?? null) !== true) {
            return null;
        }
        ClosedSessionDoor::record($events, $sessionId, (string) $input['prompt'], $closureSeq);

        return [
            'ok' => true,
            'answer' => ClosedSessionDoor::answer($closureSeq, $closure),
            'session' => $sessionId,
            'steps' => 0,
            'tools' => 0,
            'answeredWithoutModel' => true,
            'closureSeq' => $closureSeq,
            'closure' => $closure,
        ];
    }

    /**
     * The verdict a leg RECORDS at its natural end — with the capability it is about to close on run first (greenhouse
     * decisions/0605, R1; {@see CapabilityExercise}). Only here: between steps the same verdict is read and nothing runs.
     *
     * @return array<string, mixed>
     */
    public function atTheEnd(SessionStore $store, Session $session): array
    {
        $events = $this->host->events();

        return $events === null ? $this->verdict($store, $session) : CapabilityExercise::atTheEnd(
            $events,
            $session->id,
            fn (): array => $this->verdict($store, $session),
            fn (string $capability, int $seq): ?array => $this->exercise($store, $session->id, $capability, $seq),
        );
    }

    /**
     * The verdict as it stands now, for whoever asks before closing: read, not recorded, and nothing is run for it.
     *
     * @return array<string, mixed>
     */
    public function standing(SessionStore $store, Session $session): array
    {
        return $this->verdict($store, $session);
    }

    /**
     * The verdict over the stream as it stands, with files read fresh ({@see LegClosure}, greenhouse decisions/0517).
     *
     * @return array<string, mixed>
     */
    private function verdict(SessionStore $store, Session $session): array
    {
        $observe = fn (array $contract): array => CandidateProjection::read($contract, $this->house->container, $this->host->sessionStore(...), evidence: true);

        return LegClosure::atTheEnd($session, $store->stream($session->id), $observe, $this->table->lastingCalls(), $this->admittedWork());
    }

    /**
     * The house running a capability as a promotion declared it — or null when this app has no house to run it in.
     *
     * THE OPERATIONS ARE READ FROM THE PROMOTION'S RECEIPT: the leg that built a capability booted before any of it
     * landed, and its own catalogue does not hold it. A house that runs no trial runs nothing and says so: a session's
     * code is never run unconfined to find out.
     *
     * @return array<string, mixed>|null
     */
    private function exercise(SessionStore $store, string $sessionId, string $capability, int $seq): ?array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return null;
        }
        $stream = $store->stream($sessionId);
        $operations = CapabilityExercise::declaredAt($stream, $capability, $seq);
        $mutating = CapabilityExercise::mutatingAt($stream, $capability, $seq);
        try {
            $router = $this->host->trialRouter($kernel);
        } catch (\Throwable) {
            $router = null;
        }
        if ($router === null) {
            return ['exercised' => 'unjudged', 'why' => 'this house runs no trial: they are switched off, or it cannot confine a process',
                'operations' => \count($operations), 'calls' => 0];
        }

        return CapabilityExercise::of(
            $kernel->root(),
            $capability,
            $operations,
            $router->runner(),
            HouseAccess::resource('exercise-run.php'),
            mutating: $mutating,
            // Lazy resolver: BuiltCapabilities::of($kernel) runs ONLY if confinement is available AND passes 1-2 hit refused_all.
            siblingMutating: static fn (): array => self::siblingMutating($kernel, $stream, $capability, $operations),
        );
    }

    /**
     * Gather trial-eligible mutating operations declared by OTHER promoted domain capabilities in the house or
     * earlier in `$stream`, excluding any verb that requires confirmation or declares non-none externality.
     *
     * @param list<Event>  $stream
     * @param list<string> $operations
     *
     * @return list<string>
     */
    private static function siblingMutating(Kernel $kernel, array $stream, string $capability, array $operations): array
    {
        $promotedBySubject = SiblingPriming::fromStreamBySubject($stream, $capability);
        $siblings = $promotedBySubject === [] ? [] : array_merge(...array_values($promotedBySubject));
        $disallowed = [];
        try {
            $built = BuiltCapabilities::of($kernel);
            foreach ($built->capabilities() as $other) {
                if ($other === $capability) {
                    continue;
                }
                $supersededByStream = \array_key_exists($other, $promotedBySubject);
                foreach ($built->verbsOf($other) as $verb) {
                    $op = $verb->operation;
                    if (!$op->mutating) {
                        continue;
                    }
                    if ($op->requiresConfirmation || $op->effectCeiling()->externality !== Externality::None) {
                        $disallowed[] = $op->name;
                        continue;
                    }
                    if (!$supersededByStream) {
                        $siblings[] = $op->name;
                    }
                }
            }
            foreach (Operations::all($kernel, $kernel->root()) as $op) {
                if ($op->requiresConfirmation || $op->effectCeiling()->externality !== Externality::None) {
                    $disallowed[] = $op->name;
                }
            }
        } catch (\Throwable) {
            // Best-effort discovery: a broken sibling provider must never block exercising the target capability.
        }
        $siblings = array_values(array_diff(array_unique($siblings), $operations, $disallowed));
        sort($siblings);

        return $siblings;
    }

    /**
     * WHAT A PERSON ADMITTED, for closing work (greenhouse decisions/0599): whether an admission covers an operation for a
     * principal, and null when the operation is no verb of a capability built here. The same judge the gate asks, read
     * once per invocation. Without a kernel nothing is derived from work.
     *
     * @return (\Closure(string, ?string): ?bool)|null
     */
    private function admittedWork(): ?\Closure
    {
        return $this->house->admittedWork($this->memo);
    }
}
