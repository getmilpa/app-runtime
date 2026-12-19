<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/**
 * Observe copied inputs and the host through the same link-free relative paths.
 * Check both receipts again before returning a positive observation. These checks
 * never write to a workspace, reserve a file or authorize a future promotion.
 *
 * @internal
 */
final readonly class CandidateTreeInspector
{
    private string $directory;
    private string $raw;

    /** @var array<string,string> */
    private array $manifest;

    /** Open and validate every path in the recorded baseline, even for retained members. */
    public function __construct(private string $root, private string $workspace, private string $path)
    {
        $this->resolve($path);
        $this->directory = 'var/trials/' . $workspace . '/';
        $this->raw = $this->bytes($this->directory . 'manifest.json');
        $manifest = json_decode($this->raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || $manifest === []) {
            throw new \RuntimeException('baseline_unreadable');
        }
        foreach ($manifest as $rel => $hash) {
            if (!is_string($rel) || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
                || $rel === '.env' || in_array(explode('/', $rel)[0], ['var', 'vendor'], true)) {
                throw new \RuntimeException('baseline_unreadable');
            }
            $this->resolve($rel);
        }
        $this->manifest = $manifest;
    }

    /** Refuse traversal, aliases and links, including a link in any intermediate directory. */
    public static function regularPath(string $base, string $relative, ?string $reason = null): string
    {
        if ($relative === '' || str_starts_with($relative, '/') || strpbrk($relative, "\\\0") !== false) {
            throw new \RuntimeException($reason ?? 'An authoring path must be relative to the house.');
        }
        foreach (explode('/', $relative) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                throw new \RuntimeException($reason ?? 'An authoring path must not contain traversal or empty segments.');
            }
            $base .= '/' . $segment;
            if (is_link($base)) {
                throw new \RuntimeException($reason ?? "Authoring refuses a symbolic link at '{$relative}'.");
            }
        }
        return $base;
    }

    /** Compare a single-file producer's complete report against the durable and physical evidence.
     * @param array<string,array{status:string,sha256:?string}> $expected
     *
     * @return array<string,mixed>
     */
    public function inspect(array $expected, ?string $legacy, bool $member, ?StagingCleanupProof $proof): array
    {
        if ($proof !== null && !$proof->consistent($this->manifest, $this->path, isset($expected[$this->path]))) {
            return ['reason' => 'staging_cleanup_unproven'];
        }
        $file = $expected[$this->path] ?? null;
        if ($file !== null && ($file['status'] === 'modified') !== isset($this->manifest[$this->path])) {
            return ['state' => 'contradicted', 'reason' => 'baseline_status_mismatch'];
        }
        // Legacy finish has no independent preimage or normalization receipt.
        if ($legacy !== null && ($this->manifest[$legacy] ?? null) !== $expected[$this->path]['sha256']) {
            return ['state' => 'contradicted', 'reason' => 'consumed_staging_not_proven'];
        }
        return $this->locate($expected, $proof->staging ?? $legacy, $member);
    }

    /** @param array<string,array{status:string,sha256:?string}> $expected
     * @return array<string,mixed>
     */
    private function locate(array $expected, ?string $staging, bool $member): array
    {
        $receipt = $this->directory . 'promoted.json';
        return file_exists($this->resolve($receipt))
            ? $this->promoted($receipt, $expected, $staging, $member)
            : $this->pending($receipt, $expected, $member, $staging);
    }

    /** A settled receipt records the entire diff. Retained members deliberately omit input freshness.
     * @param array<string,array{status:string,sha256:?string}> $expected
     *
     * @return array<string,mixed>
     */
    private function promoted(string $receipt, array $expected, ?string $staging, bool $member): array
    {
        $raw = $this->bytes($receipt);
        $conflict = $this->promotionConflict($raw, $expected, $staging, $member);
        if ($conflict !== null) {
            return ['state' => 'contradicted', 'reason' => $conflict];
        }
        if (file_exists($this->resolve($this->directory . 'copy'))) {
            return ['reason' => 'promotion_not_settled'];
        }
        if ($this->bytes($receipt) !== $raw || !$this->sameManifest()) {
            return ['reason' => 'observation_changed'];
        }
        return [
            'state' => $member ? 'retained_member' : 'promoted', 'reason' => 'receipt_and_host_match',
            'evidence' => ['baselineSha256' => hash('sha256', $this->raw), 'promotionSha256' => hash('sha256', $raw)],
            'inputScope' => $member ? 'retained_artifact_only' : 'recorded_copied_files',
        ];
    }

    /** @param array<string,array{status:string,sha256:?string}> $expected
     */
    private function promotionConflict(string $raw, array $expected, ?string $staging, bool $member): ?string
    {
        return match (true) {
            $expected === [] || json_decode($raw, true, flags: JSON_THROW_ON_ERROR) !== $expected => 'promotion_receipt_mismatch',
            $this->hash($this->path) !== ($expected[$this->path]['sha256'] ?? $this->manifest[$this->path]) => 'promoted_bytes_changed',
            $staging !== null && file_exists($this->resolve($staging)) => 'consumed_staging_reappeared',
            !$member && !$this->unchanged([$this->path, $staging]) => 'recorded_input_changed',
            default => null,
        };
    }

    /** The native diff is relative to the manifest. Check the host independently for stale inputs.
     * @param array<string,array{status:string,sha256:?string}> $expected
     *
     * @return array<string,mixed>
     */
    private function pending(string $receipt, array $expected, bool $member, ?string $staging): array
    {
        if ($member) {
            return ['reason' => 'member_promotion_missing'];
        }
        $ws = $this->openCopy();
        if ($ws === null) {
            return ['reason' => 'candidate_and_promotion_missing'];
        }
        if ($ws->manifest() !== $this->manifest) {
            return ['reason' => 'observation_changed'];
        }
        $conflict = $this->copyConflict($ws, $expected, $staging);
        if ($conflict !== null) {
            return ['state' => 'contradicted', 'reason' => $conflict];
        }
        if ($ws->stale() !== [] || $ws->diff() !== $expected || !$this->sameManifest() || file_exists($this->resolve($receipt))) {
            return ['reason' => 'observation_changed'];
        }
        if ($expected === []) {
            return ['reason' => 'no_pending_change'];
        }
        return ['state' => 'pending', 'reason' => 'candidate_and_baseline_match',
            'evidence' => ['baselineSha256' => hash('sha256', $this->raw)], 'inputScope' => 'native_copied_inputs'];
    }

    private function openCopy(): ?TrialWorkspace
    {
        $copy = $this->resolve($this->directory . 'copy');
        if (!is_dir($copy)) {
            return null;
        }
        self::regularTree($copy);
        self::regularTree($this->root);
        return TrialWorkspace::open($this->root, $this->workspace);
    }

    /** @param array<string,array{status:string,sha256:?string}> $expected
     */
    private function copyConflict(TrialWorkspace $ws, array $expected, ?string $staging): ?string
    {
        return match (true) {
            $ws->diff() !== $expected => 'candidate_bytes_changed',
            $staging !== null && file_exists($this->resolve($this->directory . 'copy/' . $staging)) => 'consumed_staging_reappeared',
            !$this->unchanged([]) => 'recorded_input_changed',
            !$ws->hasCurrentInputs() => 'copied_inputs_changed',
            default => null,
        };
    }

    /** @param list<?string> $except */
    private function unchanged(array $except): bool
    {
        foreach ($this->manifest as $rel => $hash) {
            if (!in_array($rel, $except, true) && $this->hash($rel) !== $hash) {
                return false;
            }
        }
        return true;
    }

    private function sameManifest(): bool
    {
        return $this->bytes($this->directory . 'manifest.json') === $this->raw;
    }

    private function resolve(string $relative): string
    {
        return self::regularPath($this->root, $relative, 'unsafe_path');
    }

    private function bytes(string $relative): string
    {
        $file = $this->resolve($relative);
        if (!is_file($file) || !is_readable($file) || ($value = file_get_contents($file)) === false) {
            throw new \RuntimeException('unreadable_file');
        }
        return $value;
    }

    private function hash(string $relative): ?string
    {
        return file_exists($this->resolve($relative)) ? hash('sha256', $this->bytes($relative)) : null;
    }

    private static function regularTree(string $root): void
    {
        // Validate traversal before asking the native workspace to hash its copied-file domain.
        $base = strlen($root) + 1;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn ($file) => !in_array(explode('/', substr($file->getPathname(), $base))[0], ['var', 'vendor'], true)
        ), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                throw new \RuntimeException('unsafe_path');
            }
            if (!$file->isReadable() || (!$file->isDir() && !$file->isFile())) {
                throw new \RuntimeException('unreadable_file');
            }
        }
    }
}
