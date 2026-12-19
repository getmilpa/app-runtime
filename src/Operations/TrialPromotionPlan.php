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

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Agent\AppliedTrials;
use Milpa\AppRuntime\Agent\KeyedDeclarations;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Bind a promotion to the source bytes, target and per-key merges judged by the house.
 *
 * @phpstan-type Change array{status: string, sha256: ?string}
 * @phpstan-type Files array{writes: array<string, string>, deletes: list<string>}
 * @phpstan-type Merge array{bytes: string, touched: list<string>, conflicts: list<string>, houseSha: ?string}
 *
 * @internal
 */
final readonly class TrialPromotionPlan
{
    /**
     * @param array<string, Change> $diff
     * @param list<string>          $paths
     * @param array<string, string> $writes
     * @param list<string>          $deletes
     * @param array<string, Merge>  $merges
     */
    private function __construct(
        public TrialWorkspace $workspace,
        public array $diff,
        public array $paths,
        public array $writes,
        public array $deletes,
        public array $merges,
    ) {
    }

    /**
     * A refusal leaves the original workspace open. Only a complete plan can reach the host.
     *
     * @param array<string, Change> $diff
     *
     * @return self|array<string, mixed>
     */
    public static function prepare(TrialWorkspace $ws, array $diff, ?ToolContext $authority): self|array
    {
        $resolution = self::protectedPaths(array_keys($diff)) ?? self::staging($diff) ?? self::resolve($ws, $diff);
        if (!isset($resolution['merges'])) {
            return $resolution;
        }
        if ($diff === []) {
            return ['ok' => false, 'error' => 'nothing changed in this trial; there is nothing to promote'];
        }

        (new PluginAuthoringPolicy($ws->root))->authorizePaths($authority ?? ToolContext::cli(), array_keys($diff), $ws->copy);
        $files = self::read($ws, $diff);

        return is_string($files)
            ? ['ok' => false, 'error' => 'the trial changed while preparing its promotion']
            : self::plan($ws, $diff, $files, $resolution['merges']);
    }

    /**
     * Read each non-deleted path exactly once and check its hash. An observation
     * and a promotion both reject a source that moved after the host judged it.
     *
     * @param array<string, Change> $diff
     *
     * @return Files|string the payload or the first unreadable path
     */
    public static function read(TrialWorkspace $ws, array $diff): array|string
    {
        $writes = [];
        $deletes = [];
        foreach ($diff as $rel => $entry) {
            if ($entry['status'] === 'deleted') {
                $deletes[] = $rel;
            } else {
                $bytes = $ws->judgedBytes($rel, $entry['sha256']);
                if ($bytes === null) {
                    return $rel;
                }
                $writes[$rel] = $bytes;
            }
        }

        return ['writes' => $writes, 'deletes' => $deletes];
    }

    /**
     * @param list<string> $paths
     *
     * @return array{ok: false, error: string}|null
     */
    private static function protectedPaths(array $paths): ?array
    {
        // A TRIAL CARRIES PLAIN NAMES ONLY (the third independent review of greenhouse decisions/0625, M1). A
        // case-folding filesystem resolves a name by rules of its own — it folds Unicode case and ignores invisible
        // characters — so a name that differs from the house's token store or its `.env` only by such characters IS
        // that file there. Rather than predict every filesystem, a promotion carries printable ASCII paths only; over
        // those, folding is ASCII case alone and every refusal by name below is exact. The path is shown escaped, so
        // an invisible character can be seen in the refusal.
        $unplain = array_values(array_filter($paths, static fn (string $rel): bool => preg_match('/[^\x20-\x7E]/', $rel) === 1));
        if ($unplain !== []) {
            return ['ok' => false, 'error' => 'a trial never carries a path whose name is not plain printable ASCII — '
                . implode(', ', array_map(static fn (string $rel): string => (string) json_encode($rel, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), $unplain))
                . '; rename it in the trial and promote again; nothing was promoted'];
        }
        // A TRIAL NEVER CARRIES WHAT THE HOUSE APPLIES ON ITS OWN (greenhouse decisions/0586). That list is a
        // person's act; a seat does not write it through a rehearsal, whatever it may write.
        if (array_filter($paths, static fn (string $rel): bool => SecretFiles::names([AppliedTrials::PATH], $rel)) !== []) {
            return ['ok' => false, 'error' => 'a trial never carries the list of what the house applies on its own — a person admits an operation with sandbox:admit; nothing was promoted'];
        }
        // NOR THE BOOK OF STANDING GRANTS (greenhouse decisions/0615): what a person granted, what the house measured
        // and what it absorbed are written by the house as they happen, never carried in by a rehearsal. The book is
        // two files — its lines and its head — and neither crosses.
        // Every refusal by name compares as a case-insensitive filesystem resolves the path (the review of 0625, M1).
        $book = [\Milpa\AppRuntime\Standing\StandingLedger::PATH, \Milpa\AppRuntime\Standing\StandingLedger::PATH . \Milpa\AppRuntime\Standing\StandingLedger::HEAD];
        if (array_filter($paths, static fn (string $rel): bool => SecretFiles::names($book, $rel)) !== []) {
            return ['ok' => false, 'error' => 'a trial never carries the book of standing grants — a person gives one with standing:grant, and the house writes the rest itself; nothing was promoted'];
        }
        // NOR ANYTHING NO COPY CARRIES (greenhouse decisions/0625 §4): the house's secret files, its bearer stores and
        // its books of who may do what. No copy carries them, so a trial that has one CREATED it — and promoting it
        // would write a rehearsal's enrollment ledger, token store or declaration ledger over the house's own.
        $carried = array_values(array_filter($paths, static fn (string $rel): bool => SecretFiles::withheldFromCopy($rel)));

        return $carried === [] ? null
            : ['ok' => false, 'error' => 'a trial never carries what no copy of the house carries — ' . implode(', ', array_map(static fn (string $rel): string => "«{$rel}»", $carried))
                . ' is the house\'s own, written by the house and never by a rehearsal; nothing was promoted'];
    }

    /**
     * @param array<string, Change> $diff
     *
     * @return array{ok: false, error: string}|null
     */
    private static function staging(array $diff): ?array
    {
        // UNFINISHED MULTIPART STAGING NEVER LANDS ALONGSIDE REAL FILES (greenhouse evidence/1297, Big One v3).
        // A standalone single-file `.milpa-part` trial remains valid for non-composable multipart handoffs,
        // and deleting a `.milpa-part` during `mode=finish` cleans up the house; only an added/modified
        // `.milpa-part` mixed with real files is refused fail-closed.
        $staging = array_keys(array_filter($diff, static fn (array $entry, string $rel): bool =>
            $entry['status'] !== 'deleted' && str_ends_with(strtolower($rel), '.milpa-part'), ARRAY_FILTER_USE_BOTH));
        if ($staging !== [] && \count($staging) < \count($diff)) {
            return ['ok' => false, 'error' => 'a mixed trial never promotes unfinished multipart staging files — '
                . implode(', ', array_map(static fn (string $rel): string => "«{$rel}»", $staging))
                . '; finish the multipart write with implement mode=finish (or discard it with mode=reset) before promoting; nothing was promoted'];
        }

        return null;
    }

    /**
     * @param array<string, Change> $diff
     *
     * @return array{merges: array<string, Merge>}|array{ok: false, error: string, stale?: list<string>, conflicts?: array<string, list<string>>}
     */
    private static function resolve(TrialWorkspace $ws, array $diff): array
    {
        // NO MERGE OF WHAT ACTUALLY COLLIDES (greenhouse decisions/0467, refining 0068). A moved keyed
        // declaration store is judged per key: the keys this trial touched merge into the house when the
        // house did not move them; a key both sides changed is a conflict, named. Any other moved file is
        // a new proposal, exactly as before.
        $merges = $conflicts = $stale = [];
        foreach ($ws->stale() as $rel) {
            $merge = KeyedDeclarations::handles($rel) && ($diff[$rel]['status'] ?? null) !== 'deleted'
                ? KeyedDeclarations::merge($ws->root, $ws->baseDirectory(), $ws->copy, $rel, $ws->manifest())
                : null;
            if ($merge === null) {
                $stale[] = $rel;
            } elseif ($merge['conflicts'] !== []) {
                $conflicts[$rel] = $merge['conflicts'];
            } else {
                $merges[$rel] = $merge;
            }
        }

        return $stale === [] && $conflicts === [] ? ['merges' => $merges] : [
            'ok' => false,
            'error' => 'the target moved since the trial; this is a new proposal',
            ...array_filter(['stale' => $stale, 'conflicts' => $conflicts]),
        ];
    }

    /**
     * Recheck the moved stores after preparing the bytes. The undo receipt
     * names the merged bytes that will actually land (decisions/0467).
     *
     * @param array<string, Change> $diff
     * @param Files                 $files
     * @param array<string, Merge>  $merges
     *
     * @return self|array{ok: false, error: string}
     */
    private static function plan(TrialWorkspace $ws, array $diff, array $files, array $merges): self|array
    {
        foreach ($merges as $rel => $merge) {
            $files['writes'][$rel] = $merge['bytes'];
            $diff[$rel] = ['status' => $diff[$rel]['status'], 'sha256' => hash('sha256', $merge['bytes'])];
        }
        foreach ($ws->stale() as $rel) {
            $current = is_file($ws->root . '/' . $rel) ? (hash_file('sha256', $ws->root . '/' . $rel) ?: null) : null;
            if (! isset($merges[$rel]) || $merges[$rel]['houseSha'] !== $current) {
                return ['ok' => false, 'error' => 'the target moved while preparing its promotion'];
            }
        }
        $paths = array_keys($diff);
        sort($paths);

        return new self($ws, $diff, $paths, $files['writes'], $files['deletes'], $merges);
    }
}
