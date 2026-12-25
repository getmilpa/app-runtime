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

namespace Milpa\AppRuntime\Tests\Operations\Agent;

use Milpa\Agent\Evidence;
use Milpa\Agent\EvidenceKind;
use Milpa\Agent\Todo;
use Milpa\AppRuntime\Agent\MercureBroadcaster;
use Milpa\AppRuntime\Agent\OfferedTools;
use Milpa\AppRuntime\Agent\RecordOnlyOptionTable;
use Milpa\AppRuntime\Agent\SessionOptionTable;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\AppRuntime\Operations\Agent\GatewayFeature;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\Agent\LegSettings;
use Milpa\AppRuntime\Operations\Agent\LiveSurface;
use Milpa\AppRuntime\Operations\Agent\ModelCredential;
use Milpa\AppRuntime\Operations\Agent\OptionTables;
use Milpa\AppRuntime\Operations\Agent\StandingObligation;
use Milpa\AppRuntime\Operations\Agent\TurnRequest;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\Container\DIContainer;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What travels between the operation and its parts: nothing is lost on the way, and nothing is kept.
 */
final class SeamsOfTheOperationTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    /** The order is a contract: an app that overrides `ask()` receives these by position. */
    public function testATurnIsHandedOverInTheOrderTheOverridableSeamDeclares(): void
    {
        $turn = new TurnRequest('P', 4, new ToolRegistry(new NullLogger()), new ModelCredential('openai', 'FAKE-key', 'fixture'), static function (): void {
        }, [['role' => 'user', 'content' => 'before']]);
        $declared = (new \ReflectionMethod(AgentOperations::class, 'ask'))->getParameters();

        self::assertCount(\count($declared), $turn->arguments());
        self::assertSame(['P', 4, $turn->registry, 'openai', 'FAKE-key', 'fixture', $turn->onStep, $turn->history, null, null, null, null], $turn->arguments());
        self::assertSame(['prompt', 'pasos', 'registry', 'proveedor', 'llave', 'modelo', 'onStep', 'history', 'gate', 'mesa', 'recorder', 'tablero'], array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $declared));
    }

    public function testEachPartOfAScopeIsReplacedWithoutTouchingTheRest(): void
    {
        $house = $this->house();
        $house->sessions->start('s', 'Lend');
        $session = $house->sessions->load('s');
        $scope = (new LegScope())->governedBy('s', [['id' => 'q']], [])->speakingFor('s', [], $session)->readingOnly(true)->calledBy(null, null)->over([]);

        self::assertEquals(new LegScope(null, null, 's', [['id' => 'q']], [], true, 's', [], $session), $scope);
        self::assertSame([], (new LegScope())->grants());
        $yes = ['reason' => 'permission', 'answer' => 'yes', 'why' => (string) json_encode(['operation' => 'shelf:write', 'arguments' => ['on' => 'top']])];
        self::assertEquals([[new OperationId('shelf:write'), ['on' => 'top'], 's']], array_map(static fn (ConsentGrant $g): array => [$g->operation, $g->arguments, $g->session], (new LegScope())->governedBy('s', [$yes], [])->grants()));
    }

    public function testAnOperatorsWithdrawalHoldsWhateverTheAppSaysOfRefusals(): void
    {
        $house = $this->house();
        $house->sessions->start('s', 'Lend');
        $tables = new OptionTables(new LegSettings($house->access()));

        self::assertNull($tables->of($house->sessions, 's', []));
        self::assertNull($tables->of($house->sessions, '', ['shelf_write']), 'nowhere to write it');
        self::assertNull($tables->of(null, 's', ['shelf_write']));
        self::assertInstanceOf(SessionOptionTable::class, $tables->of($house->sessions, 's', ['shelf_write']));

        $house->sessions->removeOption('s', 'shelf_write', 'denied-by-operator', 'the brief');
        self::assertInstanceOf(SessionOptionTable::class, $tables->of($house->sessions, 's', []), 'read back from the stream in a turn that omits it');

        $lab = $this->house(['removeRefusedOptions' => 'record-only']);
        $lab->sessions->start('s', 'Lend');
        self::assertInstanceOf(RecordOnlyOptionTable::class, (new OptionTables(new LegSettings($lab->access())))->of($lab->sessions, 's', []));
        self::assertInstanceOf(SessionOptionTable::class, (new OptionTables(new LegSettings($lab->access())))->of($lab->sessions, 's', ['shelf_write']), 'a laboratory value cannot downgrade a prohibition');
    }

    public function testTheSystemRenewsAnObligationOnlyWhileAPlanHasWorkPending(): void
    {
        $house = $this->house();
        $house->sessions->start('s', 'Lend');
        $obligation = new StandingObligation(new LegSettings($house->access()), new OfferedTools(['shelf_read']));

        self::assertSame(['shelf_read'], $obligation->standing('shelf:read', 's', $house->sessions), 'in the spelling of the catalogue');
        self::assertSame(['shelf_read'], $obligation->standing(null, 's', $house->sessions), 'and it outlives the turn');
        $house->sessions->setPlan('s', 'Lend one at a time');
        $house->sessions->setTodo('s', new Todo('t1', 'the first'));
        self::assertSame(['shelf_read'], $obligation->standing(null, 's', $house->sessions), 'nothing is renewed while it still stands');

        $house->sessions->recordToolCall('s', 'shelf_read', [], 'read', true);
        self::assertSame(['agent_show'], $obligation->standing(null, 's', $house->sessions), 'it was met, and the plan has work pending');
        $house->sessions->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::cases()[0], 'the shelf', 't1'));
        self::assertSame([], $obligation->standing(null, 's', $house->sessions), 'nothing is pending');

        $house->sessions->setTodo('s', new Todo('t2', 'the second'));
        self::assertSame([], $obligation->standing('', 's', $house->sessions), 'an empty one lifts it');
        self::assertSame([], $obligation->standing(null, 's', $house->sessions), 'and the authority that set it can unset the renewal too');
        self::assertSame(['shelf_read'], $obligation->standing('shelf_read', '', null), 'without a session it governs this turn alone');
    }

    public function testLiveFactsGoToTheDeclaredSurfaceOrElseToTheHub(): void
    {
        $container = new DIContainer();
        self::assertNull(LiveSurface::of($container));

        $container->registerService('Milpa\Mercure\MercureService', new class () {
            public function publish(): void
            {
            }
        });
        self::assertInstanceOf(MercureBroadcaster::class, LiveSurface::of($container));

        $declared = $this->createStub(SurfaceBroadcaster::class);
        $container->registerService(SurfaceBroadcaster::class, $declared);
        self::assertSame($declared, LiveSurface::of($container), 'the app decides first');
    }

    public function testTheInstalledGatewayCarriesWhatThisPackageWasBuiltAgainst(): void
    {
        foreach (GatewayFeature::cases() as $feature) {
            self::assertTrue($feature->isInstalled(), $feature->name);
        }
        $house = $this->house();
        self::assertNull($house->host()->judge());
        self::assertTrue($house->host()->admits(GatewayFeature::Streaming));
        self::assertNull($this->house(kernel: false)->access()->kernel());
    }

    /**
     * @param array<string, mixed>  $agent
     * @param array<string, string> $files
     * @param list<class-string>    $plugins
     */
    private function house(array $agent = [], array $files = [], array $plugins = [AgentToolsPlugin::class], bool $kernel = true): AgentHouse
    {
        return $this->houses[] = new AgentHouse($agent, $plugins, $files, $kernel);
    }
}
