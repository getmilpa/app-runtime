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
use Milpa\Attributes\PluginMetadata;
use Milpa\Container\DIContainer;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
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
