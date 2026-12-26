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

namespace Milpa\AppRuntime\Tests\Console;

use Composer\Autoload\ClassLoader;
use Milpa\AppRuntime\Support\Capabilities;

/** The house of {@see OpensAConsole}, with exactly the capabilities a test names in its vendor. */
trait HoldsOnlyTheseCapabilities
{
    /**
     * Do this where Composer says that only these packages are installed.
     *
     * @template T
     *
     * @param array<string, string> $capabilities the id each package declares, by package
     * @param \Closure(): T         $act
     *
     * @return T
     */
    private function having(array $capabilities, \Closure $act): mixed
    {
        mkdir($this->root . '/vendor/composer', 0o777, true);
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => array_map(
            static fn (string $package, string $id): array => ['name' => $package, 'extra' => ['milpa' => ['capability' => ['id' => $id]]]],
            array_keys($capabilities),
            array_values($capabilities),
        )], \JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/vendor/composer/installed.php', '<?php return ["root" => ["install_path" => dirname(__DIR__, 2)], "versions" => []];');
        $loader = new ClassLoader($this->root . '/vendor');
        $loader->register(true);
        try {
            self::assertSame($this->root, Capabilities::raizDeLaApp());

            return $act();
        } finally {
            $loader->unregister();
        }
    }
}
