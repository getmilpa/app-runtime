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

use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * One enable request. The before/after vendor trees differ in a rehearsal.
 * Only an absent package reaches Composer. Both paths rehearse the same declaration
 * and ask the same boot witness before writing (greenhouse decisions/0515, 0520).
 *
 * @internal
 */
final readonly class CapabilityInstaller
{
    private const string DONE = 'already installed and declared — nothing to do';

    /** @param array<string, mixed>|null $index The promise we can compare with the installed manifest. */
    public function __construct(
        private string $root,
        private ?string $vendor,
        private ?string $vendorAfter,
        private ?array $index,
        private ?BootWitnessInterface $witness,
    ) {
    }

    /**
     * Resolve either a package or its id. The local manifest takes precedence over any offer.
     *
     * @param null|callable(string, string=): array{0: int, 1: list<string>} $runner
     *
     * @return array<string, mixed>
     */
    public function install(string $request, ?callable $runner, bool $dryRun): array
    {
        if ($request === '') {
            return ['ok' => false, 'error' => 'missing `capability`: which one'];
        }

        $state = Capabilities::state($this->vendor, $this->index);
        $matches = static fn (array $row): bool => $row['package'] === $request || $row['id'] === $request;
        foreach (array_filter($state['installed'], $matches) as $installed) {
            $package = $installed['package'];
            $manifest = Capabilities::declaredBy($this->vendor)[$package] ?? [];

            return $dryRun ? $this->preview($package, $manifest) : $this->wire($package, $manifest);
        }

        $offers = array_filter($state['available'], $matches);

        return $offers === [] ? [
            'ok' => false,
            'error' => "unknown capability «{$request}»",
            'reason' => $state['fallback_reason'] ?? ($state['complete'] ? 'capability_not_in_index' : 'offline_floor'),
            'available' => array_column($state['available'], 'package'),
        ] : $this->acquire($offers[array_key_last($offers)]['package'], $runner, $dryRun);
    }

    /**
     * Composer can have landed the code without ever declaring it. A dry run
     * lists pending declarations without touching a file (greenhouse evidence/0993).
     *
     * @param array<string, mixed> $manifest
     *
     * @return array<string, mixed>
     */
    private function preview(string $package, array $manifest): array
    {
        $pending = Capabilities::unwired($this->root, $manifest, $package);

        return ['ok' => true, 'capability' => $package] + ($pending === [] ? ['hint' => self::DONE] : [
            'would_declare' => $pending,
            'hint' => 'installed but not declared: enabling it declares what is listed, and runs no composer',
        ]);
    }

    /**
     * Preserve the pre-install manifests for a refused delivery. Only a successfully
     * installed package may widen a first-party pin or introduce declarations.
     *
     * @param null|callable(string, string=): array{0: int, 1: list<string>} $runner
     *
     * @return array<string, mixed>
     */
    private function acquire(string $package, ?callable $runner, bool $dryRun): array
    {
        $dev = Capabilities::isDevOnly($package, $this->index);
        $locked = CapabilityInstallPolicy::alreadyLockedDevResponse($this->root, $package, $dev);
        if ($locked !== null) {
            return $locked;
        }

        $command = 'composer require ' . ($dev ? '--dev ' : '') . $package;
        if ($dryRun) {
            return [
                'ok' => true, 'capability' => $package, 'command' => $command, 'dry_run' => true,
                'hint' => 'nothing ran — call again without `dry_run` to install',
            ];
        }

        $before = Capabilities::declaredBy($this->vendor);
        $snapshot = CapabilityInstallPolicy::snapshotManifests($this->root);
        $preserve = !$dev && CapabilityInstallPolicy::isProductionOnlyVendor($this->vendor ?? $this->root . '/vendor');
        $run = CapabilityInstallPolicy::runComposer($package, $command, $this->root, $preserve, $runner, $this->witness);
        if ($run['failed'] !== null) {
            return $run['failed'];
        }

        $pin = CapabilityComposerManifest::widenFirstPartyPin($package, $this->root);
        $after = Capabilities::declaredBy($this->vendorAfter);
        if (!isset($after[$package])) {
            return CapabilityInstallPolicy::resolveUndelivered(
                $this->root,
                $package,
                $command,
                $dev,
                $pin,
                $snapshot,
                $run['said'],
                $run['output'],
            );
        }

        // The running loader remembers misses. Teach it the new tree before resolving plugins (0226).
        CapabilityComposerManifest::teachTheRunningLoader($this->vendorAfter ?? Capabilities::raizDeLaApp() . '/vendor');

        return $this->wire($package, $after[$package], $command, array_diff_key($after, $before, [$package => true]), [
            'plugins_refused' => Capabilities::pluginsDeclaredBy($after[$package])['refused'],
            'pinned' => $pin,
            'unlocked' => self::contract($after[$package])['unlocks'],
        ] + array_filter(['composer' => $run['said']]));
    }

    /**
     * The target, fresh companions, passkey door and previously landed requirements
     * belong to one witnessed write. A failed boot leaves every declaration alone.
     * PHPStan extensions are independent of the boot and follow a successful write.
     *
     * @param array<string, mixed>                $manifest
     * @param array<string, array<string, mixed>> $arrivals
     * @param array<string, mixed>                $delivery
     *
     * @return array<string, mixed>
     */
    private function wire(string $package, array $manifest, string $command = '', array $arrivals = [], array $delivery = []): array
    {
        $fresh = $command !== '';
        $plan = CapabilityRequirementPlanner::planRequirements(
            $this->root,
            $fresh ? $this->vendorAfter : $this->vendor,
            $package,
            array_keys($arrivals),
        );
        $identity = \in_array('identity', array_column([$manifest, ...$arrivals], 'id'), true);
        [$wrote, $boot] = CapabilityRequirementPlanner::declareIfItBoots($this->root, static fn (string $at): array => [
            Capabilities::registerOperations($at, CapabilityRequirementPlanner::providersFor($manifest)),
            Capabilities::registerPlugins($at, CapabilityRequirementPlanner::pluginsFor($manifest)),
            CapabilityRequirementPlanner::applyRequirements($at, array_map(
                static fn (string $name, array $cap): array => ['package' => $name, 'manifest' => $cap, 'pending' => []],
                array_keys($arrivals),
                array_values($arrivals),
            )),
            ($fresh ? $identity : CapabilityRelyingParty::missing($at, $manifest) !== null) ? Capabilities::declareRelyingParty($at) : null,
            CapabilityRequirementPlanner::applyRequirements($at, $plan['wire']),
        ], $this->witness);

        if ($boot['refused'] !== null) {
            return self::refusal($package, $command, $boot);
        }

        [$operations, $plugins, $arrived, $party, $wired] = $wrote + [[], [], [], null, []];
        $extensions = Capabilities::registerPhpstanExtensions($this->root, Capabilities::phpstanExtensionsFor($package, $manifest));
        $result = ['ok' => true, 'capability' => $package] + array_filter(['not_wired' => $plan['not_wired']]);
        if (!$fresh && !array_filter([...$wrote, $extensions])) {
            return $result + ['hint' => self::DONE];
        }

        $door = $fresh ? $identity : $party !== null;

        return $result + [
            'command' => $command, 'registered' => $operations, 'plugins_declared' => $plugins,
            'hint' => self::hint($fresh, $door, $wired, isset($party['origins']) && !array_filter([$operations, $plugins, $wired])),
        ] + $delivery + $boot['said'] + array_filter([
            'relying_party' => $party, 'arrived_with_it' => $arrived, 'wired_with_it' => $wired, 'phpstan_extensions_wired' => $extensions,
        ]) + ($fresh ? $this->compare($package, $manifest) : []);
    }

    /**
     * @param array{refused: mixed, said: array<string, mixed>} $boot
     *
     * @return array<string, mixed>
     */
    private static function refusal(string $package, string $command, array $boot): array
    {
        return ['ok' => false, 'capability' => $package, 'error' => $boot['refused']] + $boot['said'] + ($command !== '' ? [
            'command' => $command,
            'installed' => true,
            'hint' => 'composer installed it, and the house does not boot with it declared, so nothing was declared: '
                . 'the house boots as before. Fix the package, or remove it with `composer remove ' . $package . '`.',
        ] : ['hint' => 'it is installed; declaring it would leave this house unable to boot, so nothing was declared']);
    }

    /**
     * An existing door may only have acquired its explicit origins (decision 0533).
     *
     * @param list<array<string, mixed>> $wired
     */
    private static function hint(bool $fresh, bool $door, array $wired, bool $originsOnly): string
    {
        $door = $door || CapabilityRelyingParty::wiresTheDoor($wired);
        $cli = Capabilities::cli();

        return match (true) {
            $fresh && $door => 'the passkey door is declared: run `' . $cli . 'serve` and open the first_passkey invitation this act printed (a signed enable on a house that recognizes nobody mints it; `' . $cli . 'identity:invite --sign` mints another)',
            $fresh => 'run `' . $cli . 'list` to see the new operations',
            $originsOnly => 'passkey.origins is declared now beside the rpId this house already had, with the origins its door was held to: nothing changes for anyone enrolled. List where else the house is served from there, if anywhere',
            $door => 'it was installed but not declared — the passkey door is declared now: run `' . $cli . 'serve` and open the first_passkey invitation a signed enable prints (`' . $cli . 'identity:invite --sign` mints another)',
            default => 'it was installed but not declared — declared now; run `' . $cli . 'list` to see its operations',
        };
    }

    /**
     * Keep the registry's claim separate from the installed contract. Record any
     * discrepancy without deciding policy on the strength of a claim alone (GOV-11).
     *
     * @param array<string, mixed> $manifest
     *
     * @return array<string, mixed>
     */
    private function compare(string $package, array $manifest): array
    {
        $promise = $this->index['capabilities'][$package] ?? null;
        if (!\is_array($promise)) {
            return [];
        }
        $promised = self::contract($promise);
        $delivered = self::contract($manifest);

        return ['promised_version' => \is_string($promise['version'] ?? null) ? $promise['version'] : '']
            + ($promised === $delivered ? [] : ['promise_mismatch' => compact('promised', 'delivered')]);
    }

    /**
     * @param array<string, mixed> $cap
     *
     * @return array{id: mixed, provides: list<mixed>, unlocks: list<mixed>}
     */
    private static function contract(array $cap): array
    {
        return [
            'id' => $cap['id'] ?? null,
            'provides' => \is_array($cap['provides'] ?? null) ? array_values($cap['provides']) : [],
            'unlocks' => \is_array($cap['unlocks'] ?? null) ? array_values($cap['unlocks']) : [],
        ];
    }
}
