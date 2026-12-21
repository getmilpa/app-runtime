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

use Milpa\Attributes\PluginMetadata;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * Transitive capability requirement planning and boot-witnessed declaration for {@see Capabilities}.
 *
 * @internal
 */
final class CapabilityRequirementPlanner
{
    /**
     * Resolves all transitive capability dependencies declared in `installed.json` for `$package`.
     *
     * @return array<string, array<string, mixed>> package => its `extra.milpa.capability`
     */
    public static function requiredCapabilities(string $package, string $vendor): array
    {
        $records = Capabilities::installedPackages($vendor);
        $seen = [];
        // Mark plain packages too. They can carry transitive requirements or close a cycle.
        $queue = [$package];
        while ($queue !== []) {
            $next = (string) array_pop($queue);
            if (isset($records[$next]) && !isset($seen[$next])) {
                $seen[$next] = Capabilities::contract($records[$next]) ?? [];
                array_push($queue, ...self::requireNamesOf($records[$next]));
            }
        }
        unset($seen[$package]);
        ksort($seen);

        return array_filter($seen);
    }

    /**
     * Plans which installed-but-unwired requirements of `$package` can be wired safely on `$root`.
     *
     * @param list<string> $skip packages this act wires on its own
     *
     * @return array{wire: list<array{package: string, manifest: array<string, mixed>, pending: list<string>}>, not_wired: list<array{package: string, pending: list<string>, why: string}>}
     */
    public static function planRequirements(string $root, ?string $vendor, string $package, array $skip): array
    {
        $plan = ['wire' => [], 'not_wired' => []];
        $requirements = Capabilities::requiredCapabilities($package, $vendor);
        foreach (array_diff_key($requirements, array_flip($skip)) as $required => $manifest) {
            $pending = Capabilities::unwired($root, $manifest);
            if ($pending !== []) {
                $why = self::whyNotWire($root, $manifest, $pending);
                if ($why === null) {
                    $plan['wire'][] = ['package' => $required, 'manifest' => $manifest, 'pending' => $pending];
                } else {
                    $plan['not_wired'][] = ['package' => $required, 'pending' => $pending, 'why' => $why];
                }
            }
        }

        return $plan;
    }

    /**
     * Writes planned requirement declarations under `$at` (rehearsal scratch copy or live house).
     *
     * @param list<array{package: string, manifest: array<string, mixed>, pending: list<string>}> $wire
     *
     * @return list<array<string, mixed>>
     */
    public static function applyRequirements(string $at, array $wire): array
    {
        return array_map(static fn (array $entry): array => [
            'package' => $entry['package'],
            'registered' => Capabilities::registerOperations($at, self::providersFor($entry['manifest'])),
            'plugins_declared' => Capabilities::registerPlugins($at, self::pluginsFor($entry['manifest'])),
        ] + (array_intersect(['passkey.rpId', 'passkey.origins'], $entry['pending']) === [] ? [] : [
            'relying_party' => CapabilityRelyingParty::declare($at),
        ]), $wire);
    }

    /**
     * Runs `config/*.php` writers only if the house boots with the resulting bytes (decisions/0515).
     *
     * @template T of array<mixed>
     *
     * @param callable(string): T $declare the writers, given the root they write under
     *
     * @return array{0: T|array{}, 1: array{refused: ?string, said: array<string, mixed>}}
     */
    public static function declareIfItBoots(string $root, callable $declare, ?BootWitnessInterface $witness): array
    {
        $live = static fn (): array => DeclarationLedger::around($root, static fn (): array => $declare($root));
        if ($witness === null || ($writes = self::rehearseDeclarationDiff($root, $declare)) === []) {
            return [$live(), ['refused' => null, 'said' => []]];
        }

        $report = [];
        $boot = $witness->writeIfItBoots($writes, static function () use (&$report, $live): void {
            $report = $live();
        });

        return [$report, $boot];
    }

    /**
     * Extracts valid operation provider class names from a capability manifest.
     *
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    public static function providersFor(array $manifest): array
    {
        return array_values(array_filter(
            (array) ($manifest['operations'] ?? []),
            static fn ($c): bool => \is_string($c) && trim($c, " \\") !== '',
        ));
    }

    /**
     * Collects all plugin class names declared or unlocked by a capability manifest.
     *
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    public static function pluginsFor(array $manifest): array
    {
        $id = \is_string($manifest['id'] ?? null) ? $manifest['id'] : '';

        return array_values(array_unique([
            ...Capabilities::pluginsUnlockedBy($id),
            ...Capabilities::pluginsDeclaredBy($manifest)['plugins'],
        ]));
    }

    /**
     * Build all declarations in scratch space. Commit only the exact bytes that booted,
     * once per file, after rechecking the original files. No recovery mode for an install.
     *
     * @param array<string, array<string, mixed>> $manifests
     */
    public static function declareBatch(string $root, array $manifests, BootWitnessInterface $witness): ?string
    {
        $expected = [];
        foreach (DeclarationLedger::LISTS as $path) {
            $expected[$path] = HouseFile::digest((new HouseFile($root, $path))->read());
        }
        $writes = self::rehearseDeclarationDiff($root, static function (string $at) use ($manifests): array {
            foreach ($manifests as $package => $manifest) {
                Capabilities::registerOperations($at, self::providersFor($manifest));
                Capabilities::registerPlugins($at, self::pluginsFor($manifest));
                Capabilities::registerPhpstanExtensions($at, Capabilities::phpstanExtensionsFor($package, $manifest));
                if (CapabilityRelyingParty::missing($at, $manifest) !== null) {
                    CapabilityRelyingParty::declare($at);
                }
                if (Capabilities::unwired($at, $manifest, $package) !== []) {
                    throw new \RuntimeException('Incomplete capability declaration.');
                }
            }

            return [];
        });
        if ($writes === []) {
            return null;
        }
        $change = new VerifiedHouseChange($root, $expected, $writes, recovery: false);

        return DeclarationLedger::around($root, static fn (): array => $change->apply($witness))['refused'];
    }

    /**
     * @param callable(string): array<mixed> $declare
     *
     * @return array<string, string>
     */
    private static function rehearseDeclarationDiff(string $root, callable $declare): array
    {
        $scratch = sys_get_temp_dir() . '/milpa-declare-' . bin2hex(random_bytes(6));
        if (!mkdir($scratch . '/config', 0o700, true)) {
            throw new \RuntimeException('Could not prepare a private declaration rehearsal.');
        }
        try {
            CapabilityInstallPolicy::restoreManifests($scratch, array_filter(DeclarationLedger::snapshot($root), 'is_string'));
            $declare($scratch);

            return DeclarationLedger::changes(DeclarationLedger::snapshot($root), $scratch);
        } finally {
            foreach (DeclarationLedger::LISTS as $list) {
                @unlink($scratch . '/' . $list);
            }
            @rmdir($scratch . '/config');
            @rmdir($scratch);
        }
    }

    /**
     * @param array<array-key, mixed> $entry
     *
     * @return list<string>
     */
    private static function requireNamesOf(array $entry): array
    {
        return \is_array($entry['require'] ?? null) ? array_keys($entry['require']) : [];
    }

    /**
     * @param array<string, mixed> $manifest
     * @param list<string>         $pending
     */
    private static function whyNotWire(string $root, array $manifest, array $pending): ?string
    {
        foreach (self::pluginsFor($manifest) as $class) {
            $name = self::pluginName($class);
            $record = $name === null ? null : self::registryRecord($root, $name);
            if ($record === false) {
                return 'storage/plugins.json could not be read, so an explicit disable cannot be ruled out';
            }
            if (($record['enabled'] ?? true) === false) {
                return "explicitly disabled: plugin «{$name}» is off in storage/plugins.json";
            }
        }

        $providers = self::providersFor($manifest);
        foreach ($pending as $item) {
            $file = self::configFileForPending($item, $providers);
            if (!DeclarationLedger::accounted($root, $file)) {
                return "cannot tell never-declared from removed: {$file} was edited outside the house's declaration writers";
            }
        }

        return null;
    }

    /**
     * @param list<string> $providers
     */
    private static function configFileForPending(string $item, array $providers): string
    {
        return match (true) {
            str_starts_with($item, 'passkey.') => 'config/app.php',
            \in_array($item, $providers, true) => 'config/operations.php',
            default => 'config/plugins.php',
        };
    }

    private static function pluginName(string $class): ?string
    {
        $metadata = class_exists($class) ? (new \ReflectionClass($class))->getAttributes(PluginMetadata::class) : [];
        $name = isset($metadata[0]) ? $metadata[0]->newInstance()->name : '';

        return $name !== '' ? $name : null;
    }

    /** @return array<string, mixed>|false|null */
    private static function registryRecord(string $root, string $name): array|false|null
    {
        $file = rtrim($root, '/') . '/storage/plugins.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!\is_array($data)) {
            return false;
        }
        foreach (\is_array($data['plugins'] ?? null) ? $data['plugins'] : [] as $row) {
            if (\is_array($row) && ($row['name'] ?? null) === $name) {
                return $row;
            }
        }

        return null;
    }
}
