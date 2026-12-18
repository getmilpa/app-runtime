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
        $file = rtrim($vendor, '/') . '/composer/installed.json';
        if (!is_file($file)) {
            return false;
        }
        $decoded = json_decode((string) file_get_contents($file), true);

        return \is_array($decoded) && ($decoded['dev'] ?? null) === false;
    }

    /**
     * Whether the current environment explicitly disables Composer dev installs via `COMPOSER_NO_DEV`.
     */
    public static function isComposerNoDevActive(): bool
    {
        $value = getenv('COMPOSER_NO_DEV');

        return \is_string($value) && \in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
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
        if (!self::declaredInRequireDev($dir . '/composer.json', $package)) {
            return null;
        }

        return self::capabilityInLockDev($dir . '/composer.lock', $package);
    }

    /**
     * Returns an already-declared response when a dev-only capability is already locked under `COMPOSER_NO_DEV=1`.
     *
     * @return array<string, mixed>|null
     */
    public static function alreadyLockedDevResponse(string $root, string $package, bool $isDevOnly): ?array
    {
        if (!$isDevOnly || !self::isComposerNoDevActive()) {
            return null;
        }
        if (self::lockedDevCapability($root, $package) === null) {
            return null;
        }

        return [
            'ok' => true,
            'capability' => $package,
            'dev_only' => true,
            'installed_in_vendor' => false,
            'hint' => 'already declared in require-dev and locked; vendor install skipped because COMPOSER_NO_DEV=1 is set',
        ];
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
        $response = [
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
        ];
        if ($composerSaid !== []) {
            $response['composer'] = $composerSaid;
        }

        return $response;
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
            return self::runThroughWitness($package, $command, $preserveNoDev, $runner, $witness);
        }

        $runner ??= self::defaultRunner($root, $preserveNoDev);
        [$code, $output] = $runner($command);
        if ($code !== 0) {
            return [
                'failed' => self::composerExitFailure($package, $command, $output, []),
                'output' => $output,
                'said' => [],
            ];
        }

        return ['failed' => null, 'output' => $output, 'said' => []];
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
        if ($isDevOnly && self::isComposerNoDevActive()) {
            $lockedDev = self::lockedDevCapability($root, $package);
            if ($lockedDev !== null) {
                return self::lockedDevEnableResponse($package, $command, $pinned, $lockedDev, $composerSaid);
            }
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
        $dir = rtrim($root, '/');
        $snapshot = [];
        foreach (['composer.json', 'composer.lock'] as $file) {
            $path = $dir . '/' . $file;
            $snapshot[$file] = is_file($path) ? (string) file_get_contents($path) : null;
        }

        return $snapshot;
    }

    /**
     * Restores previously snapshotted `composer.json` and `composer.lock` bytes.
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
     * @param null|callable(string, string=): array{0: int, 1: list<string>} $runner
     *
     * @return array{failed: array<string, mixed>|null, output: list<string>, said: array<string, mixed>}
     */
    private static function runThroughWitness(
        string $package,
        string $command,
        bool $preserveNoDev,
        ?callable $runner,
        HouseBootWitness $witness,
    ): array {
        $composed = $witness->composeIfItBoots(
            $command,
            $runner === null ? null : static fn (string $cmd, string $cwd): array => $runner($cmd, $cwd),
            false,
            $preserveNoDev,
        );
        if ($composed['refused'] !== null) {
            return [
                'failed' => self::composerRefusalResponse($package, $command, $composed['refused'], $composed['said']),
                'output' => $composed['output'],
                'said' => $composed['said'],
            ];
        }
        if ($composed['code'] !== 0) {
            return [
                'failed' => self::composerExitFailure($package, $command, $composed['output'], $composed['said']),
                'output' => $composed['output'],
                'said' => $composed['said'],
            ];
        }

        return ['failed' => null, 'output' => $composed['output'], 'said' => $composed['said']];
    }

    /**
     * @return \Closure(string): array{0: int, 1: list<string>}
     */
    private static function defaultRunner(string $root, bool $preserveNoDev): \Closure
    {
        $envPrefix = $preserveNoDev ? 'COMPOSER_NO_DEV=1 ' : '';

        return static function (string $cmd) use ($root, $envPrefix): array {
            $output = [];
            $code = 1;
            exec('cd ' . ShellArgument::quote($root) . ' && ' . $envPrefix . $cmd . ' --no-interaction 2>&1', $output, $code);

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
        if (\array_key_exists('unconfined_accepted', $said) && $said['unconfined_accepted'] === null) {
            return 'this machine cannot confine (no bwrap), so nothing was installed. Enable it where bwrap can confine; or a person '
                . 'accepts the unconfined boot by name, on the console: `' . Capabilities::cli() . 'capabilities:enable '
                . $package . ' --sign --accept-unconfined="<the risk you accept>"`. No operation carries '
                . 'that acceptance in its input.';
        }
        if (\array_key_exists('house_boots', $said)) {
            return 'the house does not boot with what composer would install, so nothing was installed: '
                . 'the house boots as before. Fix the package, or require a version that boots.';
        }

        return 'nothing was installed, and the house is as it was.';
    }

    private static function declaredInRequireDev(string $manifestPath, string $package): bool
    {
        if (!is_file($manifestPath)) {
            return false;
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $dev = \is_array($manifest) ? ($manifest['require-dev'] ?? null) : null;

        return \is_array($dev) && \array_key_exists($package, $dev);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function capabilityInLockDev(string $lockPath, string $package): ?array
    {
        if (!is_file($lockPath)) {
            return null;
        }
        $lock = json_decode((string) file_get_contents($lockPath), true);
        $devPackages = \is_array($lock) ? ($lock['packages-dev'] ?? null) : null;
        if (!\is_array($devPackages)) {
            return null;
        }
        foreach ($devPackages as $entry) {
            if (\is_array($entry) && ($entry['name'] ?? null) === $package) {
                return self::extractCapabilityBlock($entry);
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $entry
     *
     * @return array<string, mixed>|null
     */
    private static function extractCapabilityBlock(array $entry): ?array
    {
        $extra = \is_array($entry['extra'] ?? null) ? $entry['extra'] : [];
        $milpa = \is_array($extra['milpa'] ?? null) ? $extra['milpa'] : [];
        $cap = $milpa['capability'] ?? null;

        return \is_array($cap) && \is_string($cap['id'] ?? null) ? $cap : null;
    }
}
