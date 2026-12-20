<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Fixtures;

/** Filesystem probes loaded only inside the isolated publication test. Never record the bytes. */
final class SecretFileFaults
{
    public static string $fail = '';
    public static string $target = '';

    /** @var list<string> */
    public static array $steps = [];
}

namespace Milpa\AppRuntime\Config;

use Milpa\AppRuntime\Tests\Fixtures\SecretFileFaults;

/** @return resource|false */
function fopen(string $file, string $mode)
{
    $step = $mode === 'rb' ? 'directory' : 'stage';
    SecretFileFaults::$steps[] = $step;
    if (SecretFileFaults::$fail === $step) {
        return false;
    }
    if ($step === 'stage' && ($mode !== 'xb' || \dirname($file) !== \dirname(SecretFileFaults::$target) || !SecretFiles::isSecret($file))) {
        throw new \LogicException('Expected an exclusive, withheld stage in the destination directory.');
    }
    $resource = \fopen($file, $mode);
    if ($step === 'stage' && SecretFileFaults::$fail === 'permissions') {
        chmod($file, 0o644);
    }

    return $resource;
}

/** @param resource $stream */
function flock($stream, int $operation): bool
{
    SecretFileFaults::$steps[] = 'lock';

    return $operation === \LOCK_EX && SecretFileFaults::$fail !== 'lock' && \flock($stream, $operation);
}

/** @param resource $stream */
function fwrite($stream, string $bytes): int|false
{
    SecretFileFaults::$steps[] = 'write';
    if (((fstat($stream)['mode'] ?? 0) & 0o777) !== 0o600) {
        throw new \LogicException('The file was readable before the first byte.');
    }

    return \fwrite($stream, SecretFileFaults::$fail === 'write' ? substr($bytes, 0, 1) : $bytes);
}

/** @param resource $stream */
function fflush($stream): bool
{
    SecretFileFaults::$steps[] = 'flush';

    return SecretFileFaults::$fail !== 'flush' && \fflush($stream);
}

/** @param resource $stream */
function fsync($stream): bool
{
    SecretFileFaults::$steps[] = 'sync';
    if (SecretFileFaults::$fail === 'changed') {
        file_put_contents(SecretFileFaults::$target, '{"newer":"independent edit"}');
    }

    return SecretFileFaults::$fail !== 'sync' && \fsync($stream);
}

function rename(string $from, string $to): bool
{
    SecretFileFaults::$steps[] = 'rename';

    return $to === SecretFileFaults::$target && SecretFileFaults::$fail !== 'rename' && \rename($from, $to);
}
