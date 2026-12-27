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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Principal;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Operations\Agent\LegReadiness;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\Conditions;
use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\Readiness;
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\AppRuntime\Readiness\ReadinessState;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\Unmounted;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A leg is offered what can work in the house when it starts, and is told in one line of what cannot (greenhouse
 * decisions/0674, over the rule D of 0601).
 *
 * A house with `LivePlugin` and no `live.secret` handed its model the contracts of three operations that could only
 * refuse. The first cost was tokens; the other was a session judged for failing at something nobody could do there.
 *
 * @guards the offer without what is known to be missing, the one line that names it with its remedy, the log that
 *         keeps the state of every operation as the leg started, and why a call to one of them was turned away
 *
 * @refuses hiding an operation because its check broke; an offer that moves while the leg runs; a second line, or any
 *          line where nothing is missing; a value of the configuration in the offer, the prompt or the log
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(LegReadiness::class)]
#[CoversClass(ConsentBridge::class)]
final class ALegIsOfferedWhatCanWorkHereTest extends TestCase
{
    private const NEED_THE_WIRE = ['component_define', 'screen_declare', 'screen_observe'];

    /** @var list<string> */
    private array $roots = [];

    private ?SessionStore $sessions = null;

    private ?DIContainer $container = null;

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** Control (a) of the decision. */
    public function testWithoutTheSecretWhatNeedsTheWireIsNotOfferedAndOneLineSaysWhatIsMissing(): void
    {
        $loop = $this->leg([]);
        $offered = array_column($loop->offered, 'name');

        self::assertSame([], array_intersect(self::NEED_THE_WIRE, $offered));
        foreach (['screen_types', 'screen_readings', 'screen_list', 'ui_theme_get', 'ui_override_list', 'screen_forget', 'ui_theme_set'] as $works) {
            self::assertContains($works, $offered, $works . ' works without the wire');
        }
        $lines = array_values(array_filter(explode("\n", (string) $loop->system), static fn (string $line): bool => str_contains($line, Unmounted::CONDITION)));
        self::assertCount(1, $lines, 'one line, once');
        self::assertStringStartsWith(HouseReadiness::NOT_WORKING, $lines[0]);
        foreach ([...self::NEED_THE_WIRE, 'has no secret', '--key=live.secret'] as $said) {
            self::assertStringContainsString($said, $lines[0]);
        }
        self::assertStringContainsString("\n\n" . $lines[0], (string) $loop->system, 'set apart');
    }

    /** Control (b). */
    public function testWithTheSecretTheyAreOfferedAndNothingIsSaid(): void
    {
        $loop = $this->leg(['secret' => str_repeat('k', 32)]);

        self::assertSame(self::NEED_THE_WIRE, array_values(array_intersect(self::NEED_THE_WIRE, array_column($loop->offered, 'name'))));
        self::assertStringNotContainsString(HouseReadiness::NOT_WORKING, (string) $loop->system);
        $kept = $this->recorded()[0];
        self::assertSame([[], []], [$kept['inoperante'], $kept['desconocida']]);
        self::assertContains('screen_declare', $kept['operativa']);
    }

    /** Control (c). A check that broke says nothing of the capability, so the door is the one that decides. */
    public function testACheckThatBreaksHidesNothing(): void
    {
        $loop = $this->leg([], static fn (): never => throw new \RuntimeException('FAKE-SENTINEL at /srv/private'));

        self::assertSame(self::NEED_THE_WIRE, array_values(array_intersect(self::NEED_THE_WIRE, array_column($loop->offered, 'name'))));
        self::assertStringNotContainsString(HouseReadiness::NOT_WORKING, (string) $loop->system);
        $kept = $this->recorded()[0];
        self::assertSame(self::NEED_THE_WIRE, self::sorted(array_column($kept['desconocida'], 'name')), 'and it does not go unseen');
        self::assertSame([], $kept['inoperante']);
        self::assertStringNotContainsString('SENTINEL', $this->everything($loop));
        self::assertStringNotContainsString('/srv/private', $this->everything($loop));
    }

    /** Control (d), for what a turn hands and keeps: a value too short to sign with closes the wire with a value there. */
    public function testNoPartOfTheSecretIsInTheTurnOrInItsLog(): void
    {
        foreach (['FAKE-SENTINEL', 'FAKE-SENTINEL-' . str_repeat('x', 40)] as $secret) {
            self::assertStringNotContainsString('SENTINEL', $this->everything($this->leg(['secret' => $secret])));
        }
    }

    public function testTheLogKeepsTheStateOfEveryOperationAsTheLegStarted(): void
    {
        $this->leg([]);
        $types = array_map(static fn (Event $event): string => $event->type, $this->stream());
        $kept = $this->recorded();

        self::assertCount(1, $kept, 'once per leg');
        self::assertLessThan(array_search('session.run_terminated', $types, true), array_search(LegReadiness::EVENT, $types, true));
        self::assertSame(['operativa', 'inoperante', 'desconocida', 'digest'], array_keys($kept[0]));
        self::assertSame(self::NEED_THE_WIRE, self::sorted(array_column($kept[0]['inoperante'], 'name')));
        self::assertSame(['condition', 'reason', 'remedy'], array_keys($kept[0]['inoperante'][0]['missing'][0]));
        self::assertContains('screen_types', $kept[0]['operativa']);
        self::assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', $kept[0]['digest']);
        $closed = $kept[0]['digest'];

        $this->leg([]);
        self::assertSame($closed, $this->recorded()[0]['digest'], 'the same house, the same digest');
        $this->leg(['secret' => str_repeat('k', 32)]);
        self::assertNotSame($closed, $this->recorded()[0]['digest']);
    }

    /** A sub-agent's turn writes in its own session, and a run nobody keeps is still read. */
    public function testItIsKeptInTheSessionWhoseModelIsHandedTheTools(): void
    {
        $house = new AgentHouse();
        $this->roots[] = $house->root;
        $dry = new Operation(name: 'garden:wet', description: 'd', handler: static fn (): array => [], effects: EffectProfile::readOnly(), preconditions: Conditions::of(['water.on' => 'the tap is open']));
        ReadinessChecks::in($house->container)->register('water.on', static fn (): array => ['reason' => 'the tap is closed']);
        $kept = static fn (string $session): array => array_column(array_map(static fn (Event $event): array => (array) $event, $house->sessions->stream($session)), 'type');
        $read = static fn (LegScope $scope, array $seams = []): array => (new LegReadiness($house->host($seams + ['scope' => static fn (): LegScope => $scope]), $house->access()))->asTheLegStarts()->in(ReadinessState::Inoperative);

        self::assertSame(['garden_wet'], $read((new LegScope())->governedBy('parent', [], [$dry])->speakingFor('child', null, null)));
        self::assertSame([[LegReadiness::EVENT], []], [$kept('child'), $kept('parent')]);
        self::assertSame(['garden_wet'], $read((new LegScope())->governedBy('parent', [], [$dry])));
        self::assertSame([LegReadiness::EVENT], $kept('parent'));

        self::assertSame(['garden_wet'], $read((new LegScope())->governedBy(null, [], [$dry])), 'without a session');
        self::assertSame(['garden_wet'], $read((new LegScope())->governedBy('lost', [], [$dry]), ['events' => static fn (): null => null]), 'without a log');
        self::assertSame([], $read((new LegScope())->governedBy('empty', [], [])));
        self::assertSame([[], []], [$kept('lost'), $kept('empty')], 'a leg that looked at no operation has nothing to keep');
    }

    /** What was true when the leg started is what the leg works with, whatever changes under it. */
    public function testTheOfferDoesNotMoveWhileTheLegRuns(): void
    {
        $mounted = false;
        $loop = $this->leg([], static function () use (&$mounted): ?array {
            return $mounted ? null : ['reason' => 'not yet'];
        });
        self::assertNotContains('screen_declare', array_column($loop->offered, 'name'));

        $mounted = true;
        self::assertNotContains('screen_declare', array_column($loop->door?->getToolSummaries() ?? [], 'name'));
    }

    /** A call to one of them is turned away for what it is, and the log says so. */
    public function testACallToOneOfThemIsKeptWithItsReason(): void
    {
        $loop = $this->leg([]);
        $door = $loop->door;
        self::assertInstanceOf(ConsentBridge::class, $door);
        self::assertSame(['precondition', null, 'unknown'], array_map($door->whyNotOffered(...), ['screen_declare', 'screen_types', 'screen_nothing']));

        $door->turnedAway('screen_declare', ['name' => 'x'], 'no such tool');

        $calls = array_values(array_filter($this->stream(), static fn (Event $event): bool => $event->type === 'session.tool_called'));
        $said = (string) json_encode($calls[0]->payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('screen_declare', $said);
        self::assertStringContainsString('precondition', $said);
        self::assertStringContainsString('has no secret', $said, 'what it lacked');
    }

    /** A person who withdrew it, or a caller that could not call it anyway, is the first reason — and it is named once. */
    public function testAnEarlierReasonIsTheOneThatIsSaid(): void
    {
        $registry = new ToolRegistry(new NullLogger());
        foreach (['wet' => ['garden:write'], 'burn' => []] as $name => $scopes) {
            $registry->register($name, $name, ['type' => 'object', 'properties' => []], static fn (): array => ['ok' => true], new ToolOptions(scopes: $scopes));
        }
        $dry = new Readiness(ReadinessState::Inoperative, [['condition' => 'water.on', 'reason' => 'the tap is closed', 'remedy' => null]]);
        $door = new ConsentBridge($registry, authority: new ToolContext(principal: 'fixture', scopes: ['garden:read']), readiness: new HouseReadiness(['wet' => $dry, 'burn' => $dry, 'elsewhere' => $dry]));

        self::assertSame([], $door->getToolSummaries());
        self::assertSame(['scope', 'precondition', 'unknown'], array_map($door->whyNotOffered(...), ['wet', 'burn', 'elsewhere']));
        self::assertSame(['burn'], $door->cannotWorkHere()->in(ReadinessState::Inoperative), 'a tool this leg does not have is not one it is told about');
    }

    /** A door nobody told anything offers what it always did. */
    public function testADoorWithNoReadingHidesNothing(): void
    {
        $registry = new ToolRegistry(new NullLogger());
        $registry->register('wet', 'wet', ['type' => 'object', 'properties' => []], static fn (): array => ['ok' => true], new ToolOptions());
        $door = new ConsentBridge($registry);

        self::assertSame([['wet'], null, ''], [array_column($door->getToolSummaries(), 'name'), $door->whyNotOffered('wet'), $door->cannotWorkHere()->sentence()]);
    }

    /**
     * One leg of a session in a house with the live door.
     *
     * @param array<string, mixed>     $live
     * @param (\Closure(): mixed)|null $check instead of the one the live door brings
     */
    private function leg(array $live, ?\Closure $check = null): ReadinessRecorder
    {
        $this->roots[] = $root = sys_get_temp_dir() . '/milpa-leg-' . bin2hex(random_bytes(4));
        foreach (['config', 'var', 'storage/identity'] as $dir) {
            mkdir($root . '/' . $dir, 0o777, true);
        }
        $events = new InMemoryEventStore();
        $this->sessions = new SessionStore($events);
        $this->sessions->start('bv', 'Declare a screen.', AutonomyMode::Auto, by: new Principal('local-shell', true));
        $this->container = $container = new DIContainer();
        $container->registerService(Config::class, new Config(['live' => $live]));
        $container->registerService(SessionStore::class, $this->sessions);
        $container->registerService(EventStoreInterface::class, $events);
        if ($check !== null) {
            ReadinessChecks::in($container)->register(Unmounted::CONDITION, $check);
        }
        $container->registerService(Kernel::class, Kernel::boot(['root' => $root, 'container' => $container, 'toolRegistry' => new ToolRegistry(new NullLogger()), 'plugins' => [LivePlugin::class]]));
        $operations = new ReadinessFixtureOperations($container);
        (new \ReflectionProperty(AgentOperations::class, 'trialRouterMemo'))->setValue($operations, null);
        $loop = $operations->loop = new ReadinessRecorder($this->createMock(LlmService::class), $this->createMock(GatedToolCalls::class));

        $previous = getenv('OPENAI_API_KEY');
        putenv('OPENAI_API_KEY=fixture-key');
        try {
            $authority = new ToolContext(principal: 'local-shell', channel: 'cli', scopes: ['*']);
            $agent = array_column($operations->operations(), null, 'name')['agent'];
            $said = ($agent->handler)(['prompt' => 'continue', 'session' => 'bv'], new InvocationContext($authority->principal, true), $authority);
            self::assertTrue($said['ok'], (string) json_encode($said));
        } finally {
            $previous === false ? putenv('OPENAI_API_KEY') : putenv('OPENAI_API_KEY=' . $previous);
        }

        return $loop;
    }

    /** @return list<Event> */
    private function stream(): array
    {
        return $this->sessions?->stream('bv') ?? [];
    }

    /** @return list<array<string, mixed>> what each leg wrote of the house it started in */
    private function recorded(): array
    {
        return array_values(array_map(
            static fn (Event $event): array => $event->payload,
            array_filter($this->stream(), static fn (Event $event): bool => $event->type === LegReadiness::EVENT),
        ));
    }

    /** Everything a turn hands to a model and everything it leaves behind. */
    private function everything(ReadinessRecorder $loop): string
    {
        return $loop->system . json_encode($loop->offered) . json_encode(array_map(static fn (Event $event): array => $event->payload, $this->stream()));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}

/** A leg whose orchestrator is the test's, and that hands it the door the leg built. */
final class ReadinessFixtureOperations extends AgentOperations
{
    public ?ReadinessRecorder $loop = null;

    protected function orchestrator(LlmService $modeloRemoto, GatedToolCalls $cliente, int $pasos, ?PlanBoard $tablero, bool $lazyTools, ?SessionProgressProbe $sonda): AgentOrchestrator
    {
        \assert($this->loop !== null);
        $this->loop->door = $cliente;

        return $this->loop;
    }
}

/** An orchestrator that only remembers what it was handed: the prompt, and what its door offers. */
final class ReadinessRecorder extends AgentOrchestrator
{
    public ?GatedToolCalls $door = null;

    public ?string $system = null;

    /** @var list<array<string, mixed>> */
    public array $offered = [];

    public function run(string $prompt, string $systemPrompt = 'You are a helpful assistant.', array $history = [], ?callable $onStep = null): string
    {
        $this->system = $systemPrompt;
        $this->offered = $this->door?->getToolSummaries() ?? [];

        return 'Done.';
    }
}
