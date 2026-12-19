<?php

declare(strict_types=1);

/** Candidate location and byte continuity, derived without writes (0375/0692).
 * Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\EffectObservation;
use Milpa\EventStore\Event;

/** Derive a single-file candidate from native receipts and current files (greenhouse 0375/0692). */
final class CandidateState
{
    /**
     * Read current location and byte continuity; this does not grant or reserve a future action.
     *
     * @param list<mixed> $events The trusted session stream, checked for order and stream identity.
     *
     * @return array<string, mixed>
     */
    public static function read(string $root, array $events, string $workspace): array
    {
        return self::observe($root, $events, $workspace, false);
    }

    /** Observe only a promoted artifact's retained bytes and producer receipt, not its old execution inputs.
     * Composition acceptance must separately join every member to a current complete test.
     *
     * @param list<mixed> $events
     *
     * @return array<string,mixed>
     *
     * @internal
     */
    public static function retainedMember(string $root, array $events, string $workspace): array
    {
        return self::observe($root, $events, $workspace, true);
    }

    /** @param list<mixed> $events
     * @return array<string,mixed>
     */
    private static function observe(string $root, array $events, string $workspace, bool $member): array
    {
        clearstatcache(true);
        $observation = preg_match('/^w[a-f0-9]{12,32}$/D', $workspace) && realpath($root) === $root
            ? self::producer($root, $member, CandidateReceiptLocator::latest($events, $workspace))
            : ['reason' => 'invalid_location'];
        return array_replace([
            'workspace' => $workspace, 'artifact' => null, 'verification' => null, 'evidence' => [],
            'authorization' => 'not_evaluated', 'next' => null, 'state' => 'indeterminate',
        ], $observation);
    }

    /** @param array{?Event,?Event,array<string,mixed>|null}|null $receipts
     * @return array<string,mixed>
     */
    private static function producer(string $root, bool $member, ?array $receipts): array
    {
        if ($receipts === null) {
            return ['reason' => 'invalid_stream'];
        }
        [$run, $call, $result] = $receipts;
        return match (true) {
            $run === null => ['reason' => 'trial_receipt_missing'],
            ($run->payload['exit'] ?? null) !== 0 => ['state' => 'contradicted', 'reason' => 'trial_failed'],
            $call === null || $result === null || $call->seq <= $run->seq => ['reason' => 'producer_result_missing'],
            ($run->payload['operation'] ?? null) !== $call->payload['tool'] => ['reason' => 'unsupported_producer'],
            default => self::inspect($root, $member, $run, $call, $result),
        };
    }

    /** @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function inspect(string $root, bool $member, Event $run, Event $call, array $result): array
    {
        $next = ['operation' => 'sandbox:promote', 'arguments' => ['workspace' => $run->payload['workspace']]];
        $problem = self::callProblem($run->payload, $call->payload, $result, $next);
        if ($problem !== null) {
            return $problem;
        }
        $expected = $run->payload['report'] ?? null;
        $path = $result['output']['file'] ?? null;
        $finish = $call->payload['tool'] === 'implement' && ($call->payload['arguments']['mode'] ?? null) === 'finish';
        if (!is_string($path) || !self::matches($expected, $path, $finish, $result['changed'] ?? null)) {
            return ['reason' => 'single_file_candidate_not_proven'];
        }
        $observed = self::location($root, $member, $next, $expected, $path, $finish);
        $observed['artifact'] = ['path' => $path, 'sha256' => $expected[$path]['sha256']];
        $observed['verification'] = ['scope' => 'producer_declaration', 'detail' => $result['output']['verified']];
        $observed['evidence'] = ['trialRunSeq' => $run->seq, 'toolCallSeq' => $call->seq] + ($observed['evidence'] ?? []);
        return $observed;
    }

    /** @param array<string,mixed> $next
     * @param array<string,array{status:string,sha256:?string}> $expected
     *
     * @return array<string,mixed>
     */
    private static function location(string $root, bool $member, array $next, array $expected, string $path, bool $finish): array
    {
        try {
            $tree = new CandidateTreeInspector($root, $next['arguments']['workspace'], $path);
            $observed = $tree->inspect($expected, $finish ? $path . '.milpa-part' : null, $member);
            if (($observed['state'] ?? null) === 'pending') {
                $observed['next'] = $next + ['requiresRecheck' => true];
            }
            return $observed;
        } catch (\JsonException) {
            return ['reason' => 'unreadable_json'];
        } catch (\RuntimeException $error) {
            return ['reason' => in_array($error->getMessage(), ['unsafe_path', 'unreadable_file', 'baseline_unreadable'], true)
                ? $error->getMessage() : 'physical_state_unreadable'];
        }
    }

    /** @param array<string,mixed> $run
     * @param array<string,mixed> $call
     * @param array<string,mixed> $result
     * @param array<string,mixed> $next
     *
     * @return array<string,string>|null
     */
    private static function callProblem(array $run, array $call, array $result, array $next): ?array
    {
        return match (true) {
            !is_array($call['arguments'] ?? null)
                || EffectObservation::argumentsDigest($call['arguments']) !== ($run['arguments_digest'] ?? null)
                => ['state' => 'contradicted', 'reason' => 'arguments_mismatch'],
            ($call['resultChars'] ?? null) !== mb_strlen($call['result']) => ['reason' => 'producer_result_incomplete'],
            !self::verified($call, $result) => ['reason' => 'verification_not_declared'],
            ($result['to_apply'] ?? null) !== $next => ['state' => 'contradicted', 'reason' => 'continuation_mismatch'],
            default => null,
        };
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

    /** A finish consumes the exact sibling. It never grants permission to disregard other deletions.
     */
    private static function matches(mixed $report, string $path, bool $finish, mixed $changed): bool
    {
        if (!is_array($report) || !self::fileEntry($report[$path] ?? null)) {
            return false;
        }
        $delta = [$path => $report[$path]['status']];
        if ($finish) {
            $staging = $path . '.milpa-part';
            if (!str_ends_with($path, '.php') || ($report[$staging] ?? null) !== ['status' => 'deleted', 'sha256' => null]) {
                return false;
            }
            $delta[$staging] = 'deleted';
        }
        return count($report) === count($delta) && $changed === $delta;
    }

    private static function fileEntry(mixed $file): bool
    {
        return is_array($file) && in_array($file['status'] ?? '', ['added', 'modified'], true)
            && is_string($file['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $file['sha256']) === 1;
    }
}
