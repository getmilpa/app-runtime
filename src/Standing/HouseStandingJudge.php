<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Standing;

use Milpa\AppRuntime\Identity\IdentityKey;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Command\Standing\Canonical;
use Milpa\Command\Standing\GrantCondition;
use Milpa\Command\Standing\GrantStanding;
use Milpa\Command\Standing\GrantState;
use Milpa\Command\Standing\StandingCall;
use Milpa\Command\Standing\StandingCheck;
use Milpa\Command\Standing\StandingJudge;
use Milpa\Command\Standing\StandingVerdict;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\SignatureVerifier;
use Milpa\ToolRuntime\PolicyGate;

/**
 * THE HOUSE'S JUDGE OF STANDING GRANTS: before a seat's act, it reads the book at that moment and
 * refuses or lets pass (greenhouse decisions/0613 stage 3, decisions/0615).
 */
final class HouseStandingJudge
{
    /** Where a context says what was lent to it for the asking, and for which tool — so it can be taken back. */
    public const LENT = 'standing.lent';

    /**
     * How many refusals of one seat under one grant the book keeps in a row, with nothing but refusals written since
     * the first of them ({@see self::refused()}).
     */
    public const REFUSALS_KEPT = 32;

    /** What the last refusal the book keeps of a seat under a grant says, so that a reader knows the rest are not there. */
    public const REFUSALS_END = 'refusals of this seat under this grant are not written after this one, until a line is written that gives a grant, stops, lifts or withdraws this one, or says a falsifier fired';

    /** What the house says to a writer it will not run an instrument or a watcher for, nor lend an act — {@see self::overspent()}. */
    public const BUDGET_SPENT = '«%1$s» spent its budget: it left %2$d lines in the book since a person last lifted its stop — receipts, signs of a watcher, acts it was lent, refusals. The house will not run an instrument or a watcher for it, nor lend it an act, until a person lifts this stop (standing:reinstate --writer=%1$s --suspension=%3$s --sign). A no or a «fired» it has not yet said does not run — nothing is dropped, because nothing was measured; a key may still stop a grant it watches.';

    /** How many signs of calm of one key the book keeps in one window of a falsifier (a proposal, not decided). */
    public const SIGNS_A_WINDOW = 4;

    /** What a receipt says of its instrument when the operation that measured belongs to no unit the house can pin. */
    public const NOT_PINNED = 'not pinned';

    /** How many bytes of the arguments of a call a line keeps as they came (a proposal, not decided). */
    public const ARGUMENTS_KEPT = 256;

    private readonly StandingBookRecorder $recorder;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock the moment of the act; the wall clock when none is handed in
     */
    public function __construct(
        private readonly string $root,
        private readonly ?SignatureVerifier $verifier = null,
        private readonly ?\Closure $clock = null,
    ) {
        $this->recorder = new StandingBookRecorder($this->root, $this->book(...), $this->now(...));
    }

    /** A fresh reading of the book, or `null` in a house where nobody ever granted anything. */
    public function book(): ?StandingBook
    {
        return StandingLedger::forRoot($this->root)->exists() ? StandingBook::forRoot($this->root, $this->verifier) : null;
    }

    /**
     * The words of this operation a seat lacks and is lent FOR THE GATE'S QUESTION about one call.
     *
     * @return list<string>
     */
    public function lends(ToolContext $context, Operation $operation, ?StandingDecision $decision): array
    {
        if ($decision?->lendable !== true || $context->hasScope('*')) {
            return [];
        }

        return self::words($context, $operation);
    }

    /**
     * Whether this tool is OFFERED to a seat for the asking: some grant in force and verified lends to it and names
     * the operation.
     *
     * @param \Closure(OperationId|string): ?Operation     $operationNamed the catalogue, asked for the instruments a grant names
     * @param (\Closure(OperationId|string): ?string)|null $answeredTwice  the catalogue, asked why a name is one two operations answer to
     *
     * @return list<string>
     */
    public function offers(ToolContext $context, Operation $operation, \Closure $operationNamed, ?\Closure $answeredTwice = null): array
    {
        $seat = self::seatOf($context);
        $book = $seat === null || $context->hasScope('*') ? null : $this->book();
        if ($seat === null || $book === null) {
            return [];
        }
        $named = false;
        foreach ($book->documents() as $grant) {
            $named = $named || ($grant->lendsTo($seat) && $grant->namesOperation($operation->name));
        }
        if (!$named) {
            return [];
        }
        $now = $this->now();
        foreach ($book->records() as $record) {
            if ($record->grant->lendsTo($seat) && $record->grant->namesOperation($operation->name) && $this->faultOf($record, $operation, $operationNamed, $answeredTwice) === null && $record->inForceAt($now)) {
                return self::words($context, $operation);
            }
        }

        return [];
    }

    /**
     * The words of an operation this caller lacks, as far as they can be lent at all.
     *
     * @return list<string>
     */
    private static function words(ToolContext $context, Operation $operation): array
    {
        return array_values(array_diff(GrantableOperation::lendable($operation), $context->scopes));
    }

    /**
     * The house's answer about this call — or `null`: no grant has anything to do with it, and nothing changes.
     *
     * @param array<string, mixed>                         $arguments
     * @param \Closure(OperationId|string): ?Operation     $operationNamed the catalogue, asked for the instruments a grant names
     * @param (\Closure(OperationId|string): ?string)|null $answeredTwice  the catalogue, asked why a name is one two
     *                                                                     operations answer to ({@see self::faultOf()})
     */
    public function decide(ToolContext $context, Operation $operation, array $arguments, \Closure $operationNamed, ?\Closure $answeredTwice = null): ?StandingDecision
    {
        $seat = self::seatOf($context);
        $book = $seat === null ? null : $this->book();
        if ($seat === null || $book === null) {
            return null;
        }
        $call = new StandingCall(
            $operation->name,
            $arguments,
            $seat,
            $operation->actsOnDigest($arguments),
            $operation->ceilingForCall($arguments),
            $this->now(),
        );
        $fault = $book->ledger()->fault();
        if ($fault !== null) {
            return $context->hasScope(StandingBook::AUTHORITY) ? null : new StandingDecision($call, stopped: self::unverified($fault));
        }
        $concerned = false;
        foreach ($book->documents() as $grant) {
            $concerned = $concerned || ($grant->lendsTo($seat) && $grant->namesOperation($operation->name));
        }
        if (!$concerned) {
            return null;
        }

        $receipts = $book->receipts();
        $held = [];
        $records = [];
        foreach ($book->records() as $record) {
            if (!$record->grant->lendsTo($seat) || !$record->grant->namesOperation($operation->name)) {
                continue;
            }
            $instruments = [];
            foreach ($record->grant->conditions as $condition) {
                $pinned = $record->instruments[$condition->by->operation->canonical] ?? null;
                if ($pinned !== null) {
                    $instruments[$condition->by->operation->canonical] = $pinned;
                }
            }
            $unhonoured = $this->faultOf($record, $operation, $operationNamed, $answeredTwice);
            if ($unhonoured === null && $record->state === GrantState::InForce) {
                $outlived = $this->outlived($record, $operation, $operationNamed);
                if ($outlived !== null) {
                    return new StandingDecision($call, stopped: $outlived);
                }
            }
            $held[] = [
                'grant' => $record->grant,
                'standing' => new GrantStanding($record->state, $record->because, $unhonoured, $record->watcherSignalAt, $receipts, $instruments, recordFault: $fault),
            ];
            $records[$record->grant->id] = $record;
        }
        $answer = StandingJudge::among($held, $call, $fault);

        if ($answer === null) {
            return $this->governedUnderDoubt($context, $operation, $call, $held, $records) ?? new StandingDecision($call);
        }
        if ($answer['grant'] === null) {
            return new StandingDecision($call, stopped: $answer['verdict']->sentence);
        }
        $verdict = $answer['verdict'];
        $stands = $verdict->passes() || !\in_array($verdict->failed, [StandingCheck::Signature, StandingCheck::InForce], true);

        return new StandingDecision($call, $records[$answer['grant']->id], $verdict, lendable: $stands);
    }

    /**
     * Refuse a call no grant names exactly when the seat holds the word on its own and an in-force grant may name it.
     *
     * @param list<array{grant: \Milpa\Command\Standing\StandingGrant, standing: GrantStanding}> $held
     * @param array<string, GrantRecord>                                                         $records
     */
    private function governedUnderDoubt(ToolContext $context, Operation $operation, StandingCall $call, array $held, array $records): ?StandingDecision
    {
        if (!(new PolicyGate())->authorizeScopes(self::withoutLent($context), $operation->name, $operation->scopes)->allowed) {
            return null;
        }
        foreach ($held as ['grant' => $grant, 'standing' => $standing]) {
            if ($standing->signatureFault !== null || !$records[$grant->id]->inForceAt($call->at) || !StandingJudge::mayBeNaming($grant, $call)) {
                continue;
            }

            return new StandingDecision($call, $records[$grant->id], StandingVerdict::refuse(StandingCheck::Named, 'named_under_doubt', \sprintf(
                'Standing grant «%1$s» is in force and may be the one that names this call: it lends to this seat and covers `%2$s`, and the call does not say, beyond doubt, another value for what it fixes. What a grant may be naming is not done on a seat\'s own word: its conditions would be left behind. Say each argument «%1$s» fixes as it fixes it, and the call is judged under that grant; or say another value for one of them — of the same kind, spelled as a grant spells it — and the call is this seat\'s own.',
                $grant->id,
                Canonical::short($call->operation->forCli()),
            )));
        }

        return null;
    }

    /**
     * The house's refusal of this caller because of THE BOOK ITSELF — it does not verify, and the caller is a seat —
     * or `null`: the book is whole, there is none, or the caller is not one it stops.
     */
    public function stops(ToolContext $context): ?string
    {
        if (self::seatOf($context) === null || $context->hasScope(StandingBook::AUTHORITY)) {
            return null;
        }
        $fault = $this->book()?->ledger()->fault();

        return $fault === null ? null : self::unverified($fault);
    }

    private static function unverified(string $fault): string
    {
        return \sprintf(
            'The book of standing grants does not verify (%s), so this house cannot tell what any grant in it names. Nothing runs for a seat until a person has looked at it and repaired it.',
            $fault,
        );
    }

    /**
     * Why a grant is not honoured for this operation right now — its own signature, or the operation it covers — or `null`.
     *
     * @param \Closure(OperationId|string): ?Operation     $operationNamed the catalogue, asked for the instruments a grant names
     * @param (\Closure(OperationId|string): ?string)|null $answeredTwice
     */
    private function faultOf(GrantRecord $record, Operation $operation, \Closure $operationNamed, ?\Closure $answeredTwice = null): ?string
    {
        if ($record->fault !== null) {
            return $record->fault;
        }
        if ($answeredTwice !== null) {
            $named = [new OperationId($operation->name), ...array_map(static fn (GrantCondition $condition): OperationId => $condition->by->operation, $record->grant->conditions), $record->grant->falsifier->watcher->operation];
            foreach ($named as $name) {
                $twice = $answeredTwice($name);
                if ($twice !== null) {
                    return $twice . ' — no grant is honoured over that name until one of them takes another';
                }
            }
        }
        $ungrantable = GrantableOperation::refusal($operation);
        if ($ungrantable !== null) {
            return $ungrantable . ' — it is not an operation a grant may lend any more';
        }
        $identity = new OperationId($operation->name);
        if (($record->operations[$identity->canonical] ?? null) !== OperationPin::of($operation, $this->root)) {
            return \sprintf('`%s` is not the operation it was when this grant was given: its declaration or its code changed since', $identity->forCli());
        }
        $watched = $record->grant->falsifier;
        $asked = array_map(static fn (GrantCondition $condition): array => [$condition->by->operation, \sprintf('which measures condition «%s»', $condition->name)], $record->grant->conditions);
        $asked[] = [$watched->watcher->operation, \sprintf('which watches falsifier «%s»', $watched->name)];
        foreach ($asked as [$named, $role]) {
            $today = $operationNamed($named);
            if ($today === null || ($record->instruments[$named->canonical] ?? null) !== OperationPin::of($today, $this->root)) {
                return \sprintf(
                    '`%s`, %s, %s — what a grant is measured and watched by is the operation it was given over, never whatever holds its name today',
                    $named->forCli(),
                    $role,
                    $today === null ? 'is not in this house any more' : 'is not the operation it was when this grant was given: its declaration or its code changed since',
                );
            }
        }

        return null;
    }

    /**
     * Refuse when an operation, condition instrument, or watcher changed on disk after this process started.
     *
     * @param \Closure(OperationId|string): ?Operation $operationNamed
     */
    private function outlived(GrantRecord $record, Operation $operation, \Closure $operationNamed): ?string
    {
        $asked = [[$operation, '']];
        foreach ($record->grant->conditions as $condition) {
            $asked[] = [$operationNamed($condition->by->operation), \sprintf(', which measures condition «%s»,', $condition->name)];
        }
        $asked[] = [$operationNamed($record->grant->falsifier->watcher->operation), \sprintf(', which watches falsifier «%s»,', $record->grant->falsifier->name)];
        foreach ($asked as [$named, $as]) {
            $dated = $named === null ? null : OperationPin::changedSinceThisProcessStarted($named, $this->root);
            if ($named !== null && $dated !== null) {
                return \sprintf(
                    'Standing grant «%s» names this call, and this process does not speak for it: `%s`%s changed after this process started (`%s` is dated in the second it started, or later), and a process answers with the code it loaded. Start this process again — a leg, a server; at a terminal, run the command again. Nothing is lent by this one.',
                    $record->grant->id,
                    (new OperationId($named->name))->forCli(),
                    $as,
                    $dated,
                );
            }
        }

        return null;
    }

    /**
     * Why this judge does not honour a grant today, for each operation it covers that it does not honour.
     *
     * @param \Closure(OperationId|string): ?Operation     $operationNamed
     * @param (\Closure(OperationId|string): ?string)|null $answeredTwice
     *
     * @return array<string, string> the operation, as typed at a terminal => the sentence
     */
    public function notHonoured(GrantRecord $record, \Closure $operationNamed, ?\Closure $answeredTwice = null): array
    {
        $why = [];
        foreach ($record->grant->covers as $act) {
            $operation = $operationNamed($act->operation);
            $fault = $operation === null
                ? $record->fault ?? \sprintf('`%s` is not in this house any more', $act->operation->forCli())
                : $this->faultOf($record, $operation, $operationNamed, $answeredTwice);
            if ($fault !== null) {
                $why[$act->operation->forCli()] = $fault;
            }
        }

        return $why;
    }

    /**
     * The judgment again, with the book locked, and — when it still passes — the line that says the house lets this
     * act pass, written under that same lock.
     *
     * @param array<string, mixed>                         $arguments
     * @param \Closure(OperationId|string): ?Operation     $operationNamed
     * @param (\Closure(OperationId|string): ?string)|null $answeredTwice
     *
     * @throws \RuntimeException when the book cannot be written
     */
    public function absorbing(ToolContext $context, Operation $operation, array $arguments, \Closure $operationNamed, ?\Closure $answeredTwice = null): ?StandingDecision
    {
        return $this->recorder->absorbing(
            $context,
            fn (): ?StandingDecision => $this->decide($context, $operation, $arguments, $operationNamed, $answeredTwice),
        );
    }

    /**
     * After an absorbed act ran: was what it acted on what was judged? If not, the grant is suspended.
     *
     * @throws \RuntimeException when the swap was seen and the suspension could not be written
     */
    public function absorbed(StandingDecision $decision, Operation $operation, mixed $result, bool $returned): void
    {
        $this->recorder->absorbed($decision, $operation, $result, $returned);
    }

    /**
     * Write down a refusal of a call that a grant names. A book that cannot be written does not turn a refusal into a pass.
     */
    public function refused(StandingDecision $decision): void
    {
        $this->recorder->refused($decision);
    }

    /**
     * Check whether the writer spent its line budget, recording its stop once under the lock.
     */
    public function overspent(?ToolContext $context): ?string
    {
        return $this->recorder->overspent($context);
    }

    /**
     * What the house must note about a call BEFORE it runs, when some grant describes it as measuring or watching.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{measures: bool, refutes: bool, watches: bool, stops: bool, subject: ?string}|null
     */
    public function witnessing(Operation $operation, array $arguments): ?array
    {
        return $this->recorder->witnessing($operation, $arguments);
    }

    /**
     * Write down what a measuring or a watching operation just answered.
     *
     * @param array{measures: bool, refutes: bool, watches: bool, stops: bool, subject: ?string} $noted
     * @param array<string, mixed>                                                               $arguments
     *
     * @throws \RuntimeException when the house saw something and could not write it down
     */
    public function witnessed(array $noted, Operation $operation, array $arguments, mixed $result, ?ToolContext $context, bool $here): void
    {
        $this->recorder->witnessed($noted, $operation, $arguments, $result, $context, $here);
    }

    /**
     * Count prior refusals for this seat under this grant in the kept ledger window, or null when duplicated or capped.
     *
     * @internal
     *
     * @param list<array{type: string, at: string, prev: ?string, hash: string, data: array<string, mixed>}> $entries
     * @param array<string, mixed>                                                                           $line
     */
    public static function refusalsKept(array $entries, array $line, string $same): ?int
    {
        return StandingBookRecorder::refusalsKept($entries, $line, $same);
    }

    /**
     * Whether this key recorded an identical sign of calm within a quarter of the shortest matching falsifier window.
     *
     * @internal
     *
     * @param list<array{type: string, at: string, data: array<string, mixed>}> $entries
     * @param array<string, mixed>                                              $arguments
     */
    public function saidCalmJustNow(array $entries, Operation $operation, string $watcher, string $who, string $pin, array $arguments, \DateTimeImmutable $now): bool
    {
        return $this->recorder->saidCalmJustNow($entries, $operation, $watcher, $who, $pin, $arguments, $now);
    }

    /** The context without the words that were lent to it for the asking — the caller as it is on its own. */
    public static function withoutLent(ToolContext $context): ToolContext
    {
        $mark = $context->extra[self::LENT] ?? null;
        if (!\is_array($mark)) {
            return $context;
        }
        $lent = \is_array($mark['scopes'] ?? null) ? $mark['scopes'] : [];
        $extra = $context->extra;
        unset($extra[self::LENT]);

        return new ToolContext(
            principal: $context->principal,
            channel: $context->channel,
            scopes: array_values(array_diff($context->scopes, $lent)),
            request_id: $context->request_id,
            ip: $context->ip,
            userAgent: $context->userAgent,
            extra: $extra,
            mode: $context->mode,
            resultBudget: $context->resultBudget,
        );
    }

    /**
     * The same context, seen by the gate holding these words for this one tool — and marked so, so that whoever reads
     * it next can take them back.
     *
     * @param list<string> $words
     */
    public static function withLent(ToolContext $context, string $tool, array $words): ToolContext
    {
        return new ToolContext(
            principal: $context->principal,
            channel: $context->channel,
            scopes: [...$context->scopes, ...$words],
            request_id: $context->request_id,
            ip: $context->ip,
            userAgent: $context->userAgent,
            extra: [self::LENT => ['tool' => $tool, 'scopes' => $words]] + $context->extra,
            mode: $context->mode,
            resultBudget: $context->resultBudget,
        );
    }

    /**
     * How the caller a line names arrived: with the signature of that key, or without one.
     */
    public static function arrived(?ToolContext $context): string
    {
        return \is_string($context?->extra['signer.fingerprint'] ?? null) ? 'signed' : 'unsigned';
    }

    /**
     * The seat behind a caller: a key, as the book would name it — or `null` for whoever is not a key.
     */
    public static function seatOf(ToolContext $context): ?string
    {
        $principal = $context->principal;
        if (!\is_string($principal) || !str_starts_with($principal, 'key:') || \strlen($principal) === 4) {
            return null;
        }

        return IdentityKey::normalize(substr($principal, 4));
    }

    /** The moment this judge decides at — and the one whoever shows where a grant stands has to ask for. */
    public function now(): \DateTimeImmutable
    {
        return $this->clock === null ? new \DateTimeImmutable() : ($this->clock)();
    }
}
