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

use Milpa\AppRuntime\Support\HouseFile;
use Milpa\AppRuntime\Support\VerifiedHouseChange;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Support\ChildProcess;
use Milpa\AppRuntime\Support\ShellArgument;
use Milpa\Command\Effect\Subject;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * A DISPOSABLE COPY of the app root, where a trial may run and only the HOST decides what changed.
 *
 * ── WHY A COPY AND NOT A BRANCH ─────────────────────────────────────────────────────────────────
 *
 * greenhouse decisions/0068: the trial must not create a second house. A copy under
 * `var/trials/<id>/` is the app minus its state — no `var/` (the session stream lives there, and a
 * second stream would be a second truth) and no file that holds a secret ({@see SecretFiles}: a secret
 * does not travel into a throwaway, and the house says which files those are in one place).
 * The copy carries its own empty `var/` so the trial process boots, and the runner
 * (`trial-run.php`) so it can execute one operation the way the TUI does.
 *
 * ── WHY THE HOST COMPUTES THE DIFF ──────────────────────────────────────────────────────────────
 *
 * Because the diff is what the human audits, and a copy that reported its own changes could lie. The
 * host walks the copy against itself: the runner file and the copy's `var/` are never part of a
 * change, because they are the trial's own machinery, not its result (0069 §8).
 */
final class TrialWorkspace
{
    /** The confinement the runner imposes — named here so the runner and the confinement agree. */
    public const BOUNDS = ['fs' => 'ro-root+rw-copy', 'net' => 'unshared', 'pid' => 'unshared'];

    private const RUNNER = 'trial-run.php';

    // Top-level directories the trial never copies, hashes or diffs: `var/` (state — a second stream
    // would fork the truth) and `vendor/` (bound READ-ONLY at run time, so a mutation cannot touch it,
    // and copying/hashing 160 MB of it is the tax decisions/0070 removes).
    // Tool caches at the root record local runs and can change independently on either side.
    private const PRUNE = ['var', 'vendor', '.phpunit.cache', '.phpstan.cache', '.php-cs-fixer.cache'];

    private function __construct(
        public readonly string $root,
        public readonly string $id,
        public readonly string $copy,
    ) {
    }

    /**
     * Copy the app root into a fresh trial, without its state, with the runner in place.
     *
     * @throws \InvalidArgumentException if the id could escape the trials directory
     * @throws \RuntimeException         if the copy cannot be made
     */
    public static function materialize(string $root, string $id, string $runnerPath): self
    {
        return self::copyUnder('var/trials', $root, $id, $runnerPath);
    }

    /**
     * The copy the house makes to EXERCISE a capability it is about to close on (greenhouse decisions/0605, R1).
     *
     * The same copy a trial is — the app without its state, without a file that holds a secret, the runner in place —
     * kept APART: under `var/exercises/`, never `var/trials/`. Nothing that lists, opens, promotes or sweeps a trial
     * ({@see ids()}, {@see open()}, {@see promotedPaths()}, {@see capUndecided()}) can reach it, not even while it
     * runs: it is not a proposal, and nobody is offered it. Whoever makes it discards it ({@see discard()}).
     *
     * @throws \InvalidArgumentException if the id could escape its directory
     * @throws \RuntimeException         if the copy cannot be made
     */
    public static function forExercise(string $root, string $id, string $runnerPath): self
    {
        return self::copyUnder('var/exercises', $root, $id, $runnerPath);
    }

    private static function copyUnder(string $area, string $root, string $id, string $runnerPath): self
    {
        if (!self::validId($id)) {
            throw new \InvalidArgumentException("a trial id must name one directory, not a path: {$id}");
        }
        $copy = CandidateTreeInspector::regularPath($root, "{$area}/{$id}/copy");
        $base = dirname($copy);
        if (is_dir($base)) {
            self::rmrf($base);
        }
        if (! mkdir($copy, 0o777, true) && ! is_dir($copy)) {
            throw new \RuntimeException("could not make the trial directory at {$copy}");
        }

        try {
            self::copyTree($root, $copy);
        } catch (\RuntimeException $e) {
            self::rmrf($base);

            throw $e;
        }
        // THE BASE OF THE KEYED STORES (decisions/0467): what this trial saw of the house's declarations,
        // so its promotion can be judged per key and not per file.
        KeyedDeclarations::snapshot($root, $base . '/base');
        // THE COPY STARTS WITH AN EMPTY `var/`: the trial gets somewhere to write its own state
        // without inheriting — or forking — the host's session stream (0069 §B2).
        if (! is_dir($copy . '/var')) {
            mkdir($copy . '/var', 0o777, true);
        }
        copy($runnerPath, $copy . '/' . self::RUNNER);

        // THE BASELINE: what the host had, path → sha256, at the instant of the copy. `stale()` reads
        // it to tell whether the target moved out from under the trial before a promotion (Rule 1).
        file_put_contents($base . '/manifest.json', (string) json_encode(self::hashTree($copy), \JSON_UNESCAPED_SLASHES));

        return new self($root, $id, $copy);
    }

    /**
     * The paths a trial's promotion wrote, when this id is a trial that was already promoted — or null.
     *
     * A promoted trial has collapsed (no `copy/`), so {@see open()} no longer knows it; what remains is the record
     * {@see undo()} reads. A promotion that was undone left no record either, and is not «already promoted».
     *
     * @return list<string>|null
     */
    public static function promotedPaths(string $root, string $id): ?array
    {
        $record = self::receipt($root, $id);

        return $record === null ? null : array_map('strval', array_keys($record));
    }

    /** @return array<array-key, mixed>|null */
    private static function receipt(string $root, string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        try {
            CandidateTreeInspector::regularPath($root, "var/trials/{$id}/copy");
            $record = (new HouseFile($root, "var/trials/{$id}/promoted.json"))->read();
            $data = json_decode($record ?? '', true);
            // A very early receipt named paths only. It still identifies a closed
            // workspace, but does not contain enough evidence to authorize undo.
            return is_array($data) && $data !== [] ? $data : null;
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @phpstan-assert-if-true array<string, array{status?: string, sha256: ?string}> $data
     */
    private static function validEntries(array $data): bool
    {
        foreach ($data as $path => $meta) {
            if (!is_string($path) || !is_array($meta) || !array_key_exists('sha256', $meta)
                || !self::validEntry($meta)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<array-key,mixed> $meta */
    private static function validEntry(array $meta): bool
    {
        $sha = $meta['sha256'];
        if ($sha !== null && (!is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1)) {
            return false;
        }
        return !array_key_exists('status', $meta)
            || ($sha === null ? $meta['status'] === 'deleted' : in_array($meta['status'], ['modified', 'added'], true));
    }

    /** Reopen an existing trial, or `null` if there is none by that id. */
    public static function open(string $root, string $id): ?self
    {
        if (!self::validId($id)) {
            return null;
        }
        try {
            clearstatcache(true);
            $copy = CandidateTreeInspector::regularPath($root, "var/trials/{$id}/copy");
            return is_dir($copy) ? new self($root, $id, $copy) : null;
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * The ids of every trial under this root, in a stable order.
     *
     * @return list<string>
     */
    public static function ids(string $root): array
    {
        try {
            $dir = CandidateTreeInspector::regularPath($root, 'var/trials');
        } catch (\RuntimeException) {
            return [];
        }
        $ids = is_dir($dir) ? array_filter(scandir($dir) ?: [], static fn (string $entry): bool =>
            self::open($root, $entry) !== null) : [];
        sort($ids);

        return $ids;
    }

    /** The runner inside this copy — what a trial process executes. */
    public function runnerPath(): string
    {
        return $this->copy . '/' . self::RUNNER;
    }

    /**
     * What changed in the copy, as the HOST sees it — path → {status, sha256}.
     *
     * The copy's `var/` and the runner are the trial's machinery, never its result, so they are not
     * changes. Compare the copy against its original manifest, never the live host: an unrelated
     * host edit is not a proposal made by the trial. stale() separately checks whether the actual
     * destinations moved since this baseline (greenhouse decisions/0320).
     *
     * @return array<string, array{status: string, sha256: ?string}>
     */
    public function diff(): array
    {
        $baseline = $this->manifest();
        $out = [];
        foreach (self::fingerprints($this->copy) as $rel => $copyHash) {
            if (($baseline[$rel] ?? null) !== $copyHash) {
                $out[$rel] = ['status' => isset($baseline[$rel]) ? 'modified' : 'added', 'sha256' => $copyHash ?: null];
            }
        }
        foreach (array_keys($baseline) as $rel) {
            if (!self::pruned($rel) && $rel !== '.env' && !is_file($this->copy . '/' . $rel)) {
                $out[$rel] = ['status' => 'deleted', 'sha256' => null];
            }
        }

        return $out;
    }

    /**
     * Of the paths this trial touched, the ones whose host content MOVED since the copy — the moved
     * target of Rule 1. A promotion over a moved target is a new proposal, not a merge (0068).
     *
     * @return list<string>
     */
    public function stale(): array
    {
        $manifest = $this->manifest();
        $stale = array_filter(array_keys($this->diff()), function (string $rel) use ($manifest): bool {
            $file = $this->root . '/' . $rel;

            return ($manifest[$rel] ?? null) !== (is_file($file) ? (hash_file('sha256', $file) ?: null) : null);
        });
        sort($stale);

        return $stale;
    }

    /**
     * Whether another execution may reuse this copy's original inputs (greenhouse 0347/0664).
     * Promotion's stale() only checks proposed destinations; execution also depends on unchanged
     * files. Compare the whole copied baseline with the host, excluding live mounts and .env.
     * Never compare against the edited copy: a pending proposal is not a host input change.
     * Unreadable provenance cannot establish freshness; the router retains that old workspace.
     */
    public function hasCurrentInputs(): bool
    {
        try {
            $baseline = $this->manifest();
            $current = self::hashTree($this->root);
            // …minus what no copy carries (greenhouse decisions/0625 §3): the secret files, the stores, the books of who
            // may do what and the book of standing grants. The house writes some of them with every act; comparing
            // them against a copy that never had them made every copy stale the moment the house issued a token.
            $current = array_filter($current, static fn (string $rel): bool => !self::withheld($rel), \ARRAY_FILTER_USE_KEY);
            // …and the same on the copy's side: a copier that let one in (a secret kept as a link, by rsync) must not
            // make a fresh copy look stale (the review of 0625, L2).
            // Older manifests may still contain caches. Keep their recorded bytes intact.
            $baseline = array_filter($baseline, static fn (string $rel): bool => !self::pruned($rel) && !self::withheld($rel), \ARRAY_FILTER_USE_KEY);
            ksort($baseline);

            return $baseline === $current;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * What the host held for each copied path at materialize time.
     *
     * @return array<string, string>
     */
    public function manifest(): array
    {
        $raw = $this->hostFile('manifest.json')->read();
        $decoded = json_decode($raw ?? '', true);

        if (!\is_array($decoded)) {
            throw new \RuntimeException('The trial baseline cannot be read; its changes cannot be judged.');
        }
        foreach ($decoded as $path => $hash) {
            if (!\is_string($path) || !\is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new \RuntimeException('The trial baseline is malformed; its changes cannot be judged.');
            }
        }

        return $decoded;
    }

    /** The trial's own directory, where a promotion keeps its pre-image: the one its copy lives in. */
    public function baseDirectory(): string
    {
        return \dirname($this->copy);
    }

    /** Resolve a trial record from the house root, rechecking all ancestors on every access. */
    public function hostFile(string $name): HouseFile
    {
        return new HouseFile($this->root, substr($this->baseDirectory(), strlen($this->root) + 1) . '/' . $name);
    }

    /** Erase this trial entirely. */
    public function discard(): void
    {
        self::rmrf($this->baseDirectory());
    }

    /**
     * Free the copy of a DECIDED trial, keeping its pre-image (decisions/0071).
     *
     * A promoted trial is spent — its consequence already crossed the door (0068) — so the ~656 KB
     * copy has no further purpose and goes, bounding disk. The pre-image (`pre/`) stays: it is the
     * manual-undo material a promotion leaves (0069), and it is tiny. A collapsed trial no longer has
     * a `copy/`, so {@see ids()} stops listing it and {@see open()} returns null — it is done.
     */
    public function collapse(): void
    {
        self::rmrf($this->copy);
    }

    /**
     * Bound `var/trials/` to the newest $keep UNDECIDED trials, discarding the older copies whole.
     *
     * The count cap decisions/0071 chose over a session-end sweep, because it bounds BOTH app-life
     * growth and the within-session runaway that is the self-referential threat — `var/trials/` lives
     * on the same disk the session writes to, and a full one starves the `materialize` that
     * `confinedByTrial()` depends on. Only UNDECIDED trials count (a `copy/` still present): a promoted
     * trial has already collapsed, and its pre-image is not a 656 KB copy. Oldest by directory mtime
     * go first — an abandoned or rejected diff the human moved past.
     */
    public static function capUndecided(string $root, int $keep): void
    {
        $ids = self::ids($root);
        $undecided = array_combine($ids, array_map(static fn (string $id): int => @filemtime(self::baseDir($root, $id)) ?: 0, $ids));
        asort($undecided); // oldest first
        foreach (\array_slice(array_keys($undecided), 0, max(0, \count($undecided) - $keep)) as $id) {
            self::rmrf(self::baseDir($root, $id));
        }
    }

    /**
     * Reverse a promotion by the pre-image it left — the operation that makes the ManualRecovery a
     * promotion DECLARES (0069) a mechanism, not a word. Modified paths return to what the house held,
     * deleted paths come back, added paths are removed; then the promotion's record is erased, because
     * a reversed promotion has nothing left to reverse. A promoted trial has collapsed (no `copy/`), so
     * this reads the kept `pre/` and `promoted.json` directly — {@see open()} would return null.
     *
     * THE HOUSE MAY HAVE MOVED ON. If any promoted path no longer holds what the promotion WROTE — a
     * later edit, a deletion recreated — undoing would clobber that newer content. That is the moved
     * target of Rule 1 (0065): undo refuses and names the paths, because reversing over a moved target
     * is a new proposal, not a recovery.
     *
     * THE WAY BACK BOOTS FIRST TOO, AS RECOVERY (greenhouse decisions/0515). With a witness, the pre-image
     * is booted in a copy before it is put back. It is never refused because the house is broken now —
     * that is what an undo is for — but an undo that would break a house that boots is refused, with the
     * paths it left `unwritten`.
     *
     * @return array<string, mixed>
     */
    public static function undo(string $root, string $id, ?BootWitnessInterface $witness = null): array
    {
        $promoted = self::receipt($root, $id);
        if ($promoted === null || !self::validEntries($promoted)) {
            return ['ok' => false, 'error' => "no promotion «{$id}» to undo"];
        }

        ksort($promoted, SORT_STRING);
        $paths = array_keys($promoted);
        $hashes = array_map(static fn (array $meta): ?string => $meta['sha256'], $promoted);
        try {
            $stale = array_filter($paths, static fn (string $rel): bool =>
                HouseFile::digest((new HouseFile($root, $rel))->read()) !== $hashes[$rel]);
            if ($stale !== []) {
                return ['ok' => false, 'error' => 'the target moved since the promotion; this is a new proposal', 'stale' => array_values($stale)];
            }

            $before = self::preimages($root, $id, $promoted);
            $boot = (new VerifiedHouseChange($root, $hashes, $before))->apply($witness);
            if ($boot['refused'] !== null) {
                return ['ok' => false, 'error' => $boot['refused']] + $boot['said'];
            }
        } catch (\RuntimeException | \JsonException $failure) {
            return ['ok' => false, 'error' => $failure->getMessage()];
        }

        self::rmrf(self::baseDir($root, $id));

        return ['ok' => true, 'undone' => $paths] + $boot['said'];
    }

    /**
     * The companion records the house SHA at application, including a keyed
     * merge. Old receipts can omit status only if a real backup exists.
     *
     * @param array<string, array{status?: string, sha256: ?string}> $promoted
     *
     * @return array<string, ?string>
     */
    private static function preimages(string $root, string $id, array $promoted): array
    {
        $dir = "var/trials/{$id}";
        $map = self::backupMap($root, $dir, array_keys($promoted));

        $before = [];
        foreach ($promoted as $rel => $meta) {
            $bytes = (new HouseFile($root, $dir . '/pre/' . $rel))->read();
            $added = ($meta['status'] ?? null) === 'added';
            if (($bytes === null && !$added) || ($map !== null && HouseFile::digest($bytes) !== $map[$rel])) {
                throw new \RuntimeException("Missing or changed pre-image for '{$rel}'.");
            }
            $before[$rel] = $bytes;
        }
        return $before;
    }

    /**
     * A malformed companion can never be read as an older receipt.
     *
     * @param list<string> $paths
     *
     * @return array<string, mixed>|null
     */
    private static function backupMap(string $root, string $dir, array $paths): ?array
    {
        $raw = (new HouseFile($root, $dir . '/preimages.json'))->read();
        $map = $raw === null ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if ($raw !== null && (!is_array($map) || array_keys($map) !== $paths)) {
            throw new \RuntimeException('The pre-image map is incomplete.');
        }
        return $map;
    }

    private static function baseDir(string $root, string $id): string
    {
        return $root . '/var/trials/' . $id;
    }

    private static function validId(string $id): bool
    {
        return $id !== '' && $id !== '.' && !str_contains($id, '..') && strpbrk($id, "/\\\0") === false;
    }

    private static function copyTree(string $root, string $copy): void
    {
        // rsync is the measured mechanism (0272); the contract is «the copy, minus var/ and every file that
        // holds a secret», and a host without rsync still gets it through the plain-PHP walk below.
        //
        // IT WAS «MINUS .env» (greenhouse evidence/1161): the envelope `provider:declare` writes and Composer's
        // credentials came later and travelled with the rest. The list is the house's now, not this method's.
        //
        // …AND MINUS THE BOOK OF STANDING GRANTS AND ITS HEAD (greenhouse decisions/0615, decided by Rod 2026-10-12).
        // Every copy carried them, mode kept, for a confined process to read: every grant a person signed, every
        // call a seat made. The house's book is the house's; a rehearsal reads none and writes none.
        //
        // A COPY OF THE HOUSE NEVER CONTAINS A BEARER-CREDENTIAL STORE (greenhouse decisions/0618), NOR A BOOK OF WHO
        // MAY DO WHAT (decisions/0625): what the trial cannot read, no copy carries. Both ways of copying ask the one
        // rule, {@see SecretFiles::withheldFromCopy} — rsync through its list ({@see SecretFiles::withheldUnder}),
        // the walk path by path ({@see withheld()}). The rsync way once kept a list of its own, and a host with
        // rsync would have copied the books the walk left out (decisions/0625 §2).
        //
        // rsync's `--exclude` compares names exactly, and the rule compares them as a case-insensitive filesystem
        // does: there a house can hold `storage/Tokens.json`, the token store, which no exclude names. So after rsync
        // the copy is swept with the rule, path by path, as the walk asks it — and that also takes out a secret
        // rsync carried as a link (the second independent review of decisions/0625, L-A and L1).
        if (self::hasRsync()) {
            $excluded = [...self::PRUNE, ...SecretFiles::withheldUnder($root)];
            $cmd = sprintf(
                'rsync -a %s %s %s',
                implode(' ', array_map(static fn (string $rel): string => ShellArgument::quote('--exclude=/' . $rel), $excluded)),
                ShellArgument::quote(rtrim($root, '/') . '/'),
                ShellArgument::quote(rtrim($copy, '/') . '/'),
            );
            exec($cmd, $_, $code);
            if ($code === 0) {
                self::sweep($copy);

                return;
            }
        }

        foreach (self::relFiles($root) as $rel) {
            if (self::withheld($rel)) {
                continue;
            }
            $dest = $copy . '/' . $rel;
            $dir = \dirname($dest);
            if (! is_dir($dir)) {
                mkdir($dir, 0o777, true);
            }
            // A LINK IS COPIED AS A LINK, as rsync -a does (greenhouse decisions/0632): the copy is fingerprinted the way
            // the house is ({@see fingerprint()}), and what a link points at never becomes a file of the copy.
            if (is_link($root . '/' . $rel)) {
                symlink((string) readlink($root . '/' . $rel), $dest);

                continue;
            }
            copy($root . '/' . $rel, $dest);
        }
    }

    private static function pruned(string $rel): bool
    {
        return \in_array(explode('/', $rel, 2)[0], self::PRUNE, true);
    }

    /** Whether no copy of the house carries this path: the one rule ({@see SecretFiles::withheldFromCopy}). */
    private static function withheld(string $rel): bool
    {
        return SecretFiles::withheldFromCopy($rel);
    }

    /**
     * Take out of a copy every file and link the rule withholds, whatever spelling it was copied under. Links are
     * removed, never followed. A withheld entry that cannot be removed refuses the whole copy: a copy that still
     * holds it is not made (the third independent review of decisions/0625, L-E).
     *
     * @throws \RuntimeException when a withheld entry cannot be removed
     */
    private static function sweep(string $copy): void
    {
        $base = \strlen($copy);
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($copy, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $rel = ltrim(substr($entry->getPathname(), $base), '/');
            // Silenced: the failure is said by the exception.
            // A case variant can pass rsync's literal exclusion. Remove private directories
            // after their children, leaving unrelated empty directories alone.
            if ($entry->isLink() || !$entry->isDir()
                ? self::withheld($rel) && !@unlink($entry->getPathname())
                : SecretFiles::isAdminWire($rel) && !@rmdir($entry->getPathname())) {
                throw new \RuntimeException("could not leave «{$rel}» out of the copy, so the copy was not made");
            }
        }
    }

    private static function hasRsync(): bool
    {
        // `command -v` is a shell builtin; the shell's own stderr is a pipe, never `/dev/null` (evidence/1060).
        return ChildProcess::lines(['sh', '-c', 'command -v rsync'])[0] === 0;
    }

    /** @return array<string, string> */
    private static function hashTree(string $dir): array
    {
        return iterator_to_array(self::fingerprints($dir));
    }

    /** @return \Generator<string, string> */
    private static function fingerprints(string $dir): \Generator
    {
        foreach (self::relFiles($dir) as $rel) {
            if ($rel !== self::RUNNER && !str_starts_with($rel, 'var/')) {
                yield $rel => self::fingerprint($dir, $rel) ?? '';
            }
        }
    }

    /**
     * What a file of a tree is, for the diff and the baseline: the sha256 of its bytes — and for a symbolic link, of
     * the link itself, never of what it points at (greenhouse decisions/0632). Nothing built from a trial carries a
     * file that is not the trial's own; the change is still seen, by what the link says.
     */
    /** What a link's fingerprint is hashed with, before what the link says, so it is never the hash of a file's own bytes by accident of form. */
    private const string LINK_DOMAIN = "milpa-trial-link\0";

    private static function fingerprint(string $dir, string $rel): ?string
    {
        $path = $dir . '/' . $rel;

        return is_link($path) ? hash('sha256', self::LINK_DOMAIN . (string) readlink($path)) : (hash_file('sha256', $path) ?: null);
    }

    /**
     * The bytes of one file of this trial, exactly as its diff judged them ({@see diff()}): null when the file is a
     * symbolic link, cannot be read, or changed since — so whatever is built from a trial carries only what was judged,
     * even while the trial still writes its copy (greenhouse decisions/0632).
     */
    public function judgedBytes(string $rel, ?string $sha256): ?string
    {
        $path = $this->copy . '/' . $rel;
        if ($sha256 === null || is_link($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);

        return $bytes !== false && hash('sha256', $bytes) === $sha256 ? $bytes : null;
    }

    /**
     * The paths this trial changed that are symbolic links: none of them is read through, and nothing built from the
     * trial carries them ({@see fingerprint()}).
     *
     * @return list<string>
     */
    public function links(): array
    {
        return array_values(array_filter(
            array_keys(array_filter($this->diff(), static fn (array $e): bool => $e['status'] !== 'deleted')),
            fn (string $rel): bool => is_link($this->copy . '/' . $rel),
        ));
    }

    /** @return list<string> */
    /**
     * Where the files a trial may change WITHOUT changing what the app executes live, and what they
     * may be. The producer of a promotion's subject (greenhouse decisions/0080) is an ALLOWLIST: a path
     * must sit under one of these directories AND carry one of these extensions to count as
     * Configuration; everything else — a `.php` anywhere, `config/` (its files list what boots),
     * `composer.*`, `bin/`, `src/`, an extension nobody vouched for — keeps the declared ceiling.
     * Descending needs a written claim; the default is the worst case (the shape of decisions/0078).
     */
    private const CONFIGURATION_DIRS = ['storage/', '.milpa/', 'public/'];

    private const CONFIGURATION_EXTENSIONS = ['json', 'yaml', 'yml', 'md', 'txt', 'csv', 'sqlite', 'log', 'env'];

    /**
     * What this trial's change is made of, as far as the workspace can VOUCH for it — or null.
     *
     * The workspace owns the diff, so it is the one producer that may attest a promotion's subject
     * (greenhouse decisions/0080). It attests {@see Subject::Configuration} only when EVERY changed
     * path is an allowlisted non-code file in a data/config location; one path it cannot vouch for
     * and it attests nothing, so the declared ceiling (`Executable`) holds. It never attests `Data`
     * (a promotion's files are the app's, not a store's rows) and never anything above the ceiling:
     * composition only lowers. An empty diff attests nothing — there is no change to be made of.
     */
    public function attestedSubject(): ?Subject
    {
        $paths = array_keys($this->diff());

        return $paths !== [] && array_filter($paths, self::isConfigurationPath(...)) === $paths ? Subject::Configuration : null;
    }

    /** Allowlisted location AND allowlisted extension — both, or the ceiling holds. */
    private static function isConfigurationPath(string $rel): bool
    {
        return array_filter(self::CONFIGURATION_DIRS, static fn (string $dir): bool => str_starts_with($rel, $dir)) !== []
            && \in_array(strtolower(pathinfo($rel, \PATHINFO_EXTENSION)), self::CONFIGURATION_EXTENSIONS, true);
    }

    /** @return list<string> */
    private static function relFiles(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $base = \strlen($dir);
        // PRUNE `var/` AND `vendor/` DURING THE WALK, not after — that is where the cost is
        // (decisions/0070): the diff hashed all 9843 files, ~160 MB of them vendor the mutation can
        // never touch. Pruning at the top level means we never descend into vendor at all, and a stray
        // vendor path can never enter the diff to be silently dropped — it is out of scope by
        // construction. Deeper `vendor/`/`var/` (e.g. `src/var/…`) are real app files and stay.
        $prune = static function (\SplFileInfo $f) use ($base): bool {
            $rel = ltrim(substr($f->getPathname(), $base), '/');

            return !self::pruned($rel);
        };
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                $prune,
            ),
        );
        foreach ($it as $file) {
            if ($file->isFile()) {
                $out[] = ltrim(substr($file->getPathname(), $base), '/');
            }
        }
        sort($out);

        return $out;
    }

    private static function rmrf(string $path): void
    {
        // The path itself too: a trial directory that is a link is removed as a link, and whatever it points at is
        // left as it was (the fifth independent review of greenhouse decisions/0625, L-I).
        if (is_link($path)) {
            unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        // A copy keeps the house's modes (rsync -a), and a read-only directory in it would keep its entries — a trial
        // that could not be made stayed on disk, and every listing of the house's trials failed on it (the fourth
        // independent review of greenhouse decisions/0625, L-G). Each directory is made writable by its owner before
        // it is emptied; a link is removed, never followed.
        @chmod($path, 0o700);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            if (is_dir($full) && ! is_link($full)) {
                self::rmrf($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}
