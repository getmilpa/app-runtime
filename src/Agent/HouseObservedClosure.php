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

use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionFacts;
use Milpa\EventStore\Event;

/**
 * The closure the HOUSE derives for a session that kept no record of its own (greenhouse decisions/0487).
 *
 * ── THE DEBT THIS PAYS, MEASURED (greenhouse evidence/1017) ─────────────────────────────────────
 *
 * 20–21 of 24 resident sessions never open a todo. They promote their rehearsal and the house observes
 * the screen served in the house — a receipt the house itself produced — and still the closure verdict
 * said «no positive verification evidence recorded», so the epilogue (0477) never opened for them. The
 * session was asked to keep a record the house already holds.
 *
 * ── WHAT COUNTS, READ ONLY FROM THE STREAM ──────────────────────────────────────────────────────
 *
 * - A CHANGE to the house: a succeeded mutating call that was not kept in a rehearsal — a promotion, or
 *   any write whose receipt does not declare a trial environment. Failed calls and calls still awaiting
 *   confirmation change nothing, and neither does a call that ran in a trial and was not applied
 *   (`ran_in_trial` without `applied`, greenhouse decisions/0494 §4): the rehearsal did not land.
 * - An OBSERVATION of the house: a succeeded call whose receipt declares the predicate `served` in the
 *   HOUSE environment — a screen observed ({@see \Milpa\AppRuntime\Web\ScreenOperations}), or a route
 *   the promotion that landed it observed through the house's own front controller (`observed`,
 *   {@see HouseRouteObserver}, decisions/0494). A trial's served receipt is the rehearsal speaking, not
 *   the house, and a result that ran in a trial observes nothing about the house.
 *
 * Closure is derived when the last observation comes at or after the last change, and it is still fresh:
 * for a screen, no later forget or failed re-declare ({@see SessionFacts::evidenceByPredicate()}); for a
 * route, no later observation of it that did not answer 200. And no route the house observed is left
 * answering a server error, nor a house that did not boot to be observed. Nothing is read from prose or
 * from the goal; nothing re-runs.
 *
 * ── WHAT IT DOES NOT PROVE ──────────────────────────────────────────────────────────────────────
 *
 * That the observed subject satisfies criteria never declared, or that every subject a change touched was
 * observed: a promotion names paths, not screens. The scope says so — `house_observation` — beside the verdict.
 *
 * ── ONLY WHAT THE GOAL NAMES CLOSES (greenhouse decisions/0522) ─────────────────────────────────
 *
 * Given the subjects the goal names ({@see StandingAsk::namesSubject()}), an observation of any OTHER subject is
 * not an observation of the work: it never closes, and the reason says what was seen instead. Measured
 * (evidence/1050): registering an empty plugin made the house observe `GET /` → 200, and that closed a session
 * whose goal was `GET /blog` — while `/blog` answered 404 and the resident itself said the goal was not met.
 * Every route the house answered still counts against it: a server error on an unnamed route is still an error.
 *
 * ── A TEST RUN IS NOT A CHANGE (greenhouse decisions/0523) ──────────────────────────────────────
 *
 * Given the house's catalogue ({@see LastingCalls}), a recorded mutating call counts as a change only when its
 * operation's own declaration says it lasts. Measured (evidence/1050): three green `test` calls after /blog was
 * observed served made the observation «stale», and the closure never came. The declaration only SUBTRACTS: a call
 * recorded as not mutating never becomes a change, and a tool the catalogue does not declare keeps its flag. And a
 * declaration is witnessed where the operation reports it: a call whose result names what it wrote into the house
 * (`house_writes`, milpa/devtools' test run) counts when it wrote anything, or when it could not tell (null).
 *
 * ── A SCAFFOLD SERVED IS NOT THE WORK (greenhouse decisions/0554) ───────────────────────────────
 *
 * Naming the route is not enough: the house must not take the scaffold's answer for the work. Measured (evidence/1081,
 * D1): `make controller` landed, `GET /blog` answered 200 with the stub's 26 bytes («BlogController is running.»), and
 * a session without todos was verified on it — the epilogue opened over a page with no posts. And live (evidence/1088):
 * `make crud` landed `/posts` answering an empty list, the goal's word «posts» named it, and the house verified the
 * session while `/blog` answered 404. So a route is a scaffold's in two ways: a change that landed nothing but `make`'s
 * routed scaffolds (controller, crud, resource) gives every route the house sees for the first time to that scaffold;
 * and `make controller` stands a scaffold for the route its arguments say, whenever the house first sees it. A scaffold
 * stands until another writer lands its file (or, when the stream does not say which files, its plugin); the body the
 * house first sees that route answer while the scaffold stands is the scaffold's. An observation of that body — then, or after, by a promotion or by `route:observe` — is not an
 * observation of the work, and the reason says so. Any other body counts as before. Read from the receipts alone: the
 * writers of a promotion are the calls recorded in its trial; nothing re-runs and no stub is rendered.
 *
 * ── A ROUTE THE GOAL WRITES IS THE ONLY ONE THAT CLOSES (greenhouse decisions/0555) ─────────────
 *
 * A `/posts` WITH data would still have closed that session: the scaffold rule knows a generated body, not which route
 * was asked for. When the goal writes a route explicitly (`GET /blog`), {@see StandingAsk::namesSubject()} names nothing
 * else, so an observation of any other route — its scaffold's body or the work's — is said in the reason and never
 * counted: «the house observed «/posts» served (seq 201), and the goal writes «GET /blog»: only a route the goal
 * writes closes it».
 *
 * ── A SCAFFOLD'S BODY IS THE SCAFFOLD'S ON ANY ROUTE (greenhouse decisions/0556) ────────────────
 *
 * The scaffold was known by the route it was born on. Measured live (evidence/1089): `make crud` landed `/posts`
 * answering its empty list, the resident edited the route to `/blog`, and the house observed `/blog` serving those same
 * 34 bytes — a route it had seen before (404), changed by an `edit` — and counted it. So every body the house learned as
 * a scaffold's is a scaffold's wherever it is served, for the rest of the session: an observation of those bytes on
 * another route does not close either, and the reason says «the body of a scaffold». Bytes the house never learned from a
 * scaffold count as before, and so does a receipt without a digest on a route with no scaffold of its own.
 *
 * ── A CAPABILITY THE HOUSE SAW DECLARED WHOLE CLOSES, AND THE VERDICT SAYS IT WAS NOT SEEN WORKING (decisions/0595) ──
 *
 * A served route was the only observation there was, so work that is a CAPABILITY — operations in the catalogue —
 * could never close. Measured with a real resident (greenhouse evidence/1137 §5): three runs left four operations that
 * work, and the verdict was «artifact … has no current verification», seven times, with nothing left they could call.
 * A promotion now carries what the capabilities built where it landed declare (`capabilities`,
 * {@see HouseRouteObserver::capabilitiesOf()}), and one the goal names counts as an observation of the work when it is
 * WHOLE: it declares at least one operation, none of them is still the scaffold `make what=operation` landed, every one
 * says what it does, and every one that mutates says the scope it spends. One that is not whole is said in the reason
 * and stops the closure, whatever else answers — the last thing the house saw of it decides. A scaffold is known the
 * way a routed one is: by who wrote what each promotion landed, read from the receipts alone. When the goal writes a
 * route, only that route closes it. And the observation says what the house did NOT do: `exercised: "unjudged"` — it
 * read the declarations and called nothing.
 *
 * ── WHAT THE HOUSE SAW WHEN IT RAN IT IS READ HERE TOO (greenhouse decisions/0605, R1) ──────────
 *
 * Measured on twenty houses (evidence/1166): one of the six closed that way holds three operations that call a method
 * that does not exist. So at the natural end of a leg the house runs the capability it is about to close on, in a
 * trial that is discarded ({@see CapabilityExercise}), and leaves a receipt in this stream, bound to the declaration
 * it ran. Read here, as everything is: `exercised: "ran"`, with its counts and `behavior: "unjudged"` — it ran, and
 * whether it does what was asked nobody judged; or it THREW, and then the capability is not whole, the reason names
 * the operation, the class and the first line, and nothing else closes the session. Nothing is run from here, so
 * between steps a capability still reads `unjudged` until its end — and what already threw stands there, so the next
 * leg's epilogue does not open over it. A receipt speaks of the house it ran on: any change that lands after it takes
 * it back, whatever it said — and what is declared then is run when the house is about to close on it.
 *
 * ── AND IT DOES NOT CLOSE ON WHAT IT LAST SAW THROW (decided by Rod, 2026-10-09) ───────────────────
 *
 * Taking the receipt back left a hole. A session planned with todos is judged by its own record when the house's
 * observation does not stand (decisions/0509 §3); so, with every class verified by its own writer, a landing that
 * repaired nothing took back what threw and the record closed `verified`. The last thing the house KNEW of that
 * capability was that it threw, and it had not looked again. That is kept here across the landing — it is the
 * house's own debt, not a claim about the house as it now is: `owed`, which holds the closure in EVERY form the
 * verdict takes, with a reason that says exactly that. At the natural end of a leg, when nothing else holds the
 * closure, the house runs it again ({@see CapabilityExercise::atTheEnd()}): it ran — the debt is paid and the verdict
 * is the one it was; it threw — that is said of this house; it could not be run — the house learned nothing, and
 * what it last knew still stands. Only what THREW is owed: what ran and was taken back owes nothing.
 *
 * @phpstan-type Observation array{subject: string, seq: int, content?: array<string, mixed>|string, surface?: array<string, mixed>, capability?: array{operations: int, exercised: string, calls?: int, answered?: int, refused?: int, behavior?: 'unjudged', why?: string}}
 */
final class HouseObservedClosure
{
    /**
     * Derive whether the house observed itself serving after the last change that landed in it.
     *
     * @param list<Event>                                          $stream  the session's own stream, in order
     * @param (\Closure(string): bool)|null                        $named   whether the goal names an observed subject; null counts every subject
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting whether a call's own declaration says it lasts
     *                                                                      ({@see LastingCalls}); null reads the recorded flag alone
     * @param list<string>                                         $written the routes the goal writes explicitly
     *                                                                      ({@see StandingAsk::explicitRoutes()}): for the reason, and
     *                                                                      so a receipt served elsewhere is not taken for one of them
     *
     * @return array{derived: bool, reason: ?string, observation: ?array{subject: string, seq: int, content?: array<string, mixed>|string, surface?: array<string, mixed>, capability?: array{operations: int, exercised: string, calls?: int, answered?: int, refused?: int, behavior?: 'unjudged', why?: string}}, lastChangeSeq: ?int, landed: list<int>, unlisted: list<string>, standing: list<string>, threw: list<array{capability: string, operation: string, class: string, line: string}>, owed: list<array{subject: string, seq: int, threwAt: int, changedAt: ?int, tried: bool, why: string}>}
     */
    public static function of(array $stream, SessionFacts $facts, ?\Closure $named = null, ?\Closure $lasting = null, array $written = []): array
    {
        $counts = $named ?? static fn (string $subject): bool => true;
        // The last observation of a subject the goal does not name: said in the reason, never counted.
        $unnamed = null;
        $landed = [];
        $observation = null;
        // route => [seq, status] of the last time the house answered it, and whether that was «served».
        $routes = [];
        $unobservable = null;
        $scaffolds = new ObservedScaffolds();
        // The last observation of a named route answered by its scaffold: said in the reason, never counted.
        $scaffolded = null;
        // route => why the last page the house saw there does not list what its screen had to, or null when it does
        // or the house did not judge it (decisions/0576).
        $unlisted = [];
        // WORK IN THE DOMAIN IS NOT A CHANGE OF WHAT THE HOUSE DECLARES (greenhouse decisions/0599, question 3). A call
        // the house ran as work changes the state a verb keeps: data, not code. It does not make the observation of a
        // capability stale — and it does make that of a page, which lists that data.
        $work = HouseExecutedWork::calls($stream);
        $lastWork = null;
        // capability => the seq of the declaration the house last saw of it WHOLE, and what it found when it ran that
        // declaration (decisions/0605). A receipt is taken only for the declaration that stood when it was left; it
        // then speaks of the HOUSE it ran on, until a change lands. So a receipt kept here is always of a capability
        // the house last saw whole: it is dropped the moment one is seen that is not.
        $whole = [];
        $exercises = [];
        // capability => the receipt of the last time the house ran it and it THREW, with its seq — kept across the
        // changes that take the receipt itself back, until the house sees it run (decided 2026-10-09).
        $threwLast = [];
        foreach ($stream as $event) {
            if ($event->type === CapabilityExercise::EVENT) {
                self::applyExercise($event, $whole, $exercises, $threwLast);
                continue;
            }
            $decoded = self::decodeSuccessfulCall($event);
            if ($decoded === null) {
                continue;
            }
            [$payload, $result, $readable, $evidence, $environment, $rehearsed] = $decoded;
            $generated = null;

            if (isset($work[$event->seq])) {
                $lastWork = $event->seq;
            } elseif (($payload['mutating'] ?? false) === true && ($payload['awaitingConfirmation'] ?? null) !== true
                && $environment !== 'trial' && !$rehearsed && self::lasts($payload, $readable ? $result : null, $lasting)) {
                $landed[] = $event->seq;
                // WHAT THE HOUSE RAN, IT RAN ON THE HOUSE AS IT WAS (greenhouse decisions/0605). A repair — or a break —
                // can land outside what the capability declares: a shared class, its entity, a service. So any change
                // takes the receipt back, and the capability is again what its last declaration said.
                $exercises = [];
                $generated = $scaffolds->land($payload, $result, $evidence);
            }
            self::observeDirectServed($evidence, $environment, $event->seq, $counts, $written, $observation, $unnamed);
            if ($rehearsed) {
                $scaffolds->rehearse($payload, $result);
                continue;
            }
            $unobservable = match (true) {
                \is_string($result['observation_error'] ?? null) => ['seq' => $event->seq, 'error' => $result['observation_error']],
                \is_array($result['observed'] ?? null) => null,
                default => $unobservable,
            };
            $served = self::observeRoutes($result['observed'] ?? null, $event->seq, $counts, $scaffolds, $generated, $routes, $unnamed, $scaffolded, $unlisted);
            $declared = self::observeCapabilities($result['capabilities'] ?? null, $event->seq, $counts, $written, $scaffolds, $threwLast, $whole, $exercises, $unlisted, $unnamed);
            $observation = $served ?? $declared ?? $observation;
        }

        $threw = self::collectThrownExercises($exercises, $unlisted);
        $lastChange = $landed[array_key_last($landed)] ?? null;
        $owed = self::collectOwed($threwLast, $exercises, $whole, $lastChange);
        $observation = self::attachExerciseSummary($observation, $exercises);
        [$failing, $stale] = self::routeProblems($routes);
        $findings = array_values(array_filter($unlisted));
        $reason = self::deriveReason($unobservable, $failing, $findings, $stale, $observation, $scaffolded, $unnamed, $written, $lastChange, $lastWork, $routes, $facts, $stream);

        return ['derived' => $reason === null, 'reason' => $reason, 'observation' => $observation, 'lastChangeSeq' => $lastChange, 'landed' => $landed,
            'unlisted' => $findings,
            // The files where `make what=operation` landed a scaffold that no later change that landed has written,
            // in the order they landed: what a leg is told stands half done ({@see WhatStandsHalfDone}).
            'standing' => $scaffolds->standing(),
            // Each operation the house ran and that threw, of what it ran on the house as it is now: nothing has
            // landed since (decisions/0605).
            'threw' => $threw,
            // Each capability the house last saw throw and has not seen run since: the declaration to run, and why
            // it holds the closure. `derived` does not know of it — it is applied to every form by the verdict.
            'owed' => $owed];
    }

    /**
     * @param array<string, int>                  $whole
     * @param array<string, array<string, mixed>> $exercises
     * @param array<string, array<string, mixed>> $threwLast
     */
    private static function applyExercise(Event $event, array $whole, array &$exercises, array &$threwLast): void
    {
        $ran = $event->payload['subject'] ?? null;
        if (!\is_string($ran) || !isset($whole[$ran]) || ($event->payload['observation'] ?? null) !== $whole[$ran]) {
            return;
        }
        $exercises[$ran] = $event->payload;
        // WHAT THE HOUSE KNOWS OF IT NOW. It threw: that is the last thing it knows. It ran: it knows
        // better. It could not be run: it learned nothing, and what it knew stands.
        if (($event->payload['exercised'] ?? null) === 'threw') {
            $threwLast[$ran] = ['seq' => $event->seq] + $event->payload;
        } elseif (($event->payload['exercised'] ?? null) === 'ran') {
            unset($threwLast[$ran]);
        }
    }

    /**
     * @return array{array<string, mixed>, array<mixed>, bool, array<mixed>, mixed, bool}|null
     */
    private static function decodeSuccessfulCall(Event $event): ?array
    {
        if ($event->type !== SessionEvent::ToolCalled->value) {
            return null;
        }
        $payload = $event->payload;
        $result = json_decode(\is_string($payload['result'] ?? null) ? $payload['result'] : '', true);
        $readable = \is_array($result);
        $result = $readable ? $result : [];
        if (($payload['ok'] ?? true) !== true || ($result['ok'] ?? true) === false) {
            return null;
        }
        $evidence = $result['evidence'] ?? (\is_array($result['output'] ?? null) ? ($result['output']['evidence'] ?? null) : null);
        $evidence = \is_array($evidence) ? $evidence : [];
        $environment = \is_array($evidence['environment'] ?? null) ? ($evidence['environment']['kind'] ?? null) : null;

        return [$payload, $result, $readable, $evidence, $environment, LandedCalls::keptInATrial($result)];
    }

    /**
     * @param array<mixed>                                                       $evidence
     * @param \Closure(string): bool                                             $counts
     * @param list<string>                                                       $written
     * @param Observation|null                                                   $observation
     * @param array{subject: string, seq: int, declared?: bool, at?: mixed}|null $unnamed
     */
    private static function observeDirectServed(
        array $evidence,
        mixed $environment,
        int $seq,
        \Closure $counts,
        array $written,
        ?array &$observation,
        ?array &$unnamed,
    ): void {
        if (($evidence['predicate'] ?? null) !== 'served' || $environment !== 'house'
            || ($evidence['invalidates'] ?? false) === true || !\is_string($evidence['subject'] ?? null)) {
            return;
        }
        // A SCREEN SERVED AT ITS OWN PAGE IS NOT THE ROUTE THE GOAL WRITES (greenhouse decisions/0576 §8).
        // Measured (evidence/1110): `screen:observe` of a screen named «blog» — a receipt of
        // `/live/page?component=blog`, which the house does not judge — closed a goal that writes `GET /blog`.
        // When the goal writes a route, a receipt that says where it was served counts only if it was there.
        $at = \is_string($evidence['servedAt'] ?? null) ? explode('?', $evidence['servedAt'], 2)[0] : $evidence['subject'];
        if ($counts($evidence['subject']) && ($written === [] || $counts($at))) {
            $observation = ['subject' => $evidence['subject'], 'seq' => $seq];
        } else {
            $unnamed = ['subject' => $evidence['subject'], 'seq' => $seq]
                + ($at === $evidence['subject'] ? [] : ['at' => $evidence['servedAt']]);
        }
    }

    /**
     * @param \Closure(string): bool                                                       $counts
     * @param array{plugin: ?string}|null                                                  $generated
     * @param array<string, array{seq: int, status: ?int, served: bool, everServed: bool}> $routes
     * @param array{subject: string, seq: int, declared?: bool, at?: mixed}|null           $unnamed
     * @param array{subject: string, seq: int, whose: string}|null                         $scaffolded
     * @param array<string, ?string>                                                       $unlisted
     *
     * @return array{subject: string, seq: int, content?: array<string, mixed>|string, surface?: array<string, mixed>}|null
     */
    private static function observeRoutes(
        mixed $observed,
        int $seq,
        \Closure $counts,
        ObservedScaffolds $scaffolds,
        ?array $generated,
        array &$routes,
        ?array &$unnamed,
        ?array &$scaffolded,
        array &$unlisted,
    ): ?array {
        $served = null;
        foreach (self::houseEntries($observed) as $entry) {
            $subject = $entry['subject'];
            $status = \is_int($entry['status'] ?? null) ? $entry['status'] : null;
            $isServed = ($entry['predicate'] ?? null) === 'served' && $status === 200;
            $prior = $routes[$subject] ?? null;
            $routes[$subject] = ['seq' => $seq, 'status' => $status, 'served' => $isServed,
                'everServed' => $isServed || ($prior['everServed'] ?? false)];
            if (!$isServed) {
                continue;
            }
            // Learn the bytes even when the route is unnamed. A copy on a named route is still a scaffold.
            $whose = $scaffolds->body($subject, \is_string($entry['sha256'] ?? null) ? $entry['sha256'] : null, $prior === null ? $generated : null);
            $receipt = ['subject' => $subject, 'seq' => $seq];
            if (!$counts($subject)) {
                $unnamed = $receipt;
            } elseif ($whose !== null) {
                $scaffolded = $receipt + ['whose' => $whose];
            } else {
                // A mounted screen must list precisely the public rows it declares (0576).
                // A visual receipt without a reading stays explicitly unjudged (0579).
                $content = \is_array($entry['content'] ?? null) ? $entry['content'] : null;
                $surface = \is_array($entry['surface'] ?? null) ? $entry['surface'] : null;
                $unlisted[$subject] = $content === null ? null : self::doesNotList($content, $subject, $seq);
                $served ??= $receipt + match (true) {
                    $content !== null => ['content' => $content],
                    ($surface['kind'] ?? null) === 'visual' => ['content' => 'unjudged'],
                    default => [],
                } + ($surface === null ? [] : ['surface' => $surface]);
            }
        }

        return $served;
    }

    /**
     * WHAT A BUILT CAPABILITY DECLARES (greenhouse decisions/0595). The last thing the house saw of each one
     * decides; one the goal names counts when it is whole, and is said — and stops the closure — when it is not.
     *
     * @param \Closure(string): bool                                             $counts
     * @param list<string>                                                       $written
     * @param array<string, array<string, mixed>>                                $threwLast
     * @param array<string, int>                                                 $whole
     * @param array<string, array<string, mixed>>                                $exercises
     * @param array<string, ?string>                                             $unlisted
     * @param array{subject: string, seq: int, declared?: bool, at?: mixed}|null $unnamed
     *
     * @return array{subject: string, seq: int, capability: array{operations: int, exercised: string}}|null
     */
    private static function observeCapabilities(
        mixed $capabilities,
        int $seq,
        \Closure $counts,
        array $written,
        ObservedScaffolds $scaffolds,
        array $threwLast,
        array &$whole,
        array &$exercises,
        array &$unlisted,
        ?array &$unnamed,
    ): ?array {
        $declared = null;
        foreach (self::houseEntries($capabilities) as $entry) {
            if (($entry['predicate'] ?? null) !== 'declared') {
                continue;
            }
            // The current goal selects positive evidence. A landed declaration and its
            // exercise history survive goal changes, even when only a route can close (0555).
            $eligible = $written === [] && $counts($entry['subject']);
            if (!$eligible) {
                $unnamed = ['subject' => $entry['subject'], 'seq' => $seq, 'declared' => true];
            }
            // Remember every whole declaration so a recorded exercise can be matched
            // by subject and sequence after a goal change. A registry sweep on its own
            // does not make a foreign plugin's incomplete declaration our work.
            $why = $scaffolds->notWhole($entry, $seq);
            if ($eligible || $scaffolds->touched($entry['subject']) || isset($threwLast[$entry['subject']])) {
                $unlisted['capability:' . $entry['subject']] = $why;
            }
            if ($why !== null) {
                unset($whole[$entry['subject']], $exercises[$entry['subject']]);
            } else {
                $whole[$entry['subject']] = $seq;
                if (!$eligible) {
                    continue;
                }
                $declared = ['subject' => $entry['subject'], 'seq' => $seq,
                    'capability' => ['operations' => \count(\is_array($entry['operations'] ?? null) ? $entry['operations'] : []), 'exercised' => 'unjudged']];
            }
        }

        return $declared;
    }

    /**
     * WHAT THREW IS NOT WHOLE (greenhouse decisions/0605), whatever else answers — and it is said in every form the
     * verdict takes, as a scaffold left standing is. It is handed over as data too: the leg of the session that
     * wrote it is told ({@see WhatStandsHalfDone}).
     *
     * @param array<string, array<string, mixed>> $exercises
     * @param array<string, ?string>              $unlisted
     *
     * @return list<array{capability: string, operation: string, class: string, line: string}>
     */
    private static function collectThrownExercises(array $exercises, array &$unlisted): array
    {
        $threw = [];
        foreach ($exercises as $subject => $receipt) {
            if (($receipt['exercised'] ?? null) === 'threw') {
                $unlisted['capability:' . $subject] = CapabilityExercise::whyNotWhole($receipt);
                foreach (\is_array($receipt['thrown'] ?? null) ? $receipt['thrown'] : [] as $one) {
                    if (\is_array($one) && \is_string($one['operation'] ?? null)) {
                        $threw[] = ['capability' => (string) $subject, 'operation' => $one['operation'],
                            'class' => \is_string($one['class'] ?? null) ? $one['class'] : '?', 'line' => \is_string($one['line'] ?? null) ? $one['line'] : ''];
                    }
                }
            } elseif (($receipt['exercised'] ?? null) === 'refused_all') {
                $unlisted['capability:' . $subject] = CapabilityExercise::whyAllMutatingRefused($receipt);
            }
        }

        return $threw;
    }

    /**
     * WHAT THE HOUSE LAST SAW THROW AND HAS NOT SEEN RUN SINCE (decided 2026-10-09).
     *
     * @param array<string, array<string, mixed>> $threwLast
     * @param array<string, array<string, mixed>> $exercises
     * @param array<string, int>                  $whole
     *
     * @return list<array{subject: string, seq: int, threwAt: int, changedAt: ?int, tried: bool, why: string}>
     */
    private static function collectOwed(array $threwLast, array $exercises, array $whole, ?int $lastChange): array
    {
        $owed = [];
        foreach ($threwLast as $subject => $last) {
            $now = $exercises[$subject] ?? null;
            if (!isset($whole[$subject]) || ($now['exercised'] ?? null) === 'threw') {
                continue;
            }
            $couldNot = $now === null ? null : (\is_string($now['why'] ?? null) && $now['why'] !== '' ? $now['why'] : 'it does not say why');
            $owed[] = ['subject' => (string) $subject, 'seq' => $whole[$subject], 'threwAt' => $last['seq'], 'changedAt' => $lastChange, 'tried' => $now !== null,
                'why' => CapabilityExercise::whyOwed((string) $subject, $last, $lastChange, $couldNot)];
        }

        return $owed;
    }

    /**
     * WHAT THE HOUSE FOUND WHEN IT RAN THE CAPABILITY IT CLOSES ON: it ran, with its counts — never «correct»; or the
     * house tried and says what stopped it.
     *
     * @param Observation|null                    $observation
     * @param array<string, array<string, mixed>> $exercises
     *
     * @return Observation|null
     */
    private static function attachExerciseSummary(?array $observation, array $exercises): ?array
    {
        $ran = isset($observation['capability']) ? ($exercises[$observation['subject']] ?? null) : null;
        if ($ran === null) {
            return $observation;
        }
        $count = static fn (string $key): int => \is_int($ran[$key] ?? null) ? $ran[$key] : 0;
        $observation['capability'] = ['operations' => $observation['capability']['operations']] + match ($ran['exercised'] ?? null) {
            'ran' => ['exercised' => 'ran', 'calls' => $count('calls'), 'answered' => $count('answered'), 'refused' => $count('refused'), 'behavior' => 'unjudged'],
            'threw' => ['exercised' => 'threw'],
            default => ['exercised' => 'unjudged'] + (\is_string($ran['why'] ?? null) ? ['why' => $ran['why']] : []),
        };

        return $observation;
    }

    /**
     * A route the house answered with a server error, or with nothing, is not served — and one it served
     * before and no longer answers 200 went stale, whatever else was observed since.
     *
     * @param array<string, array{seq: int, status: ?int, served: bool, everServed: bool}> $routes
     *
     * @return array{list<string>, list<string>}
     */
    private static function routeProblems(array $routes): array
    {
        $failing = [];
        $stale = [];
        foreach ($routes as $route => $answer) {
            if ($answer['status'] === null || $answer['status'] >= 500) {
                $failing[] = "the house answered «{$route}» with " . ($answer['status'] === null ? 'nothing' : "HTTP {$answer['status']}") . " at seq {$answer['seq']}";
            } elseif (!$answer['served'] && $answer['everServed']) {
                $stale[] = "the house observation of «{$route}» went stale: it answered HTTP {$answer['status']} at seq {$answer['seq']}";
            }
        }

        return [$failing, $stale];
    }

    /**
     * @param array{seq: int, error: string}|null                                          $unobservable
     * @param list<string>                                                                 $failing
     * @param list<string>                                                                 $findings
     * @param list<string>                                                                 $stale
     * @param Observation|null                                                             $observation
     * @param array{subject: string, seq: int, whose: string}|null                         $scaffolded
     * @param array{subject: string, seq: int, declared?: bool, at?: mixed}|null           $unnamed
     * @param list<string>                                                                 $written
     * @param array<string, array{seq: int, status: ?int, served: bool, everServed: bool}> $routes
     * @param list<Event>                                                                  $stream
     */
    private static function deriveReason(
        ?array $unobservable,
        array $failing,
        array $findings,
        array $stale,
        ?array $observation,
        ?array $scaffolded,
        ?array $unnamed,
        array $written,
        ?int $lastChange,
        ?int $lastWork,
        array $routes,
        SessionFacts $facts,
        array $stream,
    ): ?string {
        return match (true) {
            $unobservable !== null => "the house could not be observed after the change at seq {$unobservable['seq']}: {$unobservable['error']}",
            $failing !== [] => implode('; ', $failing),
            $findings !== [] => implode('; ', $findings),
            $observation === null && $scaffolded === null && $unnamed === null => 'nothing observed served in the house',
            $stale !== [] => implode('; ', $stale),
            $observation === null => self::excluded($scaffolded, $unnamed, $written),
            $lastChange !== null && $lastChange > $observation['seq'] => "the house changed at seq {$lastChange} after its last observation (seq {$observation['seq']})",
            $lastWork !== null && $lastWork > $observation['seq'] && !isset($observation['capability']) =>
                "the state of the house changed at seq {$lastWork} after it observed «{$observation['subject']}» (seq {$observation['seq']})",
            !isset($routes[$observation['subject']]) && !isset($observation['capability'])
                && ($facts->evidenceByPredicate('served', $observation['subject'])['evidence']['fresh'] ?? false) !== true =>
                "the house observation of «{$observation['subject']}» went stale",
            default => self::newRequestAfter($stream, $observation['seq']),
        };
    }

    /**
     * Only observations of a named subject in the actual house belong in this fold.
     *
     * @return array<array{subject: string, ...}>
     */
    private static function houseEntries(mixed $entries): array
    {
        return array_filter(\is_array($entries) ? $entries : [], static fn ($entry): bool =>
            \is_array($entry) && \is_string($entry['subject'] ?? null) && ($entry['environment']['kind'] ?? null) === 'house');
    }

    /**
     * Explain why a scaffold or an observation outside the ask cannot close a session.
     *
     * @param array{subject: string, seq: int, whose: string}|null               $scaffolded
     * @param array{subject: string, seq: int, declared?: bool, at?: mixed}|null $unnamed
     * @param list<string>                                                       $written
     */
    private static function excluded(?array $scaffolded, ?array $unnamed, array $written): string
    {
        if ($scaffolded !== null) {
            return "the house observed «{$scaffolded['subject']}» serving the body of {$scaffolded['whose']} scaffold (seq {$scaffolded['seq']}):"
                . ' what «make» generated is not the work';
        }
        \assert($unnamed !== null);
        $verb = isset($unnamed['declared']) ? 'declared' : 'served';

        return "the house observed «{$unnamed['subject']}» {$verb}"
            . ($written !== [] && isset($unnamed['at']) ? " at «{$unnamed['at']}»" : '')
            . " (seq {$unnamed['seq']}), "
            . ($written === [] ? 'a subject the goal does not name'
                : 'and the goal writes «' . implode('», «', $written) . '»: only a route the goal writes closes it');
    }

    /**
     * A session may be preloaded with evidence before its first turn. Once a user has spoken
     * or the house has closed the work, a subsequent request needs a fresh observation.
     *
     * @param list<Event> $stream
     */
    private static function newRequestAfter(array $stream, int $observed): ?string
    {
        $prior = false;
        foreach ($stream as $index => $event) {
            $prior = $prior || self::closedWork($event);
            $text = self::userTurn($event, $stream[$index - 1] ?? null);
            if ($prior && $text !== null && $event->seq > $observed && !ClosedSessionDoor::isContinuation($text)) {
                return "the user asked for new work at seq {$event->seq} after the house observation at seq {$observed}";
            }
            $prior = $prior || $text !== null;
        }

        return null;
    }

    private static function userTurn(Event $event, ?Event $previous): ?string
    {
        if ($event->type !== SessionEvent::Turn->value || ($event->payload['role'] ?? null) !== 'user') {
            return null;
        }
        $text = $event->payload['content'] ?? null;

        return \is_string($text) && trim($text) !== '' && !self::automaticNotice($previous, $text) ? $text : null;
    }

    private static function automaticNotice(?Event $previous, string $text): bool
    {
        $after = $previous?->payload['after'] ?? null;

        return $previous?->type === HouseGoesOn::EVENT && ($previous->payload['by'] ?? null) === 'house'
            && \in_array($after, HouseGoesOn::AFTER, true) && $text === HouseGoesOn::notice($after);
    }

    private static function closedWork(Event $event): bool
    {
        // Read the epilogue event without loading the optional AI gateway's progress probe.
        return $event->type === 'session.epilogue_opened'
            || ($event->type === ClosureVerdict::EVENT && ($event->payload['verified'] ?? null) === true);
    }

    /**
     * Why a judged page does not list what its screen had to, or null when it does: at least one public row, every
     * public row shown, and none that is not public (decisions/0576).
     *
     * @param array<string, mixed> $content the `content` of a `served` receipt
     */
    private static function doesNotList(array $content, string $subject, int $seq): ?string
    {
        $entity = \is_string($content['entity'] ?? null) ? $content['entity'] : 'its entity';
        $public = \is_int($content['public'] ?? null) ? $content['public'] : 0;
        $shown = \is_int($content['shown'] ?? null) ? $content['shown'] : 0;
        $leaked = \is_int($content['leaked'] ?? null) ? $content['leaked'] : 0;

        $saw = "the house observed «{$subject}» served";
        $screen = \is_string($content['screen'] ?? null) ? "«{$content['screen']}»" : 'its screen';

        return match (true) {
            ($content['declares'] ?? null) === 'no rows' => "{$saw} with nothing to read (seq {$seq}): {$screen} binds no entity's rows and "
                . 'declares none — bind it to an entity with make what=page (the entity needs PUBLIC_WHEN)',
            $public < 1 => "{$saw} with nothing to read (seq {$seq}): its screen lists {$entity} and no public row exists — leave rows with entity:seed",
            $shown < $public => "{$saw} showing {$shown} of {$public} public rows of {$entity} (seq {$seq})",
            $leaked > 0 => "{$saw} showing {$leaked} row" . ($leaked === 1 ? '' : 's') . " of {$entity} that is not public (seq {$seq})",
            default => null,
        };
    }

    /**
     * Whether the call's own declaration says it lasts — true when there is no classifier or it does not know the tool,
     * and true whatever it declares when its result says it wrote into the house, or could not tell — or when the
     * recorded result cannot be read whole, so its witness cannot be either.
     *
     * @param array<string, mixed>                                 $payload
     * @param array<mixed>|null                                    $result  null when the recorded result is not a readable object
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting
     */
    public static function lasts(array $payload, ?array $result, ?\Closure $lasting): bool
    {
        return $lasting === null
            || !\is_string($payload['tool'] ?? null)
            || $result === null
            || (\array_key_exists('house_writes', $result) && $result['house_writes'] !== [])
            || ($lasting($payload['tool'], \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : []) ?? true);
    }
}
