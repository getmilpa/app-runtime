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

/**
 * A declared unit of intent for `recipe:apply`: a flat, domain-blind value object naming an
 * optional foundation, the capabilities it requires, and the work it wants done. It carries no
 * behaviour of its own — `RecipeExpander` reads it, and reads nothing else.
 */
final readonly class Recipe
{
    /** What it leaves works as it is. */
    public const string KIND_STARTER = 'starter';

    /** What it leaves has parts that a person still has to write. */
    public const string KIND_SCAFFOLD = 'scaffold';

    /**
     * @param array{domain: string, objective: string, boundaries?: list<string>}|null $foundation
     * @param list<string>                                                             $capabilities package names, e.g. `milpa/data`
     * @param list<array{op: string, args?: array<string, mixed>}>                     $work
     * @param self::KIND_*                                                             $kind
     */
    public function __construct(
        public string $name,
        public ?array $foundation,
        public array $capabilities,
        public array $work,
        public ?string $sourceHash = null,
        public string $kind = self::KIND_SCAFFOLD,
    ) {
    }

    /** What whoever applies it gets, in one sentence. */
    public function delivery(): string
    {
        return $this->kind === self::KIND_STARTER
            ? 'Working starter — ready to use immediately after recipe:apply.'
            : 'Skeleton scaffold — creates structure and unfilled operation stubs (run implement before calling them).';
    }

    /**
     * Maps a NESTED declaration — the shape a recipe file is authored in — onto this FLAT VO:
     * `foundation` from the top-level key, `capabilities` from `requires.capabilities`, `work`
     * from the top-level `work` list. Any path the declaration omits defaults to null/empty —
     * a recipe is never required to declare a foundation, capabilities, or work.
     *
     * @param array<string, mixed> $decl
     */
    public static function fromArray(string $name, array $decl, ?string $sourceHash = null): self
    {
        /** @var array{domain: string, objective: string, boundaries?: list<string>}|null $foundation */
        $foundation = $decl['foundation'] ?? null;
        /** @var list<string> $capabilities */
        $capabilities = $decl['requires']['capabilities'] ?? [];
        /** @var list<array{op: string, args?: array<string, mixed>}> $work */
        $work = $decl['work'] ?? [];

        return new self($name, $foundation, $capabilities, $work, $sourceHash, self::kind($work, $decl['kind'] ?? null));
    }

    /**
     * What this work leaves. An operation that is made and not written answers `not implemented`, so a recipe with one
     * is a scaffold whatever its file declares. Past that the file is believed, and one that says nothing is a starter
     * only for the kinds of `make` that work as written.
     *
     * @param list<array{op: string, args?: array<string, mixed>}> $work
     *
     * @return self::KIND_*
     */
    private static function kind(array $work, mixed $declared): string
    {
        $made = $unwritten = [];
        foreach (array_map(RecipeExpander::work(...), $work) as $step) {
            $of = static fn (mixed $class): string => json_encode([$step->arguments['plugin'] ?? null, $class], \JSON_THROW_ON_ERROR);
            if ($step->operation === 'make') {
                $made[] = $what = $step->arguments['what'] ?? null;
                if ($what === 'operation') {
                    $unwritten[$of($step->arguments['name'] ?? null)] = true;
                }
            } elseif ($step->operation === 'implement') {
                $class = $step->arguments['class'] ?? null;
                unset($unwritten[$of(\is_string($class) ? substr($class, (int) strrpos('\\' . $class, '\\')) : $class)]);
            }
        }

        return match (true) {
            $unwritten !== [] => self::KIND_SCAFFOLD,
            $declared === self::KIND_STARTER, $declared === self::KIND_SCAFFOLD => $declared,
            $declared === null && array_intersect(['crud', 'form', 'schema-crud'], $made) !== []
                && array_intersect(['operation', 'job', 'service', 'tool'], $made) === [] => self::KIND_STARTER,
            default => self::KIND_SCAFFOLD,
        };
    }
}
