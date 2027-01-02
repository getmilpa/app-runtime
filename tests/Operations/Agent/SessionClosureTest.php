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

    public function testSiblingMutatingGathersOtherBuiltAndStreamPromotedCapabilitiesExcludingUnsafeAndTarget(): void
    {
        $root = $this->root();
        $localEffect = new \Milpa\Command\Effect\EffectProfile(
            \Milpa\Command\Effect\Mutation::Persistent,
            \Milpa\Command\Effect\Externality::None,
            \Milpa\Command\Effect\Reversibility::Compensatable,
            \Milpa\Command\Effect\Authority::WriteAsUser,
        );
        $externalEffect = new \Milpa\Command\Effect\EffectProfile(
            \Milpa\Command\Effect\Mutation::Persistent,
            \Milpa\Command\Effect\Externality::ThirdParty,
            \Milpa\Command\Effect\Reversibility::ManualRecovery,
            \Milpa\Command\Effect\Authority::WriteAsUser,
        );
        $bootedSibling = $this->capability($root, 'Academias', [
            new \Milpa\Command\Operation(name: 'academias:create', description: 'Create', handler: static fn (): array => ['ok' => true], mutating: true, effects: $localEffect),
            new \Milpa\Command\Operation(name: 'academias:list', description: 'List', handler: static fn (): array => ['ok' => true], mutating: false, effects: \Milpa\Command\Effect\EffectProfile::readOnly()),
            new \Milpa\Command\Operation(name: 'academias:confirm_create', description: 'Confirmed', handler: static fn (): array => ['ok' => true], mutating: true, requiresConfirmation: true, effects: $localEffect),
            new \Milpa\Command\Operation(name: 'academias:external_create', description: 'External', handler: static fn (): array => ['ok' => true], mutating: true, effects: $externalEffect),
            new \Milpa\Command\Operation(name: 'academias:unclassified_create', description: 'Unclassified', handler: static fn (): array => ['ok' => true], mutating: true),
        ]);
        $target = $this->capability($root, 'Atletas', [
            new \Milpa\Command\Operation(name: 'atletas:create', description: 'Create', handler: static fn (): array => ['ok' => true], mutating: true, effects: $localEffect),
        ]);
        $house = $this->house(kernel: false);
        $kernel = $this->kernel($root, [$bootedSibling, $target], container: $house->container);
        $house->container->registerService(Kernel::class, $kernel);
        $house->sessions->start('s', 'Build multi-plugin academy', AutonomyMode::Auto);

        // Genuine house promotion for Sedes (safe + unsafe ops) plus an already-booted disallowed op re-listed in stream.
        $promotePayload = json_encode([
            'ok' => true,
            'workspace' => 'w1111111111111111',
            'promoted' => ['src/Plugins/Sedes/Sedes.php'],
            'evidence' => ['predicate' => 'promoted', 'subject' => 'w1111111111111111', 'environment' => ['kind' => 'house']],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'Sedes',
                'environment' => ['kind' => 'house'],
                'operations' => [
                    ['name' => 'sedes:create', 'mutating' => true, 'effects' => true, 'scoped' => true],
                    ['name' => 'sedes:list', 'mutating' => false, 'effects' => true, 'scoped' => true],
                    ['name' => 'sedes:unclassified', 'mutating' => true, 'effects' => false, 'scoped' => true],
                    ['name' => 'academias:external_create', 'mutating' => true, 'effects' => true, 'scoped' => true],
                ],
            ]],
        ], \JSON_THROW_ON_ERROR);
        $house->sessions->recordToolCall('s', 'sandbox_promote', [], $promotePayload, true, true, \strlen($promotePayload), false);

        $gather = new \ReflectionMethod(SessionClosure::class, 'siblingMutating');
        $siblings = $gather->invoke(null, $kernel, $house->sessions->stream('s'), 'Atletas', ['atletas:create', 'atletas:update']);

        self::assertSame(['academias:create', 'sedes:create'], $siblings);
    }

    public function testStreamPromotionReplacesSupersededBootedSiblingOperationsBeforeCap(): void
    {
        $root = $this->root();
        $localEffect = new \Milpa\Command\Effect\EffectProfile(
            \Milpa\Command\Effect\Mutation::Persistent,
            \Milpa\Command\Effect\Externality::None,
            \Milpa\Command\Effect\Reversibility::Compensatable,
            \Milpa\Command\Effect\Authority::WriteAsUser,
        );
        // Booted Academias has 8 obsolete creator verbs aaa1..aaa8 that would otherwise consume MAX_PRIMERS.
        $obsoleteOps = [];
        for ($i = 1; $i <= 8; ++$i) {
            $obsoleteOps[] = new \Milpa\Command\Operation(
                name: "aaa{$i}:create",
                description: "Obsolete {$i}",
                handler: static fn (): array => ['ok' => true],
                mutating: true,
                effects: $localEffect,
            );
        }
        $booted = $this->capability($root, 'Academias', $obsoleteOps);
        $house = $this->house(kernel: false);
        $kernel = $this->kernel($root, [$booted], container: $house->container);
        $house->container->registerService(Kernel::class, $kernel);
        $house->sessions->start('s', 'Build Atletas', AutonomyMode::Auto);

        // Latest promotion of Academias replaces its entire verb set with only `academias:create`.
        $promoteOne = json_encode([
            'ok' => true,
            'workspace' => 'w2222222222222222',
            'promoted' => ['src/Plugins/Academias/Academias.php'],
            'evidence' => ['predicate' => 'promoted', 'subject' => 'w2222222222222222', 'environment' => ['kind' => 'house']],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'Academias',
                'environment' => ['kind' => 'house'],
                'operations' => [['name' => 'academias:create', 'mutating' => true, 'effects' => true, 'scoped' => true]],
            ]],
        ], \JSON_THROW_ON_ERROR);
        $house->sessions->recordToolCall('s', 'sandbox_promote', [], $promoteOne, true, true, \strlen($promoteOne), false);

        $gather = new \ReflectionMethod(SessionClosure::class, 'siblingMutating');
        self::assertSame(['academias:create'], $gather->invoke(null, $kernel, $house->sessions->stream('s'), 'Atletas', ['atletas:create']));

        // A subsequent promotion clearing Academias to [] must NOT revive booted aaa1..aaa8 either!
        $promoteEmpty = json_encode([
            'ok' => true,
            'workspace' => 'w3333333333333333',
            'promoted' => ['src/Plugins/Academias/Academias.php'],
            'evidence' => ['predicate' => 'promoted', 'subject' => 'w3333333333333333', 'environment' => ['kind' => 'house']],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'Academias',
                'environment' => ['kind' => 'house'],
                'operations' => [],
            ]],
        ], \JSON_THROW_ON_ERROR);
        $house->sessions->recordToolCall('s', 'sandbox_promote', [], $promoteEmpty, true, true, \strlen($promoteEmpty), false);

        self::assertSame([], $gather->invoke(null, $kernel, $house->sessions->stream('s'), 'Atletas', ['atletas:create']));
    }

    public function testExerciseDoesNotCrashWhenThrowingSiblingPluginExistsAndConfinementIsUnavailable(): void
    {
        $root = $this->root();
        $broken = $this->capability($root, 'Broken', []);
        $house = $this->house(kernel: false);
        $kernel = $this->kernel($root, [$broken], container: $house->container);
        $house->container->registerService(Kernel::class, $kernel);
        $house->sessions->start('s', 'Build', AutonomyMode::Auto);

        // Even when trial runner is unavailable, lazy sibling resolution is never called and never crashes.
        $said = $this->exercise($house, ['trialRouter' => static fn (Kernel $k): null => null]);
        self::assertSame('unjudged', $said['exercised'] ?? null);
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
