<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Recipe;

use Milpa\AppRuntime\Agent\CandidateTreeInspector;
use Milpa\AppRuntime\Support\HouseFile;

/**
 * What `recipe:try` leaves under `var/trials/`: one directory with one file, and no copy of the house.
 *
 * A trial is known by its `copy/`, which a preview does not have, so nothing listed a preview and nothing erased it.
 * It is known by its name, whose grammar this class alone writes and reads, and by a `preview.json` that is a regular
 * file of its own, reached without crossing a link.
 *
 * @internal
 */
final readonly class RecipePreview
{
    private const string FILE = 'preview.json';

    private function __construct(private string $root, public string $workspace, private string $bytes)
    {
    }

    /** A name for the next preview of a recipe. */
    public static function workspace(string $recipe): string
    {
        return 'recipe-' . $recipe . '-' . bin2hex(random_bytes(4));
    }

    /** The preview by this name, or null when it names anything else. */
    public static function open(string $root, string $id): ?self
    {
        if (preg_match('/\Arecipe-[A-Za-z0-9][A-Za-z0-9._-]*-[a-f0-9]{8}\z/', $id) !== 1 || str_contains($id, '..')) {
            return null;
        }
        try {
            $bytes = self::file($root, $id)->read();
        } catch (\RuntimeException) {
            return null;
        }

        return $bytes === null ? null : new self($root, $id, $bytes);
    }

    /**
     * Every preview this house still holds, by name.
     *
     * @return list<self>
     */
    public static function all(string $root): array
    {
        $trials = $root . '/var/trials';
        $names = is_dir($trials) ? scandir($trials) ?: [] : [];

        return array_values(array_filter(array_map(static fn (string $id): ?self => self::open($root, $id), $names)));
    }

    /**
     * What it previews, as its file says it.
     *
     * @return array{workspace: string, recipe: ?string, planDigest: ?string, previewFile: string, error?: string}
     */
    public function summary(): array
    {
        $said = json_decode($this->bytes, true);
        $recipe = \is_array($said) && \is_string($said['recipe'] ?? null) ? $said['recipe'] : null;
        $digest = \is_array($said) && \is_string($said['planDigest'] ?? null) && preg_match('/\Asha256:[a-f0-9]{64}\z/', $said['planDigest']) === 1
            ? $said['planDigest'] : null;

        return ['workspace' => $this->workspace, 'recipe' => $recipe, 'planDigest' => $digest, 'previewFile' => "var/trials/{$this->workspace}/" . self::FILE]
            + ($recipe === null || $digest === null ? ['error' => self::FILE . ' does not hold what recipe:try writes'] : []);
    }

    /**
     * Erase the file that was read and the directory it was alone in.
     *
     * @throws RecipeRefusal when the directory holds anything else, which is not a preview's to erase
     */
    public function discard(): void
    {
        $directory = 'var/trials/' . $this->workspace;
        try {
            $path = CandidateTreeInspector::regularPath($this->root, $directory);
            $others = array_diff(scandir($path) ?: [], ['.', '..', self::FILE]);
            if ($others !== []) {
                throw new RecipeRefusal("{$directory} holds something recipe:try did not write (" . implode(', ', $others) . '), so nothing in it was erased');
            }
            self::file($this->root, $this->workspace)->replace(HouseFile::digest($this->bytes), null);
        } catch (RecipeRefusal $kept) {
            throw $kept;
        } catch (\RuntimeException) {
            throw new RecipeRefusal("{$directory} changed while it was being erased, or this process may not write there: look at it before trying again");
        }
        if (!@rmdir($path)) {
            throw new RecipeRefusal("the preview was erased, and its directory {$directory} could not be");
        }
    }

    private static function file(string $root, string $id): HouseFile
    {
        return new HouseFile($root, "var/trials/{$id}/" . self::FILE);
    }
}
