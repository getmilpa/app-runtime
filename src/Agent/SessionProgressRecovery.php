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

        $hasInPlaySourcePage = self::inPlaySourcePageTargets($recovery['stream'], $recovery['turnStartSeq']) !== [];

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
     * Allows continuing a paged source read (`offset > 0`) only for an exact `(scope, relativePath)`
     * target that is already in play in the active turn (an incomplete `source:page` or a failed
     * `edit`/`implement` target).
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

        $requestedKey = self::canonicalTargetKey($arguments['path'] ?? null, $arguments['workspace'] ?? null);
        if ($requestedKey === null) {
            return false;
        }

        $targets = self::inPlaySourcePageTargets($stream, $turnStartSeq);

        return isset($targets[$requestedKey]);
    }

    /**
     * Collects canonical `(scope, relativePath)` target keys that still have unread pages
     * (`source:page` with positive `next_offset` before EOF) or were targeted by a failed
     * `edit`/`implement` in the active turn.
     *
     * @param list<Event> $stream
     *
     * @return array<string, true>
     */
    private static function inPlaySourcePageTargets(array $stream, int $turnStartSeq): array
    {
        $incompletePages = [];
        $failedTargets = [];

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
                self::recordFailedAuthoringTarget($payload, $failedTargets);
            }
        }

        return $incompletePages + $failedTargets;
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
        $key = self::canonicalTargetKey($decoded['path'] ?? ($args['path'] ?? null), $args['workspace'] ?? null);
        if ($key === null) {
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
            $incompletePages[$key] = true;
        } else {
            unset($incompletePages[$key]);
        }
    }

    /**
     * Records at most ONE exact `(scope, relativePath)` target from a failed `edit`/`implement`.
     * Prefers recorded `summary.subject`/`diagnostic.subject` without running any fallback; only falls
     * back to `(plugin, class)` when no subject was recorded, the error is not an ambiguous-class refusal,
     * and `(plugin, class)` unambiguously identifies a single file path.
     *
     * @param array<string, mixed> $payload
     * @param array<string, true>  $failedTargets
     */
    private static function recordFailedAuthoringTarget(array $payload, array &$failedTargets): void
    {
        $args = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
        $rawResult = \is_string($payload['result'] ?? null) ? $payload['result'] : '';
        $decoded = $rawResult !== '' ? json_decode($rawResult, true) : null;
        $decoded = \is_array($decoded) ? $decoded : [];

        $scopeWorkspace = self::failedAuthoringWorkspace($args, $decoded);

        foreach (self::recordedSubjectCandidates($args, $decoded) as $candidate) {
            $key = self::canonicalTargetKey($candidate, $scopeWorkspace);
            if ($key !== null) {
                $failedTargets[$key] = true;

                return;
            }
        }

        $errorText = self::failedAuthoringErrorText($rawResult, $decoded);
        if (stripos($errorText, 'ambiguous') !== false) {
            return;
        }

        $unambiguousPath = self::unambiguousPluginClassPath($args);
        if ($unambiguousPath === null) {
            return;
        }

        $key = self::canonicalTargetKey($unambiguousPath, $scopeWorkspace);
        if ($key !== null) {
            $failedTargets[$key] = true;
        }
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $decoded
     *
     * @return list<mixed>
     */
    private static function recordedSubjectCandidates(array $args, array $decoded): array
    {
        return [
            \is_array($decoded['summary'] ?? null) ? ($decoded['summary']['subject'] ?? null) : null,
            \is_array($decoded['diagnostic'] ?? null) ? ($decoded['diagnostic']['subject'] ?? null) : null,
            \is_array($decoded['output'] ?? null) && \is_array($decoded['output']['diagnostic'] ?? null)
                ? ($decoded['output']['diagnostic']['subject'] ?? null)
                : null,
            $decoded['file'] ?? null,
            \is_array($decoded['output'] ?? null) ? ($decoded['output']['file'] ?? null) : null,
            $args['path'] ?? null,
        ];
    }

    /**
     * Resolves the trial workspace a failed `edit`/`implement` actually targeted, or `null` for the house.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $decoded
     */
    private static function failedAuthoringWorkspace(array $args, array $decoded): ?string
    {
        $decodedWs = self::validTrialId($decoded['workspace'] ?? null);
        if (
            $decodedWs !== null
            && ($decoded['workspace_discarded'] ?? false) !== true
            && (($decoded['ran_in_trial'] ?? false) === true || ($args['workspace'] ?? null) === $decodedWs)
        ) {
            return $decodedWs;
        }

        $argWs = self::validTrialId($args['workspace'] ?? null);

        return $argWs !== null && $argWs !== 'new' ? $argWs : null;
    }

    /** @param array<string, mixed> $decoded */
    private static function failedAuthoringErrorText(string $rawResult, array $decoded): string
    {
        $parts = [$rawResult];
        foreach ([$decoded['error'] ?? null, \is_array($decoded['output'] ?? null) ? ($decoded['output']['error'] ?? null) : null] as $value) {
            if (\is_string($value)) {
                $parts[] = $value;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Resolves `(plugin, class)` ONLY when it unambiguously determines one single file path without
     * scanning or wildcard-opening sibling directories (`Entities/`, `Services/`, `tests/`).
     *
     * @param array<string, mixed> $args
     */
    private static function unambiguousPluginClassPath(array $args): ?string
    {
        $plugin = $args['plugin'] ?? null;
        $class = $args['class'] ?? null;
        if (
            !\is_string($plugin)
            || !\is_string($class)
            || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $plugin) !== 1
            || preg_match('/\A\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $class) !== 1
        ) {
            return null;
        }

        $clean = ltrim($class, '\\');
        if ($clean === $plugin) {
            return 'src/Plugins/' . $plugin . '/' . $plugin . '.php';
        }
        $srcNs = 'App\\Plugins\\' . $plugin . '\\';
        if (str_starts_with($clean, $srcNs)) {
            return 'src/Plugins/' . $plugin . '/' . str_replace('\\', '/', substr($clean, \strlen($srcNs))) . '.php';
        }
        foreach (['App\\Tests\\Plugins\\' . $plugin . '\\', 'Tests\\Plugins\\' . $plugin . '\\'] as $testNs) {
            if (str_starts_with($clean, $testNs)) {
                return 'tests/Plugins/' . $plugin . '/' . str_replace('\\', '/', substr($clean, \strlen($testNs))) . '.php';
            }
        }
        if (str_contains($clean, '\\') && !str_ends_with($clean, 'Test')) {
            return 'src/Plugins/' . $plugin . '/' . str_replace('\\', '/', $clean) . '.php';
        }
        if (!str_contains($clean, '\\') && str_ends_with($clean, 'Test')) {
            return 'tests/Plugins/' . $plugin . '/' . $clean . '.php';
        }

        return null;
    }

    /**
     * Canonicalizes `(rawPath, rawWorkspace)` into `'house::<rel>'` or `'trial:<id>::<rel>'`.
     * Fails closed (`null`) on invalid paths, invalid workspace ids, or conflicting workspace vs path prefix.
     */
    private static function canonicalTargetKey(mixed $rawPath, mixed $rawWorkspace = null): ?string
    {
        $path = self::normalizeRelativePath($rawPath);
        if ($path === null) {
            return null;
        }

        $explicitWs = null;
        if ($rawWorkspace !== null) {
            $explicitWs = self::validTrialId($rawWorkspace);
            if ($explicitWs === null || $explicitWs === 'new') {
                return null;
            }
        }

        if (preg_match('#\Avar/trials/([^/]+)/copy/(.+)\z#', $path, $match) === 1) {
            $prefixWs = self::validTrialId($match[1]);
            $innerPath = self::normalizeRelativePath($match[2]);
            if ($prefixWs === null || $innerPath === null) {
                return null;
            }
            if ($explicitWs !== null && $explicitWs !== $prefixWs) {
                return null;
            }

            return 'trial:' . $prefixWs . '::' . $innerPath;
        }

        if ($explicitWs !== null) {
            return str_starts_with($path, 'var/trials/') ? null : 'trial:' . $explicitWs . '::' . $path;
        }

        return 'house::' . $path;
    }

    private static function validTrialId(mixed $id): ?string
    {
        return \is_string($id)
            && $id !== ''
            && $id !== '.'
            && !str_contains($id, '..')
            && strpbrk($id, "/\\\0") === false
            && strcasecmp($id, TrialWorkspace::HOUSE) !== 0
            ? $id
            : null;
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
}
