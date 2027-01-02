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

use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
use Milpa\AppRuntime\Support\HouseFile;

/**
 * The host writes a pending record before the child can touch staging.
 * A bwrap grant ends at copy/. Only the parent can turn this host record
 * into evidence for a later promotion (greenhouse decisions/0655).
 *
 * @phpstan-type Entry array<string, mixed>
 * @phpstan-type Report array<string, array{status: string, sha256: ?string}>
 *
 * @internal
 */
final readonly class TrialStagingAttribution
{
    private const FILE = 'staging-attribution.json';

    /** @param array<string, Entry> $entries
     * @param Report $prior
     */
    private function __construct(
        private TrialWorkspace $workspace,
        private TrialInputAttempt $attempt,
        public ?TrialStagingStep $step,
        private array $entries,
        private array $prior,
        private string $pending,
        private string $manifest,
    ) {
    }

    /**
     * Snapshot the pre-image after selecting the actual write mounts and
     * before entering bwrap. Do not create records for ordinary trials.
     *
     * @param list<string>|null $paths
     */
    public static function begin(TrialWorkspace $ws, TrialInputAttempt $attempt, ?array $paths, ?bool $discardSupported = null): ?self
    {
        $record = $ws->hostFile(self::FILE);
        $raw = $record->read();
        $entries = self::decode($ws, $raw) ?? [];
        $args = $attempt->arguments;
        $target = in_array($attempt->operation, ['implement', 'edit'], true)
            ? TrialStagingStep::capture($ws, $args, $paths) : null;
        $prior = $ws->diff();
        try {
            TrialPromotionStagingGuard::evaluate($ws, $prior, $entries, discardSupported: $discardSupported)->select($target)->requireWrite($attempt, $target);
        } catch (\DomainException) {
            throw new TrialStagingRefusal(TrialStagingState::corrupt($ws->id));
        }
        $step = $attempt->operation === 'implement' && (isset($args['mode']) || $target?->before !== null) ? $target : null;
        if ($step === null && $entries === []) {
            return null;
        }

        $manifest = self::manifest($ws);
        $pending = json_encode(['workspace_id' => $ws->id, 'pending' => $attempt->id], JSON_THROW_ON_ERROR);
        $record->replace(HouseFile::digest($raw), $pending);
        return new self($ws, $attempt, $step, $entries, $prior, $pending, $manifest);
    }

    /**
     * A red judge can leave a valid draft intact. Keep that evidence only
     * when the host observed a normal refusal and an unchanged copy.
     * Interrupted, malformed or collateral writes leave the pending barrier.
     */
    public function complete(TrialRun $run): bool
    {
        if (!in_array($run->exit, [0, 1], true) || !$this->intact($run)) {
            return false;
        }
        $entries = $this->updated($run);
        if ($entries === null || $this->manifest !== self::manifest($this->workspace) || !self::current($this->workspace, $entries)) {
            return false;
        }
        $this->workspace->hostFile(self::FILE)->replace(
            HouseFile::digest($this->pending),
            self::encode($this->workspace, $this->manifest, $entries),
        );
        return true;
    }

    private function intact(TrialRun $run): bool
    {
        return $this->step === null || ($run->output !== null && $run->stdout === TrialStagingStep::nativeOutput($run->output));
    }

    /** @return array<string, Entry>|null */
    private function updated(TrialRun $run): ?array
    {
        $entries = $this->entries;
        if ($this->step !== null && !$this->unchangedRefusal($run)) {
            $part = $this->step->part;
            if (!$run->ok() || ($entries[$part]['state'] ?? null) === 'cleaned') {
                return null;
            }
            $entry = $this->step->witness($this->attempt->arguments, $run->output ?? [], TrialCallOutcome::stepDelta($this->prior, $run->report));
            if ($entry === null) {
                return null;
            }
            if ($entry['mode'] === 'discard' && !array_key_exists($part, $this->workspace->manifest())) {
                if (array_key_exists($part, $run->report)) {
                    return null;
                }
                unset($entries[$part]);

                return $entries;
            }
            $entries[$part] = $entry + [
                'attempt_id' => $this->attempt->id,
                'arguments_digest' => TrialRouter::digest($this->attempt->arguments),
            ];
        }
        return $entries;
    }

    private function unchangedRefusal(TrialRun $run): bool
    {
        return $run->exit === 1 && ($run->output['ok'] ?? null) === false
            && is_string($run->output['error'] ?? null) && $this->prior === $run->report;
    }

    /**
     * Null means there is no host record. A present but bad record never
     * grants the caller access to the older session-based path.
     *
     * @return array<string, Entry>|null
     */
    public static function read(TrialWorkspace $ws): ?array
    {
        return self::decode($ws, $ws->hostFile(self::FILE)->read());
    }

    /** @return array<string, Entry>|null */
    private static function decode(TrialWorkspace $ws, ?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $entries = json_decode($raw, true)['entries'] ?? null;
        if (!is_array($entries) || self::encode($ws, self::manifest($ws), $entries) !== $raw || !self::current($ws, $entries)) {
            throw new TrialStagingRefusal(TrialStagingState::corrupt($ws->id));
        }
        return $entries;
    }

    /**
     * @param array<array-key, mixed> $entries
     *
     * @phpstan-assert-if-true =array<string, Entry> $entries
     */
    private static function current(TrialWorkspace $ws, array $entries): bool
    {
        foreach ($entries as $part => $entry) {
            if (!is_string($part) || !is_array($entry) || !str_ends_with($part, '.php.milpa-part')
                || !self::validCall($entry) || !self::matches($ws, $entry, $part)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A valid checksum alone does not establish a complete producer record.
     *
     * @param array<array-key, mixed> $entry
     */
    private static function validCall(array $entry): bool
    {
        if (array_keys($entry) !== ['state', 'plugin', 'class', 'mode', 'scope', 'before_sha256',
            'staging_sha256', 'landed_sha256', 'attempt_id', 'arguments_digest']) {
            return false;
        }
        $modes = $entry['state'] === 'active' ? ['start', 'append', 'reset', 'amend'] : ['finish', 'discard', null];
        return in_array($entry['mode'], $modes, true)
            && self::hex($entry['arguments_digest']) && self::hex($entry['attempt_id'], 32)
            && (self::hex($entry['before_sha256'])
                || ($entry['before_sha256'] === null && in_array($entry['mode'], ['start', 'reset'], true)));
    }

    private static function hex(mixed $value, int $length = 64): bool
    {
        return is_string($value) && strlen($value) === $length && preg_match('/^[0-9a-f]+$/D', $value) === 1;
    }

    /** @param Entry $entry */
    private static function matches(TrialWorkspace $ws, array $entry, string $part): bool
    {
        $sha = TrialStagingStep::sha($ws, $part);
        $file = substr($part, 0, -strlen('.milpa-part'));
        return ($entry['state'] ?? null) === ($sha === null ? 'cleaned' : 'active')
            && ($entry['staging_sha256'] ?? null) === $sha
            && is_string($entry['landed_sha256'] ?? null)
            && TrialStagingStep::sha($ws, $file) === $entry['landed_sha256']
            && self::bound($ws, $entry, $file);
    }

    /** @param Entry $entry */
    private static function bound(TrialWorkspace $ws, array $entry, string $file): bool
    {
        if (!is_string($entry['plugin']) || !is_string($entry['class']) || !in_array($entry['scope'], ['plugin', 'copy'], true)) {
            return false;
        }

        // Check the recorded class against its path even on a host whose
        // current install has no producer. Never use it to select a path.
        $tests = str_starts_with($file, 'tests/');
        $root = $tests ? 'tests/' : 'src/';
        $prefix = $tests ? 'App\\Tests\\' : 'App\\';
        return str_starts_with($file, $root . 'Plugins/' . $entry['plugin'] . '/')
            && $entry['class'] === $prefix . str_replace('/', '\\', substr($file, strlen($root), -4))
            && TrialStagingStep::scope($ws, $entry['plugin'], $entry['scope'] === 'plugin');
    }

    private static function manifest(TrialWorkspace $ws): string
    {
        return HouseFile::digest($ws->hostFile('manifest.json')->read())
            ?? throw new \RuntimeException('Missing trial baseline.');
    }

    /**
     * The checksum detects damage. Authority comes from the write boundary,
     * never from the checksum or a file offered by the trial.
     *
     * @param array<string, Entry> $entries
     */
    private static function encode(TrialWorkspace $ws, string $manifest, array $entries): string
    {
        $record = [
            'schema' => 'milpa.staging-attribution/v1',
            'workspace_id' => $ws->id,
            'manifest_sha256' => $manifest,
            'entries' => $entries,
        ];
        $record['sha256'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
