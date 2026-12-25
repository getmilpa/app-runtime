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

use Milpa\AppRuntime\Operations\SessionArgumentOperation;
use Milpa\AppRuntime\Operations\SessionResultOperation;
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\ProfileComposition;
use Milpa\Command\Operation;

/**
 * Uses the live progress receipt to identify blocked reads and the session history that can still be recovered.
 *
 * @internal
 */
final readonly class SessionProgressRecovery
{
    public function __construct(
        private SessionStore $sessions,
        private Session $session,
    ) {
    }

    /**
     * A stalled session can still recover its own recorded calls or make progress by writing.
     * Check the effective mutation after composition (greenhouse decisions/0187, 0340).
     *
     * @param array<string, mixed> $arguments
     */
    public function refusal(Operation $operacion, array $arguments, ?ProfileComposition $composicion): ?string
    {
        if (
            ($composicion === null || $composicion->effective->mutation === Mutation::None)
            && $this->recoveryState() === true
            && !$this->readsOwnRecordedCall($operacion, $arguments)
        ) {
            return 'Progress recovery: the last window produced no evidence, no artifact and closed no '
                . 'todo, so more reading is not on the table. Do one of these now: materialize an '
                . 'artifact, recover recorded bytes with a reader available in the current tool offer, run a verification, close a todo with its evidence, ask the human a '
                . 'decision, or declare framework debt — or, when every todo is closed with evidence, give '
                . 'your final answer. Recorded progress clears this.';
        }

        return null;
    }

    /**
     * Observe the same state as admission, and identify only visible readers with the native contract.
     *
     * @param list<string>                 $offered
     * @param callable(string): ?Operation $operationFor
     *
     * @return array{active: bool|null, result_readers: list<string>, argument_readers: list<string>}
     */
    public function context(array $offered, callable $operationFor): array
    {
        return [
            'active' => $this->recoveryState(),
            'result_readers' => array_values(array_filter($offered, static fn (string $tool): bool =>
                $operationFor($tool) instanceof SessionResultOperation)),
            'argument_readers' => array_values(array_filter($offered, static fn (string $tool): bool =>
                $operationFor($tool) instanceof SessionArgumentOperation)),
        ];
    }

    /**
     * Reads certainly unavailable under the current recovery state (greenhouse decisions/0340).
     *
     * This is a pure catalogue projection, not a speculative call to refuse(): that path may ask
     * a question or compose an argument-dependent rehearsal. A declared mutation stays offered;
     * its actual arguments can still lower it to a read, which execution continues to refuse.
     * Resolve producer contracts and self-log treatment through the same sources as admission.
     * Unknown contracts retain their existing execution refusal; this only projects recovery.
     *
     * @param list<string>                 $tools        names currently in the registry
     * @param callable(string): ?Operation $operationFor
     * @param callable(Operation): bool    $isOwnLog
     *
     * @return list<string>
     */
    public function hiddenTools(array $tools, callable $operationFor, callable $isOwnLog): array
    {
        if ($this->recoveryState() !== true) {
            return [];
        }

        return array_values(array_filter($tools, function (string $tool) use ($operationFor, $isOwnLog): bool {
            $operation = $operationFor($tool);

            return $operation !== null && ! $operation->mutating && ! $isOwnLog($operation)
                && !$this->isRecordedReader($operation);
        }));
    }

    /**
     * Whether a detected stall stands unanswered by semantic progress (greenhouse decisions/0338).
     *
     * Recovery opens when {@see SessionProgressProbe} appends a `progress_stalled` fact and closes
     * when the same receipt that detected it can prove growth after it: a successful mutation,
     * recorded evidence, or a completed todo. Failed writes, pending confirmation and mere reads
     * cannot clear it. Reuse that receipt instead of maintaining a second progress predicate.
     * Read from the session's own stream by the fact's literal type (the reader reads
     * the fact, never the emitter's class), and silent on a store that cannot answer — a recovery it
     * cannot prove is one it does not impose.
     */
    private function recoveryState(): ?bool
    {
        try {
            $stream = $this->sessions->stream($this->session->id);
        } catch (\Throwable) {
            return null;
        }

        $stalled = 0;
        $last = 0;
        foreach ($stream as $event) {
            $last = max($last, $event->seq);
            if ($event->type === SessionToolGate::PROGRESS_STALLED) {
                $stalled = max($stalled, $event->seq);
            }
        }

        return $stalled > 0
            && ProgressReceipt::of($stream, $stalled, $last)->progress !== ProgressReceipt::ADVANCING;
    }

    /**
     * Recovering a value already recorded here is continuity, not another producer invocation.
     * This only exempts the recovery restriction; all earlier and later checks still apply.
     * The producer validates its value metadata, immutable cursors and the transport budget.
     *
     * @param array<string, mixed> $arguments
     */
    private function readsOwnRecordedCall(Operation $operation, array $arguments): bool
    {
        if ($operation instanceof SessionDebtReadOperation) {
            // The closed producer captures both identities; a coinciding class or name is not enough.
            return $operation->belongsTo($this->sessions, $this->session->id);
        }
        if (!$this->isRecordedReader($operation) || ($arguments['session'] ?? null) !== $this->session->id
            || !\is_int($arguments['seq'] ?? null) || $arguments['seq'] < 1) {
            return false;
        }
        try {
            $selected = array_values(array_filter(
                $this->sessions->stream($this->session->id),
                static fn ($event): bool => $event->seq === $arguments['seq'],
            ));
        } catch (\Throwable) {
            return false;
        }

        return \count($selected) === 1 && $selected[0]->type === 'session.tool_called';
    }

    /** A declared reader contract, never an exemption based on a coinciding tool name. */
    private function isRecordedReader(Operation $operation): bool
    {
        return $operation instanceof SessionResultOperation || $operation instanceof SessionArgumentOperation
            || $operation instanceof SessionDebtReadOperation;
    }
}
