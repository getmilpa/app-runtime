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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\AppRuntime\Readiness\ReadinessState;
use Milpa\AppRuntime\Web\ComponentWordOperations;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\ScreenOperations;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\Unmounted;
use Milpa\Command\DeclaredCondition;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The visual operations that need the live wire declare it, and no other does (greenhouse decisions/0674).
 *
 * Which ones was measured by calling all fifteen in a house with `LivePlugin` and no `live.secret`: two that write
 * refuse, one that reads cannot observe any page, and the rest answer what they answer with the wire mounted. A
 * condition declared on one of those would take from a turn something that works.
 *
 * @guards the three operations that declare `live.registry_mounted`, each refusing without it; the ones that do not,
 *         each answering the same with and without the wire
 *
 * @refuses a reading that works reported as if it did not; any part of a configured secret in what is missing
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(LivePlugin::class)]
#[CoversClass(Unmounted::class)]
#[CoversClass(ScreenOperations::class)]
#[CoversClass(ComponentWordOperations::class)]
final class OnlyWhatNeedsTheLiveWireSaysSoTest extends TestCase
{
    private const NEEDS = ['component:define', 'screen:declare', 'screen:observe'];

    private const TABLE = ['type' => 'data-table', 'props' => ['columns' => [['key' => 'a', 'label' => 'A']], 'rows' => [['a' => '1']]]];

    private const WORD = ['name' => 'note', 'summary' => 'A note', 'inputs' => ['text' => ['type' => 'string', 'required' => true]], 'composition' => ['type' => 'metric-card', 'props' => ['title' => '$text', 'value' => '1']]];

    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testWithoutASecretExactlyThoseThreeAreInoperativeAndTheReadingsAreNot(): void
    {
        [$operations, $container, $root] = $this->live([]);
        $house = ReadinessChecks::in($container)->of(array_values($operations), $root);

        self::assertSame(self::NEEDS, self::sorted($house->in(ReadinessState::Inoperative)));
        self::assertSame([], $house->in(ReadinessState::Unknown));
        foreach (['screen:types', 'screen:readings', 'screen:list', 'ui:theme:get', 'ui:override:list'] as $reading) {
            self::assertSame(ReadinessState::Operative, $house->of($reading)?->state, $reading);
        }
        $causes = $house->causes(ReadinessState::Inoperative);
        self::assertSame(['live.registry_mounted'], array_column($causes, 'condition'), 'one cause for the three');
        self::assertStringContainsString('has no secret', $causes[0]['reason']);
        self::assertStringContainsString('--key=live.secret', (string) $causes[0]['remedy'], 'the key to declare is named');
    }

    /** The control: the same house with its secret. */
    public function testWithASecretEverythingIsOperative(): void
    {
        [$operations, $container, $root] = $this->live(['secret' => str_repeat('k', 32)]);
        $house = ReadinessChecks::in($container)->of(array_values($operations), $root);

        self::assertCount(\count($operations), $house->in(ReadinessState::Operative));
        self::assertSame(self::NEEDS, self::sorted(array_keys(array_filter($operations, self::needsTheWire(...)))), 'what it declares does not depend on whether it holds');
    }

    /**
     * A condition declared is owed a test that breaks it and reads the refusal.
     *
     * @param array<string, mixed> $input
     */
    #[DataProvider('calls')]
    public function testWhatDeclaresTheWireRefusesWithoutItAndWhatDoesNotAnswersTheSame(string $name, array $input): void
    {
        $answers = [];
        foreach (['closed' => [], 'mounted' => ['secret' => str_repeat('k', 32)]] as $how => $live) {
            [$operations, , $root] = $this->live($live);
            file_put_contents($root . '/config/screens.json', (string) json_encode(['kept' => self::TABLE]));
            $answers[$how] = ($operations[$name]->handler)($input);
        }

        if (\in_array($name, self::NEEDS, true)) {
            self::assertFalse($answers['closed']['ok'], $name);
            self::assertTrue($answers['mounted']['ok'], (string) json_encode($answers['mounted']));

            return;
        }
        self::assertNotFalse($answers['closed']['ok'] ?? true, "{$name} works without the wire");
        $name === 'screen:types' ? self::assertFalse($answers['closed']['operational']) : self::assertSame($answers['mounted'], $answers['closed'], $name);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> every operation of the live door that is there with and without the wire */
    public static function calls(): iterable
    {
        foreach ([
            'screen:types' => [], 'screen:readings' => [], 'screen:list' => [], 'ui:theme:get' => [], 'ui:override:list' => [],
            'screen:declare' => ['name' => 'fresh'] + self::TABLE,
            'screen:observe' => ['name' => 'kept'],
            'screen:forget' => ['name' => 'kept'],
            'screen:set-state' => ['session' => 's', 'screen' => 'kept', 'key' => 'k', 'value' => 'v'],
            'component:define' => self::WORD,
            'ui:theme:set' => ['mode' => 'light'],
            'ui:theme:reset' => [],
            'ui:override:revoke' => ['package' => 'a/b', 'component' => 'data-table'],
        ] as $name => $input) {
            yield $name => [$name, $input];
        }
    }

    /** A host with a fixed list of types has no live registry to mount, so its `screen:declare` asks for none. */
    public function testAHostWithoutALiveRegistryDeclaresNoSuchCondition(): void
    {
        [, , $root] = $this->live([]);
        $operations = (new ScreenOperations(new ScreenStore($root . '/var/screens.json'), ['data-table']))->operations();

        self::assertSame([], array_filter($operations, self::needsTheWire(...)));
    }

    /** A plugin written down twice boots twice, and a house with no secret has always taken it. */
    public function testBootingTwiceWithTheWireClosedBreaksNothing(): void
    {
        [$operations, $container, $root] = $this->live([]);
        (new LivePlugin($container))->boot();

        self::assertCount(3, ReadinessChecks::in($container)->of(array_values($operations), $root)->in(ReadinessState::Inoperative));
    }

    public function testNoPartOfASecretIsInWhatIsMissing(): void
    {
        // Too short to sign with: the wire is closed WITH a value there.
        [$operations, $container, $root] = $this->live(['secret' => 'FAKE-SENTINEL']);
        $house = ReadinessChecks::in($container)->of(array_values($operations), $root);

        self::assertCount(3, $house->in(ReadinessState::Inoperative));
        self::assertStringNotContainsString('SENTINEL', (string) json_encode([$house->toArray(), $house->sentence()]));
    }

    private static function needsTheWire(Operation $operation): bool
    {
        return \in_array(Unmounted::CONDITION, array_map(static fn (DeclaredCondition $condition): string => $condition->name, $operation->preconditions), true);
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

    /**
     * A house with the live door, booted.
     *
     * @param array<string, mixed> $live
     *
     * @return array{0: array<string, Operation>, 1: DIContainer, 2: string}
     */
    private function live(array $live): array
    {
        $this->roots[] = $root = sys_get_temp_dir() . '/milpa-wire-' . bin2hex(random_bytes(6));
        mkdir($root . '/var', 0o777, true);
        mkdir($root . '/config', 0o777, true);
        $container = new DIContainer();
        $container->registerService(Config::class, new Config(['live' => $live]));
        $kernel = (new \ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        foreach (['root' => $root, 'commands' => [], 'bootedPluginNames' => [], 'plugins' => []] as $property => $value) {
            (new \ReflectionProperty(Kernel::class, $property))->setValue($kernel, $value);
        }
        $container->registerService(Kernel::class, $kernel);
        $plugin = new LivePlugin($container);
        $plugin->boot();

        return [array_column($plugin->operations(), null, 'name'), $container, $root];
    }
}
