<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Support;

use Composer\InstalledVersions;
use Milpa\Command\CommandProvider;
use Milpa\Runtime\CommandProviderInterface;
use Milpa\Runtime\Kernel;

/**
 * Which operations of a house are its app's own domain, and not the house attending to itself.
 *
 * WHO WROTE THE PROVIDER DECIDES, not where it is listed nor what its namespace says. An app lists its own providers
 * in `config/operations.php` beside the runtime's, and a plugin scaffolded for an app may live under `Milpa\Plugins`.
 * What tells them apart is the package a class ships in: one of the framework's own (`milpa/*`) administers the
 * house, and everything else, a plugin installed from somebody else included, is what the app is for.
 */
final class AppOperations
{
    /**
     * The names of the operations the app's own providers declare: its booted plugins, and what it lists itself.
     *
     * @return list<string>
     */
    public static function names(Kernel $kernel, string $root): array
    {
        $names = [];
        foreach (BootedPlugins::providing($kernel, CommandProvider::class) as $plugin) {
            $names[] = self::isTheHouses($plugin::class) ? [] : array_column($plugin->operations(), 'name');
        }
        foreach (BootedPlugins::providing($kernel, CommandProviderInterface::class) as $plugin) {
            $names[] = self::isTheHouses($plugin::class) ? [] : array_column($plugin->commands(), 'name');
        }
        foreach (Operations::listed($root) as $class) {
            $names[] = self::isTheHouses($class) ? [] : array_column(Operations::provider($class, $kernel->container())->operations(), 'name');
        }

        return array_values(array_unique(array_merge(...$names)));
    }

    /**
     * Whether a class ships in this runtime or in another package of the framework.
     *
     * The package that is the app itself is left out, whatever it is called: a new app is still named
     * `milpa/framework` until somebody names it.
     *
     * @param class-string $class
     */
    private static function isTheHouses(string $class): bool
    {
        $file = (string) realpath((string) (new \ReflectionClass($class))->getFileName());
        $directories = [\dirname(__DIR__)];
        $app = InstalledVersions::getRootPackage()['name'];
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            if (str_starts_with($package, 'milpa/') && $package !== $app) {
                $directories[] = (string) realpath((string) InstalledVersions::getInstallPath($package));
            }
        }
        foreach (array_filter($directories) as $directory) {
            if (str_starts_with($file, $directory . '/')) {
                return true;
            }
        }

        return false;
    }
}
