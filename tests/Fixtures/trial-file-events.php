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
 * Remove a real file just after enumeration in the isolated copy test.
 *
 * @param 0|1|2 $order
 *
 * @return list<string>|false
 */
function scandir(string $directory, int $order = \SCANDIR_SORT_ASCENDING): array|false
{
    $names = \scandir($directory, $order);
    if ($names !== false && \in_array('gone', $names, true) && basename($directory) === 'storage') {
        unlink($directory . '/gone');
    }

    return $names;
}

/**
 * Grow the selected input between its first inspection and the descriptor check.
 *
 * @return resource|false
 */
function fopen(string $path, string $mode)
{
    if ($mode === 'rb' && str_ends_with($path, '/storage/growing.log')) {
        file_put_contents($path, '-first', \FILE_APPEND);
    }

    return \fopen($path, $mode);
}

/**
 * A second process appends after the descriptor check. It finishes before the first byte
 * is copied so the test always sees the same interleaving, even on a busy worker.
 *
 * @param resource $input
 * @param resource $output
 */
function stream_copy_to_stream($input, $output, ?int $length = null): int|false
{
    $path = stream_get_meta_data($input)['uri'] ?? '';
    if (str_ends_with($path, '/storage/growing.log')) {
        $code = 'file_put_contents($argv[1], "-later", FILE_APPEND);';
        $append = ChildProcess::run([\PHP_BINARY, '-r', $code, $path]);
        if ($append === null || $append['exit'] !== 0) {
            throw new \RuntimeException('The writer could not append.');
        }
    }

    if (str_ends_with($path, '/storage/truncated')) {
        file_put_contents($path, '');
    }

    return \stream_copy_to_stream($input, $output, $length);
}
