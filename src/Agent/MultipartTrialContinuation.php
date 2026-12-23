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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;

/**
 * Carry a staged part between registry invocations (decisions/0371, 0452).
 * The catalogue may narrow a choice. Only the promotion gate can authorize it.
 *
 * @internal
 */
final class MultipartTrialContinuation
{
    private ?string $pending = null;
    private readonly ?TrialPromotionSession $history;

    public function __construct(private readonly TrialRouter $router, ?SessionStore $sessions, ?string $session)
    {
        $this->history = TrialPromotionSession::select(null, ['session' => $session], static fn (): ?SessionStore => $sessions);
        if ($sessions !== null && $session !== null) {
            $this->recover($sessions, $session);
        }
    }

    /** Remember a newly accepted individual handoff in this invocation. */
    public function stage(string $workspace): void
    {
        $this->pending = $workspace;
    }

    /** Clear only the exact handoff that succeeded at both layers. */
    public function completed(mixed $workspace, bool $accepted): void
    {
        if ($accepted && $workspace === $this->pending) {
            $this->pending = null;
        }
    }

    /**
     * Keep the operation's original selector when the producer already declared one.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function selector(array $schema): array
    {
        $properties = $schema['properties'] ?? [];
        if ($properties instanceof \stdClass) {
            $properties = (array) $properties;
        }
        if (is_array($properties) && !isset($properties['workspace'])) {
            $properties['workspace'] = [
                'type' => 'string',
                'description' => 'Optional trial workspace id. Pass "new" to start a composable trial. An implement start opens one by default. Pass the returned workspace id (w...) to keep authoring, registering, and testing in the same copy before one sandbox:promote. Omitting workspace on make is refused while an open trial for the target plugin exists.',
            ];
            $schema['properties'] = $properties;
        }

        return $schema;
    }

    /**
     * Narrow an actionable handoff only when the catalogue already offers promotion.
     *
     * @template T of array{name: string}
     *
     * @param list<T> $tools
     *
     * @return list<T>
     */
    public function offer(array $tools): array
    {
        if ($this->pending === null || !$this->actionable($this->pending)) {
            $this->pending = null;
            return $tools;
        }

        $matches = array_keys(array_filter($tools, static fn (array $tool): bool => $tool['name'] === 'sandbox_promote'));

        return \count($matches) === 1 ? [$tools[$matches[0]]] : $tools;
    }

    /** A recorded offer cannot keep a changed or corrupt copy locked on promotion. */
    private function actionable(string $id): bool
    {
        try {
            $ws = $this->router->workspace($id);
            return $ws !== null && $ws->stale() === []
                && TrialPromotionStagingGuard::state($ws, $ws->diff(), fn () => $this->history)->name === 'active_standalone_part';
        } catch (\RuntimeException | \JsonException | \TypeError) {
            return false;
        }
    }

    /**
     * Recover the last unconsumed multipart promotion from the durable session ledger.
     *
     * A model may create an accepted part on its final step. The next `agent` invocation builds a
     * new registry, so the in-memory pointer above cannot be the source of truth across that
     * boundary. `session.tool_called` already records both the exact trial receipt and every later
     * promote/discard result; folding those facts restores only a still-actionable workspace.
     */
    private function recover(SessionStore $sessions, string $session): void
    {
        foreach ($sessions->stream($session) as $event) {
            $call = $event->payload;
            if ($event->type !== 'session.tool_called' || ($call['ok'] ?? null) !== true
                || ($call['awaitingConfirmation'] ?? false) === true || !is_string($call['result'] ?? null)) {
                continue;
            }
            $result = json_decode($call['result'], true);
            if (is_array($result)) {
                $this->accept($call, $result);
            }
        }
    }

    /**
     * @param array<string, mixed> $call
     * @param array<string, mixed> $result
     */
    private function accept(array $call, array $result): void
    {
        $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
        $tool = $call['tool'] ?? null;
        if ($tool === 'implement') {
            // A legacy handoff can itself become a composable trial. Only
            // continuing that same id retires its former single-tool offer.
            $this->completed($arguments['workspace'] ?? null, true);
            $this->pending = self::handoff($arguments, $result) ?? $this->pending;
        } elseif (in_array($tool, ['sandbox_promote', 'sandbox_discard'], true)) {
            $this->completed($arguments['workspace'] ?? null, ($result['ok'] ?? null) === true);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result
     */
    private static function handoff(array $arguments, array $result): ?string
    {
        $workspace = $arguments['workspace'] ?? null;
        if ((is_string($workspace) && trim($workspace) !== '')
            || !in_array($arguments['mode'] ?? null, ['start', 'append', 'amend', 'reset'], true)
            || ($result['ran_in_trial'] ?? null) !== true || ($result['applied'] ?? null) !== false) {
            return null;
        }

        return self::individual($result);
    }

    /** @param array<string, mixed> $result */
    private static function individual(array $result): ?string
    {
        $next = $result['to_apply'] ?? null;
        $id = $next['arguments']['workspace'] ?? null;

        return ($result['composable'] ?? false) !== true && is_string($id) && ($next['operation'] ?? null) === 'sandbox:promote'
            && is_array($result['output'] ?? null) && TrialCallOutcome::hasVerifiedPartialOutput($result['output']) ? $id : null;
    }
}
