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

namespace Milpa\AppRuntime\Tests\Suite;

/**
 * EACH PARALLEL WORKER GETS ITS OWN TEMP DIRECTORY.
 *
 * Under ParaTest, sibling workers run concurrently inside the same host. Tests that check no temporary
 * scratch directory outlives a call (such as `milpa-declare-*` or `milpa-page-*`) race if every worker
 * shares the same `sys_get_temp_dir()`.
 *
 * PHP caches the temporary directory on the first call to `sys_get_temp_dir()`, so this runs in
 * `tests/bootstrap.php` before any test executes, reading `TMPDIR` directly from the environment and
 * removing the worker's directory on shutdown. When `TEST_TOKEN` is absent (sequential PHPUnit), it
 * leaves the environment untouched.
 */
final class TempDirOfTheWorker
{
    /**
     * Isolate `TMPDIR` for a parallel worker identified by `TEST_TOKEN`, returning the created path or null.
     */
    public static function isolate(): ?string
    {
        $token = getenv('TEST_TOKEN');
        if (!\is_string($token) || $token === '') {
            return null;
        }

        $safeToken = preg_replace('/[^A-Za-z0-9_-]/', '_', $token) ?? 'worker';
        $base = self::baseDir();
        $workerDir = $base . '/milpa-paratest-worker-' . $safeToken . '-' . getmypid();

        if (!is_dir($workerDir) && !@mkdir($workerDir, 0o700, true) && !is_dir($workerDir)) {
            throw new \RuntimeException(sprintf('Unable to create isolated worker temp directory "%s".', $workerDir));
        }

        putenv('TMPDIR=' . $workerDir);
        $_ENV['TMPDIR'] = $workerDir;
        $_SERVER['TMPDIR'] = $workerDir;

        register_shutdown_function(static function () use ($workerDir): void {
            self::removeTree($workerDir);
        });

        return $workerDir;
    }

    private static function baseDir(): string
    {
        $env = getenv('TMPDIR');
        if (\is_string($env) && $env !== '') {
            return rtrim($env, '/\\');
        }

        return '/tmp';
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = @scandir($dir);
        if (!\is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
            } else {
                self::removeTree($path);
            }
        }

        @rmdir($dir);
    }
}
