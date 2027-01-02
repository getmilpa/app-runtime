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
     * Formats open non-empty trials as a concise, bounded, single-line summary for notices and refusals.
     *
     * @param array<array-key, mixed> $openTrials
     */
    public static function describe(array $openTrials, int $maxTrials = 5, int $maxFiles = 5): string
    {
        $items = [];
        foreach ($openTrials as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $workspace = $entry['workspace'] ?? null;
            $rawFiles = $entry['files'] ?? null;
            if (!\is_string($workspace) || preg_match(TrialRouter::WORKSPACE_PATTERN, $workspace) !== 1 || !\is_array($rawFiles)) {
                continue;
            }
            $files = [];
            foreach ($rawFiles as $file) {
                if (\is_string($file) && trim($file) !== '') {
                    $files[] = strtr(trim($file), ["\r" => ' ', "\n" => ' ', '(' => '[', ')' => ']']);
                }
            }
            if ($files === []) {
                continue;
            }
            $count = \count($files);
            $shown = \array_slice($files, 0, $maxFiles);
            $listed = implode(', ', $shown) . ($count > $maxFiles ? ', +' . ($count - $maxFiles) . ' more' : '');
            $items[] = \sprintf('%s (%d %s: %s)', $workspace, $count, $count === 1 ? 'file' : 'files', $listed);
        }
        if ($items === []) {
            return '';
        }
        $total = \count($items);
        $shown = \array_slice($items, 0, $maxTrials);

        return implode(', ', $shown) . ($total > $maxTrials ? ', +' . ($total - $maxTrials) . ' more' : '');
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
            $files = array_keys($diff);
            sort($files, \SORT_STRING);

            return $files;
        } catch (\Throwable) {
            return null;
        }
    }
}
