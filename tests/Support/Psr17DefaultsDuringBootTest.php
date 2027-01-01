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
use Milpa\Attributes\PluginMetadata;
use Milpa\Exceptions\ServiceRedefinitionException;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A plugin, a controller and a middleware can ask for the PSR-17 factories of a house that wired none
 * (getmilpa/framework#289).
 *
 * The runtime has always required nyholm/psr7 and built its factory to dispatch HTTP, and the container answered
 * `ServiceNotFoundException` to whoever asked for the same thing by its interface.
 */
final class Psr17DefaultsDuringBootTest extends TestCase
{
    private const FACTORIES = [
        ResponseFactoryInterface::class,
        StreamFactoryInterface::class,
        ServerRequestFactoryInterface::class,
        UriFactoryInterface::class,
        UploadedFileFactoryInterface::class,
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-psr17-boot-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/config', 0o700, true);
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/config/boot.php');
        rmdir($this->root . '/config');
        rmdir($this->root);
    }

    public function testEveryFactoryIsTheSameOneInAHouseThatBoundNone(): void
    {
        $container = $this->boot([])->container();

        $shared = $container->get(ResponseFactoryInterface::class);
        self::assertInstanceOf(Psr17Factory::class, $shared);
        foreach (self::FACTORIES as $factory) {
            self::assertSame($shared, $container->get($factory), $factory);
        }
    }

    public function testAPluginAMiddlewareAndAControllerReceiveThemWithNoWiring(): void
    {
        $kernel = $this->boot([FactoriesPluginFixture::class]);

        self::assertInstanceOf(StreamFactoryInterface::class, $kernel->container()->get('fixture.factory.during.boot'), 'asked for inside boot()');
        $response = AppKernel::httpHandler($kernel, new Psr17Factory(), $this->root)->handle(new ServerRequest('GET', '/hello'));
        self::assertSame(203, $response->getStatusCode());
        self::assertSame('written by the injected factories', (string) $response->getBody());
        self::assertSame('injected', $response->getHeaderLine('X-Middleware'));
    }

    /** One binding is replaced, and only that one: the other four are still filled. */
    public function testAFactoryBoundInBootConfigurationIsKeptAndTheOthersAreFilled(): void
    {
        $container = $this->boot([], ResponseFactoryInterface::class)->container();

        self::assertInstanceOf(ExplicitResponseFactoryFixture::class, $container->get(ResponseFactoryInterface::class));
        foreach (array_diff(self::FACTORIES, [ResponseFactoryInterface::class]) as $factory) {
            self::assertInstanceOf(Psr17Factory::class, $container->get($factory), $factory);
        }
    }

    /** What a plugin had to write while nobody bound them keeps working. */
    public function testAPluginThatBindsTheSameFactoryItselfStillBoots(): void
    {
        $kernel = $this->boot([SameFactoryPluginFixture::class]);

        self::assertContains('SameFactory', $kernel->bootedPluginNames());
        self::assertInstanceOf(Psr17Factory::class, $kernel->container()->get(ResponseFactoryInterface::class));
    }

    /**
     * The cost of having them during every `boot()`: the container redefines nothing, so a plugin is too late to
     * bring another implementation, and is told which two collided. `config/boot.php` is where it goes.
     */
    public function testAPluginThatBindsAnotherImplementationIsRefusedByNameUnlessBootConfigurationBoundItFirst(): void
    {
        $bound = $this->boot([AnotherFactoryPluginFixture::class], ResponseFactoryInterface::class);
        self::assertContains('AnotherFactory', $bound->bootedPluginNames());

        $this->expectException(ServiceRedefinitionException::class);
        $this->expectExceptionMessageMatches('/ResponseFactoryInterface.*Psr17Factory.*ExplicitResponseFactoryFixture/s');
        $this->boot([AnotherFactoryPluginFixture::class]);
    }

    /**
     * @param list<class-string> $plugins
     * @param class-string|null  $explicit the contract `config/boot.php` binds to its own factory
     */
    private function boot(array $plugins, ?string $explicit = null): Kernel
    {
        $binding = $explicit === null ? '' : '$container->registerService(\\' . $explicit . '::class, new \\' . ExplicitResponseFactoryFixture::class . '());';
        file_put_contents($this->root . '/config/boot.php', '<?php $container = new \\Milpa\\Container\\DIContainer();' . $binding
            . 'return ["container" => $container, "plugins" => ' . var_export($plugins, true) . '];');

        return AppKernel::boot($this->root);
    }
}

final class ExplicitResponseFactoryFixture implements ResponseFactoryInterface
{
    public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
    {
        return new Response($code, ['X-Factory' => 'explicit']);
    }
}

abstract class FactoryPluginFixture implements PluginInterface
{
    public function __construct(protected readonly DIContainerInterface $container)
    {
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

#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'Factories', type: 'Web')]
final class FactoriesPluginFixture extends FactoryPluginFixture implements RouteProviderInterface
{
    public function boot(): void
    {
        $this->container->registerService('fixture.factory.during.boot', $this->container->get(StreamFactoryInterface::class));
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return [new Route('/hello', HttpMethod::GET, 'hello', [FactoriesMiddlewareFixture::class], new HandlerReference(FactoriesControllerFixture::class, 'hello'))];
    }
}

#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'SameFactory', type: 'Web')]
final class SameFactoryPluginFixture extends FactoryPluginFixture
{
    public function boot(): void
    {
        $this->container->registerService(ResponseFactoryInterface::class, new Psr17Factory());
    }
}

#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'AnotherFactory', type: 'Web')]
final class AnotherFactoryPluginFixture extends FactoryPluginFixture
{
    public function boot(): void
    {
        $this->container->registerService(ResponseFactoryInterface::class, new ExplicitResponseFactoryFixture());
    }
}

final readonly class FactoriesControllerFixture
{
    public function __construct(private ResponseFactoryInterface $responses, private StreamFactoryInterface $streams)
    {
    }

    public function hello(): ResponseInterface
    {
        return $this->responses->createResponse(203)->withBody($this->streams->createStream('written by the injected factories'));
    }
}

final readonly class FactoriesMiddlewareFixture implements MiddlewareInterface
{
    public function __construct(private ResponseFactoryInterface $responses)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $answered = $handler->handle($request);

        return $this->responses->createResponse($answered->getStatusCode())->withBody($answered->getBody())->withHeader('X-Middleware', 'injected');
    }
}
