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
 * Remember only the last supported namespace shape in this process. A miss discards the
 * previous entry. A failed procfs mount leaves the namespace result usable and is retried.
 * This remembers flags only. Every trial still launches the confining command.
 *
 * @internal
 */
final class TrialProbeCache
{
    /** @var array{identity:string, checkedAt:int, namespaces:list<string>, proc?:true}|null */
    private ?array $success = null;

    /** Check availability on the current search path without starting a shell or a probe. */
    public static function installed(string $binary): bool
    {
        clearstatcache(true);

        return self::resolve($binary) !== null;
    }

    /**
     * Reuse the last successful shape only for its exact, current process and executable identities.
     * Never publish a success under an identity that changed while the command ran.
     *
     * @param \Closure(): (list<string>|null) $probe
     *
     * @return list<string>|null
     */
    public function namespaces(string $bwrap, string $php, \Closure $probe): ?array
    {
        // Use the same age test before and after a probe, even across a clock tick.
        $checkedAt = time();
        $key = self::identity($bwrap, $php, $checkedAt);
        if ($key !== null && $this->success !== null && $this->success['identity'] === $key) {
            return $this->success['namespaces'];
        }
        $this->success = null;
        if ($key === null && (!self::installed($bwrap) || !self::installed($php))) {
            return null;
        }
        $shape = $probe();
        if ($shape !== null && $key !== null) {
            if (self::identity($bwrap, $php, $checkedAt) !== $key) {
                return null;
            }
            $this->success = ['identity' => $key, 'checkedAt' => $checkedAt, 'namespaces' => $shape];
        }

        return $shape;
    }

    /**
     * Called immediately after namespaces(), so the mount uses the same supported flags.
     *
     * @param \Closure(): bool $probe
     */
    public function procMountable(string $bwrap, string $php, \Closure $probe): bool
    {
        $known = $this->success;
        if ($known !== null && self::identity($bwrap, $php, $known['checkedAt']) !== $known['identity']) {
            $this->success = null;

            return false;
        }
        if (isset($known['proc'])) {
            return true;
        }
        if (!$probe()) {
            return false;
        }
        if ($known !== null) {
            if (self::identity($bwrap, $php, $known['checkedAt']) !== $known['identity']) {
                $this->success = null;

                return false;
            }
            $this->success = $known + ['proc' => true];
        }

        return true;
    }

    /** Re-resolve both names, including any symlinked PATH component, before each lookup. */
    private static function identity(string $bwrap, string $php, int $checkedAt): ?string
    {
        clearstatcache(true);
        $pid = getmypid();
        if ($pid === false || !\function_exists('posix_geteuid') || !\function_exists('posix_getegid')) {
            return null;
        }
        $tool = self::signature($bwrap, $checkedAt);
        $engine = self::signature($php, $checkedAt);
        if ($tool === null || $engine === null) {
            return null;
        }

        return hash('sha256', serialize([
            $pid, posix_geteuid(), posix_getegid(), getenv('PATH'), $tool, $engine,
            @readlink('/proc/self/ns/user'), @readlink('/proc/self/ns/mnt'),
        ]));
    }

    /**
     * Hash recent executables to distinguish same-size rewrites within one timestamp tick.
     * Once both timestamps are older than two seconds, a new write advances ctime. Linux
     * also holds the running image against writes throughout its lifetime.
     */
    private static function signature(string $binary, int $checkedAt): ?string
    {
        $path = self::resolve($binary);
        $stat = $path === null ? false : @stat($path);
        if ($stat === false) {
            return null;
        }
        $image = \PHP_OS_FAMILY === 'Linux' ? @stat('/proc/self/exe') : false;
        $running = $image !== false && $stat['dev'] === $image['dev'] && $stat['ino'] === $image['ino'];
        $settled = $checkedAt - max($stat['mtime'], $stat['ctime']) > 2;
        $digest = $running || $settled ? null : @hash_file('sha256', $path);
        if ($digest === false) {
            return null;
        }

        return serialize([
            $binary, $path, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'],
            $stat['mode'], $stat['uid'], $stat['gid'], $digest,
        ]);
    }

    /** Resolve an explicit path or the first executable regular file on PATH. */
    private static function resolve(string $binary): ?string
    {
        if ($binary === '' || str_contains($binary, "\0")) {
            return null;
        }
        if (str_contains($binary, '/')) {
            return self::executable($binary);
        }
        // An unset PATH uses the system search path. An explicit empty component means the current directory.
        $path = getenv('PATH');
        foreach (explode(\PATH_SEPARATOR, $path === false ? '/bin:/usr/bin' : $path) as $directory) {
            $resolved = self::executable(($directory === '' ? '.' : $directory) . '/' . $binary);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    /** Reject absent, non-regular or non-executable candidates. */
    private static function executable(string $path): ?string
    {
        $resolved = realpath($path);

        return $resolved !== false && is_file($resolved) && is_executable($resolved) ? $resolved : null;
    }
}
