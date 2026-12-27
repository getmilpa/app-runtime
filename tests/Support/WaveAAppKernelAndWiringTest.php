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
use Milpa\AppRuntime\Support\AppRoot;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Auth\Contracts\CredentialVerifier;
use Milpa\Auth\Http\AuthenticateMiddleware;
use Milpa\Command\Effect\Authority;
use Milpa\Container\DIContainer;
use Milpa\Plugin\Contracts\AppRoot as PluginAppRoot;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\Runtime\Support\AppRoot as RuntimeAppRoot;
use Milpa\ToolRuntime\Events\ToolRuntimeEvents;
use Milpa\ToolRuntime\ToolRegistry;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Verifies Wave A boot, HTTP middleware, AppRoot, dispatcher, and declared-catalogue parity
 * in `milpa/app-runtime` (greenhouse decisions/0650).
 */
final class WaveAAppKernelAndWiringTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/milpa-wave-a-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/config', 0o777, true);
        mkdir($this->tempDir . '/.milpa', 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->rmTree($this->tempDir);
    }

    public function testAppKernelAppliesOverlaysWiresSharedDispatcherAndHttpMiddleware(): void
    {
        file_put_contents($this->tempDir . '/config/boot.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            $container = new \Milpa\Container\DIContainer();
            return ['container' => $container, 'plugins' => []];
            PHP);

        file_put_contents($this->tempDir . '/config/app.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            return ['app' => ['name' => 'base']];
            PHP);

        file_put_contents($this->tempDir . '/.milpa/agent.json', json_encode([
            'app' => ['env' => 'staging'],
        ], \JSON_THROW_ON_ERROR));

        file_put_contents($this->tempDir . '/.milpa/secrets.json', json_encode([
            'live' => ['secret' => 's3cr3t-from-overlay'],
        ], \JSON_THROW_ON_ERROR));

        file_put_contents($this->tempDir . '/config/http.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            return [
                'expose' => [],
                'middleware' => [
                    \Milpa\AppRuntime\Tests\Support\WaveAHeaderMiddleware::class,
                ],
            ];
            PHP);

        $kernel = AppKernel::boot($this->tempDir);

        // MachineOverlay and SecretOverlay both landed in Config
        /** @var Config $config */
        $config = $kernel->container()->get(Config::class);
        self::assertSame('base', $config->get('app.name'));
        self::assertSame('staging', $config->get('app.env'));
        self::assertSame('s3cr3t-from-overlay', $config->get('live.secret'));

        // Kernel is registered in container
        self::assertSame($kernel, $kernel->container()->get(Kernel::class));

        // ToolRegistry shares the kernel's EventDispatcher
        $executed = [];
        $kernel->dispatcher()->subscribe(ToolRuntimeEvents::TOOL_EXECUTED, static function (string $event) use (&$executed): void {
            $executed[] = $event;
        });
        $registry = $kernel->toolRegistry();
        self::assertInstanceOf(ToolRegistry::class, $registry);
        $registry->register('probe_tool', 'Probe', ['type' => 'object', 'properties' => []], static fn (array $args): array => ['ok' => true]);
        $registry->call('probe_tool', []);
        self::assertSame([ToolRuntimeEvents::TOOL_EXECUTED], $executed);

        // HttpHandler composes AuthenticateMiddleware when CredentialVerifier is wired,
        // plus config/http.php middleware (wrapping 404 too)
        $kernel->container()->registerService(CredentialVerifier::class, $this->createStub(CredentialVerifier::class));
        $kernel->container()->registerService(WaveAHeaderMiddleware::class, new WaveAHeaderMiddleware());
        $stack = AppKernel::httpMiddleware($kernel, new Psr17Factory(), $this->tempDir);
        self::assertCount(3, $stack);
        self::assertInstanceOf(AuthenticateMiddleware::class, $stack[1]);

        $handler = AppKernel::httpHandler($kernel, new Psr17Factory(), $this->tempDir);
        $response = $handler->handle(new ServerRequest('GET', '/not-a-route'));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('applied', $response->getHeaderLine('X-Wave-A'));
    }

    public function testAppRootResolvesRuntimeAppRootAndPluginAppRootBeforeKernelIsRegistered(): void
    {
        $container = new DIContainer();
        $container->registerService(RuntimeAppRoot::class, new RuntimeAppRoot('/tmp/custom-runtime-root'));

        self::assertSame('/tmp/custom-runtime-root', AppRoot::of($container, 'TestCaller'));

        $container2 = new DIContainer();
        $container2->registerService(PluginAppRoot::class, new PluginAppRoot('/tmp/custom-plugin-root'));

        self::assertSame('/tmp/custom-plugin-root', AppRoot::of($container2, 'TestCaller'));
    }

    public function testRebuildingTheCatalogueReadsNewProvidersAndKeepsTheDeclaredOrder(): void
    {
        $container = new DIContainer();
        $kernel = \Milpa\Runtime\Kernel::boot(['root' => $this->tempDir, 'plugins' => [], 'config' => [], 'container' => $container]);
        $before = array_column(Operations::all($kernel, $this->tempDir), 'name');
        $classes = [\Milpa\AppRuntime\Operations\FoundationOperations::class, 'UnavailableProvider', \Milpa\AppRuntime\Operations\RecipeOperations::class];
        file_put_contents($this->tempDir . '/config/operations.php', '<?php return ' . var_export($classes, true) . ';');
        $live = array_column(Operations::all($kernel, $this->tempDir), 'name');
        $web = array_column(Operations::declared($container, [], $this->tempDir), 'name');

        self::assertSame([...$before, ...$web], $live);
        self::assertSame(['recipe:apply', 'recipe:plan', 'recipe:list', 'recipe:try'], array_slice($web, -4));
        self::assertContains('foundation:found', $web);
        self::assertNotContains('recipe:apply', $before);
    }

    public function testOperationsDeclaredResolvesBorrowedCeilingsLikeOperationsAll(): void
    {
        file_put_contents($this->tempDir . '/config/operations.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            return [
                \Milpa\AppRuntime\Operations\FoundationOperations::class,
                \Milpa\AppRuntime\Operations\ConfigOperations::class,
            ];
            PHP);

        $container = new DIContainer();
        $declared = Operations::declared($container, [], $this->tempDir);

        $configSet = null;
        foreach ($declared as $op) {
            if ($op->name === 'config:set') {
                $configSet = $op;
                break;
            }
        }

        self::assertNotNull($configSet);
        self::assertNotNull($configSet->effects);
        // With withBorrowedCeilings(), ConfigOperations borrows from FoundationOperations instead of
        // remaining at its unborrowed maximum Authority::Unknown (parity with Operations::all()).
        self::assertNotSame(Authority::Unknown, $configSet->effects->authority);
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->rmTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

/** @internal */
final class WaveAHeaderMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('X-Wave-A', 'applied');
    }
}
