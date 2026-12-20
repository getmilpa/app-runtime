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

namespace Milpa\AppRuntime\Config;

use Milpa\AppRuntime\Support\HouseFile;

/**
 * One read policy for configuration, redaction and credential changes.
 *
 * The house owns the directory. Writers cooperate on its stable inode across file replacements.
 * Readers see the previous or the next complete object and never open a staging file.
 *
 * @internal
 */
final readonly class SecretDocument
{
    /** Temporary credentials must also stay out of boot candidates. */
    public const STAGE_PREFIX = '.env.secrets-';

    private HouseFile $file;

    /** Bind the fixed relative path to the application's root. */
    public function __construct(private string $root)
    {
        $this->file = new HouseFile($root, ltrim(SecretOverlay::RUTA, '/'));
    }

    /**
     * Apply a validated object with the same recursive semantics as the public configuration.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function applyTo(#[\SensitiveParameter] array $config): array
    {
        [$bytes] = $this->read();

        return $bytes === null ? $config : array_replace_recursive($config, json_decode($bytes, true));
    }

    /**
     * Only an absent regular path may start an empty overlay.
     *
     * @return array{?string, \stdClass} Original bytes and the editable JSON object
     */
    private function read(): array
    {
        try {
            $bytes = $this->file->read();
        } catch (\RuntimeException) {
            throw new \UnexpectedValueException('Check .milpa/secrets.json and its parent for links and read permissions.');
        }
        $tree = json_decode($bytes ?? '{}');
        if (!$tree instanceof \stdClass) {
            throw new \UnexpectedValueException('Restore .milpa/secrets.json from a valid JSON object before retrying.');
        }

        return [$bytes, $tree];
    }

    /** Change a validated dotted path. A null value removes that declaration. */
    public function change(string $key, #[\SensitiveParameter] ?string $value): void
    {
        $dir = \dirname($this->root . SecretOverlay::RUTA);
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0o700) && !is_dir($dir))) {
            throw new \RuntimeException('Provide a real, writable .milpa directory.');
        }
        $lock = @fopen($dir, 'rb') ?: throw new \RuntimeException('Cannot open the .milpa directory.');
        try {
            if (!@flock($lock, \LOCK_EX)) {
                throw new \RuntimeException('Cannot lock the .milpa directory.');
            }
            [$bytes, $tree] = $this->read();
            // An integer outside the local range would be rounded when re-encoded.
            if ($bytes !== null && json_decode($bytes, true) !== json_decode($bytes, true, flags: \JSON_BIGINT_AS_STRING)) {
                throw new \UnexpectedValueException('Store oversized integers in .milpa/secrets.json as strings.');
            }
            self::edit($tree, $key, $value);
            $json = json_encode($tree, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
            $this->publish($dir, $json . "\n", HouseFile::digest($bytes));
        } finally {
            fclose($lock);
        }
    }

    /** Keep untouched objects distinct from lists, even when empty. */
    private static function edit(#[\SensitiveParameter] \stdClass $tree, string $path, #[\SensitiveParameter] ?string $value): void
    {
        $parts = explode('.', $path, 2);
        $key = $parts[0];
        if (isset($parts[1])) {
            $child = property_exists($tree, $key) ? $tree->{$key} : new \stdClass();
            if ($value === null && (!$child instanceof \stdClass || (array) $child === [])) {
                return;
            }
            if (!$child instanceof \stdClass) {
                throw new \UnexpectedValueException('A parent of the requested path already holds a value.');
            }
            self::edit($child, $parts[1], $value);
            $value = (array) $child === [] ? null : $child;
        }
        if ($value === null) {
            unset($tree->{$key});
        } else {
            $tree->{$key} = $value;
        }
    }

    /** Stage in the same directory. The .env prefix also withholds the file from trial copies. */
    private function publish(string $dir, #[\SensitiveParameter] string $bytes, ?string $expected): void
    {
        $tmp = $dir . '/' . self::STAGE_PREFIX . bin2hex(random_bytes(16));
        $mask = umask(0o077);
        try {
            $stream = @fopen($tmp, 'xb') ?: throw new \RuntimeException('Cannot stage the secrets file.');
        } finally {
            umask($mask);
        }
        try {
            if (!self::privateStage($stream, $tmp, 0)
                || @fwrite($stream, $bytes) !== \strlen($bytes) || !@fflush($stream) || !@fsync($stream)) {
                throw new \RuntimeException('Cannot persist the complete private secrets file.');
            }
            $this->file->expect($expected);
            if (!self::privateStage($stream, $tmp, \strlen($bytes)) || !@rename($tmp, $this->root . SecretOverlay::RUTA)) {
                throw new \RuntimeException('Cannot install the staged secrets file.');
            }
        } catch (\Throwable $failure) {
            @unlink($tmp);

            throw $failure;
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private static function privateStage($stream, string $tmp, int $size): bool
    {
        clearstatcache(true, $tmp);
        $stat = fstat($stream);
        $path = @lstat($tmp);

        return $stat && $path && ($stat['mode'] & 0o7777) === 0o600 && $stat['nlink'] === 1
            && $stat['size'] === $size && $stat['ino'] === $path['ino'] && $stat['dev'] === $path['dev'];
    }
}
