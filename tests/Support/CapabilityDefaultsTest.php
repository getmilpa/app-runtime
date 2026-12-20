<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\CapabilityDefaults;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Command\Operation;
use Milpa\Eventing\EventDispatcher;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Jobs\FileIdempotencyStore;
use Milpa\Jobs\FileJobStore;
use Milpa\Jobs\IdempotencyStoreInterface;
use Milpa\Jobs\JobEnvelope;
use Milpa\Jobs\JobStoreInterface;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Runtime\Kernel;
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationInterface;
use Milpa\Sql\MigrationProviderInterface;
use Milpa\Sql\MigrationRunner;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlDisabledException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CapabilityDefaultsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-defaults-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/config', 0o700, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testBootDoesNotReadDeclarationsOrCreateStorage(): void
    {
        $this->config('migrations', 'throw new \LogicException("premature migration discovery");');
        $this->config('http', 'throw new \LogicException("premature HTTP discovery");');
        $container = $this->boot();
        $database = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(PdoConnection::class, $database);
        self::assertFalse($database->isConnected());
        self::assertInstanceOf(MigrationProviderInterface::class, $container->get(MigrationProviderInterface::class));
        $source = $container->get(OpenApiSourceInterface::class);
        self::assertSame(['title' => 'Milpa App', 'version' => '0.1.0'], $source->info()->toInfoArray());
        self::assertSame([], $source->routes());
        $jobs = $container->get(JobStoreInterface::class);
        self::assertInstanceOf(FileJobStore::class, $jobs);
        self::assertSame(0, $jobs->pendingCount());
        self::assertSame([], $jobs->deadLetters());
        $keys = $container->get(IdempotencyStoreInterface::class);
        self::assertInstanceOf(FileIdempotencyStore::class, $keys);
        self::assertSame([], $keys->all());
        self::assertDirectoryDoesNotExist($this->root . '/var');

        $jobs->enqueue(self::job());
        $keys->record('key', 'job', 1);
        self::assertFileExists($this->root . '/var/jobs/queue.json');
        self::assertFileExists($this->root . '/var/jobs/idempotency.json');
    }

    public function testBootAndPluginBindingsWinIndependentlyEvenOverInvalidDefaults(): void
    {
        $this->config('app', "return ['sql' => 'invalid', 'jobs' => ['queue' => '']];");
        $container = $this->boot([CapabilityFixture::class], <<<'PHP'
            $db = \Milpa\Sql\PdoConnection::fromConfig(\Milpa\Sql\SqlConfig::sqliteMemory());
            $container->registerService(\Milpa\Sql\ConnectionInterface::class, $db);
            $container->registerService('explicit', $db);
            PHP);
        self::assertSame($container->get('explicit'), $container->get(ConnectionInterface::class));
        self::assertSame($container->get('plugin.store'), $container->get(JobStoreInterface::class));
        self::assertTrue($container->has(IdempotencyStoreInterface::class));
        self::assertTrue($container->has(MigrationProviderInterface::class));
        self::assertDirectoryDoesNotExist($this->root . '/var');
    }

    public function testCustomPathsAndSqlOptionsSurviveBoot(): void
    {
        $this->config('app', <<<'PHP'
            return [
                'jobs' => ['queue' => __DIR__ . '/queue', 'idempotency' => __DIR__ . '/keys'],
                'sql' => ['dsn' => 'sqlite::memory:', 'enabled' => false],
            ];
            PHP);
        $container = $this->boot();
        $container->get(JobStoreInterface::class)->enqueue(self::job());
        $container->get(IdempotencyStoreInterface::class)->record('key', 'job', 1);
        self::assertFileExists($this->root . '/config/queue');
        self::assertFileExists($this->root . '/config/keys');
        self::assertDirectoryDoesNotExist($this->root . '/var');
        $this->expectException(SqlDisabledException::class);
        $container->get(ConnectionInterface::class)->query('SELECT 1');
    }

    public function testAnInvalidExplicitSqlConfigCannotRedirectWritesToTheDefaultDatabase(): void
    {
        $this->config('app', "return ['sql' => false];");
        $this->expectException(\InvalidArgumentException::class);
        $this->boot();
    }

    public function testOnlyBootedProvidersAndExplicitMigrationsContribute(): void
    {
        $container = $this->boot([CapabilityFixture::class]);
        $provider = $container->get(MigrationProviderInterface::class);
        self::assertSame(['plugin'], self::versions($provider));
        $this->config('migrations', 'return [new \\' . FixtureMigration::class . '("explicit"), \\' . FixtureMigration::class . '::class];');
        $list = $provider->migrations();
        self::assertSame(['plugin', 'explicit', 'class'], self::versions($provider));
        $runner = new MigrationRunner($container->get(ConnectionInterface::class));
        self::assertSame(['class', 'explicit', 'plugin'], $runner->status($list)->pending);
        self::assertDirectoryDoesNotExist($this->root . '/var');
        self::assertSame(['class', 'explicit', 'plugin'], $runner->migrate($list)->executed);
        self::assertFileExists($this->root . '/var/app.sqlite');
        self::assertSame(['plugin', 'explicit', 'class'], $runner->rollback($list, 3)->rolledBack);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidLists(): iterable
    {
        yield 'scalar' => ['false'];
        yield 'map' => ['["first" => \\' . FixtureMigration::class . '::class]'];
        yield 'missing' => ['["MissingMigration"]'];
        yield 'wrong class' => ['[\stdClass::class]'];
        yield 'wrong object' => ['[new \stdClass()]'];
        yield 'abstract' => ['[\\' . AbstractMigration::class . '::class]'];
        yield 'required argument' => ['[\\' . RequiredMigration::class . '::class]'];
    }

    #[DataProvider('invalidLists')]
    public function testInvalidMigrationDeclarationsFailWhenRead(string $invalid): void
    {
        $this->config('migrations', 'return ' . $invalid . ';');
        $provider = $this->boot()->get(MigrationProviderInterface::class);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('config/migrations.php');
        $provider->migrations();
    }

    public function testOpenApiSelectsOnlyHttpOperationsByNameOrExplicitWildcard(): void
    {
        $this->config('app', "return ['app' => ['name' => 'Ledger', 'version' => '2.3']];");
        $source = $this->boot([CapabilityFixture::class])->get(OpenApiSourceInterface::class);
        self::assertSame(['title' => 'Ledger', 'version' => '2.3'], $source->info()->toInfoArray());
        self::assertSame([], $source->operations());
        $this->config('http', "return ['expose' => ['status', 'local', 'missing', 'status']];");
        self::assertSame(['status'], array_column($source->operations(), 'name'));
        $this->config('http', "return ['expose' => ['*']];");
        self::assertSame(['status', 'details'], array_column($source->operations(), 'name'));
        self::assertSame([], $source->routes());
        $this->config('http', "return ['expose' => ['*', 1]];");
        $this->expectException(\InvalidArgumentException::class);
        $source->operations();
    }

    public function testVetoedPluginSuppliesNeitherMigrationsNorHttpOperations(): void
    {
        $dispatcher = new EventDispatcher(new NullLogger());
        $dispatcher->subscribe('plugin.booting', static function (string $event, array $payload): void {
            $payload['slot']->stop();
        });
        $this->config('http', "return ['expose' => ['*']];");
        $kernel = Kernel::boot(['root' => $this->root, 'plugins' => [CapabilityFixture::class], 'dispatcher' => $dispatcher]);
        self::assertCount(1, $kernel->plugins());
        self::assertSame([], $kernel->bootedPluginNames());
        CapabilityDefaults::wire($kernel, []);
        $container = $kernel->container();
        self::assertSame([], $container->get(MigrationProviderInterface::class)->migrations());
        self::assertSame([], $container->get(OpenApiSourceInterface::class)->operations());
        self::assertFalse($container->has('plugin.store'));
    }

    /** @param list<class-string<PluginInterface>> $plugins */
    private function boot(array $plugins = [], string $registration = ''): DIContainerInterface
    {
        $this->config('boot', '$container = new \Milpa\Container\DIContainer();' . $registration
            . 'return ["container" => $container, "plugins" => ' . var_export($plugins, true) . '];');

        return AppKernel::boot($this->root)->container();
    }

    private function config(string $key, string $body): void
    {
        file_put_contents($this->root . '/config/' . $key . '.php', '<?php ' . $body);
    }

    /** @return list<string> */
    private static function versions(MigrationProviderInterface $provider): array
    {
        return array_map(static fn (MigrationInterface $m): string => $m->version(), $provider->migrations());
    }

    private static function job(): JobEnvelope
    {
        return new JobEnvelope('job', 'test', 1, [], 'key', 0, 3, 1, 1);
    }
}

#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'CapabilityFixture', type: 'Service')]
final class CapabilityFixture implements PluginInterface, MigrationProviderInterface, CommandProvider
{
    public function __construct(private DIContainerInterface $container)
    {
    }

    public function boot(): void
    {
        $store = new FileJobStore('unused.json');
        $this->container->registerService(JobStoreInterface::class, $store);
        $this->container->registerService('plugin.store', $store);
    }

    public function migrations(): array
    {
        return [new FixtureMigration('plugin')];
    }

    public function operations(): array
    {
        return [
            new Operation('status', 'Public', static fn () => [], surfaces: ['http']),
            new Operation('local', 'Local', static fn () => [], surfaces: ['cli']),
            new Operation('details', 'Details', static fn () => [], surfaces: ['http']),
        ];
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }
}

abstract class AbstractMigration implements MigrationInterface
{
    public function description(): string
    {
        return 'Fixture migration';
    }

    public function up(ConnectionInterface $db): void
    {
        $db->execute('CREATE TABLE test_' . $this->version() . ' (id INTEGER)');
    }

    public function down(ConnectionInterface $db): void
    {
        $db->execute('DROP TABLE test_' . $this->version());
    }
}

final class FixtureMigration extends AbstractMigration
{
    public function __construct(private string $name = 'class')
    {
    }

    public function version(): string
    {
        return $this->name;
    }
}

final class RequiredMigration extends AbstractMigration
{
    public function __construct(private string $name)
    {
    }

    public function version(): string
    {
        return $this->name;
    }
}
