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

namespace Milpa\AppRuntime\Support;

use Milpa\Events\PluginBootedEvent;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Jobs\FileIdempotencyStore;
use Milpa\Jobs\FileJobStore;
use Milpa\Jobs\IdempotencyStoreInterface;
use Milpa\Jobs\JobStoreInterface;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Runtime\Event\RuntimeEvents;
use Milpa\Runtime\Kernel;
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationProviderInterface;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * Fill unbound capability contracts after plugins finish booting, so a plugin can bind its own.
 * Two contracts are needed earlier: the PSR-17 factories, by any plugin that boots (see beforePlugins()),
 * and the OpenAPI source, by a mounted route (see beforeRoutes()).
 * The objects below defer opening files, reading declarations and querying providers until use.
 *
 * @internal
 */
final class CapabilityDefaults
{
    /** The name that the skeleton's OperationsHttpPlugin declares in its metadata. */
    private const HTTP_PLUGIN = 'OperationsHttp';

    /** What a plugin, a controller or a middleware asks for to build a PSR-7 message. */
    private const PSR17 = [
        ResponseFactoryInterface::class,
        StreamFactoryInterface::class,
        ServerRequestFactoryInterface::class,
        UriFactoryInterface::class,
        UploadedFileFactoryInterface::class,
    ];

    /**
     * Share one PSR-17 factory under every contract `config/boot.php` left unbound (getmilpa/framework#289).
     *
     * It comes before every plugin because any of them may ask for it inside its own boot(). The container redefines
     * nothing, so from then on a plugin may bind the same factory again and no other: another implementation is
     * bound in `config/boot.php`.
     */
    public static function beforePlugins(DIContainerInterface $container): void
    {
        $factory = new Psr17Factory();
        foreach (self::PSR17 as $contract) {
            if (self::missing($container, $contract)) {
                $container->registerService($contract, $factory);
            }
        }
    }

    /**
     * Fill the OpenAPI source for a house that mounts its document in `config/http.php`.
     *
     * The runtime boots one plugin, collects its routes and moves on to the next one. The plugin that
     * mounts the document asks for the source while its routes are collected, before Kernel::boot()
     * returns. So the default arrives right after that plugin boots, as late as the route can use it.
     *
     * Registering it before every plugin would be simpler and wrong. The container refuses to redefine
     * a service, so a plugin that binds its own source would no longer boot. For the same reason
     * a house that mounts nothing waits for {@see wire()}.
     *
     * Nothing listens when there is no default to give: milpa/openapi is not installed, or `config/boot.php` already
     * bound a source. A source nobody bound YET is the case this exists for, so it is not a reason to skip.
     *
     * @param array<string, mixed> $config
     */
    public static function beforeRoutes(MilpaEventDispatcherInterface $dispatcher, DIContainerInterface $container, string $root, array $config): void
    {
        if (!self::missing($container, OpenApiSourceInterface::class)) {
            return;
        }
        $dispatcher->subscribe(RuntimeEvents::PLUGIN_BOOTED, static function (string $name, array $payload) use ($container, $root, $config): void {
            $event = $payload[RuntimeEvents::SUBJECT_KEY] ?? null;
            if ($event instanceof PluginBootedEvent && $event->pluginName === self::HTTP_PLUGIN && self::mountsOpenApi($root)) {
                self::openApi($container, $config, static fn (): Kernel => $container->has(Kernel::class)
                    ? $container->get(Kernel::class)
                    : throw new \LogicException('The OpenAPI catalogue is available once the kernel finishes booting.'));
            }
        });
    }

    /**
     * Wire installed capabilities independently so an explicit binding of one
     * contract leaves the others available.
     *
     * @param array<string, mixed> $config
     */
    public static function wire(Kernel $kernel, array $config): void
    {
        $container = $kernel->container();
        $var = $kernel->root() . '/var';
        self::sql($kernel, $container, $var, $config);
        self::jobs($container, $var, $config);
        self::openApi($container, $config, $kernel);
    }

    /**
     * @param array<string, mixed>      $config
     * @param Kernel|\Closure(): Kernel $kernel
     */
    private static function openApi(DIContainerInterface $container, array $config, Kernel|\Closure $kernel): void
    {
        if (self::missing($container, OpenApiSourceInterface::class)) {
            $container->registerService(OpenApiSourceInterface::class, new HouseOpenApiSource(
                $kernel,
                $config['app']['name'] ?? 'Milpa App',
                $config['app']['version'] ?? '0.1.0',
            ));
        }
    }

    /** The plugin itself judges the declared path. Any value other than false asks for the source. */
    private static function mountsOpenApi(string $root): bool
    {
        $file = $root . '/config/http.php';
        $http = is_file($file) ? require $file : [];

        return \is_array($http) && ($http['openapi'] ?? false) !== false;
    }

    /** @param array<string, mixed> $config */
    private static function sql(Kernel $kernel, DIContainerInterface $container, string $var, array $config): void
    {
        if (self::missing($container, ConnectionInterface::class) && class_exists(PdoConnection::class)) {
            if (\array_key_exists('sql', $config) && !\is_array($config['sql'])) {
                throw new \InvalidArgumentException('SQL configuration must be an array with a DSN.');
            }
            $sql = isset($config['sql']) ? SqlConfig::fromArray($config['sql']) : SqlConfig::sqliteFile($var . '/app.sqlite');
            $container->registerService(ConnectionInterface::class, PdoConnection::fromConfig($sql));
        }
        if (self::missing($container, MigrationProviderInterface::class)) {
            $container->registerService(MigrationProviderInterface::class, new HouseMigrations($kernel));
        }
    }

    /** @param array<string, mixed> $config */
    private static function jobs(DIContainerInterface $container, string $var, array $config): void
    {
        if (self::missing($container, JobStoreInterface::class) && class_exists(FileJobStore::class)) {
            $container->registerService(JobStoreInterface::class, new FileJobStore(
                $config['jobs']['queue'] ?? $var . '/jobs/queue.json',
            ));
        }
        if (self::missing($container, IdempotencyStoreInterface::class) && class_exists(FileIdempotencyStore::class)) {
            $container->registerService(IdempotencyStoreInterface::class, new FileIdempotencyStore(
                $config['jobs']['idempotency'] ?? $var . '/jobs/idempotency.json',
            ));
        }
    }

    private static function missing(DIContainerInterface $container, string $contract): bool
    {
        return interface_exists($contract) && !$container->has($contract);
    }
}
