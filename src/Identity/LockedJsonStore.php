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

namespace Milpa\AppRuntime\Identity;

/**
 * Shared locked JSON object store for identity ledgers ({@see FileEnrollmentStore},
 * {@see IdentityInvitations}).
 *
 * @internal
 */
final class LockedJsonStore
{
    /**
     * Reads a JSON object file, returning `[]` when absent/empty and `null` when unreadable or malformed.
     *
     * @return array<string, mixed>|null
     */
    public static function read(string $path): ?array
    {
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);

        return \is_string($raw) ? self::decode($raw) : null;
    }

    /**
     * Performs a read-modify-write cycle under an exclusive file lock, refusing to overwrite unreadable content.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     *
     * @throws \RuntimeException
     */
    public static function mutate(string $path, callable $fn, string $label, ?string $unreadableLabel = null): void
    {
        $dir = \dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0o775, true);
        }
        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            throw new \RuntimeException("{$label} could not be opened for writing: {$path}");
        }

        try {
            flock($fh, \LOCK_EX);
            $raw = stream_get_contents($fh);
            $map = \is_string($raw) ? self::decode($raw) : null;
            if ($map === null) {
                $subject = $unreadableLabel ?? $label;

                throw new \RuntimeException("{$subject} holds content the store cannot read, and it refuses to write over it: {$path}");
            }
            $out = json_encode($fn($map), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);
            if ($out === false) {
                throw new \RuntimeException("{$label} could not be encoded (" . json_last_error_msg() . "): {$path}");
            }
            ftruncate($fh, 0);
            rewind($fh);
            if (fwrite($fh, $out) !== \strlen($out)) {
                throw new \RuntimeException("{$label} could not be written in full: {$path}");
            }
            fflush($fh);
        } finally {
            flock($fh, \LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decode(string $raw): ?array
    {
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return \is_array($decoded) ? $decoded : null;
    }
}
