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
use Milpa\Agent\Principal;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\LaunchGrants;
use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\RunLease;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\AppRuntime\Config\SecretArguments;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Console\McpProjector;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;

/**
 * The session a leg runs in: started or resumed, its window composed, its declarations and consent seeded, and the turn
 * it is about to run written down.
 *
 * Without a session store there is nothing here to do, and the leg is one question with one answer.
 */
final readonly class LegOpening
{
    /** The event that says which window a leg obeyed. */
    public const WINDOW_COMPOSED = 'session.window_composed';

    /** Hold the seams of the leg, the app, and the memo that keeps its lease. */
    public function __construct(private AgentHost $host, private HouseAccess $house, private TurnMemo $memo)
    {
    }

    /**
     * Open the session, or say why it cannot go on.
     *
     * @return array<string, mixed>|null the refusal, or null when the leg goes on
     */
    public function open(Leg $leg): ?array
    {
        if (($store = $leg->store) === null) {
            return null;
        }
        // EXPIRE BEFORE LOOKING. An overdue question leaves a session unable to run for ever, and nobody declares it. Here
        // and not in a nightly sweep: this is the moment it matters, when someone comes back to the session (Q-P19-B).
        $store->expireIfDue($leg->session, new \DateTimeImmutable());

        $session = $store->load($leg->session);
        $refused = $session === null ? $this->start($leg, $store) : $this->resume($leg, $store, $session);
        if ($refused !== null) {
            return $refused;
        }
        $leg->declared->record($this->host, $leg->caller);
        $refused = $this->seedTheGrants($leg, $store);
        if ($refused !== null) {
            return $refused;
        }

        // THE PROCESS SAYS IT IS RUNNING THIS SESSION before the turn it runs is recorded, so no reader ever sees the turn
        // without the lease beside it (greenhouse decisions/0513 §3).
        $kernel = $this->house->kernel();
        $this->memo->lease ??= $kernel === null ? null : RunLease::take($kernel->root(), $leg->session);
        $store->recordTurn($leg->session, 'user', $leg->prompt);
        $this->recordTheWindow($leg->session);
        // AN AUTO LEG TAKES ITS STEPS FROM THE WINDOW (greenhouse decisions/0538 §1) — read once the mode of THIS call has
        // landed, so `--mode=auto` on a `continue` derives like a session born in auto. A typed `--steps` still wins.
        $leg->steps = LegWindow::steps($leg->input['steps'] ?? null, $store->load($leg->session)?->mode, $leg->window);

        return null;
    }

    /**
     * Continuing a session that does not exist is starting it, with the first prompt as its goal.
     *
     * `ask` when nobody says a mode: a session that opens asking permission shows what it will do before doing it. WHO
     * STARTED IT rides the opening event, read from its invocation (greenhouse evidence/0561).
     */
    private function start(Leg $leg, SessionStore $store): null
    {
        $store->start($leg->session, $leg->prompt, self::modeAsked($leg) ?? AutonomyMode::Ask, by: ObservedExecutor::fromContext($leg->caller)->principal);
        $leg->declaredWindow = $store->load($leg->session)?->classifiedWindow($leg->window?->inheritedContext());

        return null;
    }

    /**
     * Take the session up where it stands, with its window composed for this leg.
     *
     * The stream keeps everything; what is shortened is what the model is sent. COMPACTED BEFORE ASKING, not after
     * (P16.2): after would be learning that the window did not fit once the provider had already refused it.
     *
     * @return array<string, mixed>|null
     */
    private function resume(Leg $leg, SessionStore $store, Session $session): ?array
    {
        $held = $this->whatHolds($leg->session, $session);
        if ($held !== null) {
            return $held;
        }
        // A mode changes only when somebody typed it: inheriting each call's default would put back in `ask` a session that
        // someone moved to `auto` on purpose.
        $mode = self::modeAsked($leg);
        if ($mode !== null && $mode !== $session->mode) {
            $store->setMode($leg->session, $mode);
        }

        $inherited = $leg->window?->inheritedContext();
        $leg->history = $session->window($inherited);
        $leg->compacted = $this->compact($store, $session);
        if ($leg->compacted) {
            // Read again: sending the old window would do the work of compacting without collecting the benefit.
            $session = $store->load($leg->session);
        }
        $leg->history = $session?->window($inherited) ?? $leg->history;
        $leg->declaredWindow = $session?->classifiedWindow($inherited);

        return null;
    }

    /**
     * Compact the session if it is time to, with no secret in the summary that is kept.
     *
     * The summary is written from the log, whose questions keep the value a person was asked about, and the compactor
     * appends what it wrote: so it writes on a copy of the stream, and what this session keeps is that text redacted. A
     * house that cannot read its secrets does not compact — it throws before anything is written.
     */
    private function compact(SessionStore $store, Session $session): bool
    {
        $compactor = $this->host->compactor();
        if (!$compactor->shouldCompact($session)) {
            return false;
        }
        $stream = $store->stream($session->id);
        $secrets = SecretRedaction::values($this->host->redactRoot(), SecretArguments::proposedIn($stream));
        $copy = new InMemoryEventStore();
        array_walk($stream, $copy->append(...));
        $draft = new SessionStore($copy);
        $summary = $compactor->compactIfNeeded($draft, $session);
        if ($summary === null) {
            return false;
        }
        $compacted = array_reverse($draft->stream($session->id))[0];
        $store->compact($session->id, str_replace($secrets, SecretRedaction::REDACTED, $summary), (int) $compacted->payload['through']);

        return true;
    }

    /**
     * What keeps this session from running, said with how to go on — or null.
     *
     * A SEQUENCE PAUSED HERE HOLDS THE SESSION, and that is not an ending (greenhouse decisions/0550). A session with an
     * open question or already ended is never continued by accident: that would be answering for the person who did not.
     *
     * @return array<string, mixed>|null
     */
    private function whatHolds(string $id, Session $session): ?array
    {
        if ($session->question === null && $session->endedBecause === null && $session->pausedSequence !== null) {
            $sequence = $session->pausedSequence;

            return [
                'ok' => false,
                'error' => "session «{$id}» is held by the sequence «{$sequence->sequenceId}», paused at step "
                    . ($sequence->nextIndex + 1) . ' of ' . \count($sequence->steps)
                    . ': it resumes before the agent continues',
                'hint' => RecipeOperations::resumeLine($this->house->kernel()?->root() ?? (getcwd() ?: '.'), $id, $sequence->sequenceId),
            ];
        }
        if ($session->isRunnable()) {
            return null;
        }

        return $session->question !== null
            ? ['ok' => false, 'error' => "session «{$id}» is waiting for an answer: {$session->question->question}", 'hint' => 'answer it and run this again']
            : ['ok' => false, 'error' => "session «{$id}» already ended: {$session->endedBecause}", 'hint' => 'use another --session to start a new one'];
    }

    /**
     * SEED THE LAUNCH GRANTS, before the gate reads the session: consent seeded after it would exist in the stream and
     * govern nothing until the next turn. Judged against the live catalogue and refused whole, never narrowed in silence.
     *
     * @return array<string, mixed>|null
     */
    private function seedTheGrants(Leg $leg, SessionStore $store): ?array
    {
        if ($leg->grants === []) {
            return null;
        }
        if (($kernel = $this->house->kernel()) === null) {
            return ['ok' => false, 'error' => 'a grant needs the app catalogue to be judged against, and this app exposes none'];
        }
        // WHO CONFERS IT: whoever called the turn, and the terminal only when a terminal called (greenhouse evidence/0561).
        $by = ObservedExecutor::fromContext($leg->caller)->principal ?? Principal::fromTerminal(getenv('USER') ?: null, gethostname() ?: null);
        $seeded = (new LaunchGrants())->seed($store, $leg->session, $leg->grants, Operations::all($kernel, $kernel->root()), $by);

        return !isset($seeded['error']) ? null : [
            'ok' => false,
            'error' => $seeded['error'],
            ...(isset($seeded['signatureClass']) ? ['hint' => self::withoutTheGrant($seeded['signatureClass'], $leg->session)] : []),
        ];
    }

    /**
     * What to do when a launch grant names an act only a person's yes can admit (greenhouse decisions/0550).
     *
     * The grant stays refused — nobody pre-approves founding the house before the call exists (decisions/0177) — and the
     * way through is said: the session asks once, when the agent reaches the call.
     */
    private static function withoutTheGrant(string $operation, string $session): string
    {
        $tool = McpProjector::toolName($operation);

        return "run it without `{$operation}` in --grant: when the agent reaches «{$tool}» this session asks once, and a signed yes admits that call — "
            . Capabilities::cli() . 'agent:answer --session=' . $session . ' --answer=yes --sign';
    }

    /**
     * Record the context window this leg obeys — the same composition its result reports (greenhouse decisions/0233, 0236)
     * — so a surface divides by the window the run used, never by a number of its own (decisions/0513 §5).
     */
    private function recordTheWindow(string $session): void
    {
        if (($events = $this->host->events()) === null) {
            return;
        }
        $window = AgentEndpoint::contextWindow($this->house->config());
        $events->append(new Event(
            streamId: SessionStore::PREFIX . $session,
            type: self::WINDOW_COMPOSED,
            payload: [
                'tokens' => $window->tokens,
                'source' => $window->source->value,
                'declared' => $window->declared,
                'measured' => $window->measured,
            ],
            seq: $events->nextSeq(),
        ));
    }

    private static function modeAsked(Leg $leg): ?AutonomyMode
    {
        return AutonomyMode::tryFrom(\is_string($leg->input['mode'] ?? null) ? $leg->input['mode'] : '');
    }
}
