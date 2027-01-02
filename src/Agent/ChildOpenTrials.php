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

use Milpa\Agent\SessionStore;

/**
 * Read-only discovery of open, non-empty trial workspaces left behind by a specific child sub-agent.
 *
 * Delegates strictly to {@see OpenTrials::forSession()} so child reports and parent session
 * snapshots share one stream-scoped discovery implementation.
 *
 * @internal
 */
final class ChildOpenTrials
{
    /**
     * Attaches `trials` to `$report` only when the child left at least one open non-empty trial on disk.
     *
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    public static function attach(SessionStore $sessions, string $childId, ?string $root, array $report): array
    {
        $open = self::collect($sessions, $childId, $root);

        return $open === [] ? $report : $report + ['trials' => $open];
    }

    /**
     * Collects remaining open trial workspaces touched by `$childId` with non-empty diffs on disk.
     *
     * @return list<array{workspace: string, files: list<string>}>
     */
    public static function collect(SessionStore $sessions, string $childId, ?string $root): array
    {
        return OpenTrials::forSession($sessions, $childId, $root);
    }
}
