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

namespace Milpa\AppRuntime\Web;

use Milpa\Live\Theme\SafeThemeMorph;

/**
 * Versioned house store for the active {@see SafeThemeMorph} specification (`config/theme.json`).
 *
 * When absent, the house runs on Milpa's canonical dark tierra/oro default tokens with zero extra
 * overhead. When present, live pages and isolated screen previews emit `data-theme="{mode}"` and
 * the WCAG-verified `@layer milpa.tokens` stylesheet generated from the stored parametric spec.
 */
final class ThemeStore
{
    /** Relative path of the versioned theme specification inside a house root. */
    public const PATH = 'config/theme.json';

    public function __construct(
        private readonly string $path,
        private readonly string $lockPath,
    ) {
    }

    /**
     * Opens the theme store rooted at `$root`.
     */
    public static function forRoot(string $root): self
    {
        $root = rtrim($root, '/');

        return new self($root . '/' . self::PATH, $root . '/var/theme.lock');
    }

    /**
     * Reports whether this house currently stores an explicit theme morph specification.
     */
    public function isCustomized(): bool
    {
        return is_file($this->path);
    }

    /**
     * Loads and validates the stored theme morph, or returns {@see SafeThemeMorph::defaults()}
     * when no custom theme file is present.
     */
    public function current(): SafeThemeMorph
    {
        if (!is_file($this->path)) {
            return SafeThemeMorph::defaults();
        }

        $raw = file_get_contents($this->path);
        if (!\is_string($raw) || trim($raw) === '') {
            return SafeThemeMorph::defaults();
        }

        $decoded = json_decode($raw, true);
        if (!\is_array($decoded)) {
            return SafeThemeMorph::defaults();
        }

        return SafeThemeMorph::fromArray($decoded);
    }

    /**
     * Atomically writes a validated {@see SafeThemeMorph} to `config/theme.json` under `LOCK_EX`.
     */
    public function save(SafeThemeMorph $theme): void
    {
        $lock = $this->lock();
        try {
            @mkdir(\dirname($this->path), 0o755, true);
            $json = json_encode(
                $theme->toArray(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
            $tmp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $this->path)) {
                @unlink($tmp);
                throw new \RuntimeException('Cannot write house theme configuration.');
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Removes `config/theme.json`, restoring Milpa's default dark tierra/oro theme.
     */
    public function reset(): bool
    {
        $lock = $this->lock();
        try {
            if (!is_file($this->path)) {
                return false;
            }

            return unlink($this->path);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Compact summary suitable for diagnostics and theme inspection responses.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $theme = $this->current();

        return [
            'customized' => $this->isCustomized(),
            'mode' => $theme->mode,
            'density' => $theme->density,
            'contrast' => $theme->contrast,
            'accentHue' => $theme->accentHue,
            'navStyle' => $theme->navStyle,
        ];
    }

    /** @return resource */
    private function lock()
    {
        if (!is_dir(\dirname($this->lockPath))) {
            mkdir(\dirname($this->lockPath), 0o755, true);
        }
        $lock = fopen($this->lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock the house theme store.');
        }

        return $lock;
    }
}
