<?php

/**
 * This file is part of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Framework;

use Milpa\AppRuntime\Support\ChildProcess;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * WHAT `framework:*` ACTUALLY DECIDES — separate from the operations, and TAKING a root.
 *
 * 🚨 IT LIVES HERE BECAUSE OF A TESTABILITY FACT, not tidiness. `CommandProvider` fixes an operation
 * group's constructor to no arguments, so a handler has to resolve the app root itself — and
 * `Capabilities::raizDeLaApp()` asks Composer, which answers for the app that is really running. There
 * is no seam: with the deciding inside the handlers, no test could point them at a fixture house, and
 * the coverage floor said so at 92.51% against a floor of 95 (greenhouse decisions/0295).
 *
 * So the operations declare and delegate, and everything that decides takes a `$root`. The only parts
 * that remain untestable offline are the two in {@see FrameworkRelease} that reach the registry, and
 * those are measured on cattle with the numbers written where they are ignored.
 */
final class FrameworkUpdate
{
    /**
     * What this house was born from and which of the files it received have changed since.
     *
     * Needs no network: the birth record is on disk and hashing the tree is local. Absent a record it
     * still answers with zeros — next to the sentence that says they mean nothing, because «nothing
     * changed» and «I cannot say» are different answers (greenhouse decisions/0293).
     *
     * @return array<string, mixed>
     */
    public static function provenance(string $root): array
    {
        $summary = FrameworkDivergence::summary($root);
        if ($summary === null) {
            return [
                'version' => FrameworkStamp::version($root),
                'born' => null,
                'untouched' => 0,
                'customized' => 0,
                'deleted' => 0,
                'files' => [],
                // «Nothing changed» and «I cannot say» are different answers, and zeros would print the
                // first while meaning the second (greenhouse decisions/0293).
                'cannot_say' => 'this house carries no birth record, so nothing can say what it has changed — houses created with milpa/framework 0.48 or later record it',
            ];
        }

        return [
            'version' => FrameworkStamp::version($root),
            'born' => $summary['born'],
            'untouched' => $summary['untouched'],
            'customized' => $summary['customized'],
            'deleted' => $summary['deleted'],
            'files' => array_values(array_filter(
                FrameworkDivergence::rows($root),
                static fn (array $row): bool => $row['status'] !== FrameworkDivergence::UNTOUCHED,
            )),
        ];
    }

    /**
     * What a release would do to this house, file by file — and nothing about what it would take.
     *
     * `$version` omitted means «the newest published», which is the one branch here that reaches the
     * registry. Given a version, the answer comes from the per-release cache alone.
     *
     * @return array<string, mixed>
     */
    public static function diff(string $root, ?string $version): array
    {
        [$version, $ships, $refusal] = self::against($root, $version);
        if ($refusal !== null) {
            return ['against' => $version, 'actionable' => 0, 'files' => [], 'cannot_say' => $refusal];
        }

        $rows = FrameworkReconciliation::rows($root, $ships);
        $summary = FrameworkReconciliation::summary($root, $ships);
        if ($rows === null || $summary === null) {
            return [
                'against' => $version,
                'actionable' => 0,
                'files' => [],
                'cannot_say' => 'this house carries no birth record, so a newer release cannot be compared against anything',
            ];
        }

        return [
            'against' => $version,
            'actionable' => $summary['actionable'],
            'files' => array_values(array_filter(
                $rows,
                static fn (array $row): bool => !\in_array($row['status'], [FrameworkReconciliation::SETTLED, FrameworkReconciliation::KEPT], true),
            )),
        ];
    }

    /**
     * Writes only what the reconciliation calls `offered` or `added`, and says what it left.
     *
     * ── WHY ONLY THOSE TWO ──────────────────────────────────────────────────────────────────────────
     *
     * `offered` is «the skeleton moved this file and the house did not» — the one case where taking the
     * new bytes loses nothing, because the bytes being replaced are the ones the skeleton handed over.
     * `added` is a file this house does not have. Everything else is left, by name:
     *
     *   · `conflicted` — both moved. Overwriting is losing the house's work; a person decides, with a diff.
     *   · `kept`       — the house moved it and the skeleton did not. There is nothing to take.
     *   · `unrecorded` — the house has it and its birth bytes were never recorded, so nothing can say
     *                    whether it diverged. That is the `conflicted` risk without the evidence.
     *   · `settled`    — already identical.
     *
     * ── AND WHY IT REFUSES WITHOUT GIT ──────────────────────────────────────────────────────────────
     *
     * 🚨 `Reversibility::ManualRecovery` above is a PROMISE that a person can get back. Git is how, and
     * the panel's own copy says so in as many words — «you will see that file change in git». So this
     * refuses when git cannot be that: not a repository, or the targets already carry uncommitted
     * changes. Writing over an uncommitted edit is the one way this operation could destroy work that
     * has no copy anywhere, and declaring recoverability while removing the means is worse than
     * declaring the act irreversible.
     *
     * @return array<string, mixed>
     */
    public static function apply(string $root, ?string $version, ?BootWitnessInterface $witness = null): array
    {
        [$version, $ships, $refusal] = self::against($root, $version);
        if ($refusal !== null) {
            return self::refused($refusal);
        }

        $rows = FrameworkReconciliation::rows($root, $ships);
        if ($rows === null) {
            return self::refused('this house carries no birth record, so nothing can be judged safe to take');
        }

        $takeable = array_values(array_filter(
            $rows,
            static fn (array $row): bool => \in_array($row['status'], [FrameworkReconciliation::OFFERED, FrameworkReconciliation::ADDED], true),
        ));
        $left = array_values(array_map(
            static fn (array $row): array => ['path' => $row['path'], 'why' => $row['status']],
            array_filter(
                $rows,
                static fn (array $row): bool => \in_array($row['status'], [FrameworkReconciliation::CONFLICTED, FrameworkReconciliation::UNRECORDED], true),
            ),
        ));

        if ($takeable === []) {
            // Without `ok`: nothing was asked for that could not be done, and the steps of an upgrade can be run again.
            return ['applied' => [], 'left' => $left, 'refused' => 'nothing is safe to take: every file is either already the newest, one this house changed, or one whose original was never recorded'];
        }

        $blocked = self::gitCannotBeTheWayBack($root, array_column($takeable, 'path'));
        if ($blocked !== null) {
            return self::refused($blocked, $left);
        }

        // Fetched a second time, on purpose: the hashes came from a cache that could be days old, and
        // the BYTES are what gets written. A cache is a fine answer to «what would change»; it is not
        // one to «what shall I write into this house».
        $tree = FrameworkRelease::fetch($version, $root);
        if ($tree === null) {
            return self::refused('the release could not be fetched to take its bytes from', $left);
        }

        // THE HOUSE AS IT WOULD BE BOOTS FIRST (greenhouse decisions/0515): with a witness, a release the house
        // cannot boot with writes nothing, and one that fails after landing is put back.
        $taken = FrameworkApply::takeIfItBoots($tree, $root, array_column($takeable, 'path'), $witness);
        if ($taken['refused'] !== null) {
            FrameworkRelease::discard($tree);

            return self::refused($taken['refused'], $left) + $taken['said'];
        }
        $applied = $taken['applied'];
        $said = $taken['said'];

        // WHAT IS TAKEN STAYS WRITTEN (greenhouse decisions/0483): measured on Surco, an apply that left no
        // record made the taken file read as the house's own edit and the version never moved.
        $hashes = [];
        foreach ($applied as $path) {
            $hashes[$path] = (string) hash_file('sha256', $root . '/' . $path);
        }
        FrameworkStamp::recordTaken($root, $version, $hashes);
        FrameworkRelease::discard($tree);

        return ['applied' => $applied, 'left' => $left] + $said;
    }

    /**
     * Nothing was written, and `ok` says so to every surface: the exit code, the HTTP status and the MCP error read it,
     * and an answer without it is taken for a success.
     *
     * @param list<array{path: string, why: string}> $left
     *
     * @return array{ok: false, applied: array{}, left: list<array{path: string, why: string}>, refused: string}
     */
    private static function refused(string $why, array $left = []): array
    {
        return ['ok' => false, 'applied' => [], 'left' => $left, 'refused' => $why];
    }

    /**
     * The release to judge against and its hashes, or the sentence saying why neither is available.
     *
     * @return array{string, array<string, string>, null}|array{?string, array{}, string}
     */
    private static function against(string $root, ?string $asked): array
    {
        $version = ($asked !== null && $asked !== '') ? $asked : FrameworkRelease::latest();
        if ($version === null) {
            return [null, [], 'the package registry could not be reached, so there is nothing to compare against'];
        }
        // `cache: false` for the READ. Persisting is what made `Mutation::None` a falsehood, and the
        // fix was to stop writing rather than to declare something more comfortable (decisions/0296).
        $ships = FrameworkRelease::ships($version, $root, cache: false);
        if ($ships === null) {
            return [$version, [], 'release ' . $version . ' could not be fetched'];
        }

        return [$version, $ships, null];
    }

    /**
     * Why git cannot be the way back for these paths, or null when it can.
     *
     * @param list<string> $paths
     */
    private static function gitCannotBeTheWayBack(string $root, array $paths): ?string
    {
        // Git through ChildProcess, never `2>/dev/null`: inside a rehearsal's trial the redirect fails and the shell
        // never runs git, so every house read as «not a repository» (greenhouse evidence/1060).
        [$status] = ChildProcess::lines(['git', '-C', $root, 'rev-parse', '--is-inside-work-tree']);
        if ($status !== 0) {
            return 'this house is not a git repository, so there would be no way back from an overwrite — commit it to git first, or take the files by hand';
        }

        // 🚨 TRACKED FIRST, AND CLEAN SECOND. `git status --porcelain` answers EMPTY for a file git has
        // never seen — an untracked or ignored one — which reads exactly like «clean». Measured in the
        // real lab layout, where the app sits inside this house's own repository under a gitignored
        // `var/lab/`: `rev-parse` said yes, `status` said clean, and git held no copy of a single file.
        // The guard would have declared a way back that did not exist (greenhouse decisions/0295).
        $untracked = [];
        $dirty = [];
        foreach ($paths as $path) {
            [$tracked] = ChildProcess::lines(['git', '-C', $root, 'ls-files', '--error-unmatch', '--', $path]);
            if ($tracked !== 0) {
                // A file the release ADDS is not in this house yet, so of course git has never seen it:
                // writing it destroys nothing and `git status` will show it as new.
                if (is_file($root . '/' . $path)) {
                    $untracked[] = $path;
                }

                continue;
            }
            [$code, $lines] = ChildProcess::lines(['git', '-C', $root, 'status', '--porcelain', '--', $path]);
            if ($code === 0 && $lines !== []) {
                $dirty[] = $path;
            }
        }
        if ($untracked !== []) {
            return 'git has never seen these files, so committing them is the only way back and it has not happened: ' . implode(', ', $untracked);
        }
        if ($dirty !== []) {
            return 'these files carry uncommitted changes, and writing over them would destroy work with no copy anywhere: ' . implode(', ', $dirty);
        }

        return null;
    }
}
