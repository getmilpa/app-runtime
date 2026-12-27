<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Recipe;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\GovernedExecutor;
use Milpa\AppRuntime\Recipe\Recipe;
use Milpa\AppRuntime\Recipe\RecipeDriver;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A recipe says whether what it leaves works or still has to be written, and an author cannot declare the first over
 * an operation nobody filled in.
 *
 * @subject-in milpa/app-runtime
 */
final class ARecipeSaysWhatItDeliversTest extends TestCase
{
    /** @return iterable<string, array{string, list<array<string, mixed>>, 2?: mixed}> the kind, the work and what the file declares */
    public static function recipes(): iterable
    {
        $make = static fn (string $what, string $name = 'Items'): array => ['op' => 'make', 'args' => ['what' => $what, 'plugin' => 'Shop', 'name' => $name]];
        $fill = static fn (string $class, string $plugin = 'Shop'): array => ['op' => 'implement', 'args' => ['plugin' => $plugin, 'class' => $class, 'code' => '<?php']];

        yield 'no work' => ['scaffold', []];
        yield 'a CRUD' => ['starter', [$make('crud'), ['op' => 'plugins.register', 'args' => ['name' => 'Shop']]]];
        yield 'a form' => ['starter', [$make('form')]];
        yield 'an SQL CRUD' => ['starter', [$make('schema-crud')]];
        yield 'the shorthand of a CRUD' => ['starter', [['op' => 'make:crud', 'args' => ['plugin' => 'Shop', 'name' => 'Items']]]];
        yield 'a plugin and nothing in it' => ['scaffold', [$make('plugin')]];
        foreach (['operation', 'job', 'service', 'tool'] as $stub) {
            yield "a CRUD with a {$stub} to write" => ['scaffold', [$make('crud'), $make($stub)]];
        }

        yield 'declared a scaffold' => ['scaffold', [$make('crud')], 'scaffold'];
        yield 'declared a starter' => ['starter', [$make('entity')], 'starter'];
        yield 'declared something else' => ['scaffold', [$make('crud')], 'working'];

        yield 'an operation left empty' => ['scaffold', [$make('crud'), $make('operation', 'Total')], 'starter'];
        yield 'its shorthand' => ['scaffold', [['op' => 'make:operation', 'args' => ['plugin' => 'Shop', 'name' => 'Total']]], 'starter'];
        yield 'an operation that is written' => ['starter', [$make('operation', 'Total'), $fill('Total')], 'starter'];
        yield 'written by its whole name' => ['starter', [$make('operation', 'Total'), $fill('Operations\\Total')], 'starter'];
        yield 'written, and nothing declared' => ['scaffold', [$make('operation', 'Total'), $fill('Total')]];
        yield 'written before it is made' => ['scaffold', [$fill('Total'), $make('operation', 'Total')], 'starter'];
        yield 'one of two is written' => ['scaffold', [$make('operation', 'Total'), $make('operation', 'Tax'), $fill('Total')], 'starter'];
        yield 'arguments that are not names' => ['scaffold', [['op' => 'make', 'args' => ['what' => 'operation', 'name' => ['Total']]], ['op' => 'implement', 'args' => ['class' => ['Tax']]]], 'starter'];
        yield 'another class is written' => ['scaffold', [$make('operation', 'Total'), $fill('Totals')], 'starter'];
        yield 'that of another plugin is written' => ['scaffold', [$make('operation', 'Total'), $fill('Total', 'Desk')], 'starter'];
    }

    /** @param list<array<string, mixed>> $work */
    #[DataProvider('recipes')]
    public function testTheKindIsWhatTheWorkLeaves(string $kind, array $work, mixed $declared = null): void
    {
        $recipe = Recipe::fromArray('demo', ['work' => $work] + ($declared === null ? [] : ['kind' => $declared]), 'bytes');

        self::assertSame($kind, $recipe->kind);
        self::assertSame('bytes', $recipe->sourceHash);
        self::assertSame($kind === 'starter'
            ? 'Working starter — ready to use immediately after recipe:apply.'
            : 'Skeleton scaffold — creates structure and unfilled operation stubs (run implement before calling them).', $recipe->delivery());
    }

    /** A caller that builds one by hand and says nothing promises nothing. */
    public function testARecipeBuiltWithoutAKindIsAScaffold(): void
    {
        self::assertSame(Recipe::KIND_SCAFFOLD, (new Recipe('demo', null, [], []))->kind);
    }

    public function testAFinishedRunSaysWhatItLeft(): void
    {
        self::assertSame('starter', $this->apply(true)['kind']);
        self::assertArrayNotHasKey('kind', $this->apply(false), 'a run that did not finish left neither');
    }

    /** @return array<string, mixed> */
    private function apply(bool $ok): array
    {
        $executor = new class ($ok) implements GovernedExecutor {
            public function __construct(private readonly bool $ok)
            {
            }

            public function callTool(string $operation, array $arguments): mixed
            {
                return $this->ok ? ['ok' => true] : throw new \RuntimeException('no');
            }
        };

        return (new RecipeDriver())->apply(
            Recipe::fromArray('demo', ['work' => [['op' => 'make', 'args' => ['what' => 'crud']]]]),
            $executor,
            new SessionStore(new InMemoryEventStore()),
            'recipe:demo',
            static fn (): array => ['verdict' => 'founded', 'domain' => 'demo'],
            static fn (): array => [],
        );
    }
}
