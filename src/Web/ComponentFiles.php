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

namespace Milpa\AppRuntime\Web;

use Milpa\Live\Assets\ComponentAssetOrchestrator;
use Milpa\Live\ValueObjects\ComponentContract;

/**
 * The stylesheets and scripts the house's components declare, answered as files (greenhouse decisions/0675).
 *
 * `PageAssets` names each one `<component>.<mark of its content>.<css|js>`, so the name says which contract to ask and
 * nothing has to remember which page linked it. The wires of a house do not share a registry — a preview and the review
 * itself have their own — so each hands in its contracts, and the first whose file has that exact name answers.
 */
final readonly class ComponentFiles
{
    /** The segment under the live route where these files are served. */
    public const SEGMENT = '/components';

    /** @var list<\Closure(string): iterable<ComponentContract>> */
    private array $wires;

    /** @param \Closure(string): iterable<ComponentContract> ...$wires the contracts of a wire, likeliest first for the word a file name starts with */
    public function __construct(private ComponentAssetOrchestrator $assets, \Closure ...$wires)
    {
        $this->wires = array_values($wires);
    }

    /**
     * The file under that name, or null when no component of the house declares it.
     *
     * @return array{type: string, body: string}|null
     */
    public function file(string $name): ?array
    {
        if (preg_match('/^([a-z0-9-]+)\.[0-9a-f]{12}\.(?:css|js)$/D', $name, $named) !== 1) {
            return null;
        }
        foreach ($this->wires as $contracts) {
            foreach ($contracts($named[1]) as $contract) {
                $file = self::couldBe($contract->name, $named[1]) ? ($this->assets->collect([$contract])->files()[$name] ?? null) : null;
                if ($file !== null) {
                    return $file;
                }
            }
        }

        return null;
    }

    /**
     * Whether a component of that name could own a file whose name starts with `$word`. `PageAssets` turns `My_Card` into
     * `my-card`, so only letters and digits are compared: this skips the others, and the whole file name decides.
     */
    public static function couldBe(string $component, string $word): bool
    {
        $letters = static fn (string $text): string => (string) preg_replace('/[^a-z0-9]+/', '', strtolower($text));

        return $letters($component) === $letters($word);
    }
}
