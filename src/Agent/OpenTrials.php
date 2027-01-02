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
use Milpa\Agent\SessionStore;
use Milpa\Command\Consent\OperationId;
use Milpa\EventStore\Event;

/**
 * Read-only discovery of open, non-empty trial workspaces belonging to a single session.
 *
 * Scoped strictly to `$sessionId`'s own stream (`session.trial_run_recorded` and trial receipts
 * in `session.tool_called`) minus workspaces promoted or discarded in that same stream. Never scans
 * `var/trials/` globally so unrelated parent, child, or sibling trials can never leak across sessions.
 *
 * @internal
 */
final class OpenTrials
{
    /** Strict upper bound on the rendered single-line open-trials summary. */
    public const MAX_SUMMARY_BYTES = 1024;

    /** Maximum UTF-8 byte length kept for any individual file path in the rendered summary. */
    private const MAX_PATH_BYTES = 80;

    /**
     * Collects remaining open trial workspaces touched by `$sessionId` with non-empty diffs on disk.
     *
     * @return list<array{workspace: string, files: list<string>}>
     */
    public static function forSession(SessionStore $sessions, string $sessionId, ?string $root): array
    {
        if ($root === null || $root === '') {
            return [];
        }

        try {
            $events = $sessions->stream($sessionId);
        } catch (\Throwable) {
            return [];
        }

        $touched = [];
        $closed = [];
        foreach ($events as $event) {
            self::foldEvent($event, $touched, $closed);
        }

        $open = [];
        foreach (array_keys(array_diff_key($touched, $closed)) as $id) {
            $files = self::openDiffFiles($root, $id);
            if ($files !== null) {
                $open[] = ['workspace' => $id, 'files' => $files];
            }
        }

        return $open;
    }

    /**
     * Formats open non-empty trials as a concise, bounded, valid UTF-8 single-line summary for notices and refusals.
     *
     * @param array<array-key, mixed> $openTrials
     */
    public static function describe(array $openTrials, int $maxTrials = 5, int $maxFiles = 5): string
    {
        $items = [];
        foreach ($openTrials as $entry) {
            $item = self::formatEntry($entry, $maxFiles);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        if ($items === []) {
            return '';
        }

        return self::packSummary($items, $maxTrials);
    }

    private static function formatEntry(mixed $entry, int $maxFiles): ?string
    {
        if (!\is_array($entry)) {
            return null;
        }
        $workspace = $entry['workspace'] ?? null;
        $rawFiles = $entry['files'] ?? null;
        if (!\is_string($workspace) || preg_match(TrialRouter::WORKSPACE_PATTERN, $workspace) !== 1 || !\is_array($rawFiles)) {
            return null;
        }
        $totalFiles = 0;
        $files = [];
        foreach ($rawFiles as $file) {
            if (!\is_string($file) && !\is_int($file)) {
                continue;
            }
            $raw = (string) $file;
            if ($raw === '') {
                continue;
            }
            ++$totalFiles;
            $clean = self::sanitizePath($raw);
            if ($clean !== null) {
                $files[] = $clean;
            }
        }
        if ($totalFiles === 0) {
            return null;
        }
        $unit = $totalFiles === 1 ? 'file' : 'files';
        if ($files === []) {
            return \sprintf('%s (%d %s)', $workspace, $totalFiles, $unit);
        }
        $limit = max(1, $maxFiles);
        $prefix = \sprintf('%s (%d %s: ', $workspace, $totalFiles, $unit);
        $entryCap = self::MAX_SUMMARY_BYTES - 32;
        $shown = [];
        $used = \strlen($prefix) + 1; // closing ")"
        foreach (\array_slice($files, 0, $limit) as $index => $file) {
            $sep = $shown === [] ? 0 : 2;
            $rem = $totalFiles - ($index + 1);
            $tail = $rem > 0 ? \strlen(', +' . $rem . ' more') : 0;
            if ($shown !== [] && $used + $sep + \strlen($file) + $tail > $entryCap) {
                break;
            }
            $shown[] = $file;
            $used += $sep + \strlen($file);
        }
        $omitted = $totalFiles - \count($shown);
        $listed = implode(', ', $shown) . ($omitted > 0 ? ', +' . $omitted . ' more' : '');

        return $prefix . $listed . ')';
    }

    private static function sanitizePath(string $raw): ?string
    {
        $clean = self::normalizePath($raw);
        $clean = strtr($clean, ["\r" => ' ', "\n" => ' ', '(' => '[', ')' => ']']);
        $clean = trim((string) preg_replace('/[\p{C}\x{0085}\x{2028}\x{2029}]+/u', ' ', $clean));
        if ($clean === '') {
            return null;
        }
        if (\strlen($clean) > self::MAX_PATH_BYTES) {
            $clean = rtrim(mb_strcut($clean, 0, self::MAX_PATH_BYTES - 3, 'UTF-8')) . '...';
        }

        return $clean;
    }

    /**
     * Preserve valid UTF-8 paths intact and deterministically escape each invalid byte as `\xHH`
     * so structured JSON results and summaries never fail encoding or drop non-UTF-8 filenames.
     */
    private static function normalizePath(string $raw): string
    {
        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }
        $out = '';
        $len = \strlen($raw);
        for ($i = 0; $i < $len;) {
            $byte = \ord($raw[$i]);
            $width = match (true) {
                $byte < 0x80 => 1,
                $byte >= 0xC2 && $byte <= 0xDF => 2,
                $byte >= 0xE0 && $byte <= 0xEF => 3,
                $byte >= 0xF0 && $byte <= 0xF4 => 4,
                default => 0,
            };
            $chunk = $width > 0 && $i + $width <= $len ? substr($raw, $i, $width) : '';
            if ($chunk !== '' && mb_check_encoding($chunk, 'UTF-8')) {
                $out .= $chunk;
                $i += $width;
            } else {
                $out .= \sprintf('\\x%02X', $byte);
                ++$i;
            }
        }

        return $out;
    }

    /**
     * Pack formatted trial entries within `$maxTrials` and {@see self::MAX_SUMMARY_BYTES}.
     *
     * @param non-empty-list<string> $items
     */
    private static function packSummary(array $items, int $maxTrials): string
    {
        $total = \count($items);
        $cap = max(1, $maxTrials);
        $kept = [];
        $usedBytes = 0;

        foreach ($items as $index => $item) {
            if (\count($kept) >= $cap) {
                break;
            }
            $prefixLen = $kept === [] ? 0 : 2; // ", "
            $remainingAfter = $total - ($index + 1);
            $tailLen = $remainingAfter > 0 ? \strlen(', +' . $remainingAfter . ' more') : 0;
            if ($kept !== [] && $usedBytes + $prefixLen + \strlen($item) + $tailLen > self::MAX_SUMMARY_BYTES) {
                break;
            }
            $kept[] = $item;
            $usedBytes += $prefixLen + \strlen($item);
        }

        $omitted = $total - \count($kept);

        return implode(', ', $kept) . ($omitted > 0 ? ', +' . $omitted . ' more' : '');
    }

    /**
     * @param array<string, true> $touched
     * @param array<string, true> $closed
     */
    private static function foldEvent(Event $event, array &$touched, array &$closed): void
    {
        $payload = $event->payload;
        if ($event->type === SessionEvent::TrialRunRecorded->value) {
            self::mark($touched, $payload['workspace'] ?? null);

            return;
        }
        if ($event->type === SessionEvent::TrialPromoted->value || $event->type === SessionEvent::TrialDiscarded->value) {
            self::mark($closed, $payload['workspace'] ?? null);

            return;
        }
        if ($event->type === SessionEvent::ToolCalled->value) {
            self::foldToolCall($payload, $touched, $closed);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, true>  $touched
     * @param array<string, true>  $closed
     */
    private static function foldToolCall(array $payload, array &$touched, array &$closed): void
    {
        if (($payload['mutating'] ?? null) !== true || ($payload['awaitingConfirmation'] ?? false) === true) {
            return;
        }

        $decoded = \is_string($payload['result'] ?? null) ? json_decode($payload['result'], true) : null;
        if (!\is_array($decoded)) {
            return;
        }
        $tool = $payload['tool'] ?? null;
        if (($payload['ok'] ?? null) !== false
            && self::isComposableTool($tool)
            && ($decoded['ran_in_trial'] ?? null) === true
            && ($decoded['applied'] ?? false) !== true) {
            self::mark($touched, $decoded['workspace'] ?? null);
        }
        if (\is_string($tool) && $tool !== ''
            && ((new OperationId($tool))->is('sandbox:promote') || (new OperationId($tool))->is('sandbox:discard'))
            && ($payload['ok'] ?? null) === true
            && ($decoded['ok'] ?? null) === true) {
            $args = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
            self::mark($closed, $args['workspace'] ?? ($decoded['workspace'] ?? null));
        }
    }

    private static function isComposableTool(mixed $tool): bool
    {
        if (!\is_string($tool) || $tool === '') {
            return false;
        }
        $id = new OperationId($tool);
        foreach (TrialRouter::COMPOSABLE as $allowed) {
            if ($id->is($allowed)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, true> $set */
    private static function mark(array &$set, mixed $workspace): void
    {
        if (\is_string($workspace) && preg_match(TrialRouter::WORKSPACE_PATTERN, $workspace) === 1) {
            $set[$workspace] = true;
        }
    }

    /** @return list<string>|null */
    private static function openDiffFiles(string $root, string $id): ?array
    {
        try {
            $workspace = TrialWorkspace::open($root, $id);
            if ($workspace === null) {
                return null;
            }
            $diff = $workspace->diff();
            if ($diff === []) {
                return null;
            }
            $files = array_map(
                static fn (int|string $path): string => self::normalizePath((string) $path),
                array_keys($diff),
            );
            sort($files, \SORT_STRING);

            return $files;
        } catch (\Throwable) {
            return null;
        }
    }
}
