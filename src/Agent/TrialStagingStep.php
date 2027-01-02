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

use Composer\InstalledVersions;
use Milpa\AppRuntime\Support\HouseFile;
use Milpa\DevTools\Operations\ImplementationBody;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\VerifiedStagingLanding;

/**
 * Validate a single native implement step, whether observed by the parent
 * process or reconstructed from a complete pair of historical receipts.
 * Files are selected from the plugin and class, never from a result path.
 *
 * @internal
 */
final readonly class TrialStagingStep
{
    public string $part;
    public string $class;

    private function __construct(
        private TrialWorkspace $workspace,
        private string $file,
        public string $plugin,
        private bool $scoped,
        private string $php,
        public ?string $before,
    ) {
        $this->part = $file . '.milpa-part';
        $this->class = ImplementationBody::namespaceFor($file) . '\\' . basename($file, '.php');
    }

    /**
     * Resolve only an unambiguous existing scaffold under this plugin.
     * A historical call must also have the two exact plugin write mounts.
     *
     * @param array<string, mixed>                                       $args
     * @param list<string>|null                                          $paths
     * @param array<string, array{status: string, sha256: ?string}>|null $prior null for a live observation
     */
    public static function capture(TrialWorkspace $ws, array $args, ?array $paths, ?array $prior = null): ?self
    {
        $plugin = $args['plugin'] ?? '';
        $class = $args['class'] ?? '';
        if (!self::selector($plugin, $class)) {
            return null;
        }
        $absolute = ImplementHandler::scaffold($ws->copy, $plugin, trim($class));
        $scoped = $paths !== null || $prior !== null;
        if ($absolute === null || !self::scope($ws, $plugin, $scoped, $paths)) {
            return null;
        }
        $file = substr($absolute, strlen($ws->copy) + 1);
        $part = $file . '.milpa-part';
        [$php, $before] = $prior === null
            ? [self::sha($ws, $file), self::sha($ws, $part)]
            : self::historical($ws->manifest(), $prior, $file, $part);

        return $php === null ? null : new self($ws, $file, $plugin, $scoped, $php, $before);
    }

    /**
     * @phpstan-assert-if-true string $plugin
     * @phpstan-assert-if-true string $class
     */
    private static function selector(mixed $plugin, mixed $class): bool
    {
        return is_string($plugin) && is_string($class) && class_exists(ImplementHandler::class)
            && class_exists(ImplementationBody::class);
    }

    /**
     * Match the host-owned write boundary. A whole-copy mount is evidence
     * only when the runner itself witnessed it, never inferred from silence.
     *
     * @param list<string>|null $paths
     */
    public static function scope(TrialWorkspace $ws, string $plugin, bool $scoped, ?array $paths = null): bool
    {
        $raw = $ws->hostFile('authoring.json')->read();
        $pair = ['src/Plugins/' . $plugin, 'tests/Plugins/' . $plugin];

        return ($paths === null || $paths === $pair)
            && ($raw === null ? !$scoped : json_decode($raw, true) === ['plugin' => $plugin, 'write_paths' => $pair]);
    }

    /**
     * Only the sibling may change while staging, and it may already hold the
     * declared bytes, as after a second reset. At landing the class may also
     * change, or already have precisely the verified content.
     *
     * @param array<string, mixed>  $args
     * @param array<string, mixed>  $out
     * @param array<string, string> $delta
     *
     * @return array<string, mixed>|null
     */
    public function witness(array $args, array $out, array $delta, bool $historical = false): ?array
    {
        $mode = $args['mode'] ?? null;
        $php = self::sha($this->workspace, $this->file);
        $sha = self::sha($this->workspace, $this->part);
        if ($php === null || ($out['ok'] ?? null) !== true || ($out['file'] ?? null) !== $this->file) {
            return null;
        }

        if (!$this->valid($args, $out, $delta, $php, $sha, $historical)) {
            return null;
        }
        return [
            'state' => $sha === null ? 'cleaned' : 'active',
            'plugin' => $this->plugin, 'class' => $this->class, 'mode' => $mode,
            'scope' => $this->scoped ? 'plugin' : 'copy',
            'before_sha256' => $this->before, 'staging_sha256' => $sha, 'landed_sha256' => $php,
        ];
    }

    /**
     * @param array<string, mixed>  $args
     * @param array<string, mixed>  $out
     * @param array<string, string> $delta
     */
    private function valid(array $args, array $out, array $delta, string $php, ?string $sha, bool $historical): bool
    {
        return !array_key_exists('error', $out) && match ($args['mode'] ?? null) {
            'start', 'append', 'amend', 'reset' => $php === $this->php
                && ($delta === [] ? $sha === $this->before : array_keys($delta) === [$this->part])
                && $this->partial($args, $out, $sha),
            'discard' => $php === $this->php && $sha === null && $this->discarded($args, $out, $delta),
            'finish', null => $sha === null && $this->landed($args, $out, $delta, $php, $historical),
            default => false,
        };
    }

    /**
     * @param array<string, mixed>  $args
     * @param array<string, mixed>  $out
     * @param array<string, string> $delta
     */
    private function discarded(array $args, array $out, array $delta): bool
    {
        return $this->before !== null
            && array_keys($delta) === [$this->part]
            && in_array($delta[$this->part], ['reverted', 'deleted'], true)
            && !array_key_exists('content', $args)
            && !array_key_exists('edits', $args)
            && !array_key_exists('replace_staging_sha256', $args)
            && !array_key_exists('partial', $out)
            && !array_key_exists('staging_cleanup', $out)
            && ($out['staged'] ?? null) === false
            && ($out['discarded'] ?? null) === true
            && ($out['phase'] ?? null) === 'discard'
            && (!array_key_exists('verified', $out) || $out['verified'] === false)
            && (!array_key_exists('staging', $out) || $out['staging'] === $this->part)
            && (!array_key_exists('before_sha256', $out) || $out['before_sha256'] === $this->before);
    }

    /**
     * Hash a regular file in this exact copy. A dangling link is never absence.
     */
    public static function sha(TrialWorkspace $ws, string $file): ?string
    {
        return HouseFile::digest($ws->hostFile('copy/' . $file)->read());
    }

    /**
     * @param array<string, string>                                 $manifest
     * @param array<string, array{status: string, sha256: ?string}> $prior
     *
     * @return array{?string, ?string}
     */
    private static function historical(array $manifest, array $prior, string $file, string $part): array
    {
        return [
            array_key_exists($file, $prior) ? $prior[$file]['sha256'] : ($manifest[$file] ?? null),
            array_key_exists($part, $prior) ? $prior[$part]['sha256'] : ($manifest[$part] ?? null),
        ];
    }

    /**
     * Check the original request as well as the claimed digest. The producer
     * owns the patch grammar. The parent checks which draft it amended.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $output
     */
    private function partial(array $args, array $output, ?string $sha): bool
    {
        if (array_key_exists('staging_cleanup', $output) || !TrialCallOutcome::hasVerifiedPartialOutput($output)
            || !self::facts($output, $args['mode']) || $output['sha256'] !== $sha || array_key_exists('replace_staging_sha256', $args)) {
            return false;
        }

        return match ($args['mode']) {
            'reset' => $sha === $this->php && !array_key_exists('content', $args),
            'amend' => isset($args['expected_sha256']) && $args['expected_sha256'] === $this->before,
            default => $this->section($args['mode'], $args['content'] ?? null, $sha),
        };
    }

    /** Legacy partials omit local facts. A new claim must match the executed mode.
     * @param array<string, mixed> $output
     */
    private static function facts(array $output, string $mode): bool
    {
        return !array_intersect_key($output, ['staged' => true, 'phase' => true, 'max_inline_bytes' => true])
            || (($output['verified'] ?? null) === false && ($output['staged'] ?? null) === true
                && ($output['phase'] ?? null) === $mode && ($output['max_inline_bytes'] ?? null) === ImplementHandler::MAX_INLINE_BYTES);
    }

    private function section(string $mode, mixed $content, string $sha): bool
    {
        if (!is_string($content) || $content === '') {
            return false;
        }
        if ($mode === 'start') {
            return hash('sha256', $content) === $sha;
        }
        $bytes = $this->workspace->hostFile('copy/' . $this->part)->expect($sha);
        return $bytes !== null && str_ends_with($bytes, $content)
            && hash('sha256', substr($bytes, 0, -strlen($content))) === $this->before;
    }

    /**
     * The single JSON line the shipped trial runner emits, including the newline.
     *
     * @param array<string, mixed> $output
     */
    public static function nativeOutput(array $output): string
    {
        return json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param array<string, mixed>  $args
     * @param array<string, mixed>  $out
     * @param array<string, string> $delta
     */
    private function landed(array $args, array $out, array $delta, string $php, bool $historical): bool
    {
        if ($this->before === null || !isset($delta[$this->part]) || array_diff(array_keys($delta), [$this->file, $this->part]) !== []
            || !$this->declared($out)) {
            return false;
        }
        return array_key_exists('staging_cleanup', $out)
            ? $this->proof($args, $out['staging_cleanup'], $php)
            : $this->legacy($args, $php, $historical);
    }

    /** @param array<string, mixed> $out */
    private function declared(array $out): bool
    {
        return ($out['class'] ?? null) === $this->class && is_string($out['verified'] ?? null)
            && str_starts_with($out['verified'], 'syntax, strict_types, class, namespace')
            && !array_key_exists('partial', $out);
    }

    /** @param array<string, mixed> $args */
    private function proof(array $args, mixed $proof, string $php): bool
    {
        return is_array($proof) && StagingCleanupProof::valid($proof, $this->part, $args)
            && $proof['before_sha256'] === $this->before && $proof['landed_sha256'] === $php;
    }

    /** @param array<string, mixed> $args */
    private function legacy(array $args, string $php, bool $historical): bool
    {
        return ($args['mode'] ?? null) === 'finish' && !array_key_exists('replace_staging_sha256', $args)
            && $this->before === $php && ($historical || (!class_exists(VerifiedStagingLanding::class)
                && class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('milpa/devtools')
                && InstalledVersions::getVersion('milpa/devtools') === '0.55.3.0'));
    }
}
