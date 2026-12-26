<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\Session;
use Milpa\EventStore\Event;

/**
 * What holds a closure, by objective: when each last changed, where that change is, and what a judge said of it.
 *
 * ── THE DEBT THIS PAYS, MEASURED (greenhouse evidence/1324 §4) ──────────────────────────────────
 *
 * Three builds ended unverified and could not say what to verify again. One verdict spelled the same missing admission
 * out fourteen times and counted eleven other facts; another named fifteen classes and counted nine.
 *
 * ── AN OBJECTIVE IS WHAT THE RECORD NAMES ───────────────────────────────────────────────────────
 *
 * A todo, a capability the house owes a look, a verb it ran, a class the session touched — and `session` for what is
 * about none of them. Not the sentences of the ask: read on those same three sessions, not one of the ten objectives
 * written as prose named an artifact, so joining them here would have invented the relation.
 *
 * ── IT SAYS, AND DECIDES NOTHING ────────────────────────────────────────────────────────────────
 *
 * {@see ClosureVerdict} decides; `missing` carries its reasons word for word, every one of them, and an objective with
 * an empty `missing` holds nothing. `admission` is where the last change that succeeded is — in the house, or only in a
 * trial — and, for a verb, whether a person admitted it. A judge that spoke inside a trial is said as that —
 * `in_a_trial`, with its words — and not as a verification, until the bytes it judged land
 * ({@see PromotedVerifications}): then it is `current`, or `superseded` with the change that took it back.
 */
final class ClosureSummary
{
    /** Reasons name facts, they do not dump them: past this many, the rest is counted. */
    private const MAX_REASONS = 16;

    /** @var array<string, list<string>> what each objective lacks, by kind and key */
    private array $missing = [];

    /** @var array<string, string> the reason that says so => the artifact without a current verification */
    private array $unverified = [];

    /** Say what an objective lacks, and hand the reason back for the verdict's own list. */
    public function lacks(string $kind, string|int $key, string $reason): string
    {
        $this->missing["{$kind}:{$key}"][] = $reason;

        return $reason;
    }

    /** The one reason a session repeats once per class it wrote. */
    public function unverified(int $key, string $artifact): string
    {
        $reason = "artifact {$artifact} has no current verification";
        $this->unverified[$reason] = $artifact;

        return $this->lacks('artifact', $key, $reason);
    }

    /**
     * The reasons as the verdict says them: the classes without a verification in one fact when there is no room for one
     * each, and what still does not fit, counted.
     *
     * @param list<string> $reasons
     *
     * @return list<string>
     */
    public function bounded(array $reasons): array
    {
        if (\count($reasons) > self::MAX_REASONS && \count($this->unverified) > 1) {
            $together = \count($this->unverified) . ' artifacts have no current verification: ' . implode(', ', $this->unverified);
            $reasons = array_values(array_unique(array_map(fn (string $reason): string => isset($this->unverified[$reason]) ? $together : $reason, $reasons)));
        }
        if (\count($reasons) > self::MAX_REASONS) {
            $overflow = \count($reasons) - (self::MAX_REASONS - 1);
            $reasons = [...\array_slice($reasons, 0, self::MAX_REASONS - 1), "… and {$overflow} more recorded facts"];
        }

        return $reasons;
    }

    /**
     * One row per objective, and every reason in one of them.
     *
     * @param array<array-key, array<string, mixed>>                                                          $artifacts the work state's own entries, by the key they were judged under
     * @param list<Event>|null                                                                                $stream
     * @param (\Closure(string, array<string, mixed>): ?bool)|null                                            $lasting
     * @param array<string, array{seq: int, ok: bool, admission: string, ran: ?int, missing: list<string>}>   $verbs     {@see HouseExecutedWork::of()}
     * @param list<array{subject: string, seq: int, threwAt: int, changedAt: ?int, tried: bool, why: string}> $owed
     * @param list<string>                                                                                    $reasons   every reason, before any is folded or counted
     *
     * @return list<array{objective: string, kind: string, lastChange: ?array<string, mixed>, admission: ?string, verification: array<string, mixed>, missing: list<string>}>
     */
    public function objectives(Session $session, array $artifacts, ?array $stream, ?\Closure $lasting, array $verbs, array $owed, array $reasons): array
    {
        [$classes, $changes] = $this->artifacts($artifacts, $stream ?? [], $lasting);
        $rows = $this->todos($session, $stream ?? [], $changes);
        foreach ($owed as $one) {
            $rows[] = self::row($one['subject'], 'capability', $one['changedAt'] === null ? null : ['seq' => $one['changedAt']], 'in_the_house', ['state' => 'red', 'seq' => $one['threwAt']], [$one['why']]);
        }
        foreach ($verbs as $operation => $verb) {
            $rows[] = self::row(
                $operation,
                'work',
                ['seq' => $verb['seq'], 'operation' => $operation, 'ok' => $verb['ok']],
                $verb['admission'],
                $verb['ran'] === null ? ['state' => 'missing'] : ['state' => 'current', 'seq' => $verb['ran'], 'operation' => $operation],
                $verb['missing'],
            );
        }
        array_push($rows, ...$classes);
        $rest = array_values(array_diff($reasons, ...array_column($rows, 'missing')));
        if ($rest !== []) {
            $rows[] = self::row('session', 'session', null, null, ['state' => 'missing'], $rest);
        }

        return $rows;
    }

    /**
     * @param array<array-key, array<string, mixed>>               $artifacts
     * @param list<Event>                                          $stream
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting
     *
     * @return array{list<array{objective: string, kind: string, lastChange: ?array<string, mixed>, admission: ?string, verification: array<string, mixed>, missing: list<string>}>, array<string, ?array<string, mixed>>} the rows, and the last change of the classes each todo names
     */
    private function artifacts(array $artifacts, array $stream, ?\Closure $lasting): array
    {
        $calls = LandedCalls::of($stream, $lasting);
        $results = [];
        foreach ($stream as $event) {
            $results[$event->seq] = $event->payload['result'] ?? null;
        }
        $rows = $byTodo = [];
        foreach ($artifacts as $key => $entry) {
            $change = $made = null;
            foreach ($entry['attempts'] ?? [] as $attempt) {
                if (($attempt['mutating'] ?? false) === true && ($attempt['awaitingConfirmation'] ?? null) !== true) {
                    $change = ['seq' => $attempt['seq'], 'operation' => $attempt['operation'], 'ok' => $attempt['succeeded']];
                    $made = $attempt['succeeded'] ? $change : $made;
                }
            }
            if ($change === null && $entry['verification'] === null) {
                continue;
            }
            foreach ($entry['todos'] ?? [] as $todo) {
                $byTodo[$todo] = $change !== null && $change['seq'] > ($byTodo[$todo]['seq'] ?? 0) ? $change : ($byTodo[$todo] ?? null);
            }
            $rows[] = self::row(
                (string) ($entry['artifact']['value'] ?? '?'),
                'artifact',
                $change,
                match ($made === null ? null : $calls->reached($made['seq'])) {
                    true => 'in_the_house',
                    false => 'only_in_a_trial',
                    null => null,
                },
                self::judged($entry, $made, $results),
                $this->missing["artifact:{$key}"] ?? [],
            );
        }

        return [$rows, $byTodo];
    }

    /**
     * What a judge said of a class: its verdict as the record holds it, or its words inside the trial that wrote it.
     *
     * @param array<string, mixed>                              $entry
     * @param array{seq: int, operation: string, ok: bool}|null $made
     * @param array<int, mixed>                                 $results
     *
     * @return array<string, mixed>
     */
    private static function judged(array $entry, ?array $made, array $results): array
    {
        if (\is_array($entry['promoted'] ?? null)) {
            return $entry['promoted'];
        }
        $verdict = $entry['verification'];
        if (\is_array($verdict)) {
            $state = $verdict['verified'] === true ? ($entry['state'] === 'verified' ? 'current' : 'superseded') : 'red';

            return ['state' => $state, 'seq' => $verdict['seq'], 'operation' => $verdict['operation']];
        }
        $result = $made === null ? null : ($results[$made['seq']] ?? null);
        $result = \is_string($result) ? json_decode($result, true) : null;
        $said = \is_array($result) && LandedCalls::keptInATrial($result) ? ($result['output'] ?? null) : null;
        if ($made === null || !\is_array($said) || ($said['ok'] ?? null) !== true
            || (!\is_string($said['verified'] ?? null) && ($said['verify']['ok'] ?? null) !== true)) {
            return ['state' => 'missing'];
        }

        return ['state' => 'in_a_trial', 'seq' => $made['seq'], 'operation' => $made['operation']]
            + (\is_string($said['verified'] ?? null) ? ['says' => $said['verified']] : []);
    }

    /**
     * @param list<Event>                          $stream
     * @param array<string, ?array<string, mixed>> $changes the last change of the classes each todo names
     *
     * @return list<array{objective: string, kind: string, lastChange: ?array<string, mixed>, admission: ?string, verification: array<string, mixed>, missing: list<string>}>
     */
    private function todos(Session $session, array $stream, array $changes): array
    {
        $recorded = [];
        foreach ($stream as $event) {
            if ($event->type === 'session.evidence_recorded' && \is_string($event->payload['todo'] ?? null)) {
                $recorded[$event->payload['todo']] = ['seq' => $event->seq, 'reference' => $event->payload['reference'] ?? null];
            }
        }
        $open = array_column($session->pendingTodos(), 'id');
        $rows = [];
        foreach ($session->todos as $todo) {
            $change = $changes[$todo->id] ?? null;
            $missing = [...($this->missing["todo:{$todo->id}"] ?? []), ...(\in_array($todo->id, $open, true) ? ["todo {$todo->id} is open"] : [])];
            $evidence = $session->isDoneVerified($todo->id) ? ($recorded[$todo->id] ?? []) : null;
            $state = match (true) {
                $evidence === null => 'missing',
                $missing !== [] => 'red',
                default => ($change['seq'] ?? 0) > ($evidence['seq'] ?? \PHP_INT_MAX) ? 'superseded' : 'current',
            };
            $rows[] = self::row($todo->text, 'todo', $change, null, ['state' => $state] + ($evidence ?? []), $missing);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed>|null $lastChange
     * @param array<string, mixed>      $verification
     * @param list<string>              $missing
     *
     * @return array{objective: string, kind: string, lastChange: ?array<string, mixed>, admission: ?string, verification: array<string, mixed>, missing: list<string>}
     */
    private static function row(string $objective, string $kind, ?array $lastChange, ?string $admission, array $verification, array $missing): array
    {
        return ['objective' => $objective, 'kind' => $kind, 'lastChange' => $lastChange, 'admission' => $admission, 'verification' => $verification, 'missing' => $missing];
    }
}
