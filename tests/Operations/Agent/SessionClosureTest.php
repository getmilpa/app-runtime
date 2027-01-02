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

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Evidence;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\Agent\LegSettings;
use Milpa\AppRuntime\Operations\Agent\SessionClosure;
use Milpa\AppRuntime\Operations\Agent\ToolTable;
use Milpa\AppRuntime\Operations\Agent\TurnMemo;
use Milpa\AppRuntime\Tests\Agent\BuiltHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\EventStore\Event;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What the house runs, and what it reads as admitted, when a session is about to end.
 */
final class SessionClosureTest extends TestCase
{
    use BuiltHouse {
        tearDown as tearDownBuiltHouse;
    }

    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
        $this->tearDownBuiltHouse();
    }

    /** A session's code is never run unconfined to find out. */
    public function testAHouseThatCannotConfineSaysItCouldNotJudgeInsteadOfRunning(): void
    {
        $off = ['trialRouter' => static fn (Kernel $kernel): null => null];
        $broken = ['trialRouter' => static fn (Kernel $kernel): never => throw new \RuntimeException('no sandbox here')];
        foreach ([$off, $broken] as $seams) {
            $house = $this->house();
            $house->sessions->start('s', 'Build');
            $said = $this->exercise($house, $seams);
            self::assertSame('unjudged', $said['exercised'] ?? null);
            self::assertSame(0, $said['calls'] ?? null);
            self::assertStringStartsWith('this house runs no trial', (string) ($said['why'] ?? ''));
        }
        self::assertNull($this->exercise($this->house(kernel: false), $off), 'and without a house there is nowhere to run it');
    }

    public function testWhatAPersonAdmittedIsReadOncePerInvocation(): void
    {
        $house = $this->house();
        $memo = new TurnMemo();
        $read = new \ReflectionMethod(SessionClosure::class, 'admittedWork');

        $first = $read->invoke($this->closure($house, [], $memo));
        self::assertInstanceOf(\Closure::class, $first);
        self::assertSame($first, $read->invoke($this->closure($house, [], $memo)));
        self::assertNull($first('shelf:write', 'actor:member:42'), 'no verb of a capability built here');
        self::assertNull($read->invoke($this->closure($this->house(kernel: false), [], new TurnMemo())));
    }

    public function testSeatDoorProbeSharesAdmittedWorkJudgeAndBlocksEpilogueOnRefusedDomainActs(): void
    {
        $root = $this->root();
        $plugin = $this->capability($root, 'Prestamos', $this->prestamos());
        $house = $this->house(kernel: false);
        $house->container->registerService(Kernel::class, $this->kernel($root, [$plugin], container: $house->container));
        $house->sessions->start('s', 'Add tools and verify', AutonomyMode::Auto);
        $house->sessions->setTodo('s', new Todo('t1', 'Check baseline', TodoStatus::Pending));
        $house->sessions->completeTodo('s', 't1', Evidence::testPassed('e1', 'PrestamosTest'));
        for ($i = 0; $i < 3; ++$i) {
            $house->sessions->recordToolCall(
                's',
                'herramientas_agregar',
                ['nombre' => 'Martillo ' . $i],
                (string) json_encode(['ok' => false, 'ran_in_house' => true, 'changed' => false, 'error' => 'unable to open database file']),
                ok: false,
                mutating: true,
            );
        }
        $house->scope = (new LegScope())->governedBy('s', [], [])->speakingFor('s', [], $house->sessions->load('s'));

        $parts = $house->parts();
        $probe = $parts->door()->probe(null);
        self::assertInstanceOf(SessionProgressProbe::class, $probe);
        $house->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $house->events->nextSeq()));
        self::assertArrayNotHasKey('epilogue', $probe->afterStep(0) ?? [], 'SeatDoor::probe() must block epilogue when built domain acts were all refused');

        $session = $house->sessions->load('s');
        self::assertNotNull($session);
        $atTheEnd = $this->closure($house, [], new TurnMemo())->standing($house->sessions, $session);
        self::assertFalse($atTheEnd['verified']);
        self::assertContains('the work of this session changed nothing the house keeps: 3 acts, all refused by the domain', $atTheEnd['reasons']);
    }

    public function testMidLegCatalogGrowthRefreshesAdmittedWorkForProbeNotebookAndClosure(): void
    {
        $root = $this->root();
        $plugin = $this->capability($root, 'Prestamos', []);
        $house = $this->house(kernel: false);
        $kernel = $this->kernel($root, [$plugin], container: $house->container);
        $house->container->registerService(Kernel::class, $kernel);
        $house->sessions->start('s', 'Serve GET /panel and add a tool', AutonomyMode::Auto);
        $house->sessions->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w1'], (string) json_encode([
            'ok' => true,
            'promoted' => ['config/screens.json'],
            'evidence' => ['predicate' => 'promoted', 'subject' => 'w1', 'environment' => ['kind' => 'house'], 'paths' => ['config/screens.json']],
            'observed' => [['predicate' => 'served', 'route' => 'GET /panel', 'subject' => '/panel', 'status' => 200, 'environment' => ['kind' => 'house'], 'servedAt' => '/panel', 'bytes' => 9, 'sha256' => str_repeat('c', 64)]],
        ]), mutating: true);
        $house->scope = (new LegScope())->governedBy('s', [], [])->speakingFor('s', [], $house->sessions->load('s'));

        $parts = $house->parts();
        $probe = $parts->door()->probe(null);
        self::assertInstanceOf(SessionProgressProbe::class, $probe);

        $claimOp = null;
        foreach ($parts->sessionTools()->operations($house->sessions, 's') as $op) {
            if ($op->name === 'work:claim-verified') {
                $claimOp = $op;
                break;
            }
        }
        self::assertNotNull($claimOp);
        self::assertIsCallable($claimOp->handler);

        // Prime memoized admittedWork BEFORE the capability declares its verbs.
        $memo = (new \ReflectionProperty($parts, 'memo'))->getValue($parts);
        self::assertInstanceOf(TurnMemo::class, $memo);
        $beforeJudge = $house->access()->admittedWork($memo);
        self::assertInstanceOf(\Closure::class, $beforeJudge);
        self::assertNull($beforeJudge('herramientas_agregar', 'key:' . self::SEAT));

        $registry = new ToolRegistry(new NullLogger());
        $grown = $parts->door()->grown($registry, null);
        self::assertInstanceOf(\Closure::class, $grown);

        // Mid-leg: Prestamos gains its verbs and config/operations.php changes, triggering SeatDoor::grown().
        $this->declare($plugin, $this->prestamos());
        file_put_contents($root . '/config/operations.php', "<?php\nreturn [];\n");
        $grown('herramientas_agregar');

        // Three refused calls to the newly built verb now hold closure across probe, notebook, and SessionClosure.
        for ($i = 0; $i < 3; ++$i) {
            $house->sessions->recordToolCall(
                's',
                'herramientas_agregar',
                ['nombre' => 'Llave ' . $i],
                (string) json_encode(['ok' => false, 'ran_in_house' => true, 'changed' => false, 'error' => 'unable to open database file']),
                ok: false,
                mutating: true,
            );
        }

        $house->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $house->events->nextSeq()));
        self::assertArrayNotHasKey('epilogue', $probe->afterStep(0) ?? [], 'already-built probe must see newly grown capability via reset memo');

        $claim = ($claimOp->handler)(['todo' => 'missing', 'kind' => 'operation-ok', 'reference' => 'herramientas_agregar']);
        self::assertFalse($claim['ok'] ?? true);
        self::assertStringNotContainsString('already closed it', (string) ($claim['error'] ?? ''), 'SessionNotebooks must wire the refreshed admittedWork resolver');

        $session = $house->sessions->load('s');
        self::assertNotNull($session);
        $standing = $this->closure($house, [], $memo)->standing($house->sessions, $session);
        self::assertFalse($standing['verified']);
        self::assertContains('the work of this session changed nothing the house keeps: 3 acts, all refused by the domain', $standing['reasons']);
    }

    public function testSiblingMutatingGathersOtherBuiltAndStreamPromotedCapabilitiesExcludingTarget(): void
    {
        $root = $this->root();
        $bootedSibling = $this->capability($root, 'Academias', [
            new \Milpa\Command\Operation(name: 'academias:create', description: 'Create', handler: static fn (): array => ['ok' => true], mutating: true),
            new \Milpa\Command\Operation(name: 'academias:list', description: 'List', handler: static fn (): array => ['ok' => true], mutating: false),
        ]);
        $target = $this->capability($root, 'Atletas', [
            new \Milpa\Command\Operation(name: 'atletas:create', description: 'Create', handler: static fn (): array => ['ok' => true], mutating: true),
        ]);
        $house = $this->house(kernel: false);
        $kernel = $this->kernel($root, [$bootedSibling, $target], container: $house->container);
        $house->container->registerService(Kernel::class, $kernel);
        $house->sessions->start('s', 'Build multi-plugin academy', AutonomyMode::Auto);

        $promotePayload = json_encode([
            'ok' => true,
            'workspace' => 'w1111111111111111',
            'promoted' => ['src/Plugins/Sedes/Sedes.php'],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'Sedes',
                'environment' => ['kind' => 'house'],
                'operations' => [
                    ['name' => 'sedes:create', 'mutating' => true],
                    ['name' => 'sedes:list', 'mutating' => false],
                ],
            ]],
        ], \JSON_THROW_ON_ERROR);
        $house->sessions->recordToolCall('s', 'sandbox_promote', [], $promotePayload, true, true, \strlen($promotePayload), false);

        $gather = new \ReflectionMethod(SessionClosure::class, 'siblingMutating');
        $siblings = $gather->invoke(null, $kernel, $house->sessions->stream('s'), 'Atletas', ['atletas:create', 'atletas:update']);

        self::assertSame(['academias:create', 'sedes:create'], $siblings);
    }

    /**
     * @param array<string, \Closure> $seams
     *
     * @return array<string, mixed>|null
     */
    private function exercise(AgentHouse $house, array $seams): ?array
    {
        $said = (new \ReflectionMethod(SessionClosure::class, 'exercise'))->invoke($this->closure($house, $seams, new TurnMemo()), $house->sessions, 's', 'plugins.Shelf', 1);
        self::assertTrue($said === null || \is_array($said));

        return $said;
    }

    /** @param array<string, \Closure> $seams */
    private function closure(AgentHouse $house, array $seams, TurnMemo $memo): SessionClosure
    {
        return new SessionClosure($house->host($seams), $house->access(), new ToolTable($house->access(), new LegSettings($house->access()), $memo), $memo);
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
