<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\EventStore\Event;

/** Locate native receipts in a single ordered stream without inferring success or freshness.
 *
 * @internal
 */
final class CandidateReceiptLocator
{
    /**
     * Keep the last run and last candidate-producing call independently. A later
     * failed or unmatched run must invalidate a formerly successful candidate.
     *
     * @param list<mixed> $events
     *
     * @return array{?Event,?Event,array<string,mixed>|null}|null Null signals an invalid stream.
     */
    public static function latest(array $events, string $workspace): ?array
    {
        $run = $call = $result = null;
        $seq = 0;
        $stream = null;
        foreach ($events as $event) {
            if (!$event instanceof Event || $event->seq <= $seq || ($stream !== null && $stream !== $event->streamId)) {
                return null;
            }
            $seq = $event->seq;
            $stream = $event->streamId;
            if ($event->type === 'session.trial_run_recorded' && ($event->payload['workspace'] ?? null) === $workspace) {
                $run = $event;
            }
            $data = self::result($event, $workspace);
            if ($data !== null) {
                $call = $event;
                $result = $data;
            }
        }
        return [$run, $call, $result];
    }

    /** @return array<string,mixed>|null */
    private static function result(Event $event, string $workspace): ?array
    {
        $raw = $event->payload['result'] ?? null;
        if ($event->type !== 'session.tool_called' || !in_array($event->payload['tool'] ?? '', ['edit', 'implement'], true)
            || !is_string($raw)) {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) && ($data['workspace'] ?? null) === $workspace ? $data : null;
    }
}
