<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\HouseStart;
use Milpa\AppRuntime\Web\ScreenOperations;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\Attributes\PluginMetadata;
use Milpa\Container\DIContainer;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Compare the attributed list, the distinct paths at startup and the actual router order. */
final class RouteVisibilityTest extends TestCase
{
    public function testPluginMetadataAndRouteMultiplicitySurviveEachProjection(): void
    {
        $ops = $this->boot(VisibilityBlog::class);
        $context = $ops->houseContext();
        self::assertSame([[
            'class' => VisibilityBlog::class,
            'name' => 'VisibilityBlog',
            'aliases' => ['Posts'],
        ]], $context['plugins']);
        self::assertSame(['count' => 3, 'paths' => ['/posts', '/', '/posts']], $context['routes']);
        self::assertSame(['count' => 3, 'paths' => ['/', '/posts']], $ops->houseStart()['routes']);
        $rows = $ops->routesList()['routes'];
        self::assertSame(['/', '/posts', '/posts'], array_column($rows, 'path'));
        self::assertSame(['GET', 'GET', 'POST'], array_column($rows, 'method'));
        self::assertSame(['method', 'path', 'name', 'handler', 'middleware', 'plugin'], array_keys($rows[0]));
    }

    #[RequiresMethod(Route::class, 'withHost')]
    public function testEqualPathsOnSeparateSitesStayDistinctInAllThreeViews(): void
    {
        $ops = $this->boot(VisibilitySites::class);
        $targets = [
            ['method' => 'GET', 'path' => '/', 'host' => 'admin.blogs.example'],
            ['method' => 'GET', 'path' => '/', 'host' => '{site}.blogs.example'],
            ['method' => 'GET', 'path' => '/', 'host' => 'editorial.cliente.test'],
            ['method' => 'GET', 'path' => '/health'],
        ];
        $rows = $ops->routesList()['routes'];
        self::assertSame(4, \count($rows));
        $schema = HouseStart::OUTPUT['properties']['routes']['properties']['targets']['items'];
        self::assertSame(['method', 'path'], $schema['required']);
        self::assertSame('string', $schema['properties']['host']['type']);
        self::assertSame(array_column($targets, 'host'), array_column($rows, 'host'));
        self::assertArrayNotHasKey('host', $rows[3]);
        self::assertSame(['count' => 4, 'paths' => ['/', '/health'], 'targets' => $targets], $ops->houseStart()['routes']);
        self::assertSame(['count' => 4, 'paths' => ['/', '/', '/', '/health'], 'targets' => $targets], $ops->houseContext()['routes']);
    }

    public function testAGlobalScreenCollisionNamesTheSpecificHostItWouldHide(): void
    {
        $store = ScreenStore::fromConfig([], sys_get_temp_dir() . '/milpa-visibility-' . bin2hex(random_bytes(6)));
        $screens = new ScreenOperations($store, routes: static fn (): array => [[
            'method' => 'GET', 'path' => '/posts/{slug}', 'name' => 'article', 'plugin' => 'Blog', 'host' => '{site}.blogs.example',
        ]]);
        foreach ($screens->operations() as $operation) {
            if ($operation->name === 'screen:declare' && \is_callable($operation->handler)) {
                $answer = ($operation->handler)(['name' => 'blog', 'rows' => [], 'route' => '/posts/hello']);
                self::assertFalse($answer['ok']);
                self::assertStringContainsString('«article» of plugin Blog on host {site}.blogs.example (/posts/{slug})', $answer['reason']);

                return;
            }
        }
        self::fail('Missing screen:declare handler.');
    }

    /** @param class-string<PluginInterface> $plugin */
    private function boot(string $plugin): AgentOperations
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => __DIR__,
            'container' => $container,
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => [$plugin],
        ]);
        $container->registerService(Kernel::class, $kernel);

        return new AgentOperations($container);
    }
}

/** The declarations deliberately differ from the order of the sorted CLI table. */
#[PluginMetadata(version: '1.0.0', author: 'Milpa', site: 'https://example.test', name: 'VisibilityBlog', type: 'Service', aliases: ['Posts'])]
class VisibilityBlog implements PluginInterface, RouteProviderInterface
{
    public function __construct(DIContainerInterface $container)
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

    public function routes(): array
    {
        return [
            Route::post('/posts', [self::class, 'store']),
            Route::get('/', [self::class, 'index']),
            Route::get('/posts', [self::class, 'posts']),
        ];
    }
}

/** A panel and public editions sharing the same path, plus a global health check. */
#[PluginMetadata(version: '1.0.0', author: 'Milpa', site: 'https://example.test', name: 'VisibilitySites', type: 'Service')]
final class VisibilitySites extends VisibilityBlog
{
    public function routes(): array
    {
        // Resolve the optional method only when the installed HTTP version provides it.
        $home = Route::get('/', [self::class, 'index']);
        $bind = (new \ReflectionMethod($home, 'withHost'))->getClosure($home);

        return [
            $bind('Admin.Blogs.Example'),
            $bind('{site}.blogs.example'),
            $bind('Editorial.Cliente.Test'),
            Route::get('/health', [self::class, 'health']),
        ];
    }
}
