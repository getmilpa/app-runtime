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
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\ProfileComposition;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;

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
     * A stalled session can still recover its own recorded calls, launch governed executable work
     * (such as sub-agent delegation), or make progress by writing. Check the effective mutation
     * after composition (greenhouse decisions/0187, 0340).
     *
     * @param array<string, mixed> $arguments
     */
    public function refusal(Operation $operacion, array $arguments, ?ProfileComposition $composicion): ?string
    {
        $lacksEffectiveMutation = $composicion !== null
            ? $composicion->effective->mutation === Mutation::None
            : ! $this->launchesExecutableWork($operacion, $arguments);

        if (!$lacksEffectiveMutation) {
            return null;
        }

        $recovery = $this->activeRecoveryStream();
        if (
            $recovery !== null
            && ! $this->readsOwnRecordedCall($operacion, $arguments)
            && ! self::isRouteObservation($operacion)
            && ! self::isSandboxList($operacion)
            && ! self::isAllowedSourcePageContinuation($operacion, $arguments, $recovery['stream'], $recovery['turnStartSeq'])
        ) {
            return 'Progress recovery: the last window produced no evidence, no artifact and closed no todo, so more '
                . 'reading is not on the table: read-only calls and probes stay refused until new progress is recorded. '
                . 'What records it: materialize an artifact (create or edit it), promote a trial, run a test that yields a new result or '
                . 'diagnostic (running it again over unchanged files records nothing new), or close a todo with its '
                . 'evidence. Also open, though none of these records progress: recover recorded bytes with a reader '
                . 'available in the current tool offer, ask the human a decision, or declare framework debt. When every '
                . 'todo is closed with evidence, give your final answer.';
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
        $recovery = $this->activeRecoveryStream();
        if ($recovery === null) {
            return [];
        }

        $inPlay = self::inPlaySourcePageTargets($recovery['stream'], $recovery['turnStartSeq']);
        $hasInPlaySourcePage = $inPlay['paths'] !== [] || $inPlay['failedPluginClasses'] !== [];

        return array_values(array_filter($tools, function (string $tool) use ($operationFor, $isOwnLog, $hasInPlaySourcePage): bool {
            $operation = $operationFor($tool);

            return $operation !== null
                && ! $operation->mutating
                && ! $this->launchesExecutableWork($operation)
                && ! $isOwnLog($operation)
                && ! $this->isRecordedReader($operation)
                && ! self::isRouteObservation($operation)
                && ! self::isSandboxList($operation)
                && ! ($operation->name === 'source:page' && $hasInPlaySourcePage);
        }));
    }

    /**
     * Whether a detected stall stands unanswered by semantic progress (greenhouse decisions/0338).
     *
     * Recovery opens when {@see SessionProgressProbe} appends a `progress_stalled` fact and closes
     * when the same receipt that detected it can prove growth after it: a successful mutation,
     * recorded evidence, or a completed todo. Failed writes, pending confirmation and mere reads
     * cannot clear it. Reuse that receipt instead of maintaining a second progress predicate.
     * It also closes with the turn that stalled: like the probe, only a pause for the context window
     * carries it into the next one.
     * Read from the session's own stream by the fact's literal type (the reader reads
     * the fact, never the emitter's class), and silent on a store that cannot answer — a recovery it
     * cannot prove is one it does not impose.
     */
    private function recoveryState(): ?bool
    {
        $inspected = $this->inspectRecovery();

        return $inspected === null ? null : $inspected['active'];
    }

    /**
     * @return array{stream: list<Event>, turnStartSeq: int}|null
     */
    private function activeRecoveryStream(): ?array
    {
        $inspected = $this->inspectRecovery();

        return $inspected !== null && $inspected['active']
            ? ['stream' => $inspected['stream'], 'turnStartSeq' => $inspected['turnStartSeq']]
            : null;
    }

    /**
     * @return array{active: bool, stream: list<Event>, turnStartSeq: int}|null
     */
    private function inspectRecovery(): ?array
    {
        try {
            $stream = $this->sessions->stream($this->session->id);
        } catch (\Throwable) {
            return null;
        }

        $stalled = 0;
        $ended = 0;
        $last = 0;
        foreach ($stream as $event) {
            $last = max($last, $event->seq);
            if ($event->type === SessionToolGate::PROGRESS_STALLED) {
                $stalled = max($stalled, $event->seq);
            } elseif ($event->type === 'session.run_terminated' && ($event->payload['reason'] ?? null) !== 'context_budget_exhausted') {
                $ended = max($ended, $event->seq);
            }
        }

        return [
            'active' => $stalled > $ended
                && ProgressReceipt::of($stream, $stalled, $last)->progress !== ProgressReceipt::ADVANCING,
            'stream' => $stream,
            'turnStartSeq' => $ended,
        ];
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

    /**
     * Non-mutating executable actions (such as sub-agent delegation) launch governed work rather
     * than reading: their declared ceiling explicitly states a concrete mutation on an executable
     * subject while keeping `mutating: false` so child mutations are judged at the child's gate.
     * Unclassified operations (`Unknown`) and data-only channels (`Subject::Data`) stay closed.
     * When call arguments are present, also evaluate {@see Operation::ceilingForCall()} so a
     * dry-run or certified rehearsal lowering the call to `Mutation::None` stays refused.
     *
     * @param array<string, mixed>|null $arguments
     */
    private function launchesExecutableWork(Operation $operation, ?array $arguments = null): bool
    {
        if ($operation->mutating) {
            return false;
        }

        if (! self::isExecutableMutation($operation->effectCeiling())) {
            return false;
        }

        if ($arguments === null) {
            return true;
        }

        return self::isExecutableMutation($operation->ceilingForCall($arguments));
    }

    private static function isExecutableMutation(EffectProfile $profile): bool
    {
        return $profile->subject === Subject::Executable
            && ($profile->mutation === Mutation::Persistent || $profile->mutation === Mutation::Ephemeral);
    }

    /** A declared reader contract, never an exemption based on a coinciding tool name. */
    private function isRecordedReader(Operation $operation): bool
    {
        return $operation instanceof SessionResultOperation || $operation instanceof SessionArgumentOperation
            || $operation instanceof SessionDebtReadOperation;
    }

    /** Live or rehearsed route observation verifies house routes rather than reading source files. */
    private static function isRouteObservation(Operation $operation): bool
    {
        return $operation->name === 'route:observe';
    }

    /** Open-trial inventory is required to inspect, promote, or discard pending workspaces. */
    private static function isSandboxList(Operation $operation): bool
    {
        return $operation->name === 'sandbox:list';
    }

    /**
     * Allows continuing a paged source read (`offset > 0`) only for a path that is already in play
     * in the current turn (an incomplete `source:page` or a failed `edit`/`implement` target).
     *
     * @param array<string, mixed> $arguments
     * @param list<Event>          $stream
     */
    private static function isAllowedSourcePageContinuation(Operation $operation, array $arguments, array $stream, int $turnStartSeq): bool
    {
        if (
            $operation->name !== 'source:page'
            || !\is_int($arguments['offset'] ?? null)
            || $arguments['offset'] <= 0
            || \array_key_exists('cursor', $arguments)
        ) {
            return false;
        }

        $path = self::normalizeRelativePath($arguments['path'] ?? null);
        if ($path === null) {
            return false;
        }

        $targets = self::inPlaySourcePageTargets($stream, $turnStartSeq);
        $unwrapped = self::stripTrialCopyPrefix($path);
        if (isset($targets['paths'][$path]) || isset($targets['paths'][$unwrapped])) {
            return true;
        }

        return self::matchesFailedPluginClass($unwrapped, $targets['failedPluginClasses']);
    }

    /**
     * Collects paths that still have unread pages (`source:page` with positive `next_offset` before EOF)
     * or were targeted by a failed `edit`/`implement` in the active turn.
     *
     * @param list<Event> $stream
     *
     * @return array{paths: array<string, true>, failedPluginClasses: list<array{plugin: string, classPath: string}>}
     */
    private static function inPlaySourcePageTargets(array $stream, int $turnStartSeq): array
    {
        $incompletePages = [];
        $failedPaths = [];
        $failedPluginClasses = [];

        foreach ($stream as $event) {
            if ($event->seq <= $turnStartSeq || $event->type !== 'session.tool_called') {
                continue;
            }
            $payload = $event->payload;
            $tool = $payload['tool'] ?? null;
            if (!\is_string($tool)) {
                continue;
            }

            if ($tool === 'source_page' || $tool === 'source:page') {
                self::recordSourcePageState($payload, $incompletePages);
                continue;
            }

            if (
                ($tool === 'edit' || $tool === 'implement')
                && ($payload['ok'] ?? null) === false
                && ($payload['awaitingConfirmation'] ?? false) !== true
            ) {
                self::recordFailedAuthoringTarget($payload, $failedPaths, $failedPluginClasses);
            }
        }

        return [
            'paths' => $incompletePages + $failedPaths,
            'failedPluginClasses' => $failedPluginClasses,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, true>  $incompletePages
     */
    private static function recordSourcePageState(array $payload, array &$incompletePages): void
    {
        if (($payload['ok'] ?? null) !== true || !\is_string($payload['result'] ?? null)) {
            return;
        }
        $decoded = json_decode($payload['result'], true);
        if (!\is_array($decoded) || ($decoded['ok'] ?? null) === false) {
            return;
        }

        $args = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
        $path = self::normalizeRelativePath($decoded['path'] ?? ($args['path'] ?? null));
        if ($path === null) {
            return;
        }

        $nextOffset = $decoded['next_offset'] ?? null;
        $totalBytes = $decoded['total_bytes'] ?? null;
        $hasCursorKey = \array_key_exists('next_cursor', $decoded);
        $nextCursor = $decoded['next_cursor'] ?? null;
        $incomplete = \is_int($nextOffset)
            && $nextOffset > 0
            && (!\is_int($totalBytes) || $nextOffset < $totalBytes)
            && (!$hasCursorKey || (\is_string($nextCursor) && $nextCursor !== ''));

        if ($incomplete) {
            $incompletePages[$path] = true;
        } else {
            unset($incompletePages[$path]);
        }
    }

    /**
     * @param array<string, mixed>                           $payload
     * @param array<string, true>                            $failedPaths
     * @param list<array{plugin: string, classPath: string}> $failedPluginClasses
     */
    private static function recordFailedAuthoringTarget(array $payload, array &$failedPaths, array &$failedPluginClasses): void
    {
        $args = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
        $candidates = [$args['path'] ?? null];

        if (\is_string($payload['result'] ?? null)) {
            $decoded = json_decode($payload['result'], true);
            if (\is_array($decoded)) {
                $candidates[] = \is_array($decoded['diagnostic'] ?? null) ? ($decoded['diagnostic']['subject'] ?? null) : null;
                $candidates[] = \is_array($decoded['summary'] ?? null) ? ($decoded['summary']['subject'] ?? null) : null;
                $candidates[] = \is_array($decoded['output'] ?? null) && \is_array($decoded['output']['diagnostic'] ?? null)
                    ? ($decoded['output']['diagnostic']['subject'] ?? null)
                    : null;
                $candidates[] = $decoded['file'] ?? null;
                $candidates[] = \is_array($decoded['output'] ?? null) ? ($decoded['output']['file'] ?? null) : null;
            }
        }

        foreach ($candidates as $candidate) {
            $normalized = self::normalizeRelativePath($candidate);
            if ($normalized !== null) {
                $failedPaths[self::stripTrialCopyPrefix($normalized)] = true;
            }
        }

        $plugin = $args['plugin'] ?? null;
        $class = $args['class'] ?? null;
        if (
            \is_string($plugin)
            && \is_string($class)
            && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $plugin) === 1
            && preg_match('/\A\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $class) === 1
        ) {
            $failedPluginClasses[] = [
                'plugin' => $plugin,
                'classPath' => ltrim(str_replace('\\', '/', $class), '/') . '.php',
            ];
        }
    }

    /**
     * @param list<array{plugin: string, classPath: string}> $targets
     */
    private static function matchesFailedPluginClass(string $path, array $targets): bool
    {
        foreach ($targets as $target) {
            $prefixes = ['src/Plugins/' . $target['plugin'] . '/', 'tests/Plugins/' . $target['plugin'] . '/'];
            foreach ($prefixes as $prefix) {
                if (!str_starts_with($path, $prefix)) {
                    continue;
                }
                $rest = substr($path, \strlen($prefix));
                if ($rest === $target['classPath']) {
                    return true;
                }
                if (!str_contains($target['classPath'], '/') && str_ends_with($rest, '/' . $target['classPath'])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function normalizeRelativePath(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }
        $path = str_replace('\\', '/', trim($raw));
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }
        $path = ltrim($path, '/');

        return $path !== '' && !str_contains($path, "\0") && !\in_array('..', explode('/', $path), true)
            ? $path
            : null;
    }

    private static function stripTrialCopyPrefix(string $path): string
    {
        return preg_replace('#\Avar/trials/w[a-f0-9]{12,32}/copy/#', '', $path) ?? $path;
    }
}
