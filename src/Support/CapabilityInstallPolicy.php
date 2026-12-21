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

namespace Milpa\AppRuntime\Support;

use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * Production `--no-dev` preservation, Composer execution, atomic manifest rollback, and locked dev-only
 * handling for {@see Capabilities::install()}.
 *
 * @internal
 */
final class CapabilityInstallPolicy
{
    /**
     * Whether `$vendor/composer/installed.json` explicitly records a `--no-dev` production install (`"dev": false`).
     */
    public static function isProductionOnlyVendor(string $vendor): bool
    {
        return (CapabilityComposerManifest::read(rtrim($vendor, '/') . '/composer/installed.json')['dev'] ?? null) === false;
    }

    /**
     * Whether the current environment explicitly disables Composer dev installs via `COMPOSER_NO_DEV`.
     */
    public static function isComposerNoDevActive(): bool
    {
        return \in_array(strtolower(trim((string) getenv('COMPOSER_NO_DEV'))), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Reads a dev-only capability's metadata from `composer.lock` (`packages-dev`) when `composer.json`
     * already declares `$package` in `require-dev` (used when `COMPOSER_NO_DEV=1` skips vendor install).
     *
     * @return array<string, mixed>|null
     */
    public static function lockedDevCapability(string $root, string $package): ?array
    {
        $dir = rtrim($root, '/');
        $dev = CapabilityComposerManifest::read($dir . '/composer.json')['require-dev'] ?? null;
        if (!\is_array($dev) || !\array_key_exists($package, $dev)) {
            return null;
        }
        $entries = CapabilityComposerManifest::read($dir . '/composer.lock')['packages-dev'] ?? [];
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            if (($entry['name'] ?? null) === $package) {
                return Capabilities::contract($entry);
            }
        }

        return null;
    }

    /**
     * Returns an already-declared response when a dev-only capability is already locked under `COMPOSER_NO_DEV=1`.
     *
     * @return array<string, mixed>|null
     */
    public static function alreadyLockedDevResponse(string $root, string $package, bool $isDevOnly): ?array
    {
        return $isDevOnly && self::isComposerNoDevActive() && self::lockedDevCapability($root, $package) !== null ? [
            'ok' => true,
            'capability' => $package,
            'dev_only' => true,
            'installed_in_vendor' => false,
            'hint' => 'already declared in require-dev and locked; vendor install skipped because COMPOSER_NO_DEV=1 is set',
        ] : null;
    }

    /**
     * Builds the honest response for a dev-only capability declared and locked while `COMPOSER_NO_DEV=1`
     * intentionally skips installing dev dependencies into `vendor/`.
     *
     * @param array<string, mixed> $lockedDev
     * @param array<string, mixed> $composerSaid
     *
     * @return array<string, mixed>
     */
    public static function lockedDevEnableResponse(
        string $package,
        string $command,
        ?string $pinned,
        array $lockedDev,
        array $composerSaid = [],
    ): array {
        return [
            'ok' => true,
            'capability' => $package,
            'command' => $command,
            'registered' => [],
            'plugins_declared' => [],
            'plugins_refused' => [],
            'pinned' => $pinned,
            'unlocked' => \is_array($lockedDev['unlocks'] ?? null) ? array_values($lockedDev['unlocks']) : [],
            'dev_only' => true,
            'installed_in_vendor' => false,
            'hint' => 'declared in require-dev and locked; vendor install skipped because COMPOSER_NO_DEV=1 is set',
        ] + array_filter(['composer' => $composerSaid]);
    }

    /**
     * Executes Composer either through {@see HouseBootWitness::composeIfItBoots()} or directly,
     * returning either a refusal/error payload (`failed`) or the captured output and witness metadata.
     *
     * @param null|callable(string, string=): array{0: int, 1: list<string>} $runner
     *
     * @return array{failed: array<string, mixed>|null, output: list<string>, said: array<string, mixed>}
     */
    public static function runComposer(
        string $package,
        string $command,
        string $root,
        bool $preserveNoDev,
        ?callable $runner,
        ?BootWitnessInterface $witness,
    ): array {
        if ($witness instanceof HouseBootWitness) {
            $run = $witness->composeIfItBoots($command, $runner, false, $preserveNoDev);
            ['output' => $output, 'said' => $said, 'code' => $code] = $run;
        } else {
            [$code, $output] = $runner !== null
                ? $runner($command)
                : self::composerRunner($preserveNoDev)($command . ' --no-interaction', $root);
            $said = [];
        }
        $failed = match (true) {
            isset($run['refused']) => self::composerRefusalResponse($package, $command, $run['refused'], $said),
            $code !== 0 => self::composerExitFailure($package, $command, $output, $said),
            default => null,
        };

        return compact('failed', 'output', 'said');
    }

    /**
     * Builds the refusal response when a staged Composer run was refused by {@see HouseBootWitness}.
     *
     * @param array<string, mixed> $said
     *
     * @return array<string, mixed>
     */
    public static function composerRefusalResponse(string $package, string $command, string $refused, array $said): array
    {
        return [
            'ok' => false,
            'capability' => $package,
            'command' => $command,
            'error' => $refused,
            'installed' => false,
            'hint' => self::composerRefusalHint($package, $said),
        ] + $said;
    }

    /**
     * Resolves a missing-delivery outcome after Composer exits 0: succeeds cleanly for locked dev-only
     * capabilities under `COMPOSER_NO_DEV=1`, or restores manifests and returns an honest refusal otherwise.
     *
     * @param array<string, string|null> $manifestSnapshot
     * @param array<string, mixed>       $composerSaid
     * @param list<string>               $output
     *
     * @return array<string, mixed>
     */
    public static function resolveUndelivered(
        string $root,
        string $package,
        string $command,
        bool $isDevOnly,
        ?string $pinned,
        array $manifestSnapshot,
        array $composerSaid,
        array $output,
    ): array {
        $lockedDev = $isDevOnly && self::isComposerNoDevActive() ? self::lockedDevCapability($root, $package) : null;
        if ($lockedDev !== null) {
            return self::lockedDevEnableResponse($package, $command, $pinned, $lockedDev, $composerSaid);
        }
        self::restoreManifests($root, $manifestSnapshot);

        return [
            'ok' => false,
            'capability' => $package,
            'command' => $command,
            'error' => sprintf(
                'el comando terminó bien pero la capacidad «%s» no apareció: el paquete no está '
                . 'declarando su capacidad en este vendor.',
                $package,
            ),
            'output' => implode("\n", \array_slice($output, -12)),
            'hint' => 'corre el comando a mano para ver qué resolvió',
        ];
    }

    /**
     * Snapshots `composer.json` and `composer.lock` bytes so a refused post-composer check can restore them.
     *
     * @return array<string, string|null>
     */
    public static function snapshotManifests(string $root): array
    {
        return self::snapshotFiles($root, ['composer.json', 'composer.lock']);
    }

    /**
     * Capture the named manifests, keeping a missing file distinct from an empty one.
     *
     * @param list<string> $files
     *
     * @return array<string, string|null>
     */
    public static function snapshotFiles(string $root, array $files): array
    {
        $dir = rtrim($root, '/');

        return array_map(
            static fn (string $file): ?string => is_file($dir . '/' . $file) ? (string) file_get_contents($dir . '/' . $file) : null,
            array_combine($files, $files),
        );
    }

    /**
     * Restore the selected manifest bytes in a Composer rollback or a private declaration rehearsal.
     *
     * @param array<string, string|null> $snapshot
     */
    public static function restoreManifests(string $root, array $snapshot): void
    {
        $dir = rtrim($root, '/');
        foreach ($snapshot as $file => $bytes) {
            $path = $dir . '/' . $file;
            if ($bytes === null) {
                @unlink($path);
            } else {
                file_put_contents($path, $bytes);
            }
        }
    }

    /**
     * Run in the caller's chosen directory. Both the initial require and a staged
     * rehearsal preserve an existing production-only installation.
     *
     * @return \Closure(string, string): array{0: int, 1: list<string>}
     */
    public static function composerRunner(bool $preserveNoDev): \Closure
    {
        $envPrefix = $preserveNoDev ? 'COMPOSER_NO_DEV=1 ' : '';

        return static function (string $cmd, string $cwd) use ($envPrefix): array {
            exec('cd ' . ShellArgument::quote($cwd) . ' && ' . $envPrefix . $cmd . ' 2>&1', $output, $code);

            return [$code, $output];
        };
    }

    /**
     * @param list<string>         $output
     * @param array<string, mixed> $said
     *
     * @return array<string, mixed>
     */
    private static function composerExitFailure(string $package, string $command, array $output, array $said): array
    {
        return [
            'ok' => false,
            'capability' => $package,
            'command' => $command,
            'error' => implode("\n", \array_slice($output, -12)),
        ] + $said;
    }

    /**
     * @param array<string, mixed> $said
     */
    private static function composerRefusalHint(string $package, array $said): string
    {
        return match (true) {
            \array_key_exists('unconfined_accepted', $said) && $said['unconfined_accepted'] === null =>
                'this machine cannot confine (no bwrap), so nothing was installed. Enable it where bwrap can confine; or a person '
                . 'accepts the unconfined boot by name, on the console: `' . Capabilities::enableCommand()
                . $package . ' --sign --accept-unconfined="<the risk you accept>"`. No operation carries '
                . 'that acceptance in its input.',
            \array_key_exists('house_boots', $said) =>
                'the house does not boot with what composer would install, so nothing was installed: '
                . 'the house boots as before. Fix the package, or require a version that boots.',
            default => 'nothing was installed, and the house is as it was.',
        };
    }
}
