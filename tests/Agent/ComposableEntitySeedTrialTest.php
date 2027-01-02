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
use Milpa\AppRuntime\Agent\AppliedTrials;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Entity\SeedOperations;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * End-to-end real bubblewrap composition of `make plugin` -> `make entity` -> `plugins.register` -> `entity:seed`
 * inside a single open trial workspace followed by one `sandbox:promote` that lands the seed declaration and
 * seeds the house's own store.
 */
final class ComposableEntitySeedTrialTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = TinyHouse::create();
        mkdir($this->root . '/src/Plugins', 0o777, true);
        mkdir($this->root . '/tests/Plugins', 0o777, true);
        file_put_contents($this->root . '/vendor/autoload.php', '<?php
$loader = require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
$loader->addPsr4("App\\\\", __DIR__ . "/../src/");
return $loader;
');
        file_put_contents($this->root . '/config/plugins.php', "<?php\n\nreturn [\n];\n");
        file_put_contents($this->root . '/config/app.php', "<?php\nreturn ['storage' => ['driver' => 'file', 'path' => __DIR__ . '/../var/athletes.json']];\n");
        file_put_contents($this->root . '/config/boot.php', <<<'PHP'
<?php
$c = new \Milpa\Container\DIContainer();
$c->registerService(\Milpa\Plugin\Contracts\AppRoot::class, new \Milpa\Plugin\Contracts\AppRoot(dirname(__DIR__)));
$c->registerService(\Milpa\DevTools\Support\RootResolver::class, new \Milpa\DevTools\Support\RootResolver(dirname(__DIR__)));
return [
    'container' => $c,
    'plugins' => \Milpa\Plugin\Activation\ActivePlugins::wire($c, require __DIR__ . '/plugins.php', dirname(__DIR__) . '/storage/plugins.json'),
];
PHP);
        file_put_contents($this->root . '/composer.json', json_encode([
            'name' => 'app/test-house',
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents(
            $this->root . '/config/operations.php',
            "<?php\nreturn [\\Milpa\\DevTools\\Operations\\DevToolsOperations::class, \\Milpa\\Plugin\\Operations\\PluginManagementPlugin::class, \\Milpa\\AppRuntime\\Operations\\AgentOperations::class];\n",
        );
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            TinyHouse::remove($this->root);
        }
    }

    public function testMakePluginEntityRegisterAndSeedComposeInOneRealBwrapTrialAndSeedHouseOnPromote(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('Real bubblewrap trial confinement is required.');
        }

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('s-seed', 'Build Athletes plugin with seeded rows', AutonomyMode::Auto);

        $router = new TrialRouter($this->root, $runner, \dirname(__DIR__, 2) . '/resources/trial-run.php', confinedTesting: true);
        $registry = $this->buildRegistry($router, $sessions);

        // Even when entity:seed is admitted in AppliedTrials, explicit workspace keeps the trial open for composition.
        $applied = AppliedTrials::forRoot($this->root);
        $applied->admit('entity:seed', 'key:' . str_repeat('A', 40), '2026-12-20T00:00:00+00:00');
        $registry->houseApplies($applied);

        // 1. make plugin inside a new composable workspace.
        $pluginStep = $registry->call('make', [
            'what' => 'plugin',
            'plugin' => 'Athletes',
            'name' => 'Athletes',
            'workspace' => 'new',
            'no_verify' => true,
        ]);
        self::assertTrue($pluginStep->success, (string) $pluginStep->error);
        $ws = (string) ($pluginStep->data['workspace'] ?? '');
        self::assertMatchesRegularExpression(TrialRouter::WORKSPACE_PATTERN, $ws);
        self::assertFileDoesNotExist($this->root . '/src/Plugins/Athletes/Athletes.php');

        // 2. make entity inside the SAME workspace.
        $entityStep = $registry->call('make', [
            'what' => 'entity',
            'plugin' => 'Athletes',
            'name' => 'Athlete',
            'fields' => 'name:string,active:bool',
            'public_when' => 'active',
            'workspace' => $ws,
            'no_verify' => true,
        ]);
        self::assertTrue($entityStep->success, (string) $entityStep->error);
        self::assertSame($ws, $entityStep->data['workspace']);

        // 3. plugins.register inside the SAME workspace.
        $registerStep = $registry->call('plugins_register', [
            'name' => 'Athletes',
            'workspace' => $ws,
        ]);
        self::assertTrue($registerStep->success, (string) $registerStep->error);
        self::assertSame($ws, $registerStep->data['workspace']);

        // 4. entity:seed inside the SAME workspace: sees the newly created entity in copy/, writes Seeds/Athlete.json,
        //    and seeds the copy's store without touching the host.
        $rows = [
            ['name' => 'Ana', 'active' => true],
            ['name' => 'Luis', 'active' => false],
        ];
        $seedStep = $registry->call('entity_seed', [
            'entity' => 'Athletes/Athlete',
            'rows' => $rows,
            'workspace' => $ws,
        ]);
        self::assertTrue($seedStep->success, (string) $seedStep->error);
        self::assertSame($ws, $seedStep->data['workspace']);
        self::assertTrue($seedStep->data['ran_in_trial'] ?? false);
        self::assertFalse($seedStep->data['applied'] ?? true);
        self::assertArrayNotHasKey('applies', $seedStep->data, 'composing with workspace suppresses auto-promote');
        self::assertSame(['src/Plugins/Athletes/Seeds/Athlete.json' => 'added'], $seedStep->data['changed']);
        self::assertSame(2, $seedStep->data['output']['declared'] ?? null);
        self::assertSame(2, $seedStep->data['output']['added'] ?? null);
        self::assertSame(2, $seedStep->data['output']['seeded']['added'] ?? null, (string) json_encode($seedStep->data));
        self::assertFileDoesNotExist($this->root . '/src/Plugins/Athletes/Seeds/Athlete.json', 'host stays untouched before promote');

        // 5. Promote the whole composed workspace once into the house -> Seeds/Athlete.json lands AND house store is seeded!
        $promote = $this->promote($ws);
        self::assertTrue($promote['ok'] ?? false, (string) json_encode($promote));
        self::assertFileExists($this->root . '/src/Plugins/Athletes/Entities/Athlete.php');
        self::assertFileExists($this->root . '/src/Plugins/Athletes/Seeds/Athlete.json');
        self::assertSame(
            [['entity' => 'Athletes/Athlete', 'declared' => 2, 'added' => 2, 'already' => 0]],
            $promote['seeded'] ?? null,
        );
        self::assertStringContainsString('seeded 2 row(s) of Athletes/Athlete', (string) ($promote['note'] ?? ''));

        // Verify the house's own store holds the seeded rows!
        $ledger = $this->root . '/var/seeds/Athletes.Athlete.json';
        self::assertFileExists($ledger);
        $seededDigests = json_decode((string) file_get_contents($ledger), true);
        self::assertIsArray($seededDigests);
        self::assertCount(2, $seededDigests);

        $storeFile = $this->root . '/var/athletes.json';
        self::assertFileExists($storeFile, 'the house must persist seeded entity rows in its own store');
        $storedRows = json_decode((string) file_get_contents($storeFile), true);
        self::assertIsArray($storedRows);
        $storedRows = array_values($storedRows);
        self::assertSame(['Ana', 'Luis'], array_column($storedRows, 'name'));
        self::assertNotNull($storedRows[0]['id'] ?? null);
    }

    private function buildRegistry(TrialRouter $router, SessionStore $sessions): TrialAwareRegistry
    {
        $inner = new ToolRegistry(new NullLogger());
        $exec = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Executable);
        $config = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Configuration);

        $operations = [
            new Operation('make', 'Scaffolds a file', static fn (): array => ['ok' => true], mutating: true, effects: $exec),
            new Operation('plugins.register', 'Registers a plugin', static fn (): array => ['ok' => true], mutating: true, effects: $config),
            ...(new SeedOperations(new DIContainer(), $this->root))->operations(),
        ];

        foreach ($operations as $operation) {
            $inner->register(
                McpProjector::toolName($operation->name),
                $operation->description,
                $operation->inputSchema ?? ['type' => 'object', 'properties' => []],
                static fn (): never => throw new \LogicException("Host handler for {$operation->name} must not run during trial"),
                new ToolOptions(mutating: true),
            );
        }

        return new TrialAwareRegistry($inner, $router, $operations, $sessions, 's-seed');
    }

    /** @return array<string, mixed> */
    private function promote(string $workspace): array
    {
        foreach ((new TrialOperations(new DIContainer(), null, $this->root))->operations() as $operation) {
            if ($operation->name === 'sandbox:promote') {
                self::assertIsCallable($operation->handler);
                /** @var array<string, mixed> */
                return ($operation->handler)(['workspace' => $workspace]);
            }
        }
        self::fail('sandbox:promote operation not found');
    }
}
