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

use Milpa\AppRuntime\Support\ChildProcess;

/**
 * Reconstruct the parent's extra PHP modules without passing its environment or reading its INI files.
 * The launcher supplies only generated extension directives on a fresh descriptor. Bubblewrap consumes it
 * before executing the guest. The read-only scan directory also works for PHP started by that guest.
 *
 * @internal
 */
final class ConfinedPhpExtensions
{
    /** @var array<string, string> The loaded modules of a running PHP process do not change between calls. */
    private static array $directives = [];

    /** The only data sent to the launcher. Never execute a caller-supplied alternative PHP on the host. */
    public static function directives(string $php): string
    {
        $scan = (string) getenv('PHP_INI_SCAN_DIR');
        if ($scan === '' || $scan === \PHP_CONFIG_FILE_SCAN_DIR || $php === '' || $php !== \PHP_BINARY) {
            return '';
        }

        return self::$directives[$php . "\0" . $scan] ??= self::difference($php);
    }

    /** Compare against the same CLI with its compiled defaults, as it starts after the environment is cleared. */
    private static function difference(string $php): string
    {
        $probe = ChildProcess::run(['/usr/bin/env', '-i', $php, '-r', 'echo json_encode(get_loaded_extensions());']);
        if ($probe === null || $probe['exit'] !== 0) {
            return '';
        }
        $defaults = json_decode($probe['stdout'], true);
        if (!\is_array($defaults)) {
            return '';
        }

        $lines = [];
        // The same extension may be called xdebug in the PHP list and Xdebug in the Zend list.
        foreach (array_udiff(get_loaded_extensions(), $defaults, get_loaded_extensions(true), 'strcasecmp') as $extension) {
            $name = strtolower($extension);
            $file = \PHP_EXTENSION_DIR . '/' . $name . '.so';
            if (preg_match('/^[a-z][a-z0-9_]*$/D', $name) && self::trustedModule($file)) {
                $lines[] = 'extension=' . $file;
            }
        }

        return implode("\n", $lines);
    }

    /** No INI redirection, symlink, replaceable ancestor or writable module in the trusted installation. */
    private static function trustedModule(string $file): bool
    {
        if (!preg_match('~^/[a-zA-Z0-9_./+-]+$~D', $file) || realpath($file) !== $file || !is_file($file)) {
            return false;
        }
        for ($path = $file; $path !== '/'; $path = \dirname($path)) {
            if (fileowner($path) !== 0 || (fileperms($path) & 0o022) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Mask the real custom directories even when there is no module to add. A leading empty segment
     * preserves PHP's compiled scan directory. No original segment is forwarded to the guest.
     *
     * @return list<string>
     */
    public static function mounts(string $php, string $home, string $root): array
    {
        $args = [];
        foreach (self::extraDirectories($php, $home, $root) as $path) {
            array_push($args, '--tmpfs', $path, '--remount-ro', $path);
        }
        if (self::directives($php) === '') {
            return $args;
        }
        $scratch = realpath($home);
        if ($scratch === false || str_contains($scratch, \PATH_SEPARATOR)) {
            throw new \RuntimeException('The PHP scan directory needs a single real scratch path.');
        }
        $directory = $scratch . '/.milpa-php-' . bin2hex(random_bytes(12));

        return [...$args, '--tmpfs', $directory, '--ro-bind-data', '3', $directory . '/extensions.ini',
            '--remount-ro', $directory, '--setenv', 'PHP_INI_SCAN_DIR', \PATH_SEPARATOR . $directory];
    }

    /**
     * Resolve aliases and mount nested masks deepest first, before their parents become read-only.
     *
     * @return list<string>
     */
    private static function extraDirectories(string $php, string $home, string $root): array
    {
        $paths = [];
        foreach (explode(\PATH_SEPARATOR, (string) getenv('PHP_INI_SCAN_DIR')) as $segment) {
            $path = $segment === '' ? false : realpath($segment);
            if ($path !== false && is_dir($path) && !self::protectedPath($path, $php, $home, $root)) {
                $paths[$path] = true;
            }
        }
        $directories = array_keys($paths);
        rsort($directories, \SORT_STRING);

        return $directories;
    }

    /** A scan path must never cover the house, the scratch, PHP itself or a system directory. */
    private static function protectedPath(string $path, string $php, string $home, string $root): bool
    {
        if (\in_array($path, [
            '/', '/etc', '/etc/php', '/etc/php/conf.d', '/usr', '/usr/local', '/usr/bin', '/usr/lib',
            '/bin', '/lib', '/lib64', '/dev', '/proc', '/sys', '/tmp', '/var', '/home', '/run',
        ], true)) {
            return true;
        }
        $defaults = explode(\PATH_SEPARATOR, \PHP_CONFIG_FILE_SCAN_DIR);
        foreach ([$root, $home, $php, \PHP_EXTENSION_DIR, \PHP_CONFIG_FILE_PATH, ...$defaults] as $required) {
            $real = realpath($required);
            if ($real !== false && str_starts_with($real . '/', $path . '/')) {
                return true;
            }
        }

        return false;
    }
}
