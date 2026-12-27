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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Console\OperationBoundary;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The five answers a house needs from {@see Operations::declaredForNames()} before it trusts it with its routes: one that
 * is a selection, two that are the whole catalogue, one that arrives late and one that has a twin.
 *
 * Each is held beside its opposite. A provider that must not be built is one that throws when it is, and it is shown to
 * throw. What must be the whole catalogue is compared with {@see Operations::declared()}, contract by contract.
 */
final class TheSelectorOfAnHttpSurfaceIsHeldToFiveCasesTest extends TestCase
{
    private string $root;

    private DIContainer $container;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-selector-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o755, true);
        $this->lists();
        $this->container = new DIContainer();
        WhatAShelfOffers::$built = [];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * What `config/operations.php` lists. A name that begins with `Milpa\` is the framework's; any other is the app's own.
     *
     * @param class-string|string ...$providers
     */
    private function lists(string ...$providers): void
    {
        file_put_contents($this->root . '/config/operations.php', '<?php return ' . var_export($providers, true) . ';');
    }

    /** The same provider under a name an app would give it. */
    private static function ofTheApp(string $class): string
    {
        $own = 'Orchard\\' . substr($class, (int) strrpos($class, '\\') + 1);
        class_exists($own, false) || class_alias($class, $own);

        return $own;
    }

    /**
     * @param list<string>       $names
     * @param list<class-string> $plugins
     *
     * @return list<Operation>
     */
    private function selected(array $names, array $plugins = [WhatAShelfOffers::class]): array
    {
        return Operations::declaredForNames($this->container, $plugins, $this->root, $names);
    }

    /**
     * @param list<class-string> $plugins
     *
     * @return list<Operation>
     */
    private function whole(array $plugins = [WhatAShelfOffers::class]): array
    {
        return Operations::declared(new DIContainer(), $plugins, $this->root);
    }

    /**
     * What a caller can see of each operation: all of it but the handler, which is another closure each time.
     *
     * @param list<Operation> $operations
     *
     * @return list<array<string, mixed>>
     */
    private static function contracts(array $operations): array
    {
        return array_map(static fn (Operation $operation): array => ['ceiling' => $operation->effectCeiling(), 'handler' => null] + get_object_vars($operation), $operations);
    }

    /**
     * The names more than one operation answers to, as a route or a terminal would hear them.
     *
     * @param list<Operation> $operations
     *
     * @return list<string>
     */
    private static function twins(array $operations): array
    {
        $times = array_count_values(array_map(static fn (Operation $operation): string => (new OperationId($operation->name))->canonical, $operations));

        return array_keys(array_filter($times, static fn (int $count): bool => $count > 1));
    }

    private function boundary(): PluginAuthoringPolicy
    {
        $boundary = $this->container->get(OperationBoundary::class);
        self::assertInstanceOf(PluginAuthoringPolicy::class, $boundary);

        return $boundary;
    }

    /** 1. The selector chooses: a provider nobody asked for is not built, and it would be noticed. */
    public function testAProviderNobodyNamedIsNeverBuilt(): void
    {
        $this->lists(WhatNobodyMayBuild::class);

        self::assertSame(['shelf.list', 'shelf.put'], array_column($this->selected(['shelf.list']), 'name'));
        self::assertSame([WhatAShelfOffers::class => 1], WhatAShelfOffers::$built);

        $this->expectExceptionMessage('the provider nobody asked for was built');
        $this->whole();
    }

    /** What is chosen is the same operation the whole catalogue has, not a lighter one. */
    public function testWhatIsChosenIsWhatTheWholeCatalogueHas(): void
    {
        $this->lists(WhatAHouseOffers::class);

        $selected = self::contracts($this->selected(['shelf.list']));

        self::assertCount(2, $selected);
        self::assertEquals(\array_slice(self::contracts($this->whole()), 0, 2), $selected);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function whatIsTheWholeCatalogue(): iterable
    {
        yield '2. the wildcard alone' => [['*']];
        yield '2. the wildcard after a name a plugin has' => [['shelf.list', '*']];
        yield '3. a name nobody has' => [['shelf.burn']];
        yield '3. a name nobody has after one a plugin has' => [['shelf.list', 'shelf.burn']];
        yield '3. an empty name' => [['']];
    }

    /**
     * 2 and 3. A wildcard asks for all, and a name nobody wrote may be of whoever was not asked: both are the whole catalogue.
     *
     * @param list<string> $names
     */
    #[DataProvider('whatIsTheWholeCatalogue')]
    public function testAWildcardAndANameNobodyHasGiveExactlyTheWholeCatalogue(array $names): void
    {
        $this->lists(WhatAHouseOffers::class, self::ofTheApp(WhatAShopOffers::class));

        $selected = $this->selected($names);

        self::assertEqualsCanonicalizing([WhatAShelfOffers::class => 1, WhatAShopOffers::class => 1, WhatAHouseOffers::class => 1], WhatAShelfOffers::$built, 'each one is built, and once');
        self::assertEquals(self::contracts($this->whole()), self::contracts($selected));
        self::assertNotContains('shelf.burn', array_column($selected, 'name'), 'nothing is made up for a name nobody has');
        self::assertNotNull($this->boundary()->operationNamed('house.report'), 'and the judge is told all of it');
    }

    /** The control of the case above: a name somebody has is not the whole catalogue. */
    public function testANameSomebodyHasIsLessThanTheWholeCatalogue(): void
    {
        $this->lists(WhatAHouseOffers::class, self::ofTheApp(WhatAShopOffers::class));

        self::assertLessThan(\count($this->whole()), \count($this->selected(['shelf.list'])));
    }

    /** 4. A provider the app lists after everything else is found, and what the framework offers is still not built. */
    public function testAProviderOfTheAppThatIsDeclaredLastIsFoundWithoutTheOnesBeforeIt(): void
    {
        $this->lists(WhatNobodyMayBuild::class, 'Milpa\Nobody\Installed', self::ofTheApp(WhatAShopOffers::class));

        self::assertSame(['shelf.list', 'shelf.put', 'shop.count'], array_column($this->selected(['shop.count']), 'name'));
        self::assertSame([WhatAShelfOffers::class => 1, WhatAShopOffers::class => 1], WhatAShelfOffers::$built);
    }

    /** 4. So is one that comes with the last plugin, and then the configuration is not even read. */
    public function testAPluginThatIsDeclaredLastIsFoundWithoutTheConfiguration(): void
    {
        file_put_contents($this->root . '/config/operations.php', '<?php throw new \LogicException("it was read");');

        self::assertContains('shop.count', array_column($this->selected(['shop.count'], [WhatAShelfOffers::class, WhatAShopOffers::class]), 'name'));

        $this->expectExceptionMessage('it was read');
        $this->selected(['shop.count']);
    }

    /** 4. And one of the framework's, wherever it is: the last place looked in is the whole catalogue. */
    public function testAProviderOfTheFrameworkIsFoundInTheWholeCatalogue(): void
    {
        $this->lists(self::ofTheApp(WhatAShopOffers::class), WhatAHouseOffers::class);

        self::assertEquals(self::contracts($this->whole()), self::contracts($this->selected(['house.report'])));
    }

    /** What a route table or a terminal would trip on: with no twin there is none to find, and with one it is named. */
    public function testTheProofOfUniquenessTellsAHouseWithATwinFromOneWithout(): void
    {
        $this->lists(self::ofTheApp(WhatAShopOffers::class));
        self::assertSame([], self::twins($this->selected(['*'])), 'control: this house has none');

        $this->lists(self::ofTheApp(WhatAShopOffers::class), WhatAHouseOffers::class);
        self::assertSame(['shelf.put'], self::twins($this->selected(['*'])), '`shelf:put` of the house and `shelf.put` of the shelf');
    }

    /** 5. Two plugins under one name: both come back, in the order they are declared, on every call, and the house is told. */
    public function testTwinsAmongWhatIsChosenComeBackInTheOrderTheyAreDeclaredAndAreSaid(): void
    {
        $from = fn (array $plugins): array => array_map(
            static fn (Operation $operation): string => ($operation->handler)()['from'],
            array_values(array_filter($this->selected(['shelf.list'], $plugins), static fn (Operation $operation): bool => $operation->name === 'shelf.list')),
        );

        foreach (['the first call', 'another one'] as $call) {
            self::assertSame(['the shelf', 'its twin'], $from([WhatAShelfOffers::class, WhatATwinOffers::class]), $call);
        }
        self::assertSame(['its twin', 'the shelf'], $from([WhatATwinOffers::class, WhatAShelfOffers::class]), 'the order is the one declared, and no other');
        self::assertStringContainsString('two operations answer to `shelf:list` in this house', (string) $this->boundary()->answeredTwice('shelf.list'));
        self::assertNull($this->boundary()->answeredTwice('shelf.put'), 'control: only the shelf has it');
    }

    /**
     * 5. A twin that lives in what is left out is not seen: the app's own is served, and only the whole catalogue tells.
     *
     * This is the cost of not building it. So a house proves its names are unique over `declared()`, not over a selection.
     */
    public function testATwinInWhatIsLeftOutIsToldOnlyByTheWholeCatalogue(): void
    {
        $this->lists(WhatATwinOffers::class);

        $selected = $this->selected(['shelf.list']);
        self::assertSame([], self::twins($selected));
        self::assertSame('the shelf', ($selected[0]->handler)()['from']);
        self::assertNull($this->boundary()->answeredTwice('shelf.list'));

        self::assertSame(['shelf.list'], self::twins($this->whole()));
        $this->selected(['*']);
        self::assertNotNull($this->boundary()->answeredTwice('shelf.list'), 'and from then on this process knows it');
    }
}
