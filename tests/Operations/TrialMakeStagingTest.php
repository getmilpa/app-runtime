<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Agent\TrialInputAttempt;
use Milpa\AppRuntime\Agent\TrialRun;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialStagingAttribution;
use Milpa\AppRuntime\Agent\TrialStagingRefusal;
use Milpa\AppRuntime\Agent\TrialStagingStep;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\TrialWriteBoundary;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use Milpa\DevTools\Operations\ImplementationBody;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Real generator plans and host receipts, including indirect and forced writes (0662). */
final class TrialMakeStagingTest extends TestCase
{
    private const PLUGIN = 'src/Plugins/Carts/Carts.php';
    private const TEST = 'tests/Plugins/Carts/CheckoutTest.php';
    private const PATHS = ['src/Plugins/Carts', 'tests/Plugins/Carts'];
    private const CONTROLLER = [
        'what' => 'controller', 'plugin' => 'Carts', 'name' => 'CartsController',
        'route' => '/carts', 'methods' => 'POST', 'returns' => 'data',
    ];
    private const NEW_TEST = ['what' => 'test', 'plugin' => 'Carts', 'name' => 'CheckoutTest'];

    private string $root;
    private TrialWorkspace $ws;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create();
        TinyHouse::plugin($this->root, 'Carts');
        file_put_contents($this->root . '/config/boot.php', '<?php touch(dirname(__DIR__) . "/boot-called");');
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    private function open(string $file = self::PLUGIN): void
    {
        $path = $this->root . '/' . $file;
        if (!is_file($path)) {
            mkdir(dirname($path), 0o700, true);
            file_put_contents($path, '<?php');
        }
        $this->ws = TrialWorkspace::materialize($this->root, 'w1111222233334444', dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        TrialWriteBoundary::trialBinds($this->ws, self::PATHS);
        // The runner mounts vendor later. Detect even a request to load the copy on the host.
        file_put_contents($this->ws->copy . '/vendor/autoload.php', '<?php touch(dirname(__DIR__) . "/boot-called");');
    }

    /** @param array<string, mixed> $args */
    private function begin(string $operation, array $args): TrialStagingAttribution
    {
        $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $this->ws->copy, $operation, $args);
        $step = TrialStagingAttribution::begin($this->ws, $attempt, self::PATHS);
        self::assertNotNull($step);

        return $step;
    }

    /** @param array<string, mixed> $output */
    private function complete(TrialStagingAttribution $step, array $output): void
    {
        $run = new TrialRun(0, $output, TrialStagingStep::nativeOutput($output), '', TrialWriteBoundary::PLUGIN_BOUNDS, $this->ws->diff());
        self::assertTrue($step->complete($run));
    }

    /** Exercise the host's start and finish witnesses without executing generated code. */
    private function stage(string $file, bool $active = false): void
    {
        $namespace = ImplementationBody::namespaceFor($file);
        $name = basename($file, '.php');
        $args = ['plugin' => 'Carts', 'class' => $namespace . '\\' . $name];
        $source = $file === self::PLUGIN ? TinyHouse::pluginSource('Carts') . "\n"
            : "<?php\ndeclare(strict_types=1);\nnamespace {$namespace};\nfinal class {$name} {}\n";
        $hash = hash('sha256', $source);
        $part = $file . '.milpa-part';
        $start = $this->begin('implement', $args + ['mode' => 'start', 'content' => $source]);
        file_put_contents($this->ws->copy . '/' . $part, $source);
        $this->complete($start, [
            'ok' => true, 'file' => $file, 'partial' => 'draft', 'staging' => $part, 'sha256' => $hash,
        ]);
        if ($active) {
            return;
        }

        $finish = $this->begin('implement', $args + ['mode' => 'finish']);
        unlink($this->ws->copy . '/' . $part);
        file_put_contents($this->ws->copy . '/' . $file, $source);
        $this->complete($finish, [
            'ok' => true, 'file' => $file, 'class' => $args['class'], 'verified' => 'syntax, strict_types, class, namespace',
            'staging_cleanup' => [
                'schema' => 'milpa.staging-cleanup/v1', 'action' => 'consumed', 'staging' => $part,
                'before_sha256' => $hash, 'landed_sha256' => $hash, 'deleted' => true,
            ],
        ]);
    }

    private function generator(): MakeHandler
    {
        return new MakeHandler(new RootResolver($this->ws->copy), static fn (): null => null, static fn (): array => []);
    }

    /** @param array<string, mixed> $args */
    private function assertBlocked(array $args, bool $throughRunner = false): void
    {
        $diff = $this->ws->diff();
        $before = TrialPromotionStagingGuard::state($this->ws, $diff)->project();
        self::assertNotSame('pending_corrupt', $before['staging_state']);
        $path = $this->ws->baseDirectory() . '/staging-attribution.json';
        $bytes = file_get_contents($path);
        $inode = fileinode($path);
        try {
            if ($throughRunner) {
                (new TrialRunner())->run($this->ws, 'make', $args, self::PATHS);
            } else {
                $this->begin('make', $args);
            }
            self::fail('The host admitted a conflicting plan.');
        } catch (TrialStagingRefusal $refusal) {
            self::assertSame($before, $refusal->state->project());
            $result = $refusal->result();
            self::assertFalse($result['ok']);
            self::assertFalse($result['applied']);
            self::assertSame($before, array_diff_key($result, array_flip(['ok', 'error', 'applied'])));
            self::assertStringContainsString('workspace=new', $refusal->getMessage());
        }
        clearstatcache(true, $path);
        self::assertSame($inode, fileinode($path));
        self::assertSame($bytes, file_get_contents($path));
        self::assertSame($diff, $this->ws->diff());
        self::assertSame($before, TrialPromotionStagingGuard::state($this->ws, $diff)->project());
        self::assertFileDoesNotExist($this->ws->copy . '/boot-called');
    }

    /** @return iterable<string, array{array<string, mixed>, string, bool}> */
    public static function collisions(): iterable
    {
        $fields = ['fields' => 'title:string,visible:bool', 'public_when' => 'visible'];
        $page = ['route' => '/products', 'entity' => 'Item'] + $fields;
        $plans = [
            'controller' => [self::CONTROLLER, self::PLUGIN],
            'entity' => [['what' => 'entity', 'name' => 'Item'] + $fields, self::PLUGIN],
            'crud' => [['what' => 'crud', 'name' => 'Item'] + $fields, self::PLUGIN],
            'resource' => [['what' => 'resource', 'name' => 'Item'] + $fields, self::PLUGIN],
            'service' => [['what' => 'service', 'name' => 'Cashier'], self::PLUGIN],
            'operation' => [['what' => 'operation', 'name' => 'CheckOut'], self::PLUGIN],
            'tool' => [['what' => 'tool', 'name' => 'Quote'], self::PLUGIN],
            'page' => [['what' => 'page', 'name' => 'products'] + $page, self::PLUGIN],
            'page via controller' => [['what' => 'controller', 'name' => 'ProductsController', 'returns' => 'page'] + $page, self::PLUGIN],
            'plugin' => [['what' => 'plugin', 'name' => 'Carts', 'force' => true], self::PLUGIN],
            'migration' => [['what' => 'migration', 'name' => 'AddCart', 'force' => true], 'src/Plugins/Carts/Migrations/AddCart.php'],
            'job' => [['what' => 'job', 'name' => 'Sync', 'force' => true], 'src/Plugins/Carts/Jobs/Sync.php'],
            'test' => [self::NEW_TEST + ['force' => true], self::TEST],
            'last service' => [['what' => 'resource', 'name' => 'Item', 'force' => true] + $fields, 'src/Plugins/Carts/Services/ItemService.php'],
        ];
        foreach ($plans as $label => [$args, $file]) {
            foreach (['active' => true, 'cleaned' => false] as $state => $active) {
                yield $state . ' ' . $label => [$args + ['plugin' => 'Carts'], $file, $active];
            }
        }
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('collisions')]
    public function testEveryPlannedWriteIsCheckedBeforePending(array $args, string $file, bool $active): void
    {
        $this->open($file);
        $this->stage($file, $active);
        $plan = $this->generator()->handle(['dry_run' => true] + $args);
        self::assertTrue($plan['ok'], $plan['error'] ?? '');
        $paths = array_column($plan['files'], 'path');
        self::assertTrue(in_array($file, $paths, true) || in_array($this->ws->copy . '/' . $file, $paths, true));

        $this->assertBlocked($args);
    }

    public function testOnlyABooleanPreviewMayPassAConflict(): void
    {
        $this->open();
        $this->stage(self::PLUGIN, true);
        $this->assertBlocked(self::CONTROLLER + ['dry_run' => 'true']);
        $this->assertBlocked(self::CONTROLLER + ['dry_run' => false]);
        $preview = self::CONTROLLER + ['dry_run' => true];
        $before = $this->ws->diff();
        $this->complete($this->begin('make', $preview), $this->generator()->handle($preview));
        self::assertSame($before, $this->ws->diff());
    }

    public function testBothPairsStayProtectedInAMixedTrial(): void
    {
        $this->open(self::TEST);
        $this->stage(self::PLUGIN);
        $this->stage(self::TEST, true);
        self::assertSame('active_composable', TrialPromotionStagingGuard::state($this->ws, $this->ws->diff())->name);

        $this->assertBlocked(self::NEW_TEST + ['force' => true]);
        $this->assertBlocked(self::CONTROLLER);
    }

    public function testAnAmbiguousPlanPathKeepsTheLastVerifiedState(): void
    {
        $this->open();
        $this->stage(self::PLUGIN);
        $map = ['autoload' => ['psr-4' => ['App\\' => 'src/../src/']]];
        file_put_contents($this->ws->copy . '/composer.json', json_encode($map, JSON_THROW_ON_ERROR));
        $args = ['what' => 'job', 'plugin' => 'Carts', 'name' => 'Sync'];
        $plan = $this->generator()->handle($args + ['dry_run' => true]);
        self::assertTrue($plan['ok']);
        self::assertStringContainsString('/../', $plan['files'][0]['path']);

        $this->assertBlocked($args);
    }

    public function testAnIndependentWriteMayProceedEvenWithForce(): void
    {
        $this->open('src/Plugins/Carts/Jobs/Sync.php');
        $this->stage(self::PLUGIN);
        $args = ['what' => 'job', 'plugin' => 'Carts', 'name' => 'Sync', 'force' => true];
        $step = $this->begin('make', $args);
        $output = $this->generator()->handle($args + ['no_verify' => true]);
        self::assertTrue($output['ok']);
        self::assertSame('overwritten', $output['files'][0]['action']);
        $this->complete($step, $output);
        self::assertFileExists($this->ws->copy . '/src/Plugins/Carts/Jobs/Sync.php');
        self::assertTrue(TrialPromotionStagingGuard::state($this->ws, $this->ws->diff())->promotable());
    }

    public function testO10CanPromoteAfterTheControllerWouldMergeIntoTheFinishedPlugin(): void
    {
        $this->open();
        $this->stage(self::PLUGIN);
        $register = $this->begin('plugins.register', ['name' => 'Carts']);
        TinyHouse::register($this->ws->copy, 'Carts');
        $this->complete($register, ['ok' => true]);

        $test = $this->begin('make', self::NEW_TEST);
        $cwd = getcwd();
        self::assertIsString($cwd);
        try {
            chdir($this->ws->copy);
            $output = $this->generator()->handle(self::NEW_TEST + ['no_verify' => true]);
        } finally {
            chdir($cwd);
        }
        self::assertTrue($output['ok']);
        $this->complete($test, $output);
        self::assertFileExists($this->ws->copy . '/' . self::TEST);
        $this->stage(self::TEST);

        $diff = $this->ws->diff();
        $before = TrialPromotionStagingGuard::state($this->ws, $diff)->project();
        self::assertSame('cleaned', $before['staging_state']);
        self::assertSame($diff, $before['diff'] ?? null);
        $action = $before['to_apply'] ?? self::fail('The finished copy must be promotable.');
        self::assertSame('sandbox:promote', $action['operation']);
        $this->assertBlocked(self::CONTROLLER, true);
        self::assertFileDoesNotExist($this->ws->copy . '/src/Plugins/Carts/Controllers/CartsController.php');

        $promote = (new TrialOperations(new DIContainer(), root: $this->root, bootProbe: null))->operations()[0];
        self::assertIsCallable($promote->handler);
        $result = ($promote->handler)($action['arguments']);
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertCount(3, $diff);
        foreach ($diff as $file => $change) {
            self::assertSame($change['sha256'], hash_file('sha256', $this->root . '/' . $file));
        }
    }
}
