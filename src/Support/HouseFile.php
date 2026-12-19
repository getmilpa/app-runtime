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

namespace Milpa\AppRuntime\Support;

use Milpa\AppRuntime\Agent\CandidateTreeInspector;

/**
 * A single regular file below the house. Only a genuinely missing file
 * counts as absence. Never follow a link, including a dangling final link.
 *
 * @internal
 */
final readonly class HouseFile
{
    public function __construct(private string $root, private string $relative)
    {
    }

    /** Return the current bytes or null for an absent file, failing on an unsafe or unreadable path. */
    public function read(): ?string
    {
        $path = $this->path();
        if (!file_exists($path)) {
            return null;
        }
        $handle = $this->open($path);
        if ($handle === false) {
            throw new \RuntimeException("Cannot read regular file '{$this->relative}'.");
        }
        try {
            $bytes = stream_get_contents($handle);
            $now = self::identity($handle, $this->path());
            if ($bytes === false || strlen($bytes) !== $now['size'] || $now['nlink'] !== 1) {
                throw new \RuntimeException("Unsafe or changing file '{$this->relative}'.");
            }
            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    /** Check an observed file without treating a missing target as an empty file. */
    public function expect(?string $sha): ?string
    {
        $bytes = $this->read();
        if (self::digest($bytes) !== $sha) {
            throw new \RuntimeException("The target moved at '{$this->relative}'.");
        }
        return $bytes;
    }

    /** Hash only actual bytes. */
    public static function digest(?string $bytes): ?string
    {
        return $bytes === null ? null : hash('sha256', $bytes);
    }

    /**
     * Store a host record atomically and verify the bytes that will be read back.
     *
     * @param array<array-key, mixed> $record
     */
    public function record(array $record): void
    {
        $this->replace(self::digest($this->read()), json_encode($record, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * Record ownership only once the filesystem has accepted a write, even
     * if the immediate verification that follows finds a conflict.
     *
     * @param null|\Closure(): void $landed
     */
    public function replace(?string $expected, ?string $bytes, ?\Closure $landed = null): void
    {
        $path = $this->path();
        if ($bytes === null) {
            $this->expect($expected);
            if ($expected !== null) {
                self::remove($path, $landed);
            }
        } else {
            $this->install($path, $expected, $bytes, $landed);
        }
        $this->expect(self::digest($bytes));
    }

    /** @return resource|false */
    private function open(string $path)
    {
        return is_file($path) ? @fopen($path, "rb") : false;
    }

    private function path(): string
    {
        clearstatcache(true);
        $path = CandidateTreeInspector::regularPath($this->root, $this->relative);
        $parent = dirname($path);
        while (!file_exists($parent)) {
            $parent = dirname($parent);
        }
        if (!is_dir($parent) || !is_executable($parent)) {
            throw new \RuntimeException("Unsafe parent directory for '{$this->relative}'.");
        }
        return $path;
    }

    /**
     * @param resource $stream
     *
     * @return array{size: int, nlink: int}
     */
    private static function identity($stream, string $path): array
    {
        clearstatcache(true);
        $info = fstat($stream);
        $now = @lstat($path);
        if ($info === false || $now === false || $info['ino'] !== $now['ino'] || $info['dev'] !== $now['dev']) {
            throw new \RuntimeException('A file changed during the operation.');
        }
        return $now;
    }

    /** @return array{string,resource} */
    private function stage(string $path): array
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot prepare '{$this->relative}'.");
        }
        $tmp = $this->path() . '.trial-' . bin2hex(random_bytes(10));
        $stream = @fopen($tmp, 'xb');
        if ($stream === false) {
            throw new \RuntimeException("Cannot stage '{$this->relative}'.");
        }
        return [$tmp, $stream];
    }

    /** @param null|\Closure(): void $landed */
    private function install(string $path, ?string $expected, string $bytes, ?\Closure $landed): void
    {
        [$tmp, $stream] = $this->stage($path);
        $renamed = false;
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || !fflush($stream)) {
                throw new \RuntimeException("Incomplete write to '{$this->relative}'.");
            }
            $this->expect($expected);
            self::identity($stream, $tmp);
            if (!($expected === null ? @link($tmp, $path) : @rename($tmp, $path))) {
                throw new \RuntimeException("Cannot install '{$this->relative}'.");
            }
            $renamed = $expected !== null;
            $landed?->__invoke();
        } finally {
            try {
                if (!$renamed) {
                    self::identity($stream, $tmp);
                    self::remove($tmp);
                }
            } finally {
                fclose($stream);
            }
        }
    }

    /** @param null|\Closure(): void $landed */
    private static function remove(string $path, ?\Closure $landed = null): void
    {
        // Turn the filesystem warning into a refusal, including on a real permission failure.
        set_error_handler(static fn (): never => throw new \RuntimeException('File removal failed.'));
        try {
            if (!unlink($path)) {
                throw new \RuntimeException('File removal failed.');
            }
            $landed?->__invoke();
        } finally {
            restore_error_handler();
        }
        clearstatcache(true);
        if (file_exists($path) || is_link($path)) {
            throw new \RuntimeException('Removed file still present.');
        }
    }
}
