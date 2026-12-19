<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\EffectObservation;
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
     * @return array{?Event,?Event,array<string,mixed>|null,?Event}|null Null signals an invalid stream.
     */
    public static function latest(array $events, string $workspace): ?array
    {
        $previous = $run = $call = $result = null;
        $seq = 0;
        $stream = null;
        foreach ($events as $event) {
            if (!$event instanceof Event || $event->seq <= $seq || ($stream !== null && $stream !== $event->streamId)) {
                return null;
            }
            $seq = $event->seq;
            $stream = $event->streamId;
            if ($event->type === 'session.trial_run_recorded' && ($event->payload['workspace'] ?? null) === $workspace) {
                $previous = $run;
                $run = $event;
            }
            $data = self::result($event, $workspace);
            if ($data !== null) {
                $call = $event;
                $result = $data;
            }
        }
        return [$run, $call, $result, $previous];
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

    /** The continuation names the exact copy, independent of its current location.
     * @return array{operation:string,arguments:array{workspace:string}}
     */
    public static function next(Event $run): array
    {
        return ['operation' => 'sandbox:promote', 'arguments' => ['workspace' => $run->payload['workspace']]];
    }

    /** Check the declaration after the caller has established a zero-exit trial and an ordered producer.
     * @param array<string,mixed> $result
     *
     * @return array<string,string>|null
     */
    public static function problem(Event $trial, Event $producer, array $result): ?array
    {
        $run = $trial->payload;
        $call = $producer->payload;
        return match (true) {
            ($run['operation'] ?? null) !== $call['tool'] => ['reason' => 'unsupported_producer'],
            !self::sameArguments($producer, $trial) => ['state' => 'contradicted', 'reason' => 'arguments_mismatch'],
            ($call['resultChars'] ?? null) !== mb_strlen($call['result']) => ['reason' => 'producer_result_incomplete'],
            !self::verified($call, $result) => ['reason' => 'verification_not_declared'],
            !self::continuation($trial, $result) => ['state' => 'contradicted', 'reason' => 'continuation_mismatch'],
            !is_string($result['output']['file'] ?? null) => ['reason' => 'single_file_candidate_not_proven'],
            default => null,
        };
    }

    /** Match the complete argument list to the digest recorded by the host. */
    public static function sameArguments(Event $producer, Event $trial): bool
    {
        $arguments = $producer->payload['arguments'] ?? null;
        return is_array($arguments) && EffectObservation::argumentsDigest($arguments) === ($trial->payload['arguments_digest'] ?? null);
    }

    /** @param array<string,mixed> $call
     * @param array<string,mixed> $result
     */
    private static function verified(array $call, array $result): bool
    {
        return ($call['ok'] ?? null) === true && ($call['awaitingConfirmation'] ?? true) === false
            && ($result['ran_in_trial'] ?? null) === true && ($result['applied'] ?? null) === false
            && self::declared($result['output'] ?? null);
    }

    private static function declared(mixed $out): bool
    {
        return is_array($out) && ($out['ok'] ?? null) === true
            && is_string($out['verified'] ?? null) && trim($out['verified']) !== '';
    }

    /** A verified cleanup can leave an empty net diff. It offers no promotion.
     * @param array<string,mixed> $result
     */
    private static function continuation(Event $trial, array $result): bool
    {
        return ($trial->payload['report'] ?? null) === []
            ? !array_key_exists('to_apply', $result) && !array_key_exists('applies', $result)
            : ($result['to_apply'] ?? null) === self::next($trial);
    }
}
