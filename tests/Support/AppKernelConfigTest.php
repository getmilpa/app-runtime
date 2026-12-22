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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\HouseMigrations;
use Milpa\AppRuntime\Support\HouseOpenApiSource;
use Milpa\Jobs\FileIdempotencyStore;
use Milpa\Jobs\FileJobStore;
use Milpa\Jobs\IdempotencyStoreInterface;
use Milpa\Jobs\JobStoreInterface;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationProviderInterface;
use Milpa\Sql\PdoConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class AppKernelConfigTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-config-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o700, true);
        mkdir($this->root . '/.milpa', 0o700);
        file_put_contents($this->root . '/config/boot.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/reads', 'B', FILE_APPEND);
            $config = ['local' => true];
            return ['container' => new \Milpa\Container\DIContainer(), 'plugins' => []];
            PHP);
        file_put_contents($this->root . '/config/app.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/reads', 'A', FILE_APPEND);
            return ['app' => ['name' => 'Fixture', 'debug' => false], 'live' => ['secret' => 'original']];
            PHP);
        file_put_contents($this->root . '/.milpa/agent.json', '{"app":{"debug":true},"live":{"secret":"machine"}}');
        file_put_contents($this->root . '/.milpa/secrets.json', '{"live":{"secret":"private-fixture"}}');
    }

    protected function tearDown(): void
    {
        foreach (['config', '.milpa'] as $dir) {
            foreach (glob($this->root . '/' . $dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->root . '/' . $dir);
        }
        rmdir($this->root);
    }

    public function testReadBeforeBootPreservesConfigurationAndAllDefaultBindings(): void
    {
        $snapshot = AppKernel::config($this->root);
        self::assertSame('A', file_get_contents($this->root . '/config/reads'));
        self::assertSame(['app' => ['name' => 'Fixture', 'debug' => true], 'live' => ['secret' => 'private-fixture']], $snapshot);
        $logger = new NullLogger();
        $early = AppKernel::boot($this->root, $logger, $snapshot);
        self::assertSame($logger, $early->container()->get(LoggerInterface::class));
        $normal = AppKernel::boot($this->root);
        self::assertSame('ABBA', file_get_contents($this->root . '/config/reads'));
        foreach ([$normal, $early] as $kernel) {
            $container = $kernel->container();
            self::assertSame($kernel, $container->get(Kernel::class));
            self::assertSame($snapshot, $container->get(Config::class)->all());
            self::assertInstanceOf(PdoConnection::class, $container->get(ConnectionInterface::class));
            self::assertInstanceOf(HouseMigrations::class, $container->get(MigrationProviderInterface::class));
            self::assertInstanceOf(FileJobStore::class, $container->get(JobStoreInterface::class));
            self::assertInstanceOf(FileIdempotencyStore::class, $container->get(IdempotencyStoreInterface::class));
            $api = $container->get(OpenApiSourceInterface::class);
            self::assertInstanceOf(HouseOpenApiSource::class, $api);
            self::assertSame('Fixture', $api->info()->toInfoArray()['title']);
        }
    }

    public function testPassingASnapshotReadsNeitherTheSettingsNorEitherOverlayAgain(): void
    {
        $snapshot = AppKernel::config($this->root);
        file_put_contents($this->root . '/config/app.php', '<?php throw new \LogicException("read twice");');
        file_put_contents($this->root . '/.milpa/agent.json', '{"app":{"debug":false}}');
        file_put_contents($this->root . '/.milpa/secrets.json', '{"live":{"secret":"changed"}}');
        foreach ([$snapshot, []] as $config) {
            $kernel = AppKernel::boot($this->root, config: $config);
            self::assertSame($config, $kernel->container()->get(Config::class)->all());
        }
    }

    public function testMissingOrNonArraySettingsStillGetBothOverlays(): void
    {
        unlink($this->root . '/config/app.php');
        $expected = ['app' => ['debug' => true], 'live' => ['secret' => 'private-fixture']];
        self::assertSame($expected, AppKernel::config($this->root));
        file_put_contents($this->root . '/config/app.php', '<?php return false;');
        self::assertSame($expected, AppKernel::config($this->root));
    }
}
