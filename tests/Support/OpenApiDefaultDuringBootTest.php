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
use Milpa\Command\CommandProvider;
use Milpa\Command\Operation;
use Milpa\Exceptions\ServiceRedefinitionException;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\OpenApi\Http\OpenApiController;
use Milpa\OpenApi\OpenApiInfo;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;
use Milpa\Runtime\Support\AppRoot;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * A house that mounts its OpenAPI document needs the source while its routes are collected, which
 * happens inside Kernel::boot(). The default used to arrive afterwards, so enabling the capability
 * and mounting the route left a house that could not start, nor run the command that unmounts it.
 */
final class OpenApiDefaultDuringBootTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-openapi-boot-' . bin2hex(random_bytes(8));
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

    public function testAHouseThatMountsItsDocumentBootsAndServesTheLiveCatalogue(): void
    {
        $this->config('app', "return ['app' => ['name' => 'Ledger', 'version' => '2.3']];");
        $this->mount("'/openapi.json'", "['ledger:status']");
        $kernel = $this->boot([OpenApiOperationsFixture::class, HttpRoutesFixture::class]);

        $document = $this->document($kernel);
        self::assertSame('3.1.0', $document['openapi']);
        self::assertSame('Ledger', $document['info']['title']);
        self::assertSame('2.3', $document['info']['version']);
        self::assertCount(1, $document['paths']);
        self::assertStringContainsString('ledger', (string) array_key_first($document['paths']));

        // The catalogue is read per request: hiding the operation empties the same document.
        $this->mount("'/openapi.json'", '[]');
        self::assertSame([], $this->document($kernel)['paths']);
        self::assertDirectoryDoesNotExist($this->root . '/var');
    }

    public function testAnOperationDeclaredByAPluginThatBootsLaterStillEntersTheDocument(): void
    {
        $this->mount("'/openapi.json'", "['ledger:status']");
        $kernel = $this->boot([HttpRoutesFixture::class, OpenApiOperationsFixture::class]);
        self::assertCount(1, $this->document($kernel)['paths']);
    }

    public function testTheSourceRegisteredInBootConfigurationIsTheOneServed(): void
    {
        $this->mount("'/openapi.json'");
        $kernel = $this->boot(
            [HttpRoutesFixture::class],
            '$container->registerService(\\' . OpenApiSourceInterface::class . '::class, new \\' . ExplicitSourceFixture::class . '("boot configuration"));',
        );
        self::assertSame('boot configuration', $this->document($kernel)['info']['title']);
        self::assertInstanceOf(ExplicitSourceFixture::class, $kernel->container()->get(OpenApiSourceInterface::class));
    }

    public function testTheSourceOfAPluginThatBootsBeforeTheRoutesIsTheOneServed(): void
    {
        $this->mount("'/openapi.json'");
        $kernel = $this->boot([SourcePluginFixture::class, HttpRoutesFixture::class]);
        self::assertSame('plugin', $this->document($kernel)['info']['title']);
        self::assertInstanceOf(ExplicitSourceFixture::class, $kernel->container()->get(OpenApiSourceInterface::class));
    }

    /** @return iterable<string, array{string|null}> */
    public static function unmounted(): iterable
    {
        yield 'mount switched off' => ["return ['openapi' => false];"];
        yield 'no mount key' => ['return [];'];
        yield 'no http configuration' => [null];
    }

    #[DataProvider('unmounted')]
    public function testAPluginThatBootsAfterTheRoutesKeepsItsSourceWhenNothingIsMounted(?string $http): void
    {
        if ($http !== null) {
            $this->config('http', $http);
        }
        // The dispatcher logs what a listener throws and goes on, so a fault here would only show in the log.
        $log = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $errors = [];

            /** @param array<mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === LogLevel::ERROR) {
                    $this->errors[] = (string) $message;
                }
            }
        };
        $container = $this->boot([HttpRoutesFixture::class, SourcePluginFixture::class], logger: $log)->container();
        self::assertInstanceOf(ExplicitSourceFixture::class, $container->get(OpenApiSourceInterface::class));
        self::assertFalse($container->has('fixture.openapi.mounted'));
        self::assertSame([], $log->errors);
    }

    public function testAPluginThatBootsAfterTheRoutesCannotSilentlyReplaceTheSourceBeingServed(): void
    {
        $this->mount("'/openapi.json'");
        $this->expectException(ServiceRedefinitionException::class);
        $this->expectExceptionMessage(OpenApiSourceInterface::class);
        $this->boot([HttpRoutesFixture::class, SourcePluginFixture::class]);
    }

    public function testAMountedDocumentDoesNotFillTheContractForOtherPlugins(): void
    {
        $this->mount("'/openapi.json'");
        $container = $this->boot([OpenApiOperationsFixture::class, SourcePluginFixture::class])->container();
        self::assertInstanceOf(ExplicitSourceFixture::class, $container->get(OpenApiSourceInterface::class));
    }

    public function testAMalformedMountStillRefusesToBoot(): void
    {
        $this->mount("'openapi.json'");
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must start with "/"');
        $this->boot([HttpRoutesFixture::class]);
    }

    public function testAKernelStartedWithoutTheDefaultsStillRefusesTheMount(): void
    {
        $this->mount("'/openapi.json'");
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No OpenAPI source is registered.');
        Kernel::boot(['root' => $this->root, 'plugins' => [HttpRoutesFixture::class]]);
    }

    public function testTheSourceDescribesTheHouseButRefusesTheCatalogueUntilTheKernelIsReady(): void
    {
        $this->mount("'/openapi.json'", "['ledger:status']");
        $container = $this->boot([OpenApiOperationsFixture::class, HttpRoutesFixture::class, EagerReaderFixture::class])->container();
        self::assertSame(['Milpa App'], $container->get('fixture.title')->getArrayCopy());
        $refusal = $container->get('fixture.refusal');
        self::assertInstanceOf(\LogicException::class, $refusal);
        self::assertStringContainsString('kernel', $refusal->getMessage());

        self::assertSame(['ledger:status'], array_column($container->get(OpenApiSourceInterface::class)->operations(), 'name'));
    }

    /** @param list<class-string<PluginInterface>> $plugins */
    private function boot(array $plugins, string $registration = '', ?LoggerInterface $logger = null): Kernel
    {
        $this->config('boot', '$container = new \Milpa\Container\DIContainer();' . $registration
            . 'return ["container" => $container, "plugins" => ' . var_export($plugins, true) . '];');

        return AppKernel::boot($this->root, $logger);
    }

    private function mount(string $path, string $expose = '[]'): void
    {
        $this->config('http', "return ['expose' => {$expose}, 'openapi' => {$path}];");
    }

    private function config(string $key, string $body): void
    {
        file_put_contents($this->root . '/config/' . $key . '.php', '<?php ' . $body);
    }

    /** @return array{openapi: string, info: array{title: string, version: string}, paths: array<string, mixed>} */
    private function document(Kernel $kernel): array
    {
        $response = AppKernel::httpHandler($kernel, new Psr17Factory(), $this->root)->handle(new ServerRequest('GET', '/openapi.json'));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));

        return json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
    }
}

abstract class OpenApiPluginFixture implements PluginInterface
{
    public function __construct(protected readonly DIContainerInterface $container)
    {
    }

    public function boot(): void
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

/** Mounts the document the way the application skeleton does, under the plugin name the skeleton declares. */
#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'OperationsHttp', type: 'Web')]
final class HttpRoutesFixture extends OpenApiPluginFixture implements RouteProviderInterface
{
    /** @return list<Route> */
    public function routes(): array
    {
        $file = $this->container->get(AppRoot::class)->path . '/config/http.php';
        $http = is_file($file) ? require $file : [];
        $path = $http['openapi'] ?? false;
        if ($path === false) {
            return [];
        }
        if (!$this->container->has(OpenApiSourceInterface::class)) {
            throw new \RuntimeException('No OpenAPI source is registered.');
        }
        $route = OpenApiController::route($path);
        $this->container->registerService(OpenApiController::class, new OpenApiController(
            $this->container->get(OpenApiSourceInterface::class),
            new Psr17Factory(),
        ));
        $this->container->registerService('fixture.openapi.mounted', new \stdClass());

        return [$route];
    }
}

#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'OpenApiOperationsFixture', type: 'Service')]
final class OpenApiOperationsFixture extends OpenApiPluginFixture implements CommandProvider
{
    public function operations(): array
    {
        return [
            new Operation('ledger:status', 'Public', static fn () => [], surfaces: ['http']),
            new Operation('ledger:close', 'Not exposed', static fn () => [], surfaces: ['http']),
        ];
    }
}

#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'SourcePluginFixture', type: 'Service')]
final class SourcePluginFixture extends OpenApiPluginFixture
{
    public function boot(): void
    {
        $this->container->registerService(OpenApiSourceInterface::class, new ExplicitSourceFixture('plugin'));
    }
}

#[PluginMetadata(version: '1.0.0', author: 'Tests', site: 'https://example.test', name: 'EagerReaderFixture', type: 'Service')]
final class EagerReaderFixture extends OpenApiPluginFixture
{
    public function boot(): void
    {
        $source = $this->container->get(OpenApiSourceInterface::class);
        $this->container->registerService('fixture.title', new \ArrayObject([$source->info()->title]));
        try {
            $source->operations();
        } catch (\LogicException $refusal) {
            $this->container->registerService('fixture.refusal', $refusal);
        }
    }
}

final readonly class ExplicitSourceFixture implements OpenApiSourceInterface
{
    public function __construct(private string $title)
    {
    }

    public function info(): OpenApiInfo
    {
        return new OpenApiInfo($this->title, '9.9.9');
    }

    public function operations(): array
    {
        return [];
    }

    public function routes(): array
    {
        return [];
    }
}
