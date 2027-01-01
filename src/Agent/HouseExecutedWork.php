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
use Milpa\Command\Consent\OperationId;
use Milpa\EventStore\Event;

/**
 * The work a session did IN THE HOUSE, read from the receipts of what the house itself executed (greenhouse
 * decisions/0599).
 *
 * ── THE DEBT THIS PAYS, MEASURED (greenhouse evidence/1145 §6) ─────────────────────────────────
 *
 * Three stations of work did what was asked — every act ran in the house, confined, with the seat as principal,
 * and the store ended as expected — and the closure said `verified: false`: «nothing observed served in the
 * house». It looked for something served, and work serves nothing.
 *
 * ── THE HOUSE ALREADY LOOKED, WHEN IT EXECUTED ─────────────────────────────────────────────────
 *
 * Every act of work the domain accepted left `session.operation_executed`, a fact of the house's own that is never
 * read out of what a tool answered (decisions/0588): where it ran, confined, the digests of its state before and
 * after, whether it changed, and who ran it. Nothing is observed again here; those receipts are read.
 *
 * ── WHAT COUNTS ────────────────────────────────────────────────────────────────────────────────
 *
 * - WORK is a receipt whose environment is the house, of a verb of a capability built in the house, that CHANGED
 *   its state. One that left the house as it was did not reach it, whatever the verb answered. A read is not work.
 * - A PERSON'S ADMISSION BOUNDS IT (decisions/0590). A script of work names nothing of the house, so nothing the
 *   goal names can bound it: what bounds the work a seat may do is the admission. An act that ran for a principal
 *   no admission covers is said, and stops the closure. The house is ASKED ({@see of()}); a house that cannot be
 *   asked derives nothing.
 * - NOTHING LEFT HALFWAY. A call of a built verb that was accepted and has no receipt of the house — it ran in a
 *   trial, or only its answer says it ran — stops the closure (decisions/0587). So does a receipt of a trial, a call
 *   refused for an admission a person can give and nobody gave — never admitted, or admitted and SUSPENDED while the
 *   capability is back in works —, and receipts that do not chain: when the state a receipt started from is not the
 *   state the one before left, somebody else changed it in between.
 * - A GRANT LIFTS THE CALL IT WAS GIVEN FOR, however many times it was refused: every refusal of the same tool with
 *   the same arguments that was pending when the person granted. Not another call's, and not one refused afterwards.
 * - AN ACT THE DOMAIN REFUSED DOES NOT STOP IT. Refusing well is working well. It is counted and said.
 * - NOR DOES A REFUSAL THE HOUSE ANSWERED IN A REHEARSAL (decisions/0605, R2 — decided by Rod on 2026-10-09). The
 *   session that wrote a verb may be handed, after the refusal, what its call answered in a copy that is discarded
 *   ({@see OwnVerbRehearsal}). As first built that refusal kept waiting on a person, so a builder that tried nothing
 *   closed and one that tried its own verb did not — the incentive 0605 came to remove. While a capability is in
 *   works no seat uses its verbs, so that call could never have been work in the house: it is a try. BY THE FACT AND
 *   ITS SEQ, nothing else: the house's own `session.own_verb_rehearsed` lifts the refusal it points at, as a
 *   person's grant lifts the one it admitted, and a refusal with no such fact waits as it always did. IT ADDS
 *   NOTHING: a rehearsed call is no act, no work and no receipt — it only stops being a reason. AND IT IS SAID:
 *   `rehearsed`, beside the verdict — how many calls were answered in rehearsal, how many of them were of a verb
 *   that changes state, and that nothing of them was applied.
 *
 * ── WHAT IT DOES NOT PROVE ──────────────────────────────────────────────────────────────────────
 *
 * That what was done is what was asked: the request is in the words of the domain, and the house does not read
 * them. The work says so beside the verdict — `asked: "unjudged"`. For the same reason it cannot tell a try from
 * work that was asked for: a goal that asks to build AND to use closes on what was built, with the use undone. What
 * the house can see it says — `rehearsed`, with `applied: false` — and no more.
 */
final class HouseExecutedWork
{
    /**
     * What the house says when a call of a built verb is refused for an admission A PERSON CAN GIVE (decisions/0590),
     * and what the closure says of that call while nobody has. The key is a phrase of the house's own sentence
     * ({@see MissingAdmission::sentence()}): the stream holds the refusal as it was said, and nothing else of it.
     *
     * THE SUSPENDED ONE WAS MISSING (decided by Rod on 2026-10-09). A seat whose admission is kept and suspended
     * while the capability is back in works (rule 10) is refused in other words, and waits on a person exactly as
     * one nobody ever admitted: a person admits it again. The closure knew two phrases and that sentence says
     * neither, so a session of work could close over a call of a verb that writes, refused and waiting.
     *
     * A WITHDRAWN admission (rule 12) is not here, and nobody decided it should be.
     */
    private const WAITS_ON_A_PERSON = [
        'no person has admitted' => 'for lack of an admission, and nobody has admitted it',
        'no longer covers it' => 'for lack of an admission, and nobody has admitted it',
        'is kept and suspended' => 'because its admission is suspended while its capability is in works, and nobody has admitted it again',
    ];

    /** How many of its acts a fact about a verb names; past this many, it says how many there were and the last. */
    private const MAX_SEQS = 20;

    /**
     * Read the work of a session from its stream.
     *
     * @param list<Event>                      $stream   the session's own stream, in order
     * @param \Closure(string, ?string): ?bool $admitted whether a person's admission covers this operation for this
     *                                                   principal — true or false; null when the operation is no
     *                                                   verb of a capability built in the house. Asked with a null
     *                                                   principal, it only says whether it is such a verb
     *
     * @return array{derived: bool, reasons: list<string>, work: ?array{executed: int, refused_by_the_domain: int, state: list<array{path: string, after: ?string}>, asked: 'unjudged'}, rehearsed: ?array{calls: int, of_verbs_that_change_state: int, applied: false}, verbs: array<string, array{seq: int, ok: bool, admission: string, ran: ?int, missing: list<string>}>}
     */
    public static function of(array $stream, \Closure $admitted): array
    {
        $built = static fn (string $operation): bool => $admitted($operation, null) !== null;
        // seq => the call of a built verb the domain accepted, until the house's receipt of it arrives.
        $accepted = [];
        // seq => a call refused for an admission a person can give — its tool, WHICH call it was (the digest of its
        // arguments, as a grant's own fact names it) and what is said of it — until a person admits it, or the house
        // answers it in a rehearsal for the session that wrote that verb.
        $waiting = [];
        // seq => a refused call of a built verb that CHANGES STATE, whatever its refusal said: a call the domain itself
        // refused, or one refused for a reason nobody waits on, is still one of a verb that writes.
        $refusedWrites = [];
        // The calls the house answered in a rehearsal, and how many of them were of a verb that changes state.
        $rehearsed = $ofWrites = 0;
        // path => [the digest the last receipt left, its seq].
        $state = [];
        $last = null;
        $executed = $refused = $acts = 0;
        $reasons = $outside = $verbs = [];
        foreach ($stream as $event) {
            $payload = $event->payload;
            if ($event->type === GrantedCall::GRANTED) {
                self::liftWaitingByGrant($payload, $waiting);
                continue;
            }
            if ($event->type === OwnVerbRehearsal::EVENT) {
                // BY THE FACT AND ITS SEQ, NOTHING ELSE. The fact is the house's own and points at the refusal it
                // accompanied: that one stops being a reason. It is not an act, and nothing else is read of it.
                $rehearsed++;
                $pointed = $payload['refusal'] ?? null;
                if (\is_int($pointed)) {
                    // What it is counted as is read from the call itself, not from whether the closure was waiting.
                    $ofWrites += isset($refusedWrites[$pointed]) ? 1 : 0;
                    unset($waiting[$pointed]);
                }
                continue;
            }
            if ($event->type === SessionEvent::ToolCalled->value && \is_string($payload['tool'] ?? null) && $built($payload['tool'])) {
                self::recordToolCall($event, $payload['tool'], $refusedWrites, $waiting, $accepted, $acts, $refused, $last);
                continue;
            }
            if ($event->type !== SessionEvent::OperationExecuted->value || !\is_string($payload['environment'] ?? null)
                || !\is_string($payload['operation'] ?? null) || !$built($payload['operation'])) {
                continue;
            }
            self::recordExecution($event, $payload['operation'], $payload['environment'], $admitted, $accepted, $last, $outside, $state, $executed, $verbs, $reasons);
            $last = null;
        }
        self::summarizeUnresolved($outside, $accepted, $waiting, $executed, $acts, $refused, $verbs, $reasons);
        $left = [];
        foreach ($state as $path => $digest) {
            $left[] = ['path' => $path, 'after' => $digest['after']];
        }

        return [
            'derived' => $executed > 0 && $reasons === [],
            'reasons' => $reasons,
            'work' => $executed > 0 ? ['executed' => $executed, 'refused_by_the_domain' => $refused, 'state' => $left, 'asked' => 'unjudged'] : null,
            // What was answered in a rehearsal and is NOT in the house — said beside the verdict, never a reason and
            // never evidence. `applied` is always false: a rehearsal runs in a copy that is discarded.
            'rehearsed' => $rehearsed > 0 ? ['calls' => $rehearsed, 'of_verbs_that_change_state' => $ofWrites, 'applied' => false] : null,
            // Each verb of a built capability the session used: its last act, where it stands and what it lacks.
            'verbs' => $verbs,
        ];
    }

    /**
     * What the closure says of a verb is said of that verb too: where its last act stands, and what it lacks.
     *
     * @param array<string, array{seq: int, ok: bool, admission: string, ran: ?int, missing: list<string>}> $verbs
     * @param list<string>                                                                                  $reasons
     */
    private static function say(
        array &$verbs,
        array &$reasons,
        string $operation,
        int $seq,
        string $admission,
        ?string $reason = null,
        bool $ok = true,
        ?int $ran = null,
    ): void {
        $verb = (new OperationId($operation))->canonical;
        $held = $verbs[$verb]['missing'] ?? [];
        $verbs[$verb] = ['seq' => $seq, 'ok' => $ok, 'admission' => $held !== [] && $reason === null ? $verbs[$verb]['admission'] : $admission,
            'ran' => $ran ?? $verbs[$verb]['ran'] ?? null, 'missing' => $reason === null ? $held : [...$held, $reason]];
        if ($reason !== null) {
            $reasons[] = $reason;
        }
    }

    /**
     * A GRANT LIFTS THE CALL IT WAS GIVEN FOR, EVERY TIME IT WAS REFUSED (decided by Rod on 2026-10-09). A model
     * retries a refused call and a later leg may meet it again; a person grants once, citing one of them — the
     * frontier shows the latest — and nobody can cite the others any more. Only what was pending at grant time.
     *
     * @param array<string, mixed>                                        $payload
     * @param array<int, array{tool: string, call: string, says: string}> $waiting
     */
    private static function liftWaitingByGrant(array $payload, array &$waiting): void
    {
        $named = $payload['seq'] ?? null;
        $tool = $payload['tool'] ?? null;
        $call = $payload['arguments_sha256'] ?? null;
        foreach ($waiting as $seq => $refusal) {
            if ($seq === $named || (\is_string($tool) && \is_string($call) && $refusal['tool'] === $tool && $refusal['call'] === $call)) {
                unset($waiting[$seq]);
            }
        }
    }

    /**
     * @param array<int, true>                                            $refusedWrites
     * @param array<int, array{tool: string, call: string, says: string}> $waiting
     * @param array<int, string>                                          $accepted
     */
    private static function recordToolCall(
        Event $event,
        string $tool,
        array &$refusedWrites,
        array &$waiting,
        array &$accepted,
        int &$acts,
        int &$refused,
        ?int &$last,
    ): void {
        $payload = $event->payload;
        $last = null;
        if (($payload['mutating'] ?? false) !== true) {
            return;
        }
        $result = json_decode(\is_string($payload['result'] ?? null) ? $payload['result'] : '', true);
        if (($payload['ok'] ?? true) !== true) {
            $refusedWrites[$event->seq] = true;
            $said = \is_string($payload['result'] ?? null) ? $payload['result'] : '';
            if (\is_array($result) && ($result['ran_in_house'] ?? null) === true) {
                // THE VERB RAN AND SAID NO: the house records a refusal of the domain as a call that failed, with
                // what it left — nothing. It is an act, and it is not one that changed anything.
                $acts++;
                $refused++;
            } elseif (!\is_array($result)) {
                foreach (self::WAITS_ON_A_PERSON as $phrase => $says) {
                    if (str_contains($said, $phrase)) {
                        $arguments = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
                        $waiting[$event->seq] = ['tool' => $tool, 'call' => ConsentBridge::digest($arguments), 'says' => $says];

                        break;
                    }
                }
            }

            return;
        }
        $acts++;
        $answer = \is_array($result) ? (\is_array($result['output'] ?? null) ? $result['output'] : $result) : [];
        if (($answer['ok'] ?? null) === false) {
            $refused++;

            return;
        }
        $accepted[$event->seq] = $tool;
        $last = $event->seq;
    }

    /**
     * @param \Closure(string, ?string): ?bool                                                              $admitted
     * @param array<int, string>                                                                            $accepted
     * @param array<string, array{string, ?string, list<int>}>                                              $outside
     * @param array<string, array{after: ?string, seq: int}>                                                $state
     * @param array<string, array{seq: int, ok: bool, admission: string, ran: ?int, missing: list<string>}> $verbs
     * @param list<string>                                                                                  $reasons
     */
    private static function recordExecution(
        Event $event,
        string $operation,
        string $environment,
        \Closure $admitted,
        array &$accepted,
        ?int $last,
        array &$outside,
        array &$state,
        int &$executed,
        array &$verbs,
        array &$reasons,
    ): void {
        $payload = $event->payload;
        if ($last !== null && (new OperationId($operation))->is($accepted[$last])) {
            unset($accepted[$last]);
        }
        if ($environment !== 'house') {
            self::say($verbs, $reasons, $operation, $event->seq, 'only_in_a_trial', "«{$operation}» ran in a {$environment}, not in the house (seq {$event->seq}): a rehearsal is not work");

            return;
        }
        $principal = \is_array($payload['executed_by'] ?? null) && ($payload['executed_by']['verified'] ?? false) === true
            && \is_string($payload['executed_by']['principal'] ?? null) ? $payload['executed_by']['principal'] : null;
        if ($admitted($operation, $principal) !== true) {
            // ONE VERB FOR ONE PRINCIPAL IS ONE FACT, with every seq it ran at (greenhouse evidence/1324): a person
            // admits it once. Said once per act, the same admission filled a verdict and pushed the others out.
            $outside[$operation . "\0" . $principal] ??= [$operation, $principal, []];
            $outside[$operation . "\0" . $principal][2][] = $event->seq;

            return;
        }
        if (($payload['changed'] ?? null) !== true) {
            return;
        }
        self::say($verbs, $reasons, $operation, $event->seq, 'admitted', ran: $event->seq);
        $executed++;
        self::recordStateChain($payload['state'] ?? null, $operation, $event->seq, $state, $verbs, $reasons);
    }

    /**
     * @param array<string, array{after: ?string, seq: int}>                                                $state
     * @param array<string, array{seq: int, ok: bool, admission: string, ran: ?int, missing: list<string>}> $verbs
     * @param list<string>                                                                                  $reasons
     */
    private static function recordStateChain(
        mixed $entries,
        string $operation,
        int $seq,
        array &$state,
        array &$verbs,
        array &$reasons,
    ): void {
        foreach (\is_array($entries) ? $entries : [] as $one) {
            if (!\is_array($one) || !\is_string($one['path'] ?? null)) {
                continue;
            }
            $before = \is_string($one['before'] ?? null) ? $one['before'] : null;
            if (isset($state[$one['path']]) && $state[$one['path']]['after'] !== $before) {
                self::say($verbs, $reasons, $operation, $seq, 'admitted', "the state at «{$one['path']}» was changed by someone else between the acts at seq {$state[$one['path']]['seq']} and seq {$seq}");
            }
            $state[$one['path']] = ['after' => \is_string($one['after'] ?? null) ? $one['after'] : null, 'seq' => $seq];
        }
    }

    /**
     * @param array<string, array{string, ?string, list<int>}>                                              $outside
     * @param array<int, string>                                                                            $accepted
     * @param array<int, array{tool: string, call: string, says: string}>                                   $waiting
     * @param array<string, array{seq: int, ok: bool, admission: string, ran: ?int, missing: list<string>}> $verbs
     * @param list<string>                                                                                  $reasons
     */
    private static function summarizeUnresolved(
        array $outside,
        array $accepted,
        array $waiting,
        int $executed,
        int $acts,
        int $refused,
        array &$verbs,
        array &$reasons,
    ): void {
        foreach ($outside as [$operation, $principal, $seqs]) {
            self::say($verbs, $reasons, $operation, $seqs[\count($seqs) - 1], 'not_admitted', "«{$operation}» ran in the house for «" . ($principal ?? 'nobody the house verified')
                . '» outside any admission (' . (\count($seqs) > self::MAX_SEQS ? \count($seqs) . ' times, the last at seq ' . $seqs[\count($seqs) - 1] : 'seq ' . implode(', ', $seqs))
                . '): only work a person admitted closes');
        }
        foreach ($accepted as $seq => $tool) {
            self::say($verbs, $reasons, $tool, $seq, 'without_a_receipt', "«{$tool}» was accepted and the house has no receipt of having run it (seq {$seq}): only what the house executed is work");
        }
        foreach ($waiting as $seq => $refusal) {
            self::say($verbs, $reasons, $refusal['tool'], $seq, 'waiting_on_a_person', "a call of «{$refusal['tool']}» was refused {$refusal['says']} (seq {$seq})", false);
        }
        if ($executed === 0 && $reasons === [] && $acts > 0 && $refused === $acts) {
            $reasons[] = "the work of this session changed nothing the house keeps: {$acts} act" . ($acts === 1 ? '' : 's') . ', all refused by the domain';
        }
    }

    /**
     * The house's reading of WHAT A PERSON ADMITTED, as {@see of()} asks it: whether an admission covers an operation
     * for a principal — and null when the operation is no verb of a capability built in the house. It is the judge the
     * gate itself asks (decisions/0590), so the closure and the gate cannot disagree on what was admitted. A principal
     * that is no seat of this house holds no admission: its work is bounded by nothing a person approved.
     *
     * @return \Closure(string, ?string): ?bool
     */
    public static function admittedBy(CapabilityAdmissions $admissions): \Closure
    {
        return static function (string $operation, ?string $principal) use ($admissions): ?bool {
            $verb = $admissions->verb($operation);
            if ($verb === null) {
                return null;
            }
            $seat = $admissions->seatOf($principal);

            return $seat !== null
                && ($admissions->hasWildcardScope($seat) || $admissions->missingFor($seat, $verb) === null);
        };
    }

    /**
     * The calls of a stream that are WORK IN THE HOUSE: the seq of each tool call whose receipt says the house ran it.
     * Work changes the state a verb keeps, not what the house declares or serves (decisions/0599, question 3).
     *
     * @param list<Event> $stream
     *
     * @return array<int, true>
     */
    public static function calls(array $stream): array
    {
        $calls = [];
        $last = null;
        foreach ($stream as $event) {
            if ($event->type === SessionEvent::ToolCalled->value) {
                $last = \is_string($event->payload['tool'] ?? null) ? ['seq' => $event->seq, 'tool' => $event->payload['tool']] : null;
            } elseif ($event->type === SessionEvent::OperationExecuted->value && $last !== null
                && ($event->payload['environment'] ?? null) === 'house' && \is_string($event->payload['operation'] ?? null)
                && (new OperationId($event->payload['operation']))->is($last['tool'])) {
                $calls[$last['seq']] = true;
            }
        }

        return $calls;
    }
}
