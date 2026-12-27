<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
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
 * Immutable versioned generation token for exclusive-writer deployments (greenhouse decisions/0675).
 *
 * Written atomically (`tempnam` + `rename`) ONLY by processes that own every mutation to the kernel's
 * inputs. When absent, unreadable, or malformed, {@see KernelDefinition} falls back automatically to
 * full portable content hashing (`xxh128`), never trusting file size or modification timestamps.
 */
final class KernelGeneration
{
    /** Relative path of the immutable generation marker under the app root. */
    public const FILE = 'storage/kernel.generation';

    /** Opt-in environment switch declaring that every kernel writer bumps this generation atomically. */
    public const ENV = 'MILPA_EXCLUSIVE_KERNEL_GENERATION';

    private const TOKEN_PATTERN = '/\Agen:[0-9a-f]{32}\z/';

    /** Whether exclusive-generation mode is opted in via the environment. */
    public static function isExclusiveEnabled(): bool
    {
        return getenv(self::ENV) === '1';
    }

    /**
     * Read the current valid generation token for `$root`, or null when absent/corrupt.
     *
     * Returning null forces {@see KernelDefinition} back into portable content-hash verification.
     */
    public static function read(string $root): ?string
    {
        $path = rtrim($root, '/') . '/' . self::FILE;
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, 128);
        if (!\is_string($raw)) {
            return null;
        }
        $token = trim($raw);

        return preg_match(self::TOKEN_PATTERN, $token) === 1 ? $token : null;
    }

    /**
     * Publish a new immutable generation token atomically via temporary file + rename.
     */
    public static function advance(string $root): string
    {
        $target = rtrim($root, '/') . '/' . self::FILE;
        $dir = \dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create kernel generation directory: ' . $dir);
        }
        $token = 'gen:' . bin2hex(random_bytes(16));
        $tmp = tempnam($dir, '.kernel-gen-');
        if ($tmp === false) {
            throw new \RuntimeException('Cannot create temporary kernel generation file.');
        }
        try {
            if (file_put_contents($tmp, $token . "\n", \LOCK_EX) !== \strlen($token) + 1) {
                throw new \RuntimeException('Cannot write kernel generation token.');
            }
            if (!@rename($tmp, $target)) {
                throw new \RuntimeException('Cannot atomically publish kernel generation token.');
            }
        } catch (\Throwable $error) {
            @unlink($tmp);
            throw $error;
        }

        return $token;
    }
}
