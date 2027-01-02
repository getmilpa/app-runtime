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
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;

/**
 * The house RUNNING a capability it is about to close on (greenhouse decisions/0605, R1).
 *
 * ── THE DEBT THIS PAYS, MEASURED (greenhouse evidence/1166) ─────────────────────────────────────
 *
 * Twenty houses a build station left. The house closed six `verified`; in one, three of its four operations call a
 * method that does not exist and fail the first time anyone uses them. The closure had read what the capability
 * declares and called nothing ({@see HouseObservedClosure}, decisions/0595) — and said so: `exercised: "unjudged"`.
 * Meanwhile the four sessions that tried to call what they had just built were stopped at the frontier. The house gave
 * «verified» to the session that did not run its work and stopped the one that wanted to.
 *
 * ── WHAT IT DOES ────────────────────────────────────────────────────────────────────────────────
 *
 * In ONE trial — a copy, no network, the ceiling every trial has ({@see TrialRunner}) — it runs every operation the
 * capability declares, in catalogue order, twice: the second pass finds what only fails once something exists. Each
 * call is a process of its own, as a call is; each required input gets one value of its declared type, read from the
 * declaration as it is in the copy ({@see inputFor()}). An operation is read by its worst answer: it ANSWERED, it
 * REFUSED (in its own words), or it THREW — something the runner had to catch, a process that ended without its
 * answer, or a call the ceiling had to stop. The copy is discarded; it never was a trial anyone could list, open or
 * promote ({@see TrialWorkspace::forExercise()}).
 *
 * Nobody grants this: it is an act of the house, in a trial. It spends no seat's scope and writes nothing in the house.
 *
 * ── WHAT IT LEAVES, AND WHO READS IT ────────────────────────────────────────────────────────────
 *
 * A receipt in the session's own stream ({@see EVENT}), bound to the declaration it ran. The verdict stays what it was
 * — derived from the stream alone ({@see HouseObservedClosure}) — and reads the receipt wherever it is read: at the
 * natural end, and between steps, where nothing is ever run. So what threw STANDS: the next leg does not open its
 * epilogue over it, and the session can repair it. And it stands only for the house it ran on: any change that lands
 * later takes the receipt back, `ran` and `threw` alike, and what is declared then is run when the house is about to
 * close on it.
 *
 * ── WHAT IT DOES NOT PROVE ──────────────────────────────────────────────────────────────────────
 *
 * That the capability is CORRECT. `exercised` goes from `unjudged` to `ran` or `threw` and never further: an operation
 * that runs and does the wrong thing ran. Only who compares states sees that, and the receipt says so beside the
 * verdict — `behavior: "unjudged"`. And a house that cannot confine a process runs nothing: it says `unjudged` and why,
 * and closes as it did. It never runs a session's code unconfined to find out.
 *
 * @phpstan-type ThrownEntry array{operation: string, class: string, kind: 'engine'|'app'|'fatal'|'timeout', line: string, pass: int}
 * @phpstan-type RefusalEntry array{operation: string, line: string}
 * @phpstan-type ExerciseState array{answers: array<string, list<string>>, thrown: array<string, ThrownEntry>, refusals: array<string, RefusalEntry>, stopped: array<string, true|null>, missing: ?string, calls: int, observedId: int|string|null, observedSlug: ?string, parentId: int|string|null, parentSlug: ?string}
 */
final class CapabilityExercise
{
    /** The fact appended when the house ran a capability — outside {@see SessionEvent}, as the verdict is. */
    public const EVENT = 'session.capability_exercised';

    /** How many times each operation is run: the second finds what only fails once something exists. */
    public const PASSES = 2;

    /** The seconds one call may take before the house stops it. */
    public const CEILING = 10;

    /** Past this many characters the first line of what was thrown is cut. */
    private const LINE = 200;

    /** Past this many, the operations that threw are counted in the reason and not named. */
    private const NAMED = 4;

    /**
     * Run a capability once, in a trial that is discarded.
     *
     * @param list<string>                                 $operations      the operations it declares, by the name each one declares
     * @param string                                       $runnerPath      the script a call runs with, from the copy it is placed in (`exercise-run.php`)
     * @param list<string>                                 $mutating        optional subset of `$operations` that mutate state: when a multi-verb mutating
     *                                                                      capability (`count >= 2`) has 100 % of its mutating operations refuse on both
     *                                                                      passes on a clean store, it reports `exercised: 'refused_all'` (greenhouse evidence/1287)
     * @param list<string>|(\Closure(): list<string>)|null $siblingMutating optional mutating operations (or lazy resolver) from OTHER promoted capabilities
     *                                                                      in the house: creator verbs are tried one per fresh disposable copy ONLY when
     *                                                                      `$mutating` refuses 100 % on an empty store
     *
     * @return array{exercised: 'ran'|'threw'|'unjudged'|'refused_all', why?: string, operations: int, calls: int, answered?: int, refused?: int, threw?: int, answers?: array<string, list<string>>, thrown?: list<ThrownEntry>, refusals?: list<RefusalEntry>, primed_by?: list<string>, primed_incomplete?: true, seconds?: float, bounds?: array<string, string>}
     */
    public static function of(string $root, string $capability, array $operations, TrialRunner $runner, string $runnerPath, int $ceiling = self::CEILING, array $mutating = [], array|\Closure|null $siblingMutating = null): array
    {
        $operations = array_values(array_unique($operations));
        sort($operations);
        $unjudged = static fn (string $why, int $calls = 0): array => ['exercised' => 'unjudged', 'why' => $why, 'operations' => \count($operations), 'calls' => $calls];
        if ($operations === []) {
            return $unjudged("the house finds no operation of «{$capability}» to run");
        }
        // FAIL CLOSED (greenhouse decisions/0069 §9): no sandbox, no trial — and no exercise.
        if (! $runner->available()) {
            return $unjudged('this house cannot confine a process');
        }
        $started = microtime(true);
        try {
            $copy = TrialWorkspace::forExercise($root, bin2hex(random_bytes(8)), $runnerPath);
        } catch (\Throwable $e) {
            return $unjudged('the house could not make the copy to run it in: ' . self::kept($e->getMessage(), $root));
        }
        $runner = $runner->within($ceiling);
        $state = self::emptyState();
        $mutatingInSet = array_values(array_intersect($operations, $mutating));
        try {
            $capturedFromMutating = false;
            for ($pass = 1; $pass <= self::PASSES; ++$pass) {
                [$passId, $passSlug, $passFromMutating] = self::runPass($copy, $root, $operations, $runner, $ceiling, $pass, $state, mutatingInSet: $mutatingInSet);
                if (($passId !== null || $passSlug !== null) && (($passFromMutating && !$capturedFromMutating) || ($state['observedId'] === null && $state['observedSlug'] === null))) {
                    $state['observedId'] = $passId;
                    $state['observedSlug'] = $passSlug;
                    $capturedFromMutating = $passFromMutating;
                }
            }
        } catch (\Throwable $e) {
            return $unjudged('the house could not run it: ' . self::kept($e->getMessage(), $root, $copy->copy), $state['calls']);
        } finally {
            $copy->discard();
            // Nothing of it stays: the directory the copies live in goes with the last of them.
            @rmdir(rtrim($root, '/') . '/var/exercises');
        }

        if ($state['thrown'] === [] && $state['missing'] === null && $siblingMutating !== null && self::allMutatingRefused($mutatingInSet, $state['answers'])) {
            return self::retryWithSiblingPriming($root, $operations, $mutating, $mutatingInSet, $siblingMutating, $runner, $runnerPath, $ceiling, $state, $started);
        }

        return self::tally($operations, $mutating, $state, $started, $runner);
    }

    /** @return ExerciseState */
    private static function emptyState(
        int|string|null $observedId = null,
        ?string $observedSlug = null,
        int|string|null $parentId = null,
        ?string $parentSlug = null,
    ): array {
        return [
            'answers' => [], 'thrown' => [], 'refusals' => [], 'stopped' => [],
            'missing' => null, 'calls' => 0,
            'observedId' => $observedId, 'observedSlug' => $observedSlug,
            'parentId' => $parentId, 'parentSlug' => $parentSlug,
        ];
    }

    /**
     * Tries each eligible sibling creator in its own fresh disposable copy and, whenever a creator
     * answers, verifies the FULL target capability (all reads and mutators across all passes) in
     * that copy. Stops immediately on `'threw'` or `'ran'`; never downgrades missing to `'unjudged'`.
     *
     * @param list<string>                            $operations
     * @param list<string>                            $mutating
     * @param list<string>                            $mutatingInSet
     * @param list<string>|(\Closure(): list<string>) $siblingMutating
     * @param ExerciseState                           $baselineState
     *
     * @return array{exercised: 'ran'|'threw'|'unjudged'|'refused_all', why?: string, operations: int, calls: int, answered?: int, refused?: int, threw?: int, answers?: array<string, list<string>>, thrown?: list<ThrownEntry>, refusals?: list<RefusalEntry>, primed_by?: list<string>, primed_incomplete?: true, seconds?: float, bounds?: array<string, string>}
     */
    private static function retryWithSiblingPriming(
        string $root,
        array $operations,
        array $mutating,
        array $mutatingInSet,
        array|\Closure $siblingMutating,
        TrialRunner $runner,
        string $runnerPath,
        int $ceiling,
        array $baselineState,
        float $started,
    ): array {
        $primers = SiblingPriming::select($operations, self::resolveSiblings($siblingMutating));
        $primedBy = [];
        $primedIncomplete = false;
        foreach ($primers as $primer) {
            $attempt = self::tryPrimedCandidate($root, $primer, $operations, $mutatingInSet, $runner, $runnerPath, $ceiling);
            if ($attempt === null) {
                continue;
            }
            $primedBy[] = $primer;
            if ($attempt['outcome'] === 'threw' || $attempt['outcome'] === 'ran') {
                return self::tally($operations, $mutating, $attempt['state'], $started, $runner, $primedBy);
            }
            if ($attempt['outcome'] === 'incomplete') {
                $primedIncomplete = true;
            }
        }

        return self::tally($operations, $mutating, $baselineState, $started, $runner, $primedBy, $primedIncomplete);
    }

    /**
     * Materializes an isolated disposable copy, runs one sibling creator primer, and—ONLY if the
     * creator answered—executes a full 2-pass verification of every target operation, keeping
     * parent references (`parent_id`/`parent_slug`) separate from pass-1 target-created keys.
     *
     * When passes 1–2 leave unanswered operations after a target entity key was produced (for
     * example a verb whose input is `athlete_id` or `taskId` rather than `id`), runs one extra
     * fallback pass over only those unanswered operations with parent references cleared so they
     * receive the target's own created entity key. Known limits: a verb requiring both its own
     * suffixed key and a parent suffixed key (e.g. both `task_id` and `project_id`) receives the
     * same target id on that fallback pass, when a read sorts alphabetically before a partial
     * single-key creator its missing half is not backfilled across passes, and three-level parent
     * chains stay `refused_all`.
     *
     * @param list<string> $operations
     * @param list<string> $mutatingInSet
     *
     * @return array{outcome: 'ran'|'threw'|'refused_all'|'incomplete', state: ExerciseState}|null null when the primer itself did not answer
     */
    private static function tryPrimedCandidate(
        string $root,
        string $primer,
        array $operations,
        array $mutatingInSet,
        TrialRunner $runner,
        string $runnerPath,
        int $ceiling,
    ): ?array {
        try {
            $copy = TrialWorkspace::forExercise($root, bin2hex(random_bytes(8)), $runnerPath);
        } catch (\Throwable) {
            return null;
        }
        try {
            $primerRun = $runner->run($copy, $primer, SiblingPriming::hint(null, null, primer: true));
            [$primerAnswer] = self::read($primerRun, $ceiling);
            if ($primerAnswer !== 'answered') {
                return null;
            }
            $primerId = ExerciseInput::extractId($primerRun->output);
            $primerSlug = ExerciseInput::extractSlug($primerRun->output);
            $primedState = self::emptyState($primerId, $primerSlug, $primerId, $primerSlug);
            [$targetId, $targetSlug, $targetFromMutating] = self::runPass($copy, $root, $operations, $runner, $ceiling, 1, $primedState, passHintOnFirst: true, mutatingInSet: $mutatingInSet);
            $primedState['observedId'] = $targetId ?? $primerId;
            $primedState['observedSlug'] = $targetSlug ?? $primerSlug;
            for ($pass = 2; $pass <= self::PASSES; ++$pass) {
                [$passId, $passSlug, $passFromMutating] = self::runPass($copy, $root, $operations, $runner, $ceiling, $pass, $primedState, passHintOnFirst: true, mutatingInSet: $mutatingInSet);
                if (($passId !== null || $passSlug !== null) && (($passFromMutating && !$targetFromMutating) || ($targetId === null && $targetSlug === null))) {
                    $targetId = $passId;
                    $targetSlug = $passSlug;
                    $targetFromMutating = $passFromMutating;
                    $primedState['observedId'] = $targetId ?? $primerId;
                    $primedState['observedSlug'] = $targetSlug ?? $primerSlug;
                }
            }
            if ($primedState['thrown'] === [] && $primedState['missing'] === null && ($targetId !== null || $targetSlug !== null)) {
                $unanswered = array_values(array_filter(
                    $operations,
                    static fn (string $op): bool => !\in_array('answered', $primedState['answers'][$op] ?? [], true),
                ));
                if ($unanswered !== []) {
                    $primedState['parentId'] = null;
                    $primedState['parentSlug'] = null;
                    self::runPass($copy, $root, $unanswered, $runner, $ceiling, self::PASSES + 1, $primedState, passHintOnFirst: true, mutatingInSet: $mutatingInSet);
                }
            }
        } catch (\Throwable) {
            return null;
        } finally {
            $copy->discard();
            @rmdir(rtrim($root, '/') . '/var/exercises');
        }

        if ($primedState['thrown'] !== []) {
            return ['outcome' => 'threw', 'state' => $primedState];
        }
        if ($primedState['missing'] !== null) {
            return ['outcome' => 'incomplete', 'state' => $primedState];
        }
        if (self::allMutatingRefused($mutatingInSet, $primedState['answers'])) {
            return ['outcome' => 'refused_all', 'state' => $primedState];
        }

        return ['outcome' => 'ran', 'state' => $primedState];
    }

    /**
     * @param list<string>|(\Closure(): list<string>) $siblingMutating
     *
     * @return list<string>
     */
    private static function resolveSiblings(array|\Closure $siblingMutating): array
    {
        if (\is_array($siblingMutating)) {
            return $siblingMutating;
        }
        try {
            return $siblingMutating();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Execute one pass of `$targets` inside `$copy`, recording outcomes, refusals, throws and observed identifiers.
     * Returns `[producedId, producedSlug, fromMutating]`, preferring the first answering mutating target operation
     * over read-only operations and completing any missing half via same-row pairing first, then non-parent unpaired
     * fallback ({@see completeObservedPair()}).
     *
     * @param list<string>  $targets
     * @param ExerciseState $state
     * @param list<string>  $mutatingInSet
     *
     * @return array{0: int|string|null, 1: ?string, 2: bool}
     */
    private static function runPass(TrialWorkspace $copy, string $root, array $targets, TrialRunner $runner, int $ceiling, int $pass, array &$state, bool $passHintOnFirst = false, array $mutatingInSet = []): array
    {
        $mutatingSet = array_flip($mutatingInSet);
        $producedId = null;
        $producedSlug = null;
        $producedFromMutating = false;
        /** @var list<array{0: int|string|null, 1: ?string}> $observedPairs */
        $observedPairs = [];
        foreach ($targets as $name) {
            if (isset($state['stopped'][$name])) {
                continue;
            }
            ++$state['calls'];
            $hint = ($pass > 1 || $passHintOnFirst)
                ? SiblingPriming::hint($state['observedId'], $state['observedSlug'], false, $state['parentId'], $state['parentSlug'])
                : [];
            $run = $runner->run($copy, $name, $hint);
            [$answer, $what] = self::read($run, $ceiling);
            if ($answer === 'answered') {
                $extractedId = ExerciseInput::extractId($run->output);
                $extractedSlug = ExerciseInput::extractSlug($run->output);
                if ($extractedId !== null || $extractedSlug !== null) {
                    $observedPairs[] = [$extractedId, $extractedSlug];
                    $isMutating = isset($mutatingSet[$name]);
                    if (($isMutating && !$producedFromMutating) || ($producedId === null && $producedSlug === null)) {
                        $producedId = $extractedId;
                        $producedSlug = $extractedSlug;
                        $producedFromMutating = $isMutating;
                    }
                    if (!$passHintOnFirst && $pass > 1 && $state['observedId'] === null && $state['observedSlug'] === null) {
                        $state['observedId'] = $extractedId;
                        $state['observedSlug'] = $extractedSlug;
                    }
                }
            }
            if ($answer === 'refused' && ! isset($state['refusals'][$name])) {
                $err = \is_array($run->output) && \is_string($run->output['error'] ?? null) ? $run->output['error'] : '';
                $state['refusals'][$name] = ['operation' => $name, 'line' => $err !== '' ? self::kept($err, $root, $copy->copy) : 'refused'];
            }
            if ($what !== null) {
                $what['line'] = self::kept($what['line'], $root, $copy->copy);
            }
            $state['answers'][$name][] = $answer;
            if ($answer === 'not found') {
                $state['missing'] ??= $name;
                $state['stopped'][$name] = true;
            } elseif ($what !== null) {
                $state['thrown'][$name] ??= ['operation' => $name] + $what + ['pass' => $pass];
                // An operation the ceiling had to stop is not waited for a second time.
                $state['stopped'][$name] = $what['class'] === 'timeout' ? true : null;
            }
        }

        [$completedId, $completedSlug] = self::completeObservedPair($producedId, $producedSlug, $observedPairs, $state['parentId'], $state['parentSlug']);

        return [$completedId, $completedSlug, $producedFromMutating];
    }

    /**
     * Completes a partial `(id, slug)` pair from the same pass:
     * 1. First prefers a matching full `(id, slug)` pair distinct from the primer's `(parentId, parentSlug)`.
     * 2. Otherwise falls back to the first observed non-parent complementary key (unpaired or pre-seeded row).
     * 3. Only if no non-parent match exists, accepts a matching full parent pair.
     *
     * @param list<array{0: int|string|null, 1: ?string}> $pairs
     *
     * @return array{0: int|string|null, 1: ?string}
     */
    private static function completeObservedPair(int|string|null $id, ?string $slug, array $pairs, int|string|null $parentId, ?string $parentSlug): array
    {
        $isParentPair = static fn (int|string $pid, string $pslug): bool => $parentId !== null
            && $parentSlug !== null
            && (string) $pid === (string) $parentId
            && $pslug === $parentSlug;

        if ($id !== null && $slug === null) {
            $nonParentSlug = null;
            $parentMatchSlug = null;
            foreach ($pairs as [$pid, $pslug]) {
                if ($pid !== null && $pslug !== null && (string) $pid === (string) $id) {
                    if (!$isParentPair($pid, $pslug)) {
                        return [$id, $pslug];
                    }
                    $parentMatchSlug ??= $pslug;
                }
                if ($pslug !== null && $pslug !== $parentSlug) {
                    $nonParentSlug ??= $pslug;
                }
            }

            return [$id, $nonParentSlug ?? $parentMatchSlug];
        }
        if ($slug !== null && $id === null) {
            $nonParentId = null;
            $parentMatchId = null;
            foreach ($pairs as [$pid, $pslug]) {
                if ($pid !== null && $pslug !== null && $pslug === $slug) {
                    if (!$isParentPair($pid, $pslug)) {
                        return [$pid, $slug];
                    }
                    $parentMatchId ??= $pid;
                }
                if ($pid !== null && ($parentId === null || (string) $pid !== (string) $parentId)) {
                    $nonParentId ??= $pid;
                }
            }

            return [$nonParentId ?? $parentMatchId, $slug];
        }

        return [$id, $slug];
    }

    /**
     * Whether a multi-verb mutating capability had 100% of its mutating operations refuse on every pass.
     *
     * @param list<string>                $mutatingInSet
     * @param array<string, list<string>> $answers
     */
    private static function allMutatingRefused(array $mutatingInSet, array $answers): bool
    {
        if (\count($mutatingInSet) < 2) {
            return false;
        }
        foreach ($mutatingInSet as $op) {
            $passes = $answers[$op] ?? [];
            if ($passes === [] || \in_array('answered', $passes, true) || \in_array('threw', $passes, true) || \in_array('not found', $passes, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fold recorded pass outcomes into the final exercise receipt.
     *
     * @param list<string>  $operations
     * @param list<string>  $mutating
     * @param ExerciseState $state
     * @param list<string>  $primedBy
     *
     * @return array{exercised: 'ran'|'threw'|'unjudged'|'refused_all', why?: string, operations: int, calls: int, answered?: int, refused?: int, threw?: int, answers?: array<string, list<string>>, thrown?: list<ThrownEntry>, refusals?: list<RefusalEntry>, primed_by?: list<string>, primed_incomplete?: true, seconds?: float, bounds?: array<string, string>}
     */
    private static function tally(array $operations, array $mutating, array $state, float $started, TrialRunner $runner, array $primedBy = [], bool $primedIncomplete = false): array
    {
        $worst = array_map(static fn (array $said): string => \in_array('threw', $said, true) ? 'threw' : (\in_array('refused', $said, true) ? 'refused' : $said[0]), $state['answers']);
        $counts = array_count_values($worst) + ['answered' => 0, 'refused' => 0, 'threw' => 0];
        $mutatingInSet = array_values(array_intersect($operations, $mutating));
        // Only flag dead-on-arrival when NO mutating operation answered on ANY pass (a healthy state
        // machine creates on pass 1 and refuses duplicate creation on pass 2, while transitions refuse
        // on pass 1 and answer on pass 2 — so every op has a refusal in one pass even when healthy).
        $allMutatingRefused = self::allMutatingRefused($mutatingInSet, $state['answers']);
        $exercised = match (true) {
            $state['thrown'] !== [] => 'threw',
            $state['missing'] !== null => 'unjudged',
            $allMutatingRefused => 'refused_all',
            default => 'ran',
        };

        return ['exercised' => $exercised]
            + ($exercised === 'unjudged' ? ['why' => "the trial runner found no operation «{$state['missing']}»"] : [])
            + ($exercised === 'refused_all' ? ['refusals' => array_values(array_intersect_key($state['refusals'], array_flip($mutatingInSet)))] : [])
            + ($primedBy !== [] ? ['primed_by' => array_values(array_unique($primedBy))] : [])
            + ($exercised === 'refused_all' && $primedIncomplete ? ['primed_incomplete' => true] : [])
            + ['operations' => \count($operations), 'calls' => $state['calls'], 'answered' => $counts['answered'], 'refused' => $counts['refused'], 'threw' => $counts['threw'],
                'answers' => $state['answers'], 'thrown' => array_values($state['thrown']), 'seconds' => round(microtime(true) - $started, 1), 'bounds' => $runner->bounds()];
    }

    /**
     * How one call answered, as the runner printed it — and, when it threw, what.
     *
     * Read from the FIELDS the runner writes (`thrown`, `missing`), never from a sentence: an operation that refuses
     * with «Validation: name is required» refused; it did not throw a class named Validation.
     *
     * WHAT WAS THROWN HAS A KIND, so it can be watched by kind and not by reading it: `engine` — an `\Error`, a defect
     * no input excuses; `app` — any other exception, which an operation may mean as a refusal; and two that are not
     * exceptions at all: `fatal` — the process ended without the runner's answer — and `timeout` — the house had to
     * stop it. All four stop the closure (decided by Rod, decisions/0605).
     *
     * @return array{0: 'answered'|'refused'|'threw'|'not found', 1: array{class: string, kind: 'engine'|'app'|'fatal'|'timeout', line: string}|null}
     */
    private static function read(TrialRun $run, int $ceiling): array
    {
        if ($run->exit === 124 || $run->exit === 137) {
            return ['threw', ['class' => 'timeout', 'kind' => 'timeout', 'line' => "no answer within {$ceiling} s: the house stopped it"]];
        }
        $said = $run->output;
        if ($said === null) {
            // A fatal that is no Throwable, or an exit: the process ended and the runner never printed its answer.
            $last = self::line($run->stderr) ?: self::line($run->stdout);

            return ['threw', ['class' => 'fatal', 'kind' => 'fatal', 'line' => $last !== '' ? $last : "the process ended with exit {$run->exit} and no answer"]];
        }
        if (($said['missing'] ?? null) === true) {
            return ['not found', null];
        }
        $thrown = $said['thrown'] ?? null;
        if (\is_array($thrown) && \is_string($thrown['class'] ?? null) && $thrown['class'] !== '') {
            $error = \is_string($said['error'] ?? null) ? $said['error'] : '';
            $message = str_starts_with($error, $thrown['class'] . ': ') ? substr($error, \strlen($thrown['class']) + 2) : $error;

            return ['threw', ['class' => $thrown['class'], 'kind' => ($thrown['engine'] ?? null) === true ? 'engine' : 'app', 'line' => self::line($message)]];
        }
        // «No error», not a literal `ok: true`: most operations answer data and no verdict (greenhouse evidence/0272).
        $refused = (\array_key_exists('ok', $said) && $said['ok'] !== true) || \array_key_exists('error', $said);

        return [$refused ? 'refused' : 'answered', null];
    }

    /**
     * Extract a scalar entity identifier produced by an answering operation during pass 1 so pass 2 can target
     * a real stored row rather than bouncing off dummy-id "not found" refusals (greenhouse evidence/1285).
     */
    public static function extractId(mixed $output): int|string|null
    {
        return ExerciseInput::extractId($output);
    }

    /**
     * Extract a non-empty string slug produced by an answering operation so sibling priming and pass 2 can forward
     * real slugs (such as `org_slug`) alongside entity identifiers.
     */
    public static function extractSlug(mixed $output): ?string
    {
        return ExerciseInput::extractSlug($output);
    }

    /**
     * The input the house calls an operation with: one value of its declared type per REQUIRED input — honoring
     * `enum`, `format`, length and numeric bounds — and nothing else. When pass 1 or sibling priming produced an
     * entity identifier (`$observedId`) or reference values (`$observedValues`, such as `['slug' => 'acme-1']`),
     * subsequent passes substitute them into matching required fields. Read where the call is made, from the
     * declaration as it is there (`resources/exercise-run.php`): an object is the array a handler is handed for one.
     *
     * @param array<string, mixed> $observedValues
     *
     * @return array<string, mixed>
     */
    public static function inputFor(Operation $operation, int|string|null $observedId = null, array $observedValues = []): array
    {
        return ExerciseInput::forOperation($operation, $observedId, $observedValues);
    }

    /**
     * Mutating operations declared by OTHER capabilities in genuine house promotion receipts of `$stream`,
     * keeping the latest promotion per sibling capability.
     *
     * @param list<Event> $stream
     *
     * @return list<string>
     */
    public static function siblingMutatingIn(array $stream, string $capability): array
    {
        return SiblingPriming::fromStream($stream, $capability);
    }

    /**
     * The operations a promotion's receipt says a capability declared — the declaration the house is about to close
     * on, by the seq of that promotion. Read from the stream: the leg's own process booted before any of it landed.
     *
     * @param list<Event> $stream
     *
     * @return list<string>
     */
    public static function declaredAt(array $stream, string $capability, int $seq): array
    {
        return self::namesAt($stream, $capability, $seq, false);
    }

    /**
     * The mutating operations a promotion's receipt says a capability declared at `$seq`.
     *
     * @param list<Event> $stream
     *
     * @return list<string>
     */
    public static function mutatingAt(array $stream, string $capability, int $seq): array
    {
        return self::namesAt($stream, $capability, $seq, true);
    }

    /**
     * Only the first matching declaration at the requested sequence can vouch for a name.
     *
     * @param list<Event> $stream
     *
     * @return list<string>
     */
    private static function namesAt(array $stream, string $capability, int $seq, bool $mutatingOnly): array
    {
        foreach ($stream as $event) {
            if ($event->seq !== $seq || $event->type !== SessionEvent::ToolCalled->value) {
                continue;
            }
            $raw = $event->payload['result'] ?? null;
            foreach (self::rows(\is_string($raw) ? json_decode($raw, true) : null, 'capabilities') as $entry) {
                if (($entry['subject'] ?? null) === $capability) {
                    return self::operationNames(self::rows($entry, 'operations'), $mutatingOnly);
                }
            }
        }

        return [];
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $record, string $field): array
    {
        $rows = \is_array($record) ? ($record[$field] ?? null) : null;

        return \is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * @param list<array<array-key, mixed>> $operations
     *
     * @return list<string>
     */
    private static function operationNames(array $operations, bool $mutatingOnly): array
    {
        $selected = $mutatingOnly ? array_filter($operations, static fn (array $op): bool => ($op['mutating'] ?? null) === true) : $operations;

        return array_values(array_filter(array_column($selected, 'name'), static fn (mixed $name): bool => \is_string($name) && $name !== ''));
    }

    /**
     * Why a capability whose mutating operations all refused is not whole (greenhouse evidence/1287).
     *
     * @param array<string, mixed> $receipt the payload of a receipt that says `refused_all`
     */
    public static function whyAllMutatingRefused(array $receipt): string
    {
        $refusals = self::rows($receipt, 'refusals');
        $primed = \is_array($receipt['primed_by'] ?? null)
            ? array_values(array_filter($receipt['primed_by'], static fn (mixed $p): bool => \is_string($p) && $p !== ''))
            : [];
        if ($primed !== []) {
            if (($receipt['primed_incomplete'] ?? null) === true) {
                return sprintf(
                    'the house ran «%s» on an empty store (seq %d) where all %d mutating operations refused (%s), and primed verification after sibling creator(s) (%s) did not complete cleanly (a declared operation was missing in the primed copy) — fix the capability declarations and mutating operations with implement',
                    self::label($receipt['subject'] ?? null),
                    \is_int($receipt['observation'] ?? null) ? $receipt['observation'] : 0,
                    \count($refusals),
                    self::describe($refusals, false),
                    implode(', ', $primed),
                );
            }

            return sprintf(
                'the house ran «%s» on an empty store and after priming sibling creator(s) (%s) before closing on it (seq %d) and all %d mutating operations still refused (%s) — fix the mutating operations with implement',
                self::label($receipt['subject'] ?? null),
                implode(', ', $primed),
                \is_int($receipt['observation'] ?? null) ? $receipt['observation'] : 0,
                \count($refusals),
                self::describe($refusals, false),
            );
        }

        return sprintf(
            'the house ran «%s» on an empty store before closing on it (seq %d) and all %d mutating operations refused on both passes (%s) — at least one mutating operation must create a record on an empty store instead of requiring pre-seeded rows: fix it with implement',
            self::label($receipt['subject'] ?? null),
            \is_int($receipt['observation'] ?? null) ? $receipt['observation'] : 0,
            \count($refusals),
            self::describe($refusals, false),
        );
    }

    /**
     * The verdict of a leg at its natural end, with the capability it is about to close on RUN first.
     *
     * Only when the verdict would say `verified` over a capability the house has not run — and has not already tried
     * to: one exercise per declaration, whatever it found. The receipt goes into the stream and the verdict is derived
     * again from it. Never called between steps.
     *
     * AND WHAT IT LAST SAW THROW, IT RUNS AGAIN (decided by Rod, 2026-10-09): when the one thing that holds the
     * closure is that the house saw a capability throw and a change landed since ({@see owedBy()}). Once per landing —
     * the receipt it leaves stands until the next one, whatever it found.
     *
     * EVERYTHING THE VERDICT IS ABOUT TO CLOSE ON, AT THIS END: paying that can leave it about to close on something
     * the house has not run either, so it is asked again after each run. Nothing is run twice at one end.
     *
     * @param \Closure(): array<string, mixed>                   $derive   the leg's verdict, from the stream as it stands
     * @param \Closure(string, int): (array<string, mixed>|null) $exercise runs a capability as it was declared at a seq, or
     *                                                                     answers null: this house has nothing to run it with
     *
     * @return array<string, mixed>
     */
    public static function atTheEnd(EventStoreInterface $events, string $sessionId, \Closure $derive, \Closure $exercise): array
    {
        $closure = $derive();
        $done = [];
        while (($owed = self::owedBy($closure)) !== null && ! isset($done[$owed['subject'] . ' ' . $owed['seq']])) {
            $done[$owed['subject'] . ' ' . $owed['seq']] = true;
            $receipt = $exercise($owed['subject'], $owed['seq']);
            if ($receipt === null) {
                break;
            }
            self::record($events, $sessionId, $owed, $receipt);
            $closure = $derive();
        }

        return $closure;
    }

    /**
     * The capability a verdict is about to close on without the house having run it — or null.
     *
     * Two ways to be about to close: the verdict says `verified` over a capability nobody ran (R1); or the ONE thing
     * that holds it is a capability the house last saw throw and has not looked at since a change landed
     * (`houseOwes`, decided 2026-10-09) — one it already tried again and could not run is not owed twice.
     *
     * @param array<string, mixed> $closure
     *
     * @return array{subject: string, seq: int, lastChangeSeq: ?int}|null
     */
    public static function owedBy(array $closure): ?array
    {
        if (\is_array($closure['houseOwes'] ?? null)) {
            foreach (($closure['houseOwes']['holdsAlone'] ?? null) === true && \is_array($closure['houseOwes']['capabilities'] ?? null) ? $closure['houseOwes']['capabilities'] : [] as $one) {
                if (\is_array($one) && ($one['tried'] ?? null) === false && \is_string($one['subject'] ?? null) && \is_int($one['seq'] ?? null)) {
                    return ['subject' => $one['subject'], 'seq' => $one['seq'], 'lastChangeSeq' => \is_int($one['changedAt'] ?? null) ? $one['changedAt'] : null];
                }
            }

            return null;
        }
        $observation = \is_array($closure['derivedFrom'] ?? null) ? ($closure['derivedFrom']['observation'] ?? null) : null;
        if (($closure['verified'] ?? null) !== true || ! \is_array($observation) || ! \is_array($observation['capability'] ?? null)
            || ! \is_string($observation['subject'] ?? null) || ! \is_int($observation['seq'] ?? null)) {
            return null;
        }
        // `why` beside `unjudged` is the house having tried and said what stopped it: it does not try twice.
        if (($observation['capability']['exercised'] ?? null) !== 'unjudged' || isset($observation['capability']['why'])) {
            return null;
        }

        $lastChange = $closure['derivedFrom']['lastChangeSeq'] ?? null;

        return ['subject' => $observation['subject'], 'seq' => $observation['seq'], 'lastChangeSeq' => \is_int($lastChange) ? $lastChange : null];
    }

    /**
     * Append the receipt to the session's own stream, through the raw store as the verdict is
     * ({@see ClosureVerdict::record()}): the reducer skips a fact it does not know, so the session folds unchanged.
     *
     * It says what was run and ON WHAT: the declaration, and the last change the house had taken when it ran. A change
     * that lands later takes the receipt back, whatever it said ({@see HouseObservedClosure}).
     *
     * It is the HOUSE's receipt: it names no seat, it is not a tool call, a trial of the session's or work in the
     * domain, and it moves nothing any reader of those counts.
     *
     * @param array{subject: string, seq: int, lastChangeSeq?: ?int} $declaration the declaration that was run
     * @param array<string, mixed>                                   $exercise    what {@see of()} answered
     */
    public static function record(EventStoreInterface $events, string $sessionId, array $declaration, array $exercise): void
    {
        $events->append(new Event(
            streamId: SessionStore::PREFIX . $sessionId,
            type: self::EVENT,
            payload: ['subject' => $declaration['subject'], 'observation' => $declaration['seq'], 'last_change' => $declaration['lastChangeSeq'] ?? null] + $exercise,
            seq: $events->nextSeq(),
        ));
    }

    /**
     * Why a capability the house ran is not whole — said to the session, which wrote it: the operation, the class of
     * what was thrown and its first line.
     *
     * @param array<string, mixed> $receipt the payload of a receipt that says `threw`
     */
    public static function whyNotWhole(array $receipt): string
    {
        $thrown = self::rows($receipt, 'thrown');
        $of = \is_int($receipt['operations'] ?? null) ? $receipt['operations'] : \count($thrown);

        return sprintf(
            'the house ran «%s» in a trial before closing on it (seq %d) and %d of its %d operation%s threw: %s — an operation that throws is not whole: fix it with implement',
            self::label($receipt['subject'] ?? null),
            \is_int($receipt['observation'] ?? null) ? $receipt['observation'] : 0,
            \count($thrown),
            $of,
            $of === 1 ? '' : 's',
            self::describe($thrown, true),
        );
    }

    /**
     * Render the same bounded sample for refusals and failures.
     *
     * @param list<array<array-key, mixed>> $rows
     */
    private static function describe(array $rows, bool $thrown): string
    {
        $names = array_map(static fn (array $row): string => sprintf(
            $thrown ? '«%1$s» threw %2$s: %3$s' : '«%1$s»: %3$s',
            self::label($row['operation'] ?? null),
            self::label($row['class'] ?? null),
            self::line(self::label($row['line'] ?? null, $thrown ? '' : 'refused')),
        ), array_slice($rows, 0, self::NAMED));

        return implode('; ', \count($rows) > self::NAMED ? [...$names, 'and ' . (\count($rows) - self::NAMED) . ' more'] : $names);
    }

    private static function label(mixed $value, string $fallback = '?'): string
    {
        return \is_string($value) ? $value : $fallback;
    }

    /**
     * Why the house does not close over a capability it last saw throw — said in every form the verdict takes, while a
     * change has landed since and the house has not seen it run ({@see HouseObservedClosure}, decided 2026-10-09). It
     * claims nothing of the house as it is now: only what the house saw, and that it has not looked again.
     *
     * @param array<string, mixed> $last     the receipt that said it threw, with its `seq`
     * @param string|null          $couldNot why the house could not run it again after that change, when it tried
     */
    public static function whyOwed(string $subject, array $last, ?int $changedAt, ?string $couldNot): string
    {
        $thrown = \count(self::rows($last, 'thrown'));
        $of = \is_int($last['operations'] ?? null) ? $last['operations'] : $thrown;

        return sprintf('the house ran «%s» and %d of its %d operation%s threw (seq %d); ', $subject, $thrown, $of, $of === 1 ? '' : 's', \is_int($last['seq'] ?? null) ? $last['seq'] : 0)
            . ($couldNot === null
                ? sprintf('a change landed after that (seq %d) and the house has not run it since', $changedAt ?? 0)
                : sprintf('after the change at seq %d it could not run it again — %s', $changedAt ?? 0, $couldNot))
            . ': it does not close on what it last saw throw';
    }

    /**
     * What the house keeps of a text the session's own code wrote — the first line of what it threw — before it writes
     * it anywhere: a receipt in the ledger, a reason of the verdict, a line said to the session's next leg.
     *
     * KEPT THE WAY THE RESULT OF ANY TOOL IS ({@see SecretRedaction}, as the session gate keeps what a call answered):
     * no value the house holds as a secret. It is text that goes back to the session that wrote it, and the code that
     * threw it ran with the environment the leg has. And a path inside the copy is said as the path it is in the
     * house: where the copy stood is the house's machinery, gone by the time anyone reads the line.
     */
    private static function kept(string $text, string $root, ?string $copy = null): string
    {
        if ($copy !== null) {
            $text = str_replace([$copy . '/', $copy], '', $text);
        }

        return self::line(SecretRedaction::inText($text, $root));
    }

    /** The first line of a text that has any, cut where a reason stops being one. */
    private static function line(string $text): string
    {
        $first = trim(explode("\n", ltrim($text), 2)[0]);

        return mb_strlen($first) > self::LINE ? mb_substr($first, 0, self::LINE) . '…' : $first;
    }
}
