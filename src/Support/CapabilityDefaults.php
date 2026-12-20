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

use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Jobs\FileIdempotencyStore;
use Milpa\Jobs\FileJobStore;
use Milpa\Jobs\IdempotencyStoreInterface;
use Milpa\Jobs\JobStoreInterface;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Runtime\Kernel;
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationProviderInterface;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;

/**
 * Fill unbound capability contracts after plugins finish booting. The objects
 * below defer opening files, reading declarations and querying providers until use.
 *
 * @internal
 */
final class CapabilityDefaults
{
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
        if (self::missing($container, OpenApiSourceInterface::class)) {
            $container->registerService(OpenApiSourceInterface::class, new HouseOpenApiSource(
                $kernel,
                $config['app']['name'] ?? 'Milpa App',
                $config['app']['version'] ?? '0.1.0',
            ));
        }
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
