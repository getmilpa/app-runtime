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

use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\Live\Theme\SafeThemeMorph;

/**
 * Versioned house store for the active {@see SafeThemeMorph} specification (`config/theme.json`).
 *
 * When absent, the house runs on Milpa's canonical dark tierra/oro default tokens with zero extra
 * overhead. When present, live pages and isolated screen previews emit `data-theme="{mode}"` and
 * the WCAG-verified `@layer milpa.tokens` stylesheet generated from the stored parametric spec.
 *
 * Every change keeps ONE copy of the theme that was there, beside it, and {@see restorePrevious()} puts it back (greenhouse
 * decisions/0675). It lives in `config/` and not in `var/`: a theme set in a trial reaches the house with what the trial
 * promotes, and nothing of `var/` is promoted.
 */
final class ThemeStore
{
    /** Relative path of the versioned theme specification inside a house root. */
    public const PATH = 'config/theme.json';

    /** Relative path of the theme that was there before the last change: its bytes, or `{}` when the house had none. */
    public const PREVIOUS_PATH = 'config/theme.previous.json';

    /** What the copy holds when the house ran on Milpa's own look: a specification that specifies nothing. */
    private const NO_THEME = "{}\n";

    private readonly string $previousPath;

    public function __construct(
        private readonly string $path,
        private readonly string $lockPath,
    ) {
        $this->previousPath = \dirname($path) . '/' . basename(self::PREVIOUS_PATH);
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
     * Why the stored theme cannot be read as one, or null when it can, or when there is none.
     *
     * {@see current()} answers Milpa's look for a file it cannot read, so a page is served all the same. Whoever is about
     * to write over that file asks here first.
     */
    public function problem(): ?string
    {
        $stored = $this->bytes($this->path);

        return $stored === null ? null : self::unreadable($stored);
    }

    /**
     * Atomically writes a validated {@see SafeThemeMorph} to `config/theme.json` under `LOCK_EX`, keeping the one that
     * was there in {@see PREVIOUS_PATH}.
     */
    public function save(SafeThemeMorph $theme): void
    {
        $lock = $this->lock();
        try {
            $json = json_encode(
                $theme->toArray(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
            $this->put([...$this->copyOfWhatIsThere(), $this->path => $json . "\n"]);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Removes `config/theme.json`, restoring Milpa's default dark tierra/oro theme, and keeps the one that was there in
     * {@see PREVIOUS_PATH}. False when there was none to remove, and then nothing changes.
     */
    public function reset(): bool
    {
        $lock = $this->lock();
        try {
            if (!is_file($this->path)) {
                return false;
            }

            $this->put([...$this->copyOfWhatIsThere(), $this->path => null]);

            return true;
        } finally {
            fclose($lock);
        }
    }

    /**
     * Puts back the theme that was there before the last change, and keeps the current one as the copy: run twice, it is
     * where it started. Null when it did, or why it did not, and then nothing was touched.
     */
    public function restorePrevious(): ?string
    {
        $lock = $this->lock();
        try {
            $previous = $this->bytes($this->previousPath);
            if ($previous === null) {
                return 'there is no ' . self::PREVIOUS_PATH . ': no theme was set or reset here since this house keeps a copy';
            }
            $problem = self::unreadable($previous);
            if ($problem !== null) {
                return self::PREVIOUS_PATH . ' ' . $problem;
            }
            $this->put([
                $this->path => json_decode($previous, true) === [] ? null : $previous,
                $this->previousPath => $this->bytes($this->path) ?? self::NO_THEME,
            ]);

            return null;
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

    /**
     * The copy a change leaves of what it replaces, by its path.
     *
     * In a trial several changes are promoted as one, so the copy is of the theme THE TRIAL STARTED FROM: a step only the
     * trial saw is not a theme this house ever had.
     *
     * @return array<string, string>
     */
    private function copyOfWhatIsThere(): array
    {
        $stored = $this->bytes($this->path);
        $baseline = TrialWorkspace::baselineOf(\dirname($this->path, 2));
        $startedFrom = $baseline[self::PATH] ?? null;
        if ($baseline !== null && $startedFrom !== ($stored === null ? null : hash('sha256', $stored))) {
            return [];
        }

        return [$this->previousPath => $stored ?? self::NO_THEME];
    }

    /**
     * Puts each file in place, or removes it when there is nothing to put. Every one is written beside its place before the
     * first is moved, so a disk that refuses leaves all of them as they were.
     *
     * @param array<string, ?string> $files path → what it will hold, or null for no file
     */
    private function put(array $files): void
    {
        @mkdir(\dirname($this->path), 0o755, true);
        $beside = [];
        $done = true;
        foreach (array_filter($files, is_string(...)) as $path => $bytes) {
            $beside[$path] = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $done = $done && @file_put_contents($beside[$path], $bytes) === \strlen($bytes);
        }
        foreach ($files as $path => $bytes) {
            $done = $done && ($bytes === null ? !is_file($path) || @unlink($path) : @rename($beside[$path], $path));
        }
        if (!$done) {
            array_map(static fn (string $left): bool => @unlink($left), $beside);
            throw new \RuntimeException('Cannot write house theme configuration.');
        }
    }

    /** What a file holds, or null when it is not there. */
    private function bytes(string $path): ?string
    {
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /** Why these bytes are not a theme, or null when they are. */
    private static function unreadable(string $bytes): ?string
    {
        $decoded = json_decode($bytes, true);
        if (!\is_array($decoded)) {
            return 'does not hold a JSON object';
        }
        try {
            SafeThemeMorph::fromArray($decoded);

            return null;
        } catch (\InvalidArgumentException $refused) {
            return 'is no theme this house can use: ' . $refused->getMessage();
        }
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
