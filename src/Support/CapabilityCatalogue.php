<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Support;

/**
 * Project the installed contracts, registry promises and offline invitations in authority order.
 *
 * A manifest on disk wins even when a different version has graduated. An index fills in
 * what the floor cannot know until installation. A floor entry never promises a version.
 *
 * @internal
 */
final class CapabilityCatalogue
{
    /**
     * Merge a dated catalogue and the offline invitations beneath the installed manifests.
     *
     * @param array<string, mixed>|null $index
     *
     * @return array{installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, verified: bool, derived_at?: string, age_seconds?: int, index_source?: string, registry?: string, signature?: array<string, string>, key_id?: string, fallback_reason?: string, hint?: string, grow?: string}
     */
    public static function state(?string $vendor, ?array $index): array
    {
        $root = $vendor === null ? Capabilities::raizDeLaApp() : \dirname($vendor);
        $installed = Capabilities::declaredBy($vendor);
        $indexed = \is_array($index['capabilities'] ?? null) ? $index['capabilities'] : [];
        $facts = self::origin($index);
        $date = $facts['derived_at'] ?? null;

        $installedRows = array_map(
            static fn (string $package, array $cap): array => self::installed($root, $package, $cap) + self::published($indexed[$package] ?? null),
            array_keys($installed),
            array_values($installed),
        );
        $unwired = array_values(array_filter($installedRows, static fn (array $row): bool => ($row['wired'] ?? false) === false));
        $wired = array_values(array_filter($installedRows, static fn (array $row): bool => ($row['wired'] ?? false) !== false));

        return [
            'available' => self::offers(array_diff_key($indexed, $installed), array_diff_key(Capabilities::knownOptIns(), $installed)),
            'ports' => Capabilities::ports($vendor),
            'source' => self::source($facts),
            'complete' => $date !== null,
            ...($date === null ? ['grow' => Capabilities::cli() . 'capabilities:refresh --sign'] : []),
        ] + $facts + [
            'installed' => [...$unwired, ...$wired],
        ];
    }

    /**
     * Partition installed capability briefings by actual house wiring so callers never present
     * unwired packages (whose operations are absent from the catalogue) as active.
     *
     * @return array{wired: list<string>, unwired: list<array{package: string, title: string, unlocks: list<string>, missing: list<string>}>}
     */
    public static function briefingsByWiring(?string $vendor = null): array
    {
        $root = $vendor === null ? Capabilities::raizDeLaApp() : \dirname($vendor);
        $wired = [];
        $unwired = [];

        foreach (Capabilities::declaredBy($vendor) as $package => $cap) {
            $missing = Capabilities::unwired($root, $cap, $package);
            if ($missing === []) {
                $briefing = \is_string($cap['briefing'] ?? null) ? trim($cap['briefing']) : '';
                if ($briefing !== '') {
                    $wired[] = $briefing;
                }
                continue;
            }
            $unlocks = self::unlocksOf($cap['unlocks'] ?? null);
            $title = \is_string($cap['title'] ?? null) ? trim($cap['title']) : '';
            $unwired[] = [
                'package' => $package,
                'title' => $title,
                'unlocks' => $unlocks,
                'missing' => $missing,
            ];
        }

        sort($wired);

        return ['wired' => $wired, 'unwired' => $unwired];
    }

    /**
     * Normalize a capability's declared `unlocks` list into clean non-empty strings.
     *
     * @return list<string>
     */
    public static function unlocksOf(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $v): string => \is_string($v) ? trim($v) : '', $raw),
            static fn (string $s): bool => $s !== '',
        ));
    }

    /**
     * The catalogue an enable was resolved with, under its own name.
     *
     * Beside what the install did, a bare `verified: no` read as an install that failed its check, while all it says is
     * that nobody has refreshed the signed index.
     *
     * @param array<string, mixed>|null $index
     *
     * @return array{catalogue: array{source: string, verified: bool, derived_at?: string, age_seconds?: int, index_source?: string, registry?: string, signature?: array<string, string>, key_id?: string, fallback_reason?: string}}
     */
    public static function consulted(?array $index): array
    {
        $facts = self::origin($index);

        return ['catalogue' => ['source' => self::source($facts)] + $facts];
    }

    /** @param array{verified: bool, derived_at?: string} $facts */
    private static function source(array $facts): string
    {
        $trust = $facts['verified'] ? 'verified Ed25519' : 'unverified';

        return isset($facts['derived_at'])
            ? "cached {$trust} registry index derived {$facts['derived_at']}, offline floor beneath"
            : 'offline floor — no derived index; run `capabilities:refresh --sign` to build one';
    }

    /**
     * Attach the same dated facts to discovery, installation and a retained snapshot.
     * Verification describes the index. An installed contract still speaks for the
     * actual software on disk, even when the registry lists a different version.
     *
     * @param array<string, mixed>|null $index
     *
     * @return array{verified: bool, derived_at?: string, age_seconds?: int, index_source?: string, registry?: string, signature?: array<string, string>, key_id?: string, fallback_reason?: string}
     */
    public static function origin(?array $index): array
    {
        $verified = ($index['verified'] ?? false) === true;
        $origin = ['verified' => $verified] + self::date($index['derived_at'] ?? null);
        if (\is_string($index['source'] ?? null)) {
            $origin['index_source'] = $index['source'];
        }
        if (\is_string($index['registry'] ?? null)) {
            $origin['registry'] = $index['registry'];
        }

        return $origin + self::trust($verified, $index ?? []);
    }

    /**
     * @param array<string, mixed> $index
     *
     * @return array{signature?: array<string, string>, key_id?: string, fallback_reason?: string}
     */
    private static function trust(bool $verified, array $index): array
    {
        if (!$verified) {
            return \is_string($index['fallback_reason'] ?? null) ? ['fallback_reason' => $index['fallback_reason']] : [];
        }

        return (\is_string($index['key_id'] ?? null) ? ['key_id' => $index['key_id']] : [])
            + (\is_array($index['signature'] ?? null) ? ['signature' => array_filter($index['signature'], 'is_string')] : []);
    }

    /** @return array{derived_at?: string, age_seconds?: int} */
    private static function date(mixed $date): array
    {
        if (!\is_string($date) || $date === '') {
            return [];
        }
        $time = strtotime($date);

        return ['derived_at' => $date] + ($time === false ? [] : ['age_seconds' => max(0, time() - $time)]);
    }

    /**
     * Project just the published facts that also travel in the install report.
     *
     * @return array<string, mixed>
     */
    public static function published(mixed $entry): array
    {
        return \is_array($entry) ? array_intersect_key($entry, array_flip(['kind', 'graduated', 'latest', 'provenance', 'evidence'])) : [];
    }

    /**
     * The operation cannot accept a vendor path. The supporting API keeps this seam for
     * a caller describing a different vendor tree (greenhouse decisions/0266).
     *
     * @return array{ok: bool, installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, verified: bool, derived_at?: string, age_seconds?: int, index_source?: string, registry?: string, signature?: array<string, string>, key_id?: string, fallback_reason?: string, hint?: string, grow?: string}
     */
    public static function answer(?string $vendor): array
    {
        $state = self::state($vendor, CapabilityIndex::read($vendor === null ? null : \dirname($vendor)));
        $hint = Capabilities::hintFor($state['available'], $state['installed']);

        return ['ok' => true] + ($hint === null ? [] : ['hint' => $hint]) + $state;
    }

    /**
     * Preserve the package's advertised unlocks even when a declaration is missing.
     * The same local check that plans an enable decides whether to offer a repair.
     *
     * @param array<string, mixed> $cap
     *
     * @return array<string, mixed>
     */
    private static function installed(string $root, string $package, array $cap): array
    {
        $unwired = Capabilities::unwired($root, $cap, $package);
        $wired = $unwired === [];

        return self::row($package, $cap, [
            'provides' => \is_array($cap['provides'] ?? null) ? array_values($cap['provides']) : [],
            'wired' => $wired,
            ...($wired ? [] : ['unwired' => $unwired]),
            // Apply the same package-name check as offers() before suggesting a shell command.
            ...(!$wired && CapabilityIndex::packageName($package) ? [
                'enable_command' => Capabilities::enableCommand() . $package . ' --sign',
            ] : []),
        ]);
    }

    /**
     * Keep the registry's order and append the remaining floor. Every invitation leads
     * through the governed door, including the signature it requires (decision 0241).
     *
     * @param array<string, mixed>  $indexed
     * @param array<string, string> $floor
     *
     * @return list<array<string, mixed>>
     */
    private static function offers(array $indexed, array $floor): array
    {
        $offers = [];
        $indexed = array_filter($indexed, CapabilityIndex::packageName(...), \ARRAY_FILTER_USE_KEY);
        $missing = array_diff_key($floor, array_filter($indexed, static fn (mixed $item): bool => $item !== null));
        $floorRows = array_map(static fn (string $title): array => ['title' => $title], $missing);
        foreach (array_filter($indexed, 'is_array') + $floorRows as $package => $cap) {
            $version = isset($indexed[$package]) ? ['version' => \is_string($cap['version'] ?? null) ? $cap['version'] : ''] : [];
            $offers[] = self::row($package, $cap, self::published($cap) + $version + [
                'command' => Capabilities::enableCommand() . $package . ' --sign',
            ]);
        }

        return $offers;
    }

    /**
     * @param array<string, mixed> $cap
     * @param array<string, mixed> $details
     *
     * @return array<string, mixed>
     */
    private static function row(string $package, array $cap, array $details): array
    {
        return [
            'id' => \is_string($cap['id'] ?? null) ? $cap['id'] : (Capabilities::knownIds()[$package] ?? null),
            'package' => $package,
            'title' => \is_string($cap['title'] ?? null) ? $cap['title'] : '',
            'unlocks' => \is_array($cap['unlocks'] ?? null) ? array_values($cap['unlocks']) : [],
        ] + $details + array_filter(
            ['briefing' => $cap['briefing'] ?? null],
            static fn (mixed $text): bool => \is_string($text) && $text !== '',
        );
    }
}
