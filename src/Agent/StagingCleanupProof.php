<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\EventStore\Event;

/**
 * Bind the tool's cleanup declaration to the native step and net workspace diff.
 * The last report in this workspace describes the copy before the call. Where
 * it has no staging entry, only the manifest can supply the preimage. Replaying
 * a delivery binding does not replace that physical check at observation time.
 *
 * @internal
 */
final readonly class StagingCleanupProof
{
    private function __construct(
        public string $staging,
        public string $landed,
        private string $before,
        private ?string $previousStatus,
    ) {
    }

    /** A malformed or explicit null proof must never fall back to legacy finish.
     *
     * @param array<string,mixed> $result
     */
    public static function required(Event $call, array $result, string $path, mixed $report, ?Event $previous): bool
    {
        $staging = $path . '.milpa-part';
        return array_key_exists('staging_cleanup', $result['output'])
            || array_key_exists('replace_staging_sha256', $call->payload['arguments'])
            || ($call->payload['tool'] === 'implement' && ($call->payload['arguments']['mode'] ?? null) === null
                && (isset($report[$staging]) || isset($result['changed'][$staging]) || isset($previous->payload['report'][$staging])));
    }

    /** Read a verified producer's declaration, refusing any unrelated changes or reversions.
     *
     * @param array<string,mixed> $result
     */
    public static function read(Event $run, Event $call, array $result, string $path, ?Event $previous): ?self
    {
        $prior = self::previousReport($previous);
        $report = $run->payload['report'] ?? null;
        if (!is_array($prior) || !is_array($report) || $call->payload['tool'] !== 'implement') {
            return null;
        }
        $step = self::parse($path, $result['output'], $call->payload['arguments'], $prior);
        return $step !== null && $step->matches($path, $prior, $report, $result) ? $step : null;
    }

    private static function previousReport(?Event $previous): mixed
    {
        return $previous === null ? [] : ($previous->payload['report'] ?? null);
    }

    /** @param array<string,mixed> $out
     * @param array<string,mixed>                               $arguments
     * @param array<string,array{status:string,sha256:?string}> $prior
     */
    private static function parse(string $path, array $out, array $arguments, array $prior): ?self
    {
        $part = $path . '.milpa-part';
        $proof = $out['staging_cleanup'] ?? null;
        if (($out['file'] ?? null) !== $path || !str_ends_with($path, '.php')
            || !self::valid($proof, $part, $arguments) || !self::priorMatches($path, $prior, $part, $proof['before_sha256'])) {
            return null;
        }
        return new self($part, $proof['landed_sha256'], $proof['before_sha256'], $prior[$part]['status'] ?? null);
    }

    /** The same PHP can be verified without a PHP diff row. Only this exact deletion can bind it.
     *
     * @param array<string,mixed> $result
     */
    public static function bound(Event $run, Event $call, array $result, string $path, ?Event $previous, string $sha): bool
    {
        return ($run->payload['exit'] ?? null) === 0
            && ($run->payload['report'] ?? null) === [$path . '.milpa-part' => ['status' => 'deleted', 'sha256' => null]]
            && CandidateReceiptLocator::problem($run, $call, $result) === null
            && self::read($run, $call, $result, $path, $previous)?->landed === $sha;
    }

    /** Check the copy's preimage against the baseline, independently of normalization on landing.
     *
     * @param array<string,string> $manifest
     */
    public function consistent(array $manifest, string $path, bool $changed): bool
    {
        $original = $manifest[$this->staging] ?? null;
        return ($changed === (($manifest[$path] ?? null) !== $this->landed)) && match ($this->previousStatus) {
            'added' => $original === null,
            'modified' => $original !== null && $original !== $this->before,
            default => $original === $this->before,
        };
    }

    /** Only native, non-deleted file entries can carry new bytes. */
    public static function fileEntry(mixed $file): bool
    {
        return is_array($file) && in_array($file['status'] ?? '', ['added', 'modified'], true)
            && self::digest($file['sha256'] ?? null);
    }

    private static function digest(mixed $sha): bool
    {
        return is_string($sha) && preg_match('/^[a-f0-9]{64}$/D', $sha) === 1;
    }

    /**
     * Match the complete producer schema and the operation that could issue it.
     *
     * @param array<string,mixed> $arguments
     */
    public static function valid(mixed $proof, string $part, array $arguments): bool
    {
        return is_array($proof) && count($proof) === 6
            && isset($proof['schema'], $proof['staging'], $proof['deleted'], $proof['action'], $proof['before_sha256'], $proof['landed_sha256'])
            && $proof['schema'] === 'milpa.staging-cleanup/v1' && $proof['staging'] === $part && $proof['deleted'] === true
            && self::digests($proof) && self::authorized($arguments, $proof);
    }

    /** @param array<string,mixed> $proof */
    private static function digests(array $proof): bool
    {
        return self::digest($proof['before_sha256']) && self::digest($proof['landed_sha256']);
    }

    /** @param array<string,mixed> $args
     * @param array<string,mixed> $proof
     */
    private static function authorized(array $args, array $proof): bool
    {
        $guard = array_key_exists('replace_staging_sha256', $args);
        return match ($args['mode'] ?? null) {
            null => $proof['action'] === 'replaced'
                && (!$guard || $args['replace_staging_sha256'] === $proof['before_sha256']),
            'finish' => $proof['action'] === 'consumed' && !$guard,
            default => false,
        };
    }

    /** Compare whole maps. A staging file born in this copy reverts instead of being deleted in the net diff.
     *
     * @param array<string,array{status:string,sha256:?string}> $prior
     * @param array<string,array{status:string,sha256:?string}> $report
     * @param array<string,mixed>                               $result
     */
    private function matches(string $path, array $prior, array $report, array $result): bool
    {
        $part = $this->staging;
        $deletion = $this->previousStatus === 'added' ? [] : [$part => ['status' => 'deleted', 'sha256' => null]];
        return array_diff_key($report, [$path => true]) === $deletion
            && (!array_key_exists($path, $report) || $this->landed($report[$path]))
            && ($result['changed'] ?? null) === TrialCallOutcome::stepDelta($prior, $report)
            && (!array_key_exists('workspace_changed', $result) || $result['workspace_changed'] === TrialCallOutcome::stepDelta([], $report));
    }

    private function landed(mixed $entry): bool
    {
        return self::fileEntry($entry) && $entry['sha256'] === $this->landed;
    }

    /** @param array<string,array{status:string,sha256:?string}> $prior */
    private static function priorMatches(string $path, array $prior, string $part, string $before): bool
    {
        foreach ($prior as $name => $entry) {
            if (!self::fileEntry($entry) || ($name !== $path && ($name !== $part || $entry['sha256'] !== $before))) {
                return false;
            }
        }
        return true;
    }
}
