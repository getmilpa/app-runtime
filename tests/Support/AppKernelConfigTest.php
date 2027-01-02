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

    public function testAnchorsRelativeStoragePathToRootRegardlessOfWorkingDirectory(): void
    {
        mkdir($this->root . '/public', 0o700, true);
        unlink($this->root . '/.milpa/agent.json');
        unlink($this->root . '/.milpa/secrets.json');

        try {
            foreach ([
                ['sqlite', 'var/db/app.sqlite', $this->root . '/var/db/app.sqlite'],
                [' SQLITE ', './var/db/app.sqlite', $this->root . '/var/db/app.sqlite'],
                ['file', '././var/data/app.json', $this->root . '/var/data/app.json'],
                ['FILE', 'var\\db\\nested.sqlite', $this->root . '/var/db/nested.sqlite'],
            ] as [$driver, $rawPath, $expected]) {
                file_put_contents(
                    $this->root . '/config/app.php',
                    '<?php return ' . var_export(['storage' => ['driver' => $driver, 'path' => $rawPath]], true) . ";\n",
                );
                $cfg = AppKernel::config($this->root);
                self::assertSame($expected, $cfg['storage']['path'], "Failed anchoring {$driver}:{$rawPath}");
            }

            // Overlays (MachineOverlay / SecretOverlay) relative storage.path values are also anchored.
            file_put_contents($this->root . '/config/app.php', "<?php return [];\n");
            file_put_contents($this->root . '/.milpa/agent.json', '{"storage":{"driver":"sqlite","path":"./var/db/overlay.sqlite"}}');
            self::assertSame($this->root . '/var/db/overlay.sqlite', AppKernel::config($this->root)['storage']['path']);

            // Subprocess CWD-independence proof: chdir($root . '/public') still anchors to $root/var/db/app.sqlite.
            unlink($this->root . '/.milpa/agent.json');
            file_put_contents(
                $this->root . '/config/app.php',
                "<?php return ['storage' => ['driver' => 'sqlite', 'path' => 'var/db/app.sqlite']];\n",
            );
            $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
            $script = <<<'PHP'
require $argv[1];
$root = $argv[2];
chdir($root . '/public');
$cfg = \Milpa\AppRuntime\Support\AppKernel::config($root);
echo json_encode(['cwd' => getcwd(), 'path' => $cfg['storage']['path']], JSON_THROW_ON_ERROR);
PHP;
            $proc = proc_open(
                [\PHP_BINARY, '-r', $script, $autoload, $this->root],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($proc);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            $exit = proc_close($proc);
            self::assertSame(0, $exit, "subprocess failed: {$stderr}");
            $decoded = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame(realpath($this->root . '/public'), realpath((string) $decoded['cwd']));
            self::assertSame($this->root . '/var/db/app.sqlite', $decoded['path']);
        } finally {
            @rmdir($this->root . '/public');
        }
    }

    public function testLeavesMemoryAbsoluteUriTraversalNonFileDriverAndNonStringStoragePathUntouched(): void
    {
        unlink($this->root . '/.milpa/agent.json');
        unlink($this->root . '/.milpa/secrets.json');

        $untouched = [
            ['sqlite', ':memory:'],
            ['sqlite', ':MEMORY:'],
            ['sqlite', '/tmp/x.sqlite'],
            ['sqlite', '\\\\server\\share\\x.sqlite'],
            ['sqlite', 'C:\\data\\app.sqlite'],
            ['sqlite', 'C:/data/app.sqlite'],
            ['sqlite', 'file:///x'],
            ['sqlite', 'file:test.db?mode=memory'],
            ['sqlite', 'php://memory'],
            ['sqlite', '../escape.sqlite'],
            ['sqlite', 'var/../escape.sqlite'],
            ['sqlite', 'var\\..\\escape.sqlite'],
            ['sqlite', "var/db/app.sqlite\0bad"],
            ['sqlite', '.'],
            ['sqlite', './'],
            ['sqlite', '   '],
            ['mysql', 'var/db/app.sqlite'],
            ['sqlite', 123],
            ['sqlite', null],
            ['sqlite', ['nested']],
        ];

        foreach ($untouched as [$driver, $rawPath]) {
            file_put_contents(
                $this->root . '/config/app.php',
                '<?php return ' . var_export(['storage' => ['driver' => $driver, 'path' => $rawPath]], true) . ";\n",
            );
            $cfg = AppKernel::config($this->root);
            self::assertSame($rawPath, $cfg['storage']['path'], 'Must leave untouched: ' . var_export([$driver, $rawPath], true));
        }
    }
}
