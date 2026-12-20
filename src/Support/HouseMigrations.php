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

use Milpa\Runtime\Kernel;
use Milpa\Sql\MigrationInterface;
use Milpa\Sql\MigrationProviderInterface;

/**
 * Resolve only booted providers and the single explicit application list.
 * The migration runner validates uniqueness and orders the combined versions.
 *
 * @internal
 */
final readonly class HouseMigrations implements MigrationProviderInterface
{
    public function __construct(private Kernel $kernel)
    {
    }

    /**
     * Combine plugin migrations and the explicit application list on demand.
     *
     * @return list<MigrationInterface>
     */
    public function migrations(): array
    {
        $all = [];
        foreach (BootedPlugins::providing($this->kernel, MigrationProviderInterface::class) as $plugin) {
            array_push($all, ...$plugin->migrations());
        }

        $file = $this->kernel->root() . '/config/migrations.php';
        if (!file_exists($file) && !is_link($file)) {
            return $all;
        }
        $entries = is_file($file) ? require $file : null;
        if (!\is_array($entries) || !array_is_list($entries)) {
            throw new \InvalidArgumentException('config/migrations.php must return a list of migrations.');
        }
        foreach ($entries as $index => $entry) {
            $all[] = self::migration($entry, $index);
        }

        return $all;
    }

    private static function migration(mixed $entry, int $index): MigrationInterface
    {
        if ($entry instanceof MigrationInterface) {
            return $entry;
        }
        if (\is_string($entry) && is_subclass_of($entry, MigrationInterface::class)) {
            $type = new \ReflectionClass($entry);
            if ($type->isInstantiable() && ($type->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0) {
                return $type->newInstance();
            }
        }

        throw new \InvalidArgumentException(\sprintf(
            'config/migrations.php[%d] must be a %s instance or a class constructible without arguments.',
            $index,
            MigrationInterface::class,
        ));
    }
}
