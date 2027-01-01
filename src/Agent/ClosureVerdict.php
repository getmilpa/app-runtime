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

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\EffectObservation;
use Milpa\Agent\EvidenceKind;
use Milpa\Agent\Session;
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionFacts;
use Milpa\Agent\SessionStore;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;

/**
 * Whether the session's recorded work has current positive evidence, never inferred from answer prose.
 * The scope is recorded_work; this does not certify completeness against an undeclared goal contract.
 *
 * ── THE DEBT THIS PAYS, MEASURED (greenhouse evidence/0442) ─────────────────────────────────────
 *
 * A headless run ended with the answer «listo» while the scaffolded behavioral test was red and
 * todos were open: the agent declared done with state < verified, and nothing in the runtime named
 * the gap. The answer is the model's claim; the ledger is the system's. This verdict is the ledger
 * speaking beside the claim — it BLOCKS THE ASSERTION, not the write: the answer still returns,
 * but the envelope cannot present a completion the recorded facts do not back.
 *
 * ── DERIVED, NEVER RE-MEASURED ──────────────────────────────────────────────────────────────────
 *
 * Everything here reads facts already in the stream — unevidenced dones, open todos, the latest
 * producer-declared verification verdicts. No filesystem scan, no test run, no model call: the
 * verdict is deterministic for a given stream, so replaying the session reproduces it exactly.
 */
final class ClosureVerdict
{
    /**
     * The event type the verdict is appended under — outside {@see \Milpa\Agent\SessionEvent} on
     * purpose: the reducer ignores types it does not know (a stream may carry events from a newer
     * producer), so the projection is additive and an old reader keeps folding the session
     * untouched. Surfaces that want the verdict read it from the stream by this name.
     */
    public const EVENT = 'session.closure_derived';

    /**
     * Derive the closure verdict for a session's final answer from its recorded facts.
     *
     * Positive recorded evidence is required; an empty ledger is not verification. Every touched
     * artifact needs a current verification, every done needs evidence, and nothing stays open.
     * Read-only discovery does not create a verification obligation. The explicit scope covers
     * recorded work, not completeness against a human goal whose criteria were never declared.
     *
     * A session that never opened a todo kept no record of its own; given its stream, the HOUSE derives
     * the closure from its own receipts instead ({@see HouseObservedClosure}, greenhouse decisions/0487):
     * the house observed a subject the goal names served in the house after the last change landed
     * (decisions/0522: an observation of anything else never closes). A session with todos
     * keeps its own record — every todo done with accepted evidence — and when the house observed what
     * landed, its observation stands beside that record: what never landed stops binding, and the scope
     * says both (`recorded_work_and_house_observation`, greenhouse decisions/0509). A done todo whose test
     * reference's last run is red is not done, with or without the house.
     *
     * A call is a change to the house only when its operation's own declaration says it lasts (`$lasting`,
     * {@see LastingCalls}, decisions/0523): a green test run after the observation does not take it back.
     *
     * WORK IN THE DOMAIN closes on the receipts of what the house itself executed ({@see HouseExecutedWork}, greenhouse
     * decisions/0599): every act a person's admission covers, run in the house and changing its state, with nothing left
     * halfway. The scope says so — `house_execution`, or `recorded_work_and_house_execution` beside todos — and the work
     * carries `asked: "unjudged"`: the house saw what was done, not whether that was what was asked. It needs the
     * house's reading of what was admitted (`$admitted`); without it nothing is derived from work, as before.
     *
     * @param list<Event>|null                                     $stream   the session's stream, or `null` to judge the recorded work alone
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting  the house's reading of which calls last; null reads the recorded flag
     * @param (\Closure(string, ?string): ?bool)|null              $admitted whether a person's admission covers an operation for a principal; null
     *                                                                       when it is no verb of a built capability; no closure, no work is read
     *
     * WHAT THE HOUSE OWES (`houseOwes`, decided 2026-10-09): the capabilities it last saw throw and has not seen run
     * since ({@see HouseObservedClosure}), which hold the closure in every form above, and whether they are ALL that
     * holds it — then the house runs them again at the natural end of the leg ({@see CapabilityExercise::atTheEnd()}).
     *
     * WHAT WAS REHEARSED (`rehearsed`, decisions/0605 R2): the calls of its own verbs the house answered for the
     * session in a rehearsal ({@see OwnVerbRehearsal}) — how many, how many of a verb that changes state, and
     * `applied: false`: nothing of them is in the house. A refusal so answered does not hold the closure
     * ({@see HouseExecutedWork}); this line is what tells a builder that tried from one that did not. Absent when
     * nothing was rehearsed.
     *
     * WHAT A TRIAL VERIFIED COUNTS ONCE ITS BYTES LAND (decisions/0673): a class judged in a trial has a current
     * verification when that trial was promoted and the house still holds the very bytes the judge read
     * ({@see PromotedVerifications}). It settles what the class owed; it is not by itself the positive evidence a
     * session needs, and what no promotion carried verifies nothing.
     *
     * WHAT IS MISSING, BY OBJECTIVE (`objectives`, greenhouse evidence/1324): beside a verdict that does not close, when
     * each thing last changed, where that change is, what a judge said of it, and every reason it holds the closure by
     * ({@see ClosureSummary}). `$summarized` is false for whoever only asks whether it closed.
     *
     * @return array{verified: bool, reasons: list<string>, scope: string, objectives?: list<array<string, mixed>>, derivedFrom?: array<string, mixed>, houseOwes?: array{capabilities: list<array{subject: string, seq: int, threwAt: int, changedAt: ?int, tried: bool}>, holdsAlone: bool}, rehearsed?: array{calls: int, of_verbs_that_change_state: int, applied: false}}
     */
    public static function derive(Session $session, SessionFacts $facts, ?array $stream = null, ?\Closure $lasting = null, ?\Closure $admitted = null, bool $summarized = true): array
    {
        $summary = new ClosureSummary();
        $verified = array_column(array_filter($session->todos, static fn ($todo): bool => $session->isDoneVerified($todo->id)), 'id');
        $ask = $stream !== null ? StandingAsk::in($stream) : null;
        $hasEvidence = $planned = $ask?->hasPlan($verified) ?? ($verified !== []);
        $hasTodos = $ask?->hasTodos($session, $planned) ?? ($session->todos !== []);
        $reasons = array_map(static fn ($todo): string => $summary->lacks('todo', $todo->id, "todo {$todo->id} done without evidence"), $session->unverifiedDones());

        $open = \count($session->pendingTodos());
        if ($open > 0) {
            $reasons[] = $open === 1 ? '1 todo open' : "{$open} todos open";
        }

        if ($stream !== null && $verified !== []) {
            array_push($reasons, ...self::staleTodoEvidenceReasons($session, $facts, $stream, $verified, $lasting, $summary));
        }

        // A session that never opened a todo kept no record of its own; given its stream, the HOUSE derives the
        // closure from what landed in it and what it observed after (decisions/0487).
        //
        // A session WITH todos keeps its record, and the house speaks beside it only when it observed what landed
        // (greenhouse decisions/0509 §2): something landed, and the house saw it served after, fresh. Measured
        // (evidence/1036): a resident planned 8 todos, closed them all with accepted evidence, and the house saw
        // /blog served after its last promotion — and the verdict stayed open on eight artifacts written in trials
        // (and one refused call) that no call could ever verify. When the house did not observe what landed, a
        // session with todos is judged as it always was, and the house's reason is not added (§3).
        //
        // AND IT SPEAKS ONLY OF WHAT THE GOAL NAMES (greenhouse decisions/0522). An observation of a subject the
        // standing ask does not name is not an observation of the work: measured (evidence/1050), registering an
        // empty plugin made the house see `GET /` → 200, and that closed a session whose goal was `GET /blog`.
        //
        // AND WHEN THE GOAL WRITES A ROUTE, ONLY OF THAT ROUTE (greenhouse decisions/0555). Measured (evidence/1088):
        // «published posts» named `/posts`, and the house verified the session on it while `/blog` answered 404.
        $house = $ask !== null
            ? HouseObservedClosure::of($stream, $facts, static fn (string $subject): bool => $ask->namesSubject($subject), $lasting, $ask->explicitRoutes())
            : null;
        // A PAGE THE HOUSE SAW AND THAT DOES NOT LIST IS SAID IN EVERY FORM (greenhouse decisions/0576 §2). Measured
        // (evidence/1110): a session with todos whose house observation does not derive is judged by its record alone
        // (§3 of 0509, below), so closing the todos made the house's finding vanish and an empty page closed verified.
        $notListing = $house['unlisted'] ?? [];
        // AND SO IS WHAT THE HOUSE LAST SAW THROW AND HAS NOT LOOKED AT AGAIN (decided by Rod, 2026-10-09). A landing
        // takes back the receipt that said a capability threw; when the house's observation then does not stand, the
        // record below judged alone — and closed over it. It is the house's own debt, and it holds every form.
        $owed = $house['owed'] ?? [];
        $observation = self::resolveHouseObservation($house, $ask, $verified, $planned, $hasTodos, $reasons);

        $promoted = PromotedVerifications::of($stream);
        $artifacts = $promoted->beside(array_values(array_filter($facts->workState()['artifacts'] ?? [], 'is_array')));
        array_push($reasons, ...self::artifactObligationReasons($artifacts, $promoted, $house, $observation, $summary, $hasEvidence, $ask, $verified !== [], $stream));
        // What the HOUSE saw, apart from what the session's own record lacks: it is said first (below).
        $seen = self::houseSeenReasons($house, $observation, $ask, $hasTodos, $open, $notListing);
        array_push($reasons, ...$seen);
        // THE WORK THE HOUSE EXECUTED (greenhouse decisions/0599): its own receipts are evidence, and what they leave
        // halfway is said.
        $worked = $stream !== null && $admitted !== null ? HouseExecutedWork::of($stream, $admitted) : null;
        if ($worked !== null && !$worked['derived']) {
            array_push($reasons, ...$worked['reasons']);
        }
        $workedCurrent = $worked !== null && $worked['derived'] && self::workAccepted($worked['verbs'], $ask, $verified !== []);
        if (!$hasEvidence && $observation === null && !$workedCurrent) {
            $reasons[] = 'no positive verification evidence recorded';
        }

        // THE HOUSE DOES NOT CLOSE ON WHAT IT LAST SAW THROW. Whether anything ELSE holds the closure is said beside it:
        // only then is there nothing for the house to run — it looks again when its look is all that is missing.
        [$owes, $houseOwes] = self::houseOwesPayload($owed, $reasons === []);

        // WHAT THE HOUSE SAW IS THE FIRST THING SAID (greenhouse decisions/0605). A session that does not close is told
        // of every class it wrote that no call verified, and the house's own finding came after those lines. Measured
        // on houses a build run left (evidence/1171): of ten reasons, the one that names the operations that threw
        // was the ninth; and since the verdict says sixteen facts and counts the rest, with enough classes it was
        // counted and not said. What a session can act on comes before what no call of its can satisfy.
        $reasons = [...$owes, ...array_intersect($reasons, $seen), ...array_diff($reasons, $seen)];
        $objectives = $reasons === [] || !$summarized ? []
            : ['objectives' => $summary->objectives($session, $artifacts, $stream, $lasting, $worked['verbs'] ?? [], $owed, $reasons)];

        $form = self::verdictForm($session, $house, $observation, $workedCurrent ? $worked : null);

        // WHAT WAS REHEARSED AND NOT APPLIED IS SAID BESIDE THE VERDICT (greenhouse decisions/0605, R2 — decided by Rod
        // on 2026-10-09). A refusal the house answered in a rehearsal no longer holds the closure, so a builder that
        // tried its own verbs closes as one that tried nothing does — and whoever reads «verified» is told the
        // difference: so many calls were answered in a copy, and nothing of them is in the house.
        $rehearsed = \is_array($worked['rehearsed'] ?? null) ? ['rehearsed' => $worked['rehearsed']] : [];

        return ['verified' => $reasons === [], 'reasons' => $summary->bounded($reasons)] + $form + $houseOwes + $rehearsed + $objectives;
    }

    /**
     * What a surface watching the session is told when the house records its verdict, or null for any other fact.
     *
     * The stream keeps the whole fact; the surface gets what it paints — whether the house verified, why not,
     * and on what scope — the same three things a reloaded page reads from the stream (greenhouse
     * decisions/0563). Only a literal `true` is a verification.
     *
     * @return array{session: string, kind: 'closure', at: int, closure: array{verified: bool, reasons: list<string>, scope: string, rehearsed?: array<string, mixed>}}|null
     */
    public static function surface(Event $event, string $sessionId): ?array
    {
        if ($event->type !== self::EVENT) {
            return null;
        }
        $p = $event->payload;

        return [
            'session' => $sessionId,
            'kind' => 'closure',
            'at' => $event->seq,
            'closure' => [
                'verified' => ($p['verified'] ?? null) === true,
                'reasons' => array_values(array_filter(
                    \is_array($p['reasons'] ?? null) ? $p['reasons'] : [],
                    static fn (mixed $reason): bool => \is_string($reason) && $reason !== '',
                )),
                'scope' => \is_string($p['scope'] ?? null) ? $p['scope'] : '',
                // What was answered in a rehearsal and is not in the house, when anything was: a surface that paints
                // «verified» can say it of a builder that tried its own verbs.
            ] + (\is_array($p['rehearsed'] ?? null) ? ['rehearsed' => $p['rehearsed']] : []),
        ];
    }

    /**
     * Append the verdict to the session's own stream, so surfaces can project it.
     *
     * One append per leg that ends on the closure — a final answer, or an epilogue the house opened
     * on this verdict and the model exhausted (greenhouse decisions/0489); the caller's single
     * natural-end site is the only one that records. It goes through the raw store because {@see SessionStore} types its appends by its
     * own enum; the reducer skips what it does not know, so the session keeps folding unchanged
     * while any projection may read the verdict back by {@see self::EVENT}.
     *
     * @param array{verified: bool, reasons: list<string>, scope?: string} $closure
     */
    public static function record(EventStoreInterface $events, string $sessionId, array $closure): void
    {
        $events->append(new Event(
            streamId: SessionStore::PREFIX . $sessionId,
            type: self::EVENT,
            payload: $closure,
            seq: $events->nextSeq(),
        ));
    }

    /**
     * What the house saw, apart from what the session's own record lacks.
     *
     * @param array<string, mixed>|null                  $house
     * @param array{subject: string, seq: int, ...}|null $observation
     * @param list<string>                               $notListing
     *
     * @return list<string>
     */
    private static function houseSeenReasons(
        ?array $house,
        ?array $observation,
        ?StandingAsk $ask,
        bool $hasTodos,
        int $open,
        array $notListing,
    ): array {
        $requiresExplicitRoute = $ask !== null && $ask->explicitRoutes() !== [] && $open === 0;
        $seen = (!$hasTodos || $requiresExplicitRoute)
            && $house !== null
            && $observation === null
            && $house['lastChangeSeq'] !== null
            && $house['reason'] !== null
            ? ($notListing !== [] && $house['reason'] === implode('; ', $notListing)
                ? $notListing
                : array_values(array_unique([$house['reason'], ...$notListing])))
            : $notListing;
        if ($observation !== null && !$hasTodos && $ask !== null && $ask->hasMultipleObjectives()) {
            $seen[] = self::missingPlan($ask, $observation);
        }

        return $seen;
    }

    /** @param array{subject: string, seq: int, ...} $observation */
    private static function missingPlan(StandingAsk $ask, array $observation): string
    {
        $verb = isset($observation['capability']) ? 'declared' : 'served';

        return 'the standing ask lists ' . \count($ask->objectives()) . " objectives, and the house observed only «{$observation['subject']}» {$verb} (seq {$observation['seq']}) "
            . 'with no todos covering the remaining objectives — track open deliverables with todos or declare a delivery scope';
    }

    /**
     * A TODO IS NOT DONE AGAINST A RED JUDGE (greenhouse decisions/0509 §4). A done todo backed by a passed test
     * is only as done as the last run that declares that reference: a red run after the green one the claim
     * cited takes it back. A trial alone cannot attest to an artifact or a domain call (0587). Keep test failures
     * ahead of rehearsals regardless of the order the evidence arrived.
     *
     * @param list<Event>                                          $stream
     * @param list<string>                                         $verified
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting
     *
     * @return list<string>
     */
    private static function staleTodoEvidenceReasons(
        Session $session,
        SessionFacts $facts,
        array $stream,
        array $verified,
        ?\Closure $lasting,
        ClosureSummary $summary,
    ): array {
        $calls = LandedCalls::of($stream, $lasting);
        $reasons = [];
        $rehearsals = [];
        foreach ($session->evidence as $evidence) {
            if (!\in_array($evidence->todo, $verified, true)) {
                continue;
            }
            $ref = $evidence->reference;
            $claim = "todo {$evidence->todo} rests on «{$ref}»";
            if ($evidence->kind === EvidenceKind::TestPassed) {
                $last = LastTestRun::of($stream, $ref);
                if ($last !== null && !$last['green']) {
                    $reasons[] = $summary->lacks('todo', $evidence->todo, "{$claim}, whose last test run is red (seq {$last['seq']})");
                }
            }
            $trial = match ($evidence->kind) {
                EvidenceKind::OperationOk => $calls->answeredOk($ref) === null && $calls->executed($ref) === null
                    ? $calls->rehearsalOf($ref) : null,
                EvidenceKind::ArtifactCreated => $calls->madeOnlyInATrial($facts->workStateFor($ref)['workState']['attempts'] ?? []),
                default => null,
            };
            if ($trial !== null) {
                $did = $evidence->kind === EvidenceKind::OperationOk ? 'answered ok' : 'was made';
                $rehearsals[] = $summary->lacks('todo', $evidence->todo, "{$claim}, which {$did} only inside a trial nothing promoted (seq {$trial['seq']})");
            }
        }

        return [...$reasons, ...$rehearsals];
    }

    /**
     * A change of goal retires the prior positive evidence, never the house's outstanding debt.
     *
     * @param array<string, mixed>|null $house
     * @param list<string>              $verified
     * @param list<string>              $reasons
     *
     * @return array{subject: string, seq: int, content?: array<string, mixed>|string, surface?: array<string, mixed>, capability?: array{operations: int, exercised: string, calls?: int, answered?: int, refused?: int, behavior?: 'unjudged', why?: string}}|null
     */
    private static function resolveHouseObservation(
        ?array $house,
        ?StandingAsk $ask,
        array $verified,
        bool $planned,
        bool $hasTodos,
        array &$reasons,
    ): ?array {
        $observation = ($house['derived'] ?? false) ? $house['observation'] : null;
        if ($observation !== null && $ask !== null && !$ask->accepts($observation['seq'], $verified !== [])) {
            $observation = null;
            if (!$planned) {
                $reasons[] = 'the changed goal needs a fresh observation or evidence recorded for this goal';
            }
        }
        if ($hasTodos && ($house['lastChangeSeq'] ?? null) === null) {
            return null;
        }

        return $observation;
    }

    /**
     * @param list<array<string, mixed>> $artifacts
     * @param array<string, mixed>|null  $house
     * @param array<string, mixed>|null  $observation
     * @param list<Event>|null           $stream
     *
     * @return list<string>
     */
    private static function artifactObligationReasons(
        array $artifacts,
        PromotedVerifications $promoted,
        ?array $house,
        ?array $observation,
        ClosureSummary $summary,
        bool &$hasEvidence,
        ?StandingAsk $ask,
        bool $hasVerifiedTodos,
        ?array $stream,
    ): array {
        [$calls, $observations] = self::indexStreamEvents($stream);
        $reasons = [];
        foreach (array_filter($artifacts, static fn (array $entry): bool => ($entry['promoted']['state'] ?? null) !== 'current') as $key => $entry) {
            if ($promoted->discardedOnly($entry)) {
                continue;
            }
            $verification = $entry['verification'] ?? null;
            $artifact = \is_array($entry['artifact'] ?? null) && \is_string($entry['artifact']['value'] ?? null)
                ? $entry['artifact']['value']
                : '?';
            $current = ($entry['state'] ?? null) === 'verified';
            $verifiedSeq = \is_array($verification) && \is_int($verification['seq'] ?? null) ? $verification['seq'] : null;
            $hasEvidence = $hasEvidence
                || ($current && ($ask === null || ($verifiedSeq !== null && $ask->accepts($verifiedSeq, $hasVerifiedTodos))));
            if (\is_array($verification) && ($verification['verified'] ?? null) === false) {
                $judge = \is_string($verification['operation'] ?? null) ? $verification['operation'] : '?';
                $reasons[] = $summary->lacks('artifact', $key, "judge {$judge} recorded red for {$artifact}");
                continue;
            }
            $touched = array_filter($entry['attempts'] ?? [], static fn ($attempt): bool =>
                \is_array($attempt)
                && ($attempt['mutating'] ?? false) === true
                && ($attempt['awaitingConfirmation'] ?? null) !== true
                && !self::isFailedZeroEffectMake($attempt, $calls, $observations));
            // WHAT NEVER LANDED DOES NOT BIND THE HOUSE (greenhouse decisions/0494 §5). When the house derived its
            // closure, an artifact every mutating attempt of which was a rehearsal or a call that failed is a fact
            // about a copy: the house changed only through what landed, and it observed that served after. Measured
            // (evidence/1024): a blog written in trials and promoted kept five such obligations no call could meet.
            if ($house !== null && $observation !== null && $verification === null
                && array_intersect(array_column($entry['attempts'] ?? [], 'seq'), $house['landed']) === []) {
                continue;
            }
            if (!$current && ($touched !== [] || $verification !== null)) {
                $reasons[] = $summary->unverified($key, $artifact);
            }
        }

        return $reasons;
    }

    /**
     * Index recorded tool calls and effect observations by sequence number for constant-time lookup.
     *
     * @param list<Event>|null $stream
     *
     * @return array{0: array<int, Event>, 1: array<int, Event>}
     */
    private static function indexStreamEvents(?array $stream): array
    {
        $calls = [];
        $observations = [];
        foreach ($stream ?? [] as $event) {
            if ($event->type === SessionEvent::ToolCalled->value) {
                $calls[$event->seq] = $event;
            } elseif ($event->type === SessionEvent::EffectObserved->value) {
                $observations[$event->seq] = $event;
            }
        }

        return [$calls, $observations];
    }

    /**
     * Whether a recorded `make` attempt positively proves zero filesystem effect in the house or trial.
     *
     * Fails closed whenever the stream, linked effect observation, complete JSON payload, or explicit
     * file-action list cannot prove that zero files were written or left behind.
     *
     * @param array<string, mixed> $attempt
     * @param array<int, Event>    $calls
     * @param array<int, Event>    $observations
     */
    private static function isFailedZeroEffectMake(
        array $attempt,
        array $calls,
        array $observations,
    ): bool {
        if (($attempt['operation'] ?? null) !== 'make' || ($attempt['succeeded'] ?? true) !== false) {
            return false;
        }
        $seq = $attempt['seq'] ?? null;
        $call = \is_int($seq) ? ($calls[$seq] ?? null) : null;
        if ($call === null) {
            return false;
        }
        $obsSeq = $call->payload['effectObservationSeq'] ?? null;
        if ($obsSeq !== null) {
            $obs = \is_int($obsSeq) ? ($observations[$obsSeq] ?? null) : null;
            $measured = $obs !== null ? EffectObservation::fromArray($obs->payload['observation'] ?? null) : null;
            if ($measured === null || !$measured->known || $measured->artifacts !== []) {
                return false;
            }
        }
        $raw = $call->payload['result'] ?? null;
        $resultChars = $call->payload['resultChars'] ?? null;
        if (!\is_string($raw) || $raw === '' || ($resultChars !== null && (!\is_int($resultChars) || $resultChars > mb_strlen($raw)))) {
            return false;
        }
        $decoded = json_decode($raw, true);

        return \is_array($decoded) && !self::makePayloadWroteFiles($decoded);
    }

    /** @param array<mixed> $decoded */
    private static function makePayloadWroteFiles(array $decoded): bool
    {
        $output = $decoded['output'] ?? null;
        if ($output !== null && !\is_array($output)) {
            return true;
        }
        $scopes = $output !== null ? [$decoded, $output] : [$decoded];
        $hasFilesKey = false;
        foreach ($scopes as $scope) {
            if (($scope['incomplete'] ?? false) === true) {
                return true;
            }
            foreach (['changed', 'workspace_changed', 'artifacts'] as $key) {
                if (\array_key_exists($key, $scope) && (!\is_array($scope[$key]) || $scope[$key] !== [])) {
                    return true;
                }
            }
            if (!\array_key_exists('files', $scope)) {
                continue;
            }
            $hasFilesKey = true;
            if (!\is_array($scope['files'])) {
                return true;
            }
            foreach ($scope['files'] as $file) {
                $action = \is_array($file) ? ($file['action'] ?? null) : null;
                if (!\is_string($action) || !\in_array($action, ['unwritten', 'rolled-back', 'would-create'], true)) {
                    return true;
                }
            }
        }

        return !$hasFilesKey;
    }

    /**
     * Whether executed house work ran after the current goal or post-closure turn boundary.
     *
     * @param array<string, array{seq: int, ok: bool, admission: string, ran: ?int, missing: list<string>}> $verbs
     */
    private static function workAccepted(array $verbs, ?StandingAsk $ask, bool $hasVerifiedTodos): bool
    {
        if ($ask === null) {
            return true;
        }
        $ran = array_filter(array_column($verbs, 'ran'), 'is_int');

        return $ran !== [] && $ask->accepts(max($ran), $hasVerifiedTodos);
    }

    /**
     * @param list<array{subject: string, seq: int, threwAt: int, changedAt: ?int, tried: bool, why: string}> $owed
     *
     * @return array{list<string>, array{houseOwes?: array{capabilities: list<array{subject: string, seq: int, threwAt: int, changedAt: ?int, tried: bool}>, holdsAlone: bool}}}
     */
    private static function houseOwesPayload(array $owed, bool $holdsAlone): array
    {
        $owes = array_column($owed, 'why');
        $capabilities = [];
        foreach ($owed as $one) {
            unset($one['why']);
            $capabilities[] = $one;
        }
        $houseOwes = $owed === [] ? [] : ['houseOwes' => [
            'capabilities' => $capabilities,
            'holdsAlone' => $holdsAlone,
        ]];

        return [$owes, $houseOwes];
    }

    /**
     * @param array<string, mixed>|null $house
     * @param array<string, mixed>|null $observation
     * @param array<string, mixed>|null $worked
     *
     * @return array{scope: string, derivedFrom?: array<string, mixed>}
     */
    private static function verdictForm(Session $session, ?array $house, ?array $observation, ?array $worked): array
    {
        $work = $worked !== null && $worked['derived'] ? ['work' => $worked['work']] : [];

        return match (true) {
            $house !== null && $observation !== null => [
                'scope' => $session->todos === [] ? 'house_observation' : 'recorded_work_and_house_observation',
                'derivedFrom' => ['observation' => $observation, 'lastChangeSeq' => $house['lastChangeSeq']] + $work,
            ],
            $work !== [] => ['scope' => $session->todos === [] ? 'house_execution' : 'recorded_work_and_house_execution', 'derivedFrom' => $work],
            default => ['scope' => 'recorded_work'],
        };
    }
}
