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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Tests\Standing\LabHouse;
use Milpa\Command\Operation;
use Milpa\Console\Http\OperationRefusedException;
use Milpa\Console\OperationBoundary;
use Milpa\Container\DIContainer;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An HTTP request that serves one verb of a plugin does not build the house's own providers to serve it.
 *
 * It is a shortcut, so it is taken only when what it leaves out cannot change the answer: every name asked for is
 * written by a declared plugin or by a provider the app lists for itself, none of them borrows its ceiling from the
 * rest, and the house keeps no book of standing grants. Anything else is answered with the whole catalogue, as before.
 */
final class AnHttpSurfaceLoadsOnlyWhatItNamesTest extends TestCase
{
    private string $root;

    private DIContainer $container;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-named-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o755, true);
        mkdir($this->root . '/storage/identity', 0o755, true);
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . WhatAHouseOffers::class . '::class];');
        $this->container = new DIContainer();
        WhatAShelfOffers::$built = [];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param list<string>       $names
     * @param list<class-string> $declared
     *
     * @return list<string> the names of what came back, in order
     */
    private function named(array $names, array $declared = [WhatAShelfOffers::class]): array
    {
        return array_map(static fn (Operation $operation): string => $operation->name, Operations::declaredForNames($this->container, $declared, $this->root, $names));
    }

    private function houseWasRead(): bool
    {
        return \in_array(realpath($this->root . '/config/operations.php'), get_included_files(), true);
    }

    private function boundary(): PluginAuthoringPolicy
    {
        $boundary = $this->container->get(OperationBoundary::class);
        self::assertInstanceOf(PluginAuthoringPolicy::class, $boundary);

        return $boundary;
    }

    public function testAVerbOfAPluginIsServedWithoutBuildingTheHouse(): void
    {
        self::assertSame(['shelf.list', 'shelf.put'], $this->named(['shelf.list']));

        self::assertSame([WhatAShelfOffers::class => 1], WhatAShelfOffers::$built);
        self::assertFalse($this->houseWasRead(), 'config/operations.php is not read');
    }

    public function testWhatIsServedThatWayIsGovernedAllTheSame(): void
    {
        $operations = array_column(Operations::declaredForNames($this->container, [WhatAShelfOffers::class], $this->root, ['shelf.put']), null, 'name');
        $ran = static fn (): string => 'ran';

        self::assertSame('ran', $this->boundary()->execute($operations['shelf.list'], [], new ToolContext(principal: 'someone', channel: 'web'), $ran));
        $this->expectException(OperationRefusedException::class);
        $this->boundary()->execute($operations['shelf.put'], [], new ToolContext(principal: 'someone', channel: 'web'), $ran);
    }

    public function testNothingAskedForBuildsNothing(): void
    {
        self::assertSame([], $this->named([]));
        self::assertSame([], WhatAShelfOffers::$built);
        self::assertFalse($this->houseWasRead());
    }

    /** @return iterable<string, array{0: list<string>, 1?: list<class-string>}> */
    public static function whatNeedsTheWholeHouse(): iterable
    {
        yield 'every operation' => [['*']];
        yield 'every operation, among others' => [['shelf.list', '*']];
        yield 'a verb of the house' => [['house.report']];
        yield 'a verb of the house beside one of the plugin' => [['shelf.list', 'house.report']];
        yield 'a name nobody has' => [['shelf.burn']];
        yield 'another spelling, which the house may be the one that writes' => [['shelf:put']];
        yield 'a plugin that borrows its ceiling' => [['shelf.any'], [WhatAShelfOffers::class, WhatALenderOffers::class]];
        yield 'no plugin at all' => [['shelf.list'], []];
    }

    /**
     * @param list<string>       $names
     * @param list<class-string> $declared
     */
    #[DataProvider('whatNeedsTheWholeHouse')]
    public function testAnythingElseIsAnsweredWithTheWholeCatalogue(array $names, array $declared = [WhatAShelfOffers::class]): void
    {
        $answered = $this->named($names, $declared);

        self::assertTrue($this->houseWasRead());
        self::assertContains('house.report', $answered);
        self::assertSame(array_fill_keys([...$declared, WhatAHouseOffers::class], 1), WhatAShelfOffers::$built, 'and no provider is built twice to get there');
        $whole = Operations::declared(new DIContainer(), $declared, $this->root);
        self::assertSame(array_map(static fn (Operation $operation): string => $operation->name, $whole), $answered);
    }

    /**
     * The provider an app writes for itself and lists in `config/operations.php`, by a name that is not the framework's.
     *
     * @param class-string $as what it is
     */
    private function listsItsOwn(string $as): void
    {
        $own = 'Shop\\' . substr($as, (int) strrpos($as, '\\') + 1);
        if (!class_exists($own, false)) {
            class_alias($as, $own);
        }
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . WhatAHouseOffers::class . "::class, \\{$own}::class, \\Milpa\\Nobody\\Installed::class];");
    }

    public function testAVerbTheAppListsForItselfIsServedWithoutBuildingWhatTheFrameworkOffers(): void
    {
        $this->listsItsOwn(WhatAShopOffers::class);
        $asked = [];
        spl_autoload_register($spy = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        }, prepend: true);
        try {
            self::assertSame(['shelf.list', 'shelf.put', 'shop.count'], $this->named(['shop.count', 'shelf.list']));
        } finally {
            spl_autoload_unregister($spy);
        }

        self::assertSame([WhatAShelfOffers::class => 1, WhatAShopOffers::class => 1], WhatAShelfOffers::$built);
        self::assertNotContains('Milpa\\Nobody\\Installed', $asked, 'and no class of the framework is even looked for');
        self::assertNull($this->boundary()->operationNamed('shop.count'), 'told a part, it does not claim to know the catalogue');
    }

    /** @return iterable<string, array{0: list<string>, 1?: class-string, 2?: bool}> */
    public static function whatTheAppsOwnAreNotEnoughFor(): iterable
    {
        yield 'a verb of the house beside one of the app' => [['shop.count', 'house.report']];
        yield 'a name nobody has' => [['shop.count', 'shop.burn']];
        yield 'every operation' => [['*']];
        yield 'a provider of the app that borrows its ceiling' => [['shelf.any'], WhatALenderOffers::class];
        yield 'a book of standing grants' => [['shop.count'], WhatAShopOffers::class, true];
    }

    /**
     * @param list<string> $names
     * @param class-string $own
     */
    #[DataProvider('whatTheAppsOwnAreNotEnoughFor')]
    public function testOtherwiseTheWholeListIsReadInItsOwnOrder(array $names, string $own = WhatAShopOffers::class, bool $book = false): void
    {
        $this->listsItsOwn($own);
        if ($book) {
            file_put_contents($this->root . '/' . StandingLedger::PATH, '');
        }

        $answered = Operations::declaredForNames($this->container, [WhatAShelfOffers::class], $this->root, $names);

        self::assertEquals([WhatAShelfOffers::class => 1, WhatAHouseOffers::class => 1, $own => 1], WhatAShelfOffers::$built, 'each one is built, and once');
        $whole = Operations::declared(new DIContainer(), [WhatAShelfOffers::class], $this->root);
        $told = static fn (Operation $operation): array => [$operation->name, $operation->effectCeiling()];
        self::assertEquals(array_map($told, $whole), array_map($told, $answered), 'the same operations, in the same order, under the same ceilings');
        self::assertNotNull($this->boundary()->operationNamed('house.report'), 'and the judge is told all of it');
    }

    public function testABorrowedCeilingIsLentByTheWholeCatalogue(): void
    {
        $lender = array_column(Operations::declaredForNames($this->container, [WhatALenderOffers::class], $this->root, ['shelf.any']), null, 'name')['shelf.any'];

        self::assertFalse($lender->effectCeiling()->isFullyClassified(), 'what the house left unclassified reached it');
    }

    public function testAHouseThatKeepsABookOfGrantsIsAlwaysReadWhole(): void
    {
        file_put_contents($this->root . '/' . StandingLedger::PATH, '');

        self::assertContains('house.report', $this->named(['shelf.list']));
        self::assertTrue($this->houseWasRead());
        self::assertNotNull($this->boundary()->answeredTwice('shelf.put'), 'and with it, that the house has another operation of that name');
    }

    public function testTwoPluginsUnderOneNameAreStillTold(): void
    {
        $second = new class () extends WhatAShelfOffers {
            public function operations(): array
            {
                return [new Operation('shelf:list', 'd', static fn (): array => ['ok' => true])];
            }
        };
        WhatAShelfOffers::$built = [];
        $this->named(['shelf.list'], [WhatAShelfOffers::class, $second::class]);

        self::assertFalse($this->houseWasRead());
        self::assertStringContainsString('two operations answer to `shelf:list` in this house (' . WhatAShelfOffers::class . ', WhatAShelfOffers.php:', (string) $this->boundary()->answeredTwice('shelf.list'));
        self::assertNull($this->boundary()->answeredTwice('shelf.put'));
    }

    public function testWhatTheWholeCatalogueToldIsNotForgottenByAPartOfIt(): void
    {
        Operations::declared($this->container, [WhatAShelfOffers::class], $this->root);
        $twice = $this->boundary()->answeredTwice('shelf.put');
        self::assertNotNull($twice);

        $this->named(['shelf.list']);

        self::assertSame($twice, $this->boundary()->answeredTwice('shelf.put'));
        self::assertNotNull($this->boundary()->operationNamed('house.report'));
        self::assertSame('shelf:put', $this->boundary()->operationNamed('shelf.put')?->name, 'and of two under one name, the last is the one it holds');
    }

    public function testOnePluginListedTwiceIsNotTwoOperations(): void
    {
        $this->named(['shelf.list'], [WhatAShelfOffers::class, WhatAShelfOffers::class]);

        self::assertNull($this->boundary()->answeredTwice('shelf.list'), 'both are written in the same place');
    }

    public function testAProcessToldAPartNeverSpeaksForAGrantGivenAfterItStarted(): void
    {
        $this->named(['shelf.put']);
        self::assertNull($this->boundary()->operationNamed('shelf.put'), 'it was not told the catalogue, and does not claim to know it');

        $house = new LabHouse();
        try {
            $house->granted();
            $policy = new PluginAuthoringPolicy($house->root);
            $container = new DIContainer();
            $container->registerService(OperationBoundary::class, $policy);
            PluginAuthoringPolicy::catalogue($container, [$house->operation('lab:merge')], whole: false);

            $this->expectException(OperationRefusedException::class);
            $this->expectExceptionMessage('this process was never told which operations this house has');
            $policy->execute($house->operation('lab:merge'), [], new ToolContext(principal: 'key:' . LabHouse::SEAT, channel: 'web', scopes: ['agent:run']), static fn (): string => 'ran');
        } finally {
            $house->destroy();
        }
    }
}
