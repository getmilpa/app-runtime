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

namespace Milpa\AppRuntime\Support;

use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\RouterInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;

/**
 * The route table of a booted app, WITH who declared each route — the one fold `routes:list` and the panel's
 * Routes section share (greenhouse decisions/0216, F4: two doors, one fact).
 *
 * The kernel's router holds the assembled table and has forgotten which plugin brought each route; so the
 * fold asks every booted plugin that provides routes for them again, the way the admin's section does, and
 * attributes each row. Rows are sorted by path, then method, so two readers print the same order.
 */
final class Routes
{
    /**
     * Read the router's own table for house:context, including repeated paths.
     * Older supported routers expose that same immutable list only as a private property.
     *
     * @internal
     *
     * @return list<Route>
     */
    public static function registered(RouterInterface $router): array
    {
        $routes = \is_callable([$router, 'routes'])
            ? $router->routes()
            : (new \ReflectionProperty($router, 'routes'))->getValue($router);

        return \is_array($routes) ? array_values(array_filter($routes, static fn (mixed $route): bool => $route instanceof Route)) : [];
    }

    /**
     * Both house views count declarations. Startup collapses the sorted paths for display.
     * Context preserves every entry in the order the router will try it.
     *
     * A mixed table needs every target, including global routes, to distinguish equal paths.
     * Hostless tables keep their original wire shape.
     *
     * @internal
     *
     * @param list<Route>|list<array{method: string, path: string, host?: string, ...}> $routes
     *
     * @return array{count: int, paths: list<string>, targets?: list<array{method: string, path: string, host?: string}>}
     */
    public static function summary(array $routes, bool $unique = false): array
    {
        $targets = array_map(
            static fn (Route|array $route): array => $route instanceof Route
                ? self::target($route)
                : array_intersect_key($route, ['method' => true, 'path' => true, 'host' => true]),
            $routes,
        );
        $paths = array_column($targets, 'path');

        return [
            'count' => \count($paths),
            'paths' => $unique ? array_values(array_unique($paths)) : $paths,
            ...(array_column($targets, 'host') === [] ? [] : ['targets' => $targets]),
        ];
    }

    /**
     * Project the routing coordinates once. Older HTTP releases have no host property.
     *
     * @internal
     *
     * @return array{method: string, path: string, host?: string}
     */
    public static function target(Route $route): array
    {
        $host = get_object_vars($route)['host'] ?? null;

        return [
            'method' => implode(' ', array_column($route->methods, 'value')),
            'path' => $route->path,
            ...($host === null ? [] : ['host' => $host]),
        ];
    }

    /**
     * The table, one row per declared route, attributed to the plugin that declared it.
     *
     * @return list<array{method: string, path: string, host?: string, name: string, handler: string, middleware: list<string>, plugin: string}>
     */
    public static function table(Kernel $kernel): array
    {
        $rows = [];
        foreach (BootedPlugins::providing($kernel, RouteProviderInterface::class) as $plugin) {
            foreach ($plugin->routes() as $route) {
                $rows[] = self::row($route, $plugin::class);
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

        return $rows;
    }

    /**
     * @return array{method: string, path: string, host?: string, name: string, handler: string, middleware: list<string>, plugin: string}
     */
    private static function row(Route $route, string $plugin): array
    {
        $handler = $route->handler;

        return [
            ...self::target($route),
            'name' => (string) ($route->name ?? ''),
            'handler' => $handler === null ? '' : self::shortName($handler->controller) . '::' . $handler->method,
            'middleware' => array_map(self::shortName(...), array_values(array_filter($route->middleware, 'is_string'))),
            'plugin' => self::shortName($plugin),
        ];
    }

    private static function shortName(string $class): string
    {
        $slash = strrpos($class, '\\');

        return $slash === false ? $class : substr($class, $slash + 1);
    }
}
