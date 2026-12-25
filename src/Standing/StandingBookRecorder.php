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

use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Command\Standing\Canonical;
use Milpa\Command\Standing\ConditionReceipt;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Ledger writer and deduplication policy for {@see HouseStandingJudge}: records
 * absorbed acts, post-act consumption checks, refusals, writer budget stops,
 * condition measurements, and watcher signs.
 */
final class StandingBookRecorder
{
    /**
     * @param \Closure(): ?StandingBook      $book
     * @param \Closure(): \DateTimeImmutable $now
     */
    public function __construct(
        private readonly string $root,
        private readonly \Closure $book,
        private readonly \Closure $now,
    ) {
    }

    /**
     * Re-judge under the ledger lock and append the absorption line when the call still passes.
     *
     * @param \Closure(): ?StandingDecision $decide
     *
     * @throws \RuntimeException when the book cannot be written
     */
    public function absorbing(ToolContext $context, \Closure $decide): ?StandingDecision
    {
        $ledger = StandingLedger::forRoot($this->root);

        return $ledger->exclusively(function () use ($ledger, $context, $decide): ?StandingDecision {
            $decision = $decide();
            $record = $decision?->record;
            $verdict = $decision?->verdict;
            if ($decision === null || $record === null || $verdict === null || !$verdict->passes()) {
                return $decision;
            }
            $ledger->append(StandingLedger::ABSORBED, [
                'grant' => $record->grant->id,
                'operation' => $decision->call->operation->canonical,
                'seat' => $decision->call->seat,
                'who' => $context->principal ?? 'unknown',
                'subject' => $decision->call->subject,
                'receipts' => array_map(static fn (ConditionReceipt $receipt): array => $receipt->toArray(), $verdict->cited),
                'arrived' => HouseStandingJudge::arrived($context),
            ] + self::kept($decision->call->arguments), ($this->now)());

            return $decision;
        });
    }

    /**
     * Verify post-run consumption of an absorbed act and suspend the grant when content changed or was not declared.
     *
     * @throws \RuntimeException when the swap was seen and the suspension could not be written
     */
    public function absorbed(StandingDecision $decision, Operation $operation, mixed $result, bool $returned): void
    {
        $record = $decision->record;
        if ($record === null || !$decision->passes()) {
            return;
        }
        $judged = (string) $decision->call->subject;
        $found = $operation->actsOnDigest($decision->call->arguments);
        $said = \is_array($result) && \is_string($result['acted_on'] ?? null) ? $result['acted_on'] : null;
        $name = $decision->call->operation->forCli();
        $spelled = static fn (?string $digest): string => StandingBook::said($digest, 'nothing readable');
        $reason = match (true) {
            $found !== $judged => \sprintf('what `%s` acted on changed between the judgment and the act: %s was judged, %s was there afterwards', $name, $spelled($judged), $spelled($found)),
            $returned && $said === null => \sprintf('`%s` did not say what it consumed (`acted_on`), so the house cannot tell it acted on %s, which was judged', $name, $spelled($judged)),
            $returned && $said !== $judged => \sprintf('`%s` said it consumed %s, and %s was judged', $name, $spelled($said), $spelled($judged)),
            default => null,
        };
        if ($reason !== null) {
            StandingLedger::forRoot($this->root)->append(StandingLedger::SUSPENDED, ['grant' => $record->grant->id, 'by' => 'the house', 'reason' => $reason], ($this->now)());
        }
    }

    /**
     * Write down a refusal of a call named by a grant, deduplicated and capped per seat and grant.
     */
    public function refused(StandingDecision $decision): void
    {
        $record = $decision->record;
        $verdict = $decision->verdict;
        if ($record === null || $verdict === null || $verdict->passes()) {
            return;
        }
        $ledger = StandingLedger::forRoot($this->root);
        $line = [
            'grant' => $record->grant->id,
            'operation' => $decision->call->operation->canonical,
            'seat' => $decision->call->seat,
            'who' => 'key:' . $decision->call->seat,
            'subject' => $decision->call->subject,
            'check' => $verdict->failed?->value,
            'reason' => $verdict->reason,
        ] + self::kept($decision->call->arguments);
        try {
            $same = Canonical::json($line);
        } catch (\JsonException) {
            return;
        }
        $kept = self::refusalsKept($ledger->kept(), $line, $same);
        if ($kept === null) {
            return;
        }
        if ($kept === HouseStandingJudge::REFUSALS_KEPT - 1) {
            $line['then'] = HouseStandingJudge::REFUSALS_END;
        }
        try {
            $ledger->append(StandingLedger::REFUSED, $line, ($this->now)());
        } catch (\RuntimeException) {
            // The refusal stands without its line: a book that cannot be written does not turn a no into a yes.
        }
    }

    /**
     * Check whether the writer exhausted its line budget, recording the stop once under the lock.
     */
    public function overspent(?ToolContext $context): ?string
    {
        $who = $context === null ? 'local-shell' : ($context->principal ?? 'unknown');
        $writer = StandingLedger::writerOf($who) ?? $who;
        $ledger = StandingLedger::forRoot($this->root);
        $budget = StandingLedger::BUDGET;
        if ($ledger->spentBy($writer)['lines'] < $budget) {
            return null;
        }

        return $ledger->exclusively(function () use ($ledger, $writer, $budget): ?string {
            $spent = $ledger->spentBy($writer);
            $left = $budget - $spent['lines'];
            if ($left > 0) {
                return null;
            }
            if (!$spent['stopped']) {
                $ledger->append(StandingLedger::OVERSPENT, ['writer' => $writer, 'by' => 'the house', 'reason' => \sprintf('it left %d lines in the book', $spent['lines'])], ($this->now)());
            }

            return \sprintf(HouseStandingJudge::BUDGET_SPENT, $writer, $spent['lines'], (string) $ledger->haltedAt($writer));
        });
    }

    /**
     * Determine what the house must note before an instrument or watcher runs.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{measures: bool, refutes: bool, watches: bool, stops: bool, subject: ?string}|null
     */
    public function witnessing(Operation $operation, array $arguments): ?array
    {
        $measures = false;
        $refutes = false;
        $watches = false;
        $stops = false;
        foreach (($this->book)()?->documents() ?? [] as $grant) {
            foreach ($grant->conditions as $condition) {
                $measures = $measures || $condition->by->matchesExactly($operation->name, $arguments);
                $refutes = $refutes || $condition->by->operation->is($operation->name);
            }
            $watches = $watches || $grant->falsifier->watcher->matchesExactly($operation->name, $arguments);
            $stops = $stops || $grant->falsifier->watcher->operation->is($operation->name);
        }

        return $refutes || $stops
            ? ['measures' => $measures, 'refutes' => $refutes, 'watches' => $watches, 'stops' => $stops, 'subject' => $refutes ? $operation->actsOnDigest($arguments) : null]
            : null;
    }

    /**
     * Record what a measuring or watching operation answered, under the ledger lock.
     *
     * @param array{measures: bool, refutes: bool, watches: bool, stops: bool, subject: ?string} $noted
     * @param array<string, mixed>                                                               $arguments
     *
     * @throws \RuntimeException when the house saw something and could not write it down
     */
    public function witnessed(array $noted, Operation $operation, array $arguments, mixed $result, ?ToolContext $context, bool $here): void
    {
        $ledger = StandingLedger::forRoot($this->root);
        $ledger->exclusively(function () use ($ledger, $noted, $operation, $arguments, $result, $context, $here): void {
            $this->written($ledger, $noted, $operation, $arguments, $result, $context, $here);
        });
    }

    /**
     * Count prior refusals for this seat under this grant in the kept ledger window, or null when duplicated/capped.
     *
     * @param list<array{type: string, at: string, prev: ?string, hash: string, data: array<string, mixed>}> $entries
     * @param array<string, mixed>                                                                           $line
     */
    public static function refusalsKept(array $entries, array $line, string $same): ?int
    {
        $kept = 0;
        for ($at = \count($entries) - 1; $at >= 0; --$at) {
            $entry = $entries[$at];
            if ($entry['type'] !== StandingLedger::REFUSED) {
                continue;
            }
            $written = $entry['data'];
            if (($written['seat'] ?? null) !== $line['seat'] || ($written['grant'] ?? null) !== $line['grant']) {
                continue;
            }
            if (Canonical::json($written) === $same || ++$kept >= HouseStandingJudge::REFUSALS_KEPT) {
                return null;
            }
        }

        return $kept;
    }

    /**
     * Whether this key recorded an identical sign of calm within a quarter of the shortest matching falsifier window.
     *
     * @param list<array{type: string, at: string, data: array<string, mixed>}> $entries
     * @param array<string, mixed>                                              $arguments
     */
    public function saidCalmJustNow(array $entries, Operation $operation, string $watcher, string $who, string $pin, array $arguments, \DateTimeImmutable $now): bool
    {
        $window = null;
        foreach (($this->book)()?->documents() ?? [] as $grant) {
            if ($grant->falsifier->watcher->matchesExactly($operation->name, $arguments)) {
                $window = min($window ?? $grant->falsifier->withinSeconds, $grant->falsifier->withinSeconds);
            }
        }
        if ($window === null) {
            return false;
        }
        for ($at = \count($entries) - 1; $at >= 0; --$at) {
            $data = $entries[$at]['data'];
            if (\in_array($entries[$at]['type'], [StandingLedger::MEASURED, StandingLedger::REFUSED, StandingLedger::ABSORBED], true)) {
                continue;
            }
            if ($entries[$at]['type'] !== StandingLedger::WATCHED || ($data['fired'] ?? null) !== false) {
                return false;
            }
            if (($data['watcher'] ?? null) === $watcher && ($data['who'] ?? null) === $who && ($data['pin'] ?? null) === $pin && ($data['arguments'] ?? null) == $arguments) {
                $last = date_create_immutable($entries[$at]['at']);

                return $last !== false && $now->getTimestamp() - $last->getTimestamp() < intdiv($window, HouseStandingJudge::SIGNS_A_WINDOW);
            }
        }

        return false;
    }

    /**
     * {@see self::witnessed()}, with the book locked.
     *
     * @param array{measures: bool, refutes: bool, watches: bool, stops: bool, subject: ?string} $noted
     * @param array<string, mixed>                                                               $arguments
     */
    private function written(StandingLedger $ledger, array $noted, Operation $operation, array $arguments, mixed $result, ?ToolContext $context, bool $here): void
    {
        $now = ($this->now)();
        $name = (new OperationId($operation->name))->canonical;
        $who = $context === null ? 'local-shell' : ($context->principal ?? 'unknown');
        $pin = OperationPin::of($operation, $this->root);
        $subject = $noted['subject'];
        $kept = self::kept($arguments);
        $mine = $here && $pin !== null && !isset($kept['arguments_given']) && OperationPin::changedSinceThisProcessStarted($operation, $this->root) === null ? $pin : null;
        $no = \is_array($result) && ($result['ok'] ?? null) !== true;
        $said = \is_array($result) && \is_string($result['acted_on'] ?? null) ? $result['acted_on'] : null;
        $kept += ['arrived' => HouseStandingJudge::arrived($context)];
        $receipt = static fn (string $content, bool $green, string $by): array => array_replace((new ConditionReceipt($operation->name, $kept['arguments'], $content, $green, $by, $who, $now))->toArray(), $kept);
        if ($no && $noted['refutes']) {
            $after = $operation->actsOnDigest($arguments);
            if ($said !== null && !\in_array($said, [$subject, $after], true) && (!Canonical::oneLine($said) || \strlen($said) > HouseStandingJudge::ARGUMENTS_KEPT)) {
                $said = 'sha256:' . hash('sha256', $said);
            }
            foreach (array_unique(array_filter([$subject, $after, $said], static fn (?string $content): bool => $content !== null && trim($content) !== '')) as $content) {
                $ledger->append(StandingLedger::MEASURED, $receipt($content, false, $pin ?? HouseStandingJudge::NOT_PINNED), $now);
            }
        } elseif (!$no && $noted['measures'] && $mine !== null && $subject !== null && $operation->actsOnDigest($arguments) === $subject && $said === $subject) {
            $ledger->append(StandingLedger::MEASURED, $receipt($subject, true, $mine), $now);
        }

        $fired = \is_array($result) ? ($result['fired'] ?? null) : null;
        $sign = ['watcher' => $name, 'fired' => $fired, 'who' => $who, 'pin' => $pin] + $kept;
        if ($fired === true && $noted['stops']) {
            $ledger->append(StandingLedger::WATCHED, $sign, $now);
        } elseif ($fired === false && $noted['watches'] && $mine !== null && !$this->saidCalmJustNow($ledger->kept(), $operation, $name, $who, $mine, $arguments, $now)) {
            $ledger->append(StandingLedger::WATCHED, $sign, $now);
        }
    }

    /**
     * Normalize call arguments for a ledger line, collapsing oversized or non-round-trippable payloads to a digest.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{arguments: array<string, mixed>, arguments_given?: array{bytes: int, sha256: string}}
     */
    private static function kept(array $arguments): array
    {
        try {
            $spelled = Canonical::json($arguments);
            if (\strlen($spelled) <= HouseStandingJudge::ARGUMENTS_KEPT && Canonical::json(json_decode($spelled, true)) === $spelled) {
                return ['arguments' => $arguments];
            }
        } catch (\JsonException) {
            $spelled = serialize($arguments);
        }

        return ['arguments' => [], 'arguments_given' => ['bytes' => \strlen($spelled), 'sha256' => 'sha256:' . hash('sha256', $spelled)]];
    }
}
