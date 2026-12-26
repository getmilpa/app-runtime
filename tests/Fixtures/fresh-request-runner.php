<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

// WHAT ONE REQUEST LOADS can only be read in a process that loaded nothing else: the suite's own has every class.
// `fresh-request-runner.php <root> <steps…>` boots the house at <root>, answers GET /, runs the steps in order and
// prints one JSON line. Steps: `register:<plugin>`, `probe-fails-once`, `no-openapi`, `openapi`.
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\CapabilityDefaults;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Support\PhpBinary;
use Milpa\Container\DIContainer;
use Milpa\Eventing\EventDispatcher;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Runtime\Event\RuntimeEvents;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Log\NullLogger;

$root = $argv[1];
$steps = array_slice($argv, 2);
$loader = require $root . '/vendor/autoload.php';

$failures = 0;
if (in_array('probe-fails-once', $steps, true)) {
    // The class that finds PHP is not there for a moment, as when `vendor/` is being swapped under a running process.
    spl_autoload_register(static function (string $class) use (&$failures): void {
        if ($class === PhpBinary::class && $failures === 0) {
            ++$failures;
            throw new RuntimeException('vendor/ is being replaced');
        }
    }, prepend: true);
}
if (in_array('no-openapi', $steps, true)) {
    $loader->setPsr4('Milpa\\OpenApi\\', []); // the package is not installed in this house
}

$loaded = static fn (): array => array_values(array_filter(
    [BootProbe::class, TrialRunner::class, PhpBinary::class],
    static fn (string $class): bool => class_exists($class, false),
));

$said = [];
try {
    $kernel = AppKernel::boot($root);
    $handler = AppKernel::httpHandler($kernel, new Psr17Factory(), $root);
    $get = static fn (string $path): array => [
        ($response = $handler->handle(new ServerRequest('GET', $path)))->getStatusCode(),
        (string) $response->getBody(),
    ];
    $said['get'] = $get('/');
    // What the web surface reads on each request to find the operations it serves.
    $operations = [];
    foreach (Operations::declared($kernel->container(), require $root . '/config/plugins.php', $root) as $operation) {
        $operations[$operation->name] = $operation;
    }
    $said['after_get'] = $loaded();

    foreach ($steps as $step) {
        if (str_starts_with($step, 'register:')) {
            try {
                $said['steps'][] = ($operations['plugins.register']->handler)(['name' => substr($step, 9)]);
            } catch (Throwable $e) {
                $said['steps'][] = ['threw' => $e->getMessage()];
            }
        }
        if ($step === 'openapi') {
            $said['document'] = $get('/openapi.json');
        }
    }
    $said['at_the_end'] = $loaded();
    $said['source'] = interface_exists(OpenApiSourceInterface::class) && $kernel->container()->has(OpenApiSourceInterface::class)
        ? $kernel->container()->get(OpenApiSourceInterface::class)::class
        : null;
} catch (Throwable $e) {
    $said['did_not_boot'] = $e->getMessage();
}
$dispatcher = new EventDispatcher(new NullLogger());
CapabilityDefaults::beforeRoutes($dispatcher, new DIContainer(), $root, []);
$said['listens'] = $dispatcher->hasSubscribers(RuntimeEvents::PLUGIN_BOOTED);

echo json_encode($said, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
