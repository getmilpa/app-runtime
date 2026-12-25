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

use Milpa\AppRuntime\Config\SecretFiles;

/**
 * The tree a trial may inherit. Select the names before touching their contents, including on
 * a case-sensitive host. A freshness check walks precisely the same inputs (decisions/0625).
 *
 * @internal
 *
 * @phpstan-type Entry array{mode:int, dev:int, ino:int, nlink:int, size:int}
 */
final class TrialTreeCopier
{
    /** The runner is supplied by the host, never by a file or link of the house. */
    public const RUNNER = 'trial-run.php';

    private const PRUNE = ['var', 'vendor', '.phpunit.cache', '.phpstan.cache', '.php-cs-fixer.cache'];
    private const TYPE = 0o170000;
    private const DIRECTORY = 0o040000;
    private const FILE = 0o100000;
    private const LINK = 0o120000;

    /** State, live mounts and tool caches at the root only. A nested src/var is real input. */
    public static function pruned(string $relative): bool
    {
        return \in_array(strtolower(explode('/', $relative, 2)[0]), self::PRUNE, true);
    }

    /**
     * Copy the admitted tree, finishing children before restoring read-only directory modes.
     *
     * @return array<string, true> Withheld identities for the runner installed after the sweep.
     */
    public static function copy(string $root, string $copy): array
    {
        $directories = [];
        $entries = self::entries($root);
        foreach ($entries as $relative => [$entry, $target]) {
            $path = $copy . '/' . $relative;
            if ($target !== null) {
                if (!@symlink($target, $path)) {
                    throw new \RuntimeException("Could not create trial link '{$relative}'.");
                }
            } elseif (($entry['mode'] & self::TYPE) === self::DIRECTORY) {
                if (!@mkdir($path, 0o700)) {
                    throw new \RuntimeException("Could not create trial directory '{$relative}'.");
                }
                $directories[$path] = $entry['mode'];
            } else {
                self::file($root . '/' . $relative, $path, $entry);
            }
        }
        foreach (array_reverse($directories, true) as $path => $mode) {
            self::permissions($path, $mode);
        }

        return $entries->getReturn();
    }

    /**
     * Install the trusted runner as a fresh regular file.
     *
     * @param array<string, true> $withheld
     */
    public static function installRunner(string $root, string $runner, string $copy, array $withheld): void
    {
        $entry = @lstat($runner);
        if ($entry === false || ($entry['mode'] & self::TYPE) !== self::FILE) {
            throw new \RuntimeException('The trial runner is not a regular file.');
        }
        $house = realpath($root);
        $path = realpath($runner);
        if ($house === false || $path === false) {
            throw new \RuntimeException('Could not locate the trial runner.');
        }
        $name = str_starts_with($path, $house . '/') ? substr($path, \strlen($house) + 1) : $path;
        if (SecretFiles::withheldFromCopy($name) || isset($withheld[self::identity($entry)])) {
            throw new \RuntimeException('A withheld file cannot be the trial runner.');
        }
        self::file($path, $copy . '/' . self::RUNNER, $entry);
    }

    /**
     * Paths fingerprinted on the house side, excluding directories.
     *
     * @return \Generator<int, string>
     */
    public static function inputs(string $root): \Generator
    {
        foreach (self::entries($root) as $relative => [$entry]) {
            if (($entry['mode'] & self::TYPE) !== self::DIRECTORY) {
                yield $relative;
            }
        }
    }

    /**
     * Links travel as text (decisions/0632). Wait for the complete set of withheld identities
     * before admitting files with multiple names, regardless of directory iteration order.
     *
     * @return \Generator<string, array{Entry, ?string}, mixed, array<string, true>>
     */
    private static function entries(string $root): \Generator
    {
        clearstatcache(true);
        $withheld = SecretFiles::withheldInodes($root);
        $shared = [];
        foreach (self::walk($root, '', $withheld) as $relative => $entry) {
            $type = $entry['mode'] & self::TYPE;
            if ($type === self::LINK) {
                $target = @readlink($root . '/' . $relative);
                if ($target === false) {
                    throw new \RuntimeException("Could not read trial link '{$relative}'.");
                }
                yield $relative => [$entry, $target];
            } elseif ($type === self::FILE && $entry['nlink'] > 1) {
                $shared[$relative] = $entry;
            } elseif ($type === self::DIRECTORY || !isset($withheld[self::identity($entry)])) {
                yield $relative => [$entry, null];
            }
        }
        foreach ($shared as $relative => $entry) {
            if (!isset($withheld[self::identity($entry)])) {
                yield (string) $relative => [$entry, null];
            }
        }

        return $withheld;
    }

    /**
     * The same device and inode identify all names of a regular file.
     *
     * @param Entry $entry
     */
    private static function identity(array $entry): string
    {
        return $entry['dev'] . ':' . $entry['ino'];
    }

    /**
     * Apply the rule before opening any file. A private directory contributes only metadata,
     * including all descendants. Never descend through a link or open a special file.
     *
     * @param array<string, true> $withheld
     *
     * @return \Generator<string, Entry>
     */
    private static function walk(string $root, string $prefix, array &$withheld, bool $private = false): \Generator
    {
        $directory = $root . '/' . $prefix;
        $children = @scandir($directory, \SCANDIR_SORT_NONE);
        if ($children === false) {
            throw new \RuntimeException("Could not read trial directory '{$prefix}'.");
        }
        foreach ($children as $name) {
            $relative = $prefix . $name;
            if ($name === '.' || $name === '..' || self::pruned($relative) || $relative === self::RUNNER) {
                continue;
            }
            $hidden = $private || SecretFiles::withheldFromCopy($relative);
            $entry = self::inspect($directory, $name);
            if ($entry === null) {
                continue;
            }
            $type = $entry['mode'] & self::TYPE;
            if ($hidden) {
                $withheld[self::identity($entry)] = true;
            } elseif ($type === self::DIRECTORY || $type === self::LINK || $type === self::FILE) {
                yield $relative => $entry;
            }
            if ($type === self::DIRECTORY) {
                yield from self::walk($root, $relative . '/', $withheld, $hidden);
            }
        }
    }

    /**
     * Only skip a vanished input after a second successful listing confirms its absence.
     *
     * @return Entry|null
     */
    private static function inspect(string $directory, string $name): ?array
    {
        $entry = @lstat($directory . $name);
        if ($entry !== false) {
            return $entry;
        }
        clearstatcache(true);
        $current = @scandir($directory, \SCANDIR_SORT_NONE);
        if ($current !== false && !\in_array($name, $current, true)) {
            return null;
        }

        throw new \RuntimeException("Could not inspect trial input '{$directory}{$name}'.");
    }

    /**
     * Check the opened descriptor against the selected file before transferring any bytes.
     * Exclusive creation also refuses an existing destination link.
     *
     * @param Entry $entry
     */
    private static function file(string $source, string $destination, array $entry): void
    {
        clearstatcache();
        if (is_link($source)) {
            throw new \RuntimeException("Trial input '{$source}' became a link.");
        }
        $input = @fopen($source, 'rb');
        if ($input === false) {
            throw new \RuntimeException("Could not open trial input '{$source}'.");
        }
        try {
            $now = fstat($input);
            if ($now === false || $now['dev'] !== $entry['dev'] || $now['ino'] !== $entry['ino']
                || $now['mode'] !== $entry['mode']) {
                throw new \RuntimeException("Trial input '{$source}' changed during the copy.");
            }
            $output = @fopen($destination, 'xb');
            if ($output === false) {
                throw new \RuntimeException("Could not create trial file '{$destination}'.");
            }
            try {
                // A writer may keep appending. Copy the exact extent observed at open.
                $size = $now['size'];
                if (@stream_copy_to_stream($input, $output, $size) !== $size || !@fflush($output)) {
                    throw new \RuntimeException("Incomplete trial copy of '{$source}'.");
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
        self::permissions($destination, $entry['mode']);
    }

    /** Restore only ordinary permission bits after populating a file or directory. */
    private static function permissions(string $path, int $mode): void
    {
        if (!@chmod($path, $mode & 0o777)) {
            throw new \RuntimeException("Could not set trial permissions at '{$path}'.");
        }
    }
}
