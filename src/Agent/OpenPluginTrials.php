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

use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;

/**
 * Detects open, fresh, non-empty trials of THIS session already authoring a target plugin so
 * omitting `workspace` on `make` fails closed instead of silently scattering files across isolated
 * copies (greenhouse evidence/1317).
 *
 * Scoped strictly to the active session's own successful trial runs: standalone callers without a
 * session, failed or empty trials, and another session's open trials never interfere.
 * Purely read-only: never creates, modifies, or discards any trial workspace.
 *
 * @internal
 */
final class OpenPluginTrials
{
    /**
     * Returns a fail-closed refusal naming open fresh trials of `$sessionId` for `$plugin`,
     * or `null` when no session is bound or no matching open trial exists.
     */
    public static function refusalForOmittedWorkspace(
        string $root,
        string $plugin,
        ?SessionStore $sessions = null,
        ?string $sessionId = null,
    ): ?string {
        if ($sessions === null || $sessionId === null || $sessionId === '') {
            return null;
        }

        $open = self::forPlugin($root, $plugin, $sessions, $sessionId);
        if ($open === []) {
            return null;
        }

        $latest = $open[0];
        $listed = implode(', ', $open);

        return sprintf(
            'Open trial workspace already exists for plugin «%s» (%s). Pass workspace="%s" to continue scaffolding in that trial copy, or workspace="new" to explicitly open a separate trial. Nothing ran.',
            $plugin,
            $listed,
            $latest,
        );
    }

    /**
     * Open, undecided, non-stale, non-empty trial IDs of `$sessionId` currently authoring
     * `$plugin`, ordered newest-first by last successful trial run in this session.
     *
     * @return list<string>
     */
    public static function forPlugin(string $root, string $plugin, SessionStore $sessions, string $sessionId): array
    {
        $seen = [];
        $matched = [];

        foreach (array_reverse($sessions->stream($sessionId)) as $event) {
            if ($event->type !== SessionEvent::TrialRunRecorded->value || ($event->payload['exit'] ?? null) !== 0) {
                continue;
            }
            $id = $event->payload['workspace'] ?? null;
            if (!\is_string($id) || $id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            try {
                $workspace = TrialWorkspace::open($root, $id);
                if ($workspace === null || !$workspace->hasCurrentInputs()) {
                    continue;
                }
                $diff = $workspace->diff();
            } catch (\Throwable) {
                continue;
            }

            if ($diff !== [] && self::belongsToPlugin($workspace, $diff, $plugin)) {
                $matched[] = $id;
            }
        }

        return $matched;
    }

    /**
     * @param array<string, array{status: string, sha256: ?string}> $diff
     */
    private static function belongsToPlugin(TrialWorkspace $workspace, array $diff, string $plugin): bool
    {
        $bound = TrialRouter::boundPlugin($workspace);
        if ($bound !== null) {
            return $bound === $plugin;
        }

        $srcPrefix = "src/Plugins/{$plugin}/";
        $testsPrefix = "tests/Plugins/{$plugin}/";
        foreach (array_keys($diff) as $path) {
            if (str_starts_with($path, $srcPrefix) || str_starts_with($path, $testsPrefix)) {
                return true;
            }
        }

        return false;
    }
}
