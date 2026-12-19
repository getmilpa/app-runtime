<?php

declare(strict_types=1);

/** Candidate location and byte continuity, derived without writes (0375/0692).
 * Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

namespace Milpa\AppRuntime\Agent;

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

    /** @param array{?Event,?Event,array<string,mixed>|null,?Event}|null $receipts
     * @return array<string,mixed>
     */
    private static function producer(string $root, bool $member, ?array $receipts): array
    {
        if ($receipts === null) {
            return ['reason' => 'invalid_stream'];
        }
        [$run, $call, $result, $previous] = $receipts;
        return match (true) {
            $run === null => ['reason' => 'trial_receipt_missing'],
            ($run->payload['exit'] ?? null) !== 0 => ['state' => 'contradicted', 'reason' => 'trial_failed'],
            $call === null || $result === null || $call->seq <= $run->seq => ['reason' => 'producer_result_missing'],
            default => CandidateReceiptLocator::problem($run, $call, $result) ?? self::inspect($root, $member, $run, $call, $result, $previous),
        };
    }

    /** @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function inspect(string $root, bool $member, Event $run, Event $call, array $result, ?Event $previous): array
    {
        $expected = $run->payload['report'] ?? null;
        $path = $result['output']['file'];
        $finish = self::finish($call);
        $proof = null;
        if (StagingCleanupProof::required($call, $result, $path, $expected, $previous)) {
            $proof = StagingCleanupProof::read($run, $call, $result, $path, $previous);
            if ($proof === null) {
                return ['reason' => 'staging_cleanup_unproven'];
            }
        } elseif (!self::matches($expected, $path, $finish, $result['changed'] ?? null)) {
            return ['reason' => 'single_file_candidate_not_proven'];
        }
        $observed = self::location($root, $member, CandidateReceiptLocator::next($run), $expected, $path, $finish, $proof);
        if ($expected === [] || $observed['reason'] === 'staging_cleanup_unproven') {
            return $observed;
        }
        $observed['artifact'] = ['path' => $path, 'sha256' => $proof->landed ?? $expected[$path]['sha256']];
        $observed['verification'] = ['scope' => 'producer_declaration', 'detail' => $result['output']['verified']];
        $observed['evidence'] = ['trialRunSeq' => $run->seq, 'toolCallSeq' => $call->seq] + ($observed['evidence'] ?? []);
        return $observed;
    }

    /** @param array<string,mixed> $next
     * @param array<string,array{status:string,sha256:?string}> $expected
     *
     * @return array<string,mixed>
     */
    private static function location(string $root, bool $member, array $next, array $expected, string $path, bool $finish, ?StagingCleanupProof $proof): array
    {
        try {
            $tree = new CandidateTreeInspector($root, $next['arguments']['workspace'], $path);
            $observed = $tree->inspect($expected, $finish && $proof === null ? $path . '.milpa-part' : null, $member, $proof);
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

    private static function finish(Event $call): bool
    {
        return $call->payload['tool'] === 'implement' && ($call->payload['arguments']['mode'] ?? null) === 'finish';
    }

    /** A finish consumes the exact sibling. It never grants permission to disregard other deletions.
     */
    private static function matches(mixed $report, string $path, bool $finish, mixed $changed): bool
    {
        if (!is_array($report) || !StagingCleanupProof::fileEntry($report[$path] ?? null)) {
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
}
