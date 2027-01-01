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

use Milpa\Agent\SessionEvent;
use Milpa\EventStore\Event;

/**
 * Holds closure when a lasting house change landed after the session's last passing full (unscoped) `test` run.
 *
 * Backwards-compatible by construction: sessions that never recorded a passing unscoped `test` run return `null`.
 * Trial-tested promotions are accepted only when the host stream proves an unscoped passing `test` ran inside the
 * exact promoted workspace at the exact promoted `diff_digest`, with no intervening lasting house change and no
 * keyed merge altering the promoted bytes.
 *
 * @phpstan-type FullTest array{seq: int, inTrial: bool, workspace: ?string, emptyDiff: bool, explicitWorkspace: bool, diffDigest: ?string}
 * @phpstan-type Promotion array{seq: int, workspace: string, diff_digest: ?string}
 *
 * @internal
 */
final class StaleHouseTestRun
{
    /** Arguments that narrow `test` to a subset rather than the full house suite. */
    private const SCOPING_ARGS = ['filter', 'path', 'plugin'];

    /** Stream boundary events that sever any unconsumed preceding `session.trial_run_recorded`. */
    private const PENDING_RESET_EVENTS = [
        SessionEvent::TrialDiscarded->value,
        SessionEvent::Turn->value,
        'session.model_called',
        'session.run_terminated',
    ];

    /** PHPUnit CLI options that narrow the test suite rather than executing all tests. */
    private const PHPUNIT_SCOPING_FLAGS = [
        '--filter',
        '--testsuite',
        '--group',
        '--exclude-group',
        '--covers',
        '--uses',
        '--test-suffix',
    ];

    /** Non-narrowing PHPUnit CLI options that consume the following argument as their value. */
    private const PHPUNIT_VALUE_FLAGS = [
        '-c',
        '-d',
        '--configuration',
        '--bootstrap',
        '--cache-directory',
        '--log-junit',
        '--log-teamcity',
        '--log-events-text',
        '--log-events-verbose-text',
        '--colors',
        '--columns',
        '--order-by',
        '--random-order-seed',
        '--include-path',
        '--coverage-clover',
        '--coverage-cobertura',
        '--coverage-crap4j',
        '--coverage-html',
        '--coverage-php',
        '--coverage-text',
        '--coverage-xml',
        '--coverage-filter',
    ];

    /**
     * Return a closure hold reason if the house changed after the last passing full test run, or `null` otherwise.
     *
     * @param list<Event> $stream
     * @param list<int>   $landed lasting house change sequence numbers from {@see HouseObservedClosure}
     */
    public static function reason(array $stream, ?int $lastChangeSeq, array $landed = []): ?string
    {
        if ($lastChangeSeq === null) {
            return null;
        }

        [$fullTests, $callsBySeq, $promotions, $earliestWorkspaceSeq] = self::collect($stream);
        if ($fullTests === []) {
            return null;
        }

        if (self::coveredByPostChangeTest($fullTests, $lastChangeSeq, $earliestWorkspaceSeq)
            || self::coveredByTrialTestedPromotion($lastChangeSeq, $landed, $callsBySeq, $promotions, $fullTests, $earliestWorkspaceSeq)) {
            return null;
        }

        $preChange = array_values(array_filter(
            $fullTests,
            static fn (array $test): bool => $test['seq'] < $lastChangeSeq,
        ));
        if ($preChange !== []) {
            $lastFullTestSeq = $preChange[\count($preChange) - 1]['seq'];

            return "the house changed at seq {$lastChangeSeq} after the last full test run (seq {$lastFullTestSeq}) — re-run `test` to confirm the house suite is still green";
        }

        $lastFullTestSeq = $fullTests[\count($fullTests) - 1]['seq'];

        return "the house changed at seq {$lastChangeSeq} and the only later full test run (seq {$lastFullTestSeq}) ran inside an unpromoted or stale trial — re-run `test` to confirm the house suite is still green";
    }

    /**
     * Walk the stream once to index full passing tests, tool calls, promotions, and earliest trial run sequences.
     *
     * @param list<Event> $stream
     *
     * @return array{0: list<FullTest>, 1: array<int, Event>, 2: list<Promotion>, 3: array<string, int>}
     */
    private static function collect(array $stream): array
    {
        $fullTests = [];
        $callsBySeq = [];
        $promotions = [];
        $earliestWorkspaceSeq = [];
        /** @var array{workspace: string, operation: string, report: ?array<mixed>}|null $pendingRun */
        $pendingRun = null;

        foreach ($stream as $event) {
            if ($event->type === SessionEvent::TrialRunRecorded->value) {
                $workspace = \is_string($event->payload['workspace'] ?? null) ? $event->payload['workspace'] : '';
                if ($workspace !== '' && !isset($earliestWorkspaceSeq[$workspace])) {
                    $earliestWorkspaceSeq[$workspace] = $event->seq;
                }
                $pendingRun = [
                    'workspace' => $workspace,
                    'operation' => \is_string($event->payload['operation'] ?? null) ? $event->payload['operation'] : '',
                    'report' => \is_array($event->payload['report'] ?? null) ? $event->payload['report'] : null,
                ];
                continue;
            }
            if ($event->type === SessionEvent::TrialPromoted->value) {
                $workspace = \is_string($event->payload['workspace'] ?? null) ? $event->payload['workspace'] : '';
                if ($workspace !== '') {
                    $promotions[] = [
                        'seq' => $event->seq,
                        'workspace' => $workspace,
                        'diff_digest' => \is_string($event->payload['diff_digest'] ?? null) ? $event->payload['diff_digest'] : null,
                    ];
                }
                $pendingRun = null;
                continue;
            }
            if (\in_array($event->type, self::PENDING_RESET_EVENTS, true)) {
                $pendingRun = null;
                continue;
            }
            if ($event->type !== SessionEvent::ToolCalled->value) {
                continue;
            }

            $callsBySeq[$event->seq] = $event;
            $parsed = self::passingFullTest($event, $pendingRun);
            if ($parsed !== null) {
                $fullTests[] = $parsed;
            }
            $pendingRun = null;
        }

        return [$fullTests, $callsBySeq, $promotions, $earliestWorkspaceSeq];
    }

    /**
     * Parse a passing unscoped `test` call, or `null` when scoped, failed, unconfirmed, or lacking green counts.
     *
     * @param array{workspace: string, operation: string, report: ?array<mixed>}|null $pendingRun
     *
     * @return FullTest|null
     */
    private static function passingFullTest(Event $event, ?array $pendingRun): ?array
    {
        $payload = $event->payload;
        if (($payload['tool'] ?? null) !== 'test'
            || ($payload['awaitingConfirmation'] ?? null) === true
            || ($payload['ok'] ?? null) !== true) {
            return null;
        }

        $arguments = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
        if (self::isScoped($arguments)) {
            return null;
        }

        $raw = $payload['result'] ?? null;
        $result = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($result) || (\array_key_exists('ok', $result) && $result['ok'] !== true)) {
            return null;
        }

        $output = \is_array($result['output'] ?? null) ? $result['output'] : $result;
        if (!self::isGreenUnscopedOutput($output)) {
            return null;
        }

        return self::classifyFullTest($event->seq, $arguments, $result, $pendingRun);
    }

    /** @param array<mixed> $output */
    private static function isGreenUnscopedOutput(array $output): bool
    {
        if (($output['ok'] ?? null) !== true
            || ($output['ran'] ?? null) !== true
            || !\is_int($output['tests'] ?? null)
            || $output['tests'] < 1
            || ($output['errors'] ?? null) !== 0
            || ($output['failures'] ?? null) !== 0) {
            return false;
        }

        return !\array_key_exists('command', $output) || !self::commandIsScoped($output['command']);
    }

    /**
     * @param array<mixed>                                                            $arguments
     * @param array<mixed>                                                            $result
     * @param array{workspace: string, operation: string, report: ?array<mixed>}|null $pendingRun
     *
     * @return FullTest
     */
    private static function classifyFullTest(int $seq, array $arguments, array $result, ?array $pendingRun): array
    {
        $resultWorkspace = \is_string($result['workspace'] ?? null) && $result['workspace'] !== '' ? $result['workspace'] : null;
        $ranInTrialFlag = ($result['ran_in_trial'] ?? false) === true;
        $matchedPending = $pendingRun !== null
            && $pendingRun['operation'] === 'test'
            && ($result['ran_in_house'] ?? null) !== true
            && ($ranInTrialFlag || ($resultWorkspace !== null && $resultWorkspace === $pendingRun['workspace']))
            && ($resultWorkspace === null || $resultWorkspace === $pendingRun['workspace']);
        $inTrial = $ranInTrialFlag || $matchedPending;
        $workspace = $inTrial
            ? ($resultWorkspace ?? ($matchedPending && $pendingRun['workspace'] !== '' ? $pendingRun['workspace'] : null))
            : null;
        $report = $matchedPending ? $pendingRun['report'] : null;
        $noReportedChanges = (!\array_key_exists('changed', $result) || $result['changed'] === [])
            && (!\array_key_exists('workspace_changed', $result) || $result['workspace_changed'] === []);
        $argWorkspace = $arguments['workspace'] ?? null;
        $explicitWorkspace = \array_key_exists('workspace', $arguments)
            && $argWorkspace !== null
            && $argWorkspace !== ''
            && $argWorkspace !== 'new';

        return [
            'seq' => $seq,
            'inTrial' => $inTrial,
            'workspace' => $workspace,
            'emptyDiff' => $inTrial && $report === [] && $noReportedChanges,
            'explicitWorkspace' => $explicitWorkspace,
            'diffDigest' => $inTrial && \is_array($report) ? WhatAPromotionLands::digestOf($report) : null,
        ];
    }

    /**
     * Fail closed whenever a recorded PHPUnit command is malformed, narrows via a scoping flag, or passes any positional path.
     */
    private static function commandIsScoped(mixed $command): bool
    {
        if (!\is_string($command) || trim($command) === '') {
            return true;
        }
        $tokens = self::tokenizeCommand($command);
        if ($tokens === null || $tokens === []) {
            return true;
        }

        $phpunitIdx = self::findPhpUnitIndex($tokens);
        if ($phpunitIdx === null) {
            return true;
        }

        $count = \count($tokens);
        for ($i = $phpunitIdx + 1; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if ($tok === '--') {
                return $i + 1 < $count;
            }
            if (!str_starts_with($tok, '-')) {
                // Any positional path/file argument means PHPUnit ran a scoped subset.
                return true;
            }
            $flag = str_contains($tok, '=') ? explode('=', $tok, 2)[0] : $tok;
            if (\in_array($flag, self::PHPUNIT_SCOPING_FLAGS, true)) {
                return true;
            }
            if (!str_contains($tok, '=') && \in_array($flag, self::PHPUNIT_VALUE_FLAGS, true)) {
                if ($i + 1 >= $count) {
                    return true;
                }
                ++$i;
            }
        }

        return false;
    }

    /**
     * Split a command line into shell-like tokens; returns `null` on unclosed quotes.
     *
     * @return list<string>|null
     */
    private static function tokenizeCommand(string $command): ?array
    {
        $tokens = [];
        $current = '';
        $inToken = false;
        $quote = null;
        $len = \strlen($command);
        for ($i = 0; $i < $len; ++$i) {
            $ch = $command[$i];
            if ($quote !== null) {
                if ($ch === $quote) {
                    $quote = null;
                } elseif ($ch === '\\' && $quote === '"' && $i + 1 < $len) {
                    $current .= $command[++$i];
                } else {
                    $current .= $ch;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $inToken = true;
            } elseif ($ch === '\\' && $i + 1 < $len) {
                $current .= $command[++$i];
                $inToken = true;
            } elseif (ctype_space($ch)) {
                if ($inToken) {
                    $tokens[] = $current;
                    $current = '';
                    $inToken = false;
                }
            } else {
                $current .= $ch;
                $inToken = true;
            }
        }
        if ($quote !== null) {
            return null;
        }
        if ($inToken) {
            $tokens[] = $current;
        }

        return $tokens;
    }

    /**
     * Locate the `phpunit` binary token (skipping a leading PHP binary and its options), or `null` if absent.
     *
     * @param list<string> $tokens
     */
    private static function findPhpUnitIndex(array $tokens): ?int
    {
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $base = strtolower(basename($tokens[$i]));
            if ($base === 'phpunit' || $base === 'phpunit.phar' || $base === 'paratest') {
                return $i;
            }
            if ($i === 0 && preg_match('/^php(?:\d+(?:\.\d+)*)?(?:\.exe)?\z/', $base) === 1) {
                continue;
            }
            if (str_starts_with($tokens[$i], '-')) {
                if (\in_array($tokens[$i], ['-d', '-c', '-z'], true)) {
                    ++$i;
                }
                continue;
            }

            return null;
        }

        return null;
    }

    /** @param array<mixed> $arguments */
    private static function isScoped(array $arguments): bool
    {
        foreach (self::SCOPING_ARGS as $key) {
            if (!\array_key_exists($key, $arguments)) {
                continue;
            }
            $value = $arguments[$key];
            if ($value !== null && (!\is_string($value) || trim($value) !== '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a passing unscoped test ran on the house (or a freshly materialized empty-diff trial over the house) after `$lastChangeSeq`.
     *
     * @param list<FullTest>     $fullTests
     * @param array<string, int> $earliestWorkspaceSeq
     */
    private static function coveredByPostChangeTest(array $fullTests, int $lastChangeSeq, array $earliestWorkspaceSeq): bool
    {
        foreach ($fullTests as $test) {
            if ($test['seq'] < $lastChangeSeq) {
                continue;
            }
            if (!$test['inTrial']) {
                return true;
            }
            if ($test['emptyDiff'] && !$test['explicitWorkspace'] && $test['seq'] > $lastChangeSeq) {
                $firstSeq = $test['workspace'] !== null ? ($earliestWorkspaceSeq[$test['workspace']] ?? $test['seq']) : $test['seq'];
                if ($firstSeq > $lastChangeSeq) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether `$lastChangeSeq` is a non-merged `sandbox_promote` whose exact promoted bytes passed an unscoped trial
     * test in that workspace with no intervening lasting house change.
     *
     * @param list<int>          $landed
     * @param array<int, Event>  $callsBySeq
     * @param list<Promotion>    $promotions
     * @param list<FullTest>     $fullTests
     * @param array<string, int> $earliestWorkspaceSeq
     */
    private static function coveredByTrialTestedPromotion(
        int $lastChangeSeq,
        array $landed,
        array $callsBySeq,
        array $promotions,
        array $fullTests,
        array $earliestWorkspaceSeq,
    ): bool {
        $lastCall = $callsBySeq[$lastChangeSeq] ?? null;
        if ($lastCall === null
            || ($lastCall->payload['tool'] ?? null) !== 'sandbox_promote'
            || ($lastCall->payload['ok'] ?? null) !== true
            || ($lastCall->payload['awaitingConfirmation'] ?? null) === true) {
            return false;
        }

        $raw = $lastCall->payload['result'] ?? null;
        $result = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($result) || ($result['ok'] ?? null) !== true) {
            return false;
        }
        // Any keyed merge altered the workspace's bytes relative to what ran inside the trial.
        if (isset($result['merged']) && $result['merged'] !== []) {
            return false;
        }

        $workspace = self::promotedWorkspace($lastCall->payload, $result);
        if ($workspace === null) {
            return false;
        }

        $previousChange = self::previousChangeBefore($landed, $lastChangeSeq);
        $promotedDigest = self::matchingPromotedDigest($promotions, $workspace, $previousChange, $lastChangeSeq);
        if ($promotedDigest === null) {
            return false;
        }

        // If the workspace was already active before an earlier lasting house change, its copy had a stale baseline.
        $earliest = $earliestWorkspaceSeq[$workspace] ?? null;
        if ($earliest !== null && self::hasChangeBetween($landed, $earliest, $lastChangeSeq)) {
            return false;
        }

        foreach ($fullTests as $test) {
            if ($test['inTrial']
                && $test['workspace'] === $workspace
                && $test['seq'] < $lastChangeSeq
                && $test['diffDigest'] === $promotedDigest
                && !self::hasChangeBetween($landed, $test['seq'], $lastChangeSeq)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<mixed>         $result
     */
    private static function promotedWorkspace(array $payload, array $result): ?string
    {
        $from = \is_array($result['evidence'] ?? null) && \is_array($result['evidence']['from'] ?? null)
            ? ($result['evidence']['from']['workspace'] ?? null)
            : null;
        $asked = \is_array($payload['arguments'] ?? null) ? ($payload['arguments']['workspace'] ?? null) : null;
        foreach ([$from, $result['workspace'] ?? null, $asked] as $candidate) {
            if (\is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /** @param list<int> $landed */
    private static function previousChangeBefore(array $landed, int $lastChangeSeq): int
    {
        $prev = 0;
        foreach ($landed as $seq) {
            if ($seq < $lastChangeSeq && $seq > $prev) {
                $prev = $seq;
            }
        }

        return $prev;
    }

    /** @param list<Promotion> $promotions */
    private static function matchingPromotedDigest(array $promotions, string $workspace, int $afterSeq, int $lastChangeSeq): ?string
    {
        $matched = null;
        foreach ($promotions as $promotion) {
            if ($promotion['workspace'] === $workspace
                && $promotion['seq'] > $afterSeq
                && $promotion['seq'] <= $lastChangeSeq + 1) {
                $matched = $promotion['diff_digest'];
            }
        }

        return \is_string($matched) && $matched !== '' ? $matched : null;
    }

    /** @param list<int> $landed */
    private static function hasChangeBetween(array $landed, int $fromSeq, int $toSeq): bool
    {
        foreach ($landed as $seq) {
            if ($seq > $fromSeq && $seq < $toSeq) {
                return true;
            }
        }

        return false;
    }
}
