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
     * @return array{installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, grow?: string}
     */
    public static function state(?string $vendor, ?array $index): array
    {
        $installed = Capabilities::declaredBy($vendor);
        $indexed = \is_array($index['capabilities'] ?? null) ? $index['capabilities'] : [];
        $date = \is_string($index['derived_at'] ?? null) ? $index['derived_at'] : null;

        return [
            'installed' => array_map(self::installed(...), array_keys($installed), array_values($installed)),
            'available' => self::offers(array_diff_key($indexed, $installed), array_diff_key(Capabilities::knownOptIns(), $installed)),
            'ports' => Capabilities::ports($vendor),
            'source' => $date !== null
                ? "registry index derived {$date}, offline floor beneath"
                : 'offline floor — no derived index; run `capabilities:refresh` to build one',
            'complete' => $date !== null,
            ...($date === null ? ['grow' => Capabilities::cli() . 'capabilities:refresh'] : []),
        ];
    }

    /**
     * The operation cannot accept a vendor path. The supporting API keeps this seam for
     * a caller describing a different vendor tree (greenhouse decisions/0266).
     *
     * @return array{ok: bool, installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, hint?: string, grow?: string}
     */
    public static function answer(?string $vendor): array
    {
        $state = self::state($vendor, CapabilityIndex::read());
        $hint = Capabilities::hintFor($state['available']);

        return ['ok' => true, ...$state] + ($hint === null ? [] : ['hint' => $hint]);
    }

    /**
     * @param array<string, mixed> $cap
     *
     * @return array<string, mixed>
     */
    private static function installed(string $package, array $cap): array
    {
        return self::row($package, $cap, [
            'provides' => \is_array($cap['provides'] ?? null) ? array_values($cap['provides']) : [],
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
        $missing = array_diff_key($floor, array_filter($indexed, static fn (mixed $item): bool => $item !== null));
        $floorRows = array_map(static fn (string $title): array => ['title' => $title], $missing);
        foreach (array_filter($indexed, 'is_array') + $floorRows as $package => $cap) {
            $version = isset($indexed[$package]) ? ['version' => \is_string($cap['version'] ?? null) ? $cap['version'] : ''] : [];
            $offers[] = self::row($package, $cap, $version + [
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
