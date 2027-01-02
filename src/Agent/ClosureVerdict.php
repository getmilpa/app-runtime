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

use Milpa\Agent\EvidenceKind;
use Milpa\Agent\Session;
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
     * @param list<Event>|null                                     $stream     the session's stream, or `null` to judge the recorded work alone
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting    the house's reading of which calls last; null reads the recorded flag
     * @param (\Closure(string, ?string): ?bool)|null              $admitted   whether a person's admission covers an operation for a principal; null
     *                                                                         when it is no verb of a built capability; no closure, no work is read
     * @param bool                                                 $summarized whether to attach the per-objective summary beside an unverified verdict
     * @param bool                                                 $workCloses whether successful admitted house work may positively close the session;
     *                                                                         false between steps so multi-act work waits for natural end while failed/refused
     *                                                                         house work reasons still hold closure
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
    public static function derive(Session $session, SessionFacts $facts, ?array $stream = null, ?\Closure $lasting = null, ?\Closure $admitted = null, bool $summarized = true, bool $workCloses = true): array
    {
        $summary = new ClosureSummary();
        $verified = array_column(array_filter($session->todos, static fn ($todo): bool => $session->isDoneVerified($todo->id)), 'id');
        $ask = $stream !== null ? StandingAsk::in($stream) : null;
        $plannedIds = $ask !== null ? $ask->planned($verified) : $verified;
        $hasEvidence = $planned = $plannedIds !== [];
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
        $observation = self::resolveHouseObservation($house, $ask, $verified, $planned, $hasTodos, $reasons);
        $promoted = PromotedVerifications::of($stream);
        $artifacts = $promoted->beside(array_values(array_filter($facts->workState()['artifacts'] ?? [], 'is_array')));
        array_push(
            $reasons,
            ...self::artifactObligationReasons($artifacts, $promoted, $house, $observation, $summary, $hasEvidence, $ask, $verified !== [], $stream),
            ...($seen = self::houseSeenReasons($session, $house, $observation, $ask, $hasTodos, $open, $plannedIds, $house['unlisted'] ?? [], $stream)),
        );
        // THE WORK THE HOUSE EXECUTED (greenhouse decisions/0599): its own receipts are evidence, and what they leave
        // halfway is said.
        $worked = $stream !== null && $admitted !== null ? HouseExecutedWork::of($stream, $admitted) : null;
        if ($worked !== null && !$worked['derived']) {
            array_push($reasons, ...$worked['reasons']);
        }
        $workedCurrent = $workCloses && $worked !== null && $worked['derived'] && self::workAccepted($worked['verbs'], $ask, $verified !== []);
        if (!$hasEvidence && $observation === null && !$workedCurrent) {
            $reasons[] = 'no positive verification evidence recorded';
        }
        // THE HOUSE DOES NOT CLOSE ON WHAT IT LAST SAW THROW; what it saw is said first (decisions/0605).
        $owed = $house['owed'] ?? [];
        [$owes, $houseOwes] = self::houseOwesPayload($owed, $reasons === []);
        $reasons = [...$owes, ...array_intersect($reasons, $seen), ...array_diff($reasons, $seen)];
        $objectives = $reasons === [] || !$summarized ? []
            : ['objectives' => $summary->objectives($session, $artifacts, $stream, $lasting, $worked['verbs'] ?? [], $owed, $reasons)];

        return ['verified' => $reasons === [], 'reasons' => $summary->bounded($reasons)]
            + self::verdictForm($session, $house, $observation, $workedCurrent ? $worked : null)
            + $houseOwes
            + (\is_array($worked['rehearsed'] ?? null) ? ['rehearsed' => $worked['rehearsed']] : [])
            + $objectives;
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
     * @param list<string>                               $plannedIds
     * @param list<string>                               $notListing
     * @param list<Event>|null                           $stream
     *
     * @return list<string>
     */
    private static function houseSeenReasons(
        Session $session,
        ?array $house,
        ?array $observation,
        ?StandingAsk $ask,
        bool $hasTodos,
        int $open,
        array $plannedIds,
        array $notListing,
        ?array $stream,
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
        $planGap = self::multiObjectivePlanGap($session, $ask, $observation, $hasTodos, $open, $plannedIds, $stream);
        if ($planGap !== null) {
            $seen[] = $planGap;
        }
        if ($stream !== null && $house !== null) {
            $staleTest = StaleHouseTestRun::reason($stream, $house['lastChangeSeq'], $house['landed']);
            if ($staleTest !== null) {
                $seen[] = $staleTest;
            }
        }

        return $seen;
    }

    /**
     * Holds closure when a multi-objective ask has no todo plan (with a single house observation)
     * or only 1 closed todo backed solely by one narrow plugin test or route/screen.
     *
     * @param array{subject: string, seq: int, ...}|null $observation
     * @param list<string>                               $plannedIds
     * @param list<Event>|null                           $stream
     */
    private static function multiObjectivePlanGap(
        Session $session,
        ?StandingAsk $ask,
        ?array $observation,
        bool $hasTodos,
        int $open,
        array $plannedIds,
        ?array $stream,
    ): ?string {
        if ($ask === null || !$ask->hasMultipleObjectives()) {
            return null;
        }
        $objectives = \count($ask->objectives());
        if (!$hasTodos) {
            return $observation === null ? null
                : "the standing ask lists {$objectives} objectives, and the house observed only «{$observation['subject']}» "
                    . (isset($observation['capability']) ? 'declared' : 'served') . " (seq {$observation['seq']}) "
                    . 'with no todos covering the remaining objectives — track open deliverables with todos or declare a delivery scope';
        }
        $evidence = $open === 0 && \count($plannedIds) === 1 ? $ask->evidenceFor($session, $plannedIds[0]) : [];
        $covered = $evidence === [] ? null : self::narrowCoverage($evidence, $observation, $stream);

        return $covered === null ? null
            : "the standing ask lists {$objectives} objectives, and only 1 todo ({$plannedIds[0]}) covering {$covered} "
                . 'was closed — track remaining deliverables with todos or declare a delivery scope';
    }

    /**
     * Returns a label when every receipt on a lone todo covers only one observed route/screen
     * or one narrow plugin test / route; otherwise null.
     *
     * @param non-empty-list<\Milpa\Agent\Evidence>      $evidence
     * @param array{subject: string, seq: int, ...}|null $observation
     * @param list<Event>|null                           $stream
     */
    private static function narrowCoverage(array $evidence, ?array $observation, ?array $stream): ?string
    {
        if ($observation !== null && !isset($observation['capability'])) {
            $subjectKey = strtolower(trim($observation['subject'], '/'));

            return array_filter($evidence, static fn ($e): bool => $e->kind !== EvidenceKind::ScreenServed || strtolower(trim($e->reference, '/')) !== $subjectKey) !== []
                ? null
                : 'the observed ' . (str_starts_with($observation['subject'], '/') ? 'route' : 'screen') . " «{$observation['subject']}» (seq {$observation['seq']})";
        }
        $key = $label = null;
        foreach ($evidence as $entry) {
            $ref = trim($entry->reference);
            $current = match ($entry->kind) {
                EvidenceKind::ScreenServed => $ref === '' ? null
                    : ['screen:' . strtolower(trim($ref, '/')), (str_starts_with($ref, '/') ? 'route' : 'screen') . " «{$ref}»"],
                EvidenceKind::TestPassed => self::narrowPluginTest($ref, $stream !== null ? LastTestRun::resolvedPath($stream, $ref) : null),
                default => null,
            };
            if ($current === null || ($key !== null && $key !== $current[0])) {
                return null;
            }
            [$key, $label] = $current;
        }

        return $label;
    }

    /**
     * Classifies whether a `test-passed` reference targets only a single `tests/Plugins/<Plugin>`
     * subtree, preferring the executor-resolved house-relative path from the stream when recorded
     * and falling back to lexical path canonicalization.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function narrowPluginTest(string $ref, ?string $resolvedPath = null): ?array
    {
        if ($resolvedPath !== null) {
            $plugin = $resolvedPath === '' ? null : self::pluginFromPath($resolvedPath, relativeOnly: true);

            return $plugin === null ? null : ['plugin:' . strtolower($plugin), "plugin «{$plugin}» ({$ref})"];
        }
        $target = self::extractTestTarget($ref);
        if ($target === null) {
            return null;
        }
        $plugin = self::pluginFromPath($target, relativeOnly: false);

        return $plugin === null ? null : ['plugin:' . strtolower($plugin), "plugin «{$plugin}» ({$ref})"];
    }

    /** Strips an optional PHPUnit CLI prefix while preserving spaces inside plain filesystem paths. */
    private static function extractTestTarget(string $ref): ?string
    {
        if (preg_match('~^(?:php\s+)?(?:\.?/?vendor/bin/)?phpunit(?:\s+(.*))?\z~', $ref, $cli) === 1) {
            $target = trim($cli[1] ?? '');
            if ($target === '') {
                return null;
            }
            if (\strlen($target) >= 2 && (($target[0] === '"' && str_ends_with($target, '"')) || ($target[0] === "'" && str_ends_with($target, "'")))) {
                $target = substr($target, 1, -1);
            } elseif (preg_match('/\s/', $target) === 1 || str_starts_with($target, '-')) {
                return null;
            }
        } else {
            $target = $ref;
        }

        return $target === '' || preg_match('/[\r\n\0]/', $target) === 1 ? null : $target;
    }

    /** Canonicalizes lexical path segments and returns the single plugin name under `tests/Plugins/<Plugin>`, or null. */
    private static function pluginFromPath(string $path, bool $relativeOnly): ?string
    {
        $normalized = str_replace('\\', '/', $path);
        $drive = preg_match('~^[A-Za-z]:/~', $normalized) === 1;
        $absolute = $drive || str_starts_with($normalized, '/');
        if ($drive) {
            $normalized = substr($normalized, 2);
        }
        $segments = [];
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments !== [] && end($segments) !== '..') {
                    array_pop($segments);
                } elseif (!$absolute) {
                    $segments[] = '..';
                }
                continue;
            }
            $segments[] = $segment;
        }
        if ($relativeOnly || (!$absolute && ($segments[0] ?? null) !== '..')) {
            return ($segments[0] ?? null) === 'tests' && ($segments[1] ?? null) === 'Plugins'
                && isset($segments[2]) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segments[2]) === 1
                ? $segments[2] : null;
        }
        if ($segments === [] || end($segments) === 'tests' || \array_slice($segments, -2) === ['tests', 'Plugins']) {
            return null;
        }
        for ($i = \count($segments) - 3; $i >= 0; --$i) {
            if ($segments[$i] === 'tests' && $segments[$i + 1] === 'Plugins'
                && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segments[$i + 2]) === 1) {
                return $segments[$i + 2];
            }
        }

        return null;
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
        $failedMake = FailedMakeZeroEffect::fromStream($stream);
        $landed = $house !== null && $observation !== null ? $house['landed'] : null;
        $pending = array_filter($artifacts, static fn (array $entry): bool => ($entry['promoted']['state'] ?? null) !== 'current' && !$promoted->discardedOnly($entry));

        return array_values(array_filter(array_map(
            static function (array $entry, int $key) use ($landed, $failedMake, $summary, &$hasEvidence, $ask, $hasVerifiedTodos): ?string {
                return self::artifactEntryReason($key, $entry, $landed, $failedMake, $summary, $hasEvidence, $ask, $hasVerifiedTodos);
            },
            $pending,
            array_keys($pending),
        ), 'is_string'));
    }

    /**
     * Evaluates one artifact's verification obligation, updating `$hasEvidence` when verified under the current ask.
     *
     * @param array<string, mixed> $entry
     * @param list<int>|null       $landed
     */
    private static function artifactEntryReason(int $key, array $entry, ?array $landed, FailedMakeZeroEffect $failedMake, ClosureSummary $summary, bool &$hasEvidence, ?StandingAsk $ask, bool $hasVerifiedTodos): ?string
    {
        $verification = \is_array($entry['verification'] ?? null) ? $entry['verification'] : null;
        $artifact = \is_array($entry['artifact'] ?? null) && \is_string($entry['artifact']['value'] ?? null) ? $entry['artifact']['value'] : '?';
        $current = ($entry['state'] ?? null) === 'verified';
        $verifiedSeq = \is_int($verification['seq'] ?? null) ? $verification['seq'] : null;
        $hasEvidence = $hasEvidence || ($current && ($ask === null || ($verifiedSeq !== null && $ask->accepts($verifiedSeq, $hasVerifiedTodos))));
        if ($verification !== null && ($verification['verified'] ?? null) === false) {
            return $summary->lacks('artifact', $key, 'judge ' . (\is_string($verification['operation'] ?? null) ? $verification['operation'] : '?') . " recorded red for {$artifact}");
        }
        $attempts = $entry['attempts'] ?? [];
        if ($landed !== null && $verification === null && array_intersect(array_column($attempts, 'seq'), $landed) === []) {
            return null;
        }

        return !$current && ($verification !== null || array_filter($attempts, static fn (mixed $a): bool => self::isUnprovenMutation($a, $failedMake)) !== [])
            ? $summary->unverified($key, $artifact)
            : null;
    }

    private static function isUnprovenMutation(mixed $attempt, FailedMakeZeroEffect $failedMake): bool
    {
        return \is_array($attempt)
            && ($attempt['mutating'] ?? false) === true
            && ($attempt['awaitingConfirmation'] ?? null) !== true
            && !$failedMake->provesZeroEffect($attempt);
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
        return [
            array_column($owed, 'why'),
            $owed === [] ? [] : ['houseOwes' => [
                'capabilities' => array_map(static function (array $one): array {
                    unset($one['why']);

                    return $one;
                }, $owed),
                'holdsAlone' => $holdsAlone,
            ]],
        ];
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
