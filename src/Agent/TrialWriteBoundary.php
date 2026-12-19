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

/**
 * The writable mounts for a call of work or a trial, checked again at the point of confinement.
 *
 * @internal
 */
final class TrialWriteBoundary
{
    /** The exact host mounts attested in a native plugin trial. */
    public const PLUGIN_BOUNDS = [
        'fs' => 'ro-root+rw-plugin-source+rw-plugin-tests+rw-trial-var+tmpfs-phpunit-cache',
        'net' => 'unshared', 'pid' => 'unshared',
    ];

    /**
     * Validate each state entry and bind it only if it still exists in the house.
     *
     * @param list<string> $state the declared state, relative to the real house
     *
     * @return list<string> the writable binds for work
     */
    public static function stateBinds(string $house, array $state): array
    {
        $command = [];
        foreach ($state as $relative) {
            $why = HouseWork::notAPlaceForState($house, $relative);
            if ($why !== null) {
                throw new \RuntimeException("«{$relative}» is not mounted for work: {$why}.");
            }
            $path = $house . '/' . $relative;
            if (! file_exists($path)) {
                throw new \RuntimeException("«{$relative}» is not mounted for work: it does not exist.");
            }
            array_push($command, '--bind', $path, $path);
        }

        return $command;
    }

    /**
     * Prepare the trial copy and apply the plugin boundary before the vendor mount.
     *
     * @param list<string>|null $writePaths null allows the trial copy, a list confines authoring to one plugin
     *
     * @return list<string> the copy's mounts in order, with vendor read-only
     */
    public static function trialBinds(TrialWorkspace $workspace, ?array $writePaths): array
    {
        $command = [];
        if ($writePaths === null) {
            array_push($command, '--bind', $workspace->copy, $workspace->copy);
        } else {
            foreach ($writePaths as $relative) {
                $path = self::pluginDirectory($workspace->copy, $relative);
                array_push($command, '--bind', $path, $path);
            }
            array_push($command, '--bind', $workspace->copy . '/var', $workspace->copy . '/var');
            foreach (['.phpunit.cache', 'vendor'] as $directory) {
                if (!is_dir($workspace->copy . '/' . $directory)) {
                    mkdir($workspace->copy . '/' . $directory, 0o700, true);
                }
            }
            array_push($command, '--tmpfs', $workspace->copy . '/.phpunit.cache');
            $plugin = explode('/', $writePaths[0])[2];
            $existing = TrialRouter::boundPlugin($workspace);
            if ($existing !== null && $existing !== $plugin) {
                throw new \RuntimeException("Trial workspace «{$workspace->id}» is bound to plugin «{$existing}» and cannot write plugin «{$plugin}».");
            }
            $binding = ['plugin' => $plugin, 'write_paths' => $writePaths];
            $record = $workspace->hostFile('authoring.json');
            $raw = $record->read();
            if ($raw === null) {
                $record->record($binding);
            } elseif (json_decode($raw, true) !== $binding) {
                throw new \RuntimeException('The trial write boundary has changed.');
            }
        }

        // VENDOR IS BOUND READ-ONLY, NOT COPIED (decisions/0070): the trial boots from the host vendor
        // at the copy path, which keeps the two-root-authorities fix of evidence/0272 (Composer resolves
        // against <copy>) while removing the 160 MB copy — and it TIGHTENS confinement, because a
        // mutation that tried to write vendor now takes an EPERM at write time instead of being caught
        // later at diff time. The bind comes AFTER `--bind <copy>` so it wins over the writable copy at
        // that one path. When the host has no vendor (a bare app), there is nothing to bind.
        $vendor = $workspace->root . '/vendor';
        if (is_dir($vendor)) {
            array_push($command, '--ro-bind', $vendor, $workspace->copy . '/vendor');
        }

        return $command;
    }

    /** Check each component before creating or binding an authoring directory. */
    private static function pluginDirectory(string $copy, string $relative): string
    {
        if (!preg_match('~^(?:src|tests)/Plugins/[A-Za-z_][A-Za-z0-9_]*$~D', $relative)) {
            throw new \RuntimeException('Invalid plugin write boundary.');
        }
        $path = $copy;
        foreach (explode('/', $relative) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) {
                throw new \RuntimeException('A plugin write boundary cannot contain symbolic links.');
            }
        }
        if (!is_dir($path) && !mkdir($path, 0o700, true) && !is_dir($path)) {
            throw new \RuntimeException('Could not prepare the plugin write boundary.');
        }

        return $path;
    }
}
