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
 * The PHP a child process of the house runs with — found, not assumed to be `PHP_BINARY`.
 *
 * ── THE DEFECT THIS CLOSES, MEASURED (greenhouse decisions/0505, evidence/1038) ─────────────────
 *
 * Under FrankenPHP — classic or worker — `PHP_BINARY` is the empty string: the process is the web
 * server, not a PHP executable. Under `php-fpm` or CGI SAPIs, `PHP_BINARY` points at a server SAPI
 * binary (such as `php-fpm`) rather than the CLI executable, and `PATH` is often cleared by default.
 * The house spawns PHP children in places that require the CLI executable (`-r` and script execution):
 * the route observer a promotion runs (decisions/0494), the boot probe, and the trial runner.
 *
 * `PHP_BINARY` still wins when the process runs under a CLI SAPI (`cli` or `cli-server`) and names
 * a CLI executable; otherwise the CLI `php` beside this build (`PHP_BINDIR`), and last the first CLI
 * `php` on `PATH` (falling back to standard system directories when `PATH` is unset). Empty means
 * none was found, and the callers already treat an unrunnable binary as «could not ask».
 */
final class PhpBinary
{
    /** SAPIs whose `PHP_BINARY` is the CLI PHP executable. */
    private const CLI_SAPIS = ['cli', 'cli-server'];

    /** Standard directories searched when the process inherits no `PATH` (e.g. `php-fpm` `clear_env`). */
    private const FALLBACK_PATH = '/usr/local/bin:/usr/bin:/bin';

    /**
     * The PHP executable a child process should run.
     *
     * @param string      $binary the running process's `PHP_BINARY` (injectable for tests)
     * @param string      $bindir the running build's `PHP_BINDIR` (injectable for tests)
     * @param string|null $path   the `PATH` to search last; null reads the environment
     * @param string|null $sapi   the running process's `PHP_SAPI` (injectable for tests)
     */
    public static function path(
        string $binary = \PHP_BINARY,
        string $bindir = \PHP_BINDIR,
        ?string $path = null,
        ?string $sapi = null,
    ): string {
        $effectiveSapi = $sapi ?? \PHP_SAPI;
        if (\in_array($effectiveSapi, self::CLI_SAPIS, true) && self::isCliExecutable($binary)) {
            return $binary;
        }

        $versioned = 'php' . \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;
        $candidates = [];
        if ($bindir !== '') {
            $base = rtrim($bindir, '/');
            $candidates[] = $base . '/' . $versioned;
            $candidates[] = $base . '/php';
        }

        if ($path === null) {
            $envPath = getenv('PATH');
            $path = ($envPath !== false && $envPath !== '') ? $envPath : self::FALLBACK_PATH;
        }

        foreach (explode(\PATH_SEPARATOR, $path) as $dir) {
            if ($dir !== '') {
                $base = rtrim($dir, '/');
                $candidates[] = $base . '/' . $versioned;
                $candidates[] = $base . '/php';
            }
        }

        foreach ($candidates as $candidate) {
            if (self::isCliExecutable($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Whether a path names an executable regular file that is not a server or CGI SAPI binary.
     */
    private static function isCliExecutable(string $candidate): bool
    {
        if ($candidate === '' || !is_file($candidate) || !is_executable($candidate)) {
            return false;
        }

        if (self::isNonCliName(basename($candidate))) {
            return false;
        }

        $resolved = realpath($candidate);

        return $resolved === false || !self::isNonCliName(basename($resolved));
    }

    /**
     * Reject known non-CLI SAPI executable names even if symlinked or passed explicitly.
     */
    private static function isNonCliName(string $name): bool
    {
        return preg_match('/\A(?:php-?(?:fpm|cgi|dbg)|frankenphp|apache2|httpd|lsphp)(?:[0-9._-].*)?\z/is', $name) === 1;
    }
}
