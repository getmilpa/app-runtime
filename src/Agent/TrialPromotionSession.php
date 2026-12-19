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
use Milpa\EventStore\Event;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * An individual handoff from before the host marker needs both native
 * receipts. Inspect one exact session stream and never resolve a name.
 *
 * @phpstan-type Report array<string, array{status: string, sha256: ?string}>
 *
 * @internal
 */
final readonly class TrialPromotionSession
{
    private function __construct(private SessionStore $sessions, private string $id)
    {
    }

    /** Carry a host object privately, preserving the caller, operation arguments and consent. */
    public static function attach(ToolContext $ctx, SessionStore $sessions, string $id): ToolContext
    {
        return new ToolContext(
            principal: $ctx->principal,
            channel: $ctx->channel,
            scopes: $ctx->scopes,
            request_id: $ctx->request_id,
            ip: $ctx->ip,
            userAgent: $ctx->userAgent,
            mode: $ctx->mode,
            resultBudget: $ctx->resultBudget,
            extra: [self::class => new self($sessions, $id)] + $ctx->extra,
        );
    }

    /**
     * A contextual id cannot be overridden. A direct request must name its session explicitly.
     *
     * @param array<string, mixed>      $input
     * @param \Closure(): ?SessionStore $store
     */
    public static function select(?ToolContext $ctx, array $input, \Closure $store): ?self
    {
        $bound = $ctx?->extra[self::class] ?? null;
        if ($bound instanceof self) {
            if (array_key_exists('session', $input) && $input['session'] !== $bound->id) {
                throw new \RuntimeException('The promotion session differs from the current session.');
            }
            return $bound;
        }

        $id = $input['session'] ?? null;
        return is_string($id) && $id !== '' && trim($id) === $id && ($sessions = $store()) !== null
            ? new self($sessions, $id) : null;
    }

    /**
     * Reconstruct the exact step, including the entry it removed or replaced.
     *
     * @param Report $diff
     *
     * @return array<string, array<string, mixed>>
     */
    public function evidence(TrialWorkspace $ws, array $diff): array
    {
        $events = $this->sessions->stream($this->id);
        $pair = CandidateReceiptLocator::latest($events, $ws->id);
        if (!isset($pair[0], $pair[1], $pair[2]) || ($events[0]->type ?? null) !== 'session.started') {
            return [];
        }
        [$run, $call, $result, $previous] = $pair;
        if (!$this->ordered($run, $call, $diff)
            || !self::successful($run, $call, $result)) {
            return [];
        }

        $args = $call->payload['arguments'];
        if (!self::selected($ws, $args, $previous)) {
            return [];
        }
        $prior = $previous === null ? [] : ($previous->payload['report'] ?? null);
        return is_array($prior) ? self::step($ws, $prior, $diff, $args, $result) : [];
    }

    /** @param array<string,mixed> $args */
    private static function selected(TrialWorkspace $ws, array $args, ?Event $previous): bool
    {
        return !array_key_exists('workspace', $args) || $args['workspace'] === $ws->id
            || ($previous === null && $args['workspace'] === 'new');
    }

    /** @param Report $diff */
    private function ordered(Event $run, Event $call, array $diff): bool
    {
        $data = $run->payload;
        return $run->streamId === SessionStore::PREFIX . $this->id && $run->seq < $call->seq
            && ($data['exit'] ?? null) === 0 && ($data['operation'] ?? null) === 'implement'
            && ($data['report'] ?? null) === $diff && ($data['bounds'] ?? null) === TrialWriteBoundary::PLUGIN_BOUNDS;
    }

    /** @param array<string,mixed> $result */
    private static function successful(Event $run, Event $producer, array $result): bool
    {
        $call = $producer->payload;

        return isset($call['mutating'], $call['ok'], $call['awaitingConfirmation'])
            && $call['mutating'] === true && $call['ok'] === true && $call['awaitingConfirmation'] === false
            && ($result['ran_in_trial'] ?? null) === true
            && ($result['applied'] ?? null) === false && !array_key_exists('applies', $result)
            && self::intact($run, $producer, $result);
    }

    /** @param array<string,mixed> $result */
    private static function intact(Event $run, Event $producer, array $result): bool
    {
        $call = $producer->payload;
        return $call['tool'] === 'implement' && CandidateReceiptLocator::sameArguments($producer, $run)
            && ($call['resultChars'] ?? null) === mb_strlen($call['result'])
            && ($result['to_apply'] ?? null) === CandidateReceiptLocator::next($run)
            && is_array($result['output'] ?? null)
            && ($run->payload['output_digest'] ?? null) === hash('sha256', TrialStagingStep::nativeOutput($result['output']));
    }

    /**
     * @param Report              $prior
     * @param Report              $diff
     * @param array<string,mixed> $args
     * @param array<string,mixed> $result
     *
     * @return array<string, array<string, mixed>>
     */
    private static function step(TrialWorkspace $ws, array $prior, array $diff, array $args, array $result): array
    {
        $delta = TrialCallOutcome::stepDelta($prior, $diff);
        if (($result['changed'] ?? null) !== $delta
            || (($prior !== [] || array_key_exists('workspace_changed', $result))
                && ($result['workspace_changed'] ?? null) !== TrialCallOutcome::stepDelta([], $diff))) {
            return [];
        }
        $step = TrialStagingStep::capture($ws, $args, null, $prior);
        $entry = $step?->witness($args, $result['output'], $delta, historical: true);
        return $step === null || $entry === null ? [] : [$step->part => $entry];
    }
}
