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

use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Web\PasskeySessionMiddleware;
use Milpa\Auth\Contracts\CredentialVerifier;
use Milpa\Auth\Http\AuthenticateMiddleware;
use Milpa\Eventing\EventDispatcher;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Runtime\Http\ExceptionMiddleware;
use Milpa\Runtime\Http\RequestHandler;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Canonical application boot and HTTP pipeline assembly shared across CLI, MCP, and HTTP entry points
 * (greenhouse decisions/0650).
 *
 * Guarantees every surface sees the exact same configuration overlays (`MachineOverlay` +
 * `SecretOverlay`), the same event dispatcher wired into both `Kernel` and `ToolRegistry`, the
 * booted `Kernel` registered in its own container, and the declared HTTP middleware pipeline
 * (`ExceptionMiddleware`, `AuthenticateMiddleware`, `PasskeySessionMiddleware`, plus opt-in
 * `config/http.php` `'middleware' => [...]`).
 */
final class AppKernel
{
    /**
     * Boots the application rooted at `$root` with `MachineOverlay`, `SecretOverlay`, and a shared
     * `EventDispatcher` wired into both `Kernel` and `ToolRegistry`.
     */
    public static function boot(string $root, ?LoggerInterface $logger = null): Kernel
    {
        /** @var array{container: DIContainerInterface, plugins: list<class-string>} $boot */
        $boot = require $root . '/config/boot.php';
        $configFile = $root . '/config/app.php';
        $rawConfig = is_file($configFile) ? require $configFile : [];
        /** @var array<string, mixed> $config */
        $config = \is_array($rawConfig) ? $rawConfig : [];

        // Apply machine-managed config and secrets on EVERY surface — CLI, MCP, and HTTP — so
        // `config:set` and `provider:declare` (including `live.secret`) reach web requests just
        // as they reach terminal commands (greenhouse decisions/0267, 0650).
        $config = MachineOverlay::sobre($config, $root);
        $config = SecretOverlay::sobre($config, $root);

        $container = $boot['container'];
        $psr11 = $container->getContainer();
        if ($logger === null && $psr11->has(LoggerInterface::class)) {
            $candidate = $container->get(LoggerInterface::class);
            if ($candidate instanceof LoggerInterface) {
                $logger = $candidate;
            }
        }
        $resolvedLogger = $logger ?? new NullLogger();
        $dispatcher = new EventDispatcher($resolvedLogger);

        $kernel = Kernel::boot([
            'root' => $root,
            'plugins' => $boot['plugins'],
            'config' => $config,
            'container' => $container,
            'logger' => $resolvedLogger,
            'dispatcher' => $dispatcher,
            'toolRegistry' => new ToolRegistry($resolvedLogger, $dispatcher),
        ]);

        // Register the booted Kernel into its own container so post-boot handlers on every surface
        // (CLI, MCP, HTTP) resolve the same application root and catalogue.
        $container->registerService(Kernel::class, $kernel);

        return $kernel;
    }

    /**
     * Builds the canonical PSR-15 global HTTP middleware stack for `$kernel`:
     * 1. {@see ExceptionMiddleware} (redacted 500 responses + logging);
     * 2. {@see AuthenticateMiddleware} when `milpa/auth` + a `CredentialVerifier` are wired;
     * 3. {@see PasskeySessionMiddleware} when `PasskeyPlugin` registered it in the container;
     * 4. Opt-in middlewares declared under `'middleware' => [...]` in `config/http.php`.
     *
     * @return list<MiddlewareInterface|class-string<MiddlewareInterface>>
     */
    public static function httpMiddleware(Kernel $kernel, ResponseFactoryInterface $psr17, ?string $root = null): array
    {
        $container = $kernel->container();
        $psr11 = $container->getContainer();

        $logger = $psr11->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null;
        $resolvedLogger = $logger instanceof LoggerInterface ? $logger : new NullLogger();

        /** @var list<MiddlewareInterface|class-string<MiddlewareInterface>> $middleware */
        $middleware = [
            new ExceptionMiddleware($psr17, $resolvedLogger),
        ];

        if (interface_exists(CredentialVerifier::class) && class_exists(AuthenticateMiddleware::class) && $psr11->has(CredentialVerifier::class)) {
            $verifier = $container->get(CredentialVerifier::class);
            if ($verifier instanceof CredentialVerifier) {
                $middleware[] = new AuthenticateMiddleware($verifier);
            }
        }

        if ($psr11->has(PasskeySessionMiddleware::class)) {
            $passkey = $container->get(PasskeySessionMiddleware::class);
            if ($passkey instanceof MiddlewareInterface) {
                $middleware[] = $passkey;
            }
        }

        $httpConfigFile = ($root ?? $kernel->root()) . '/config/http.php';
        if (is_file($httpConfigFile)) {
            $httpConfig = require $httpConfigFile;
            if (\is_array($httpConfig) && isset($httpConfig['middleware'])) {
                if (!\is_array($httpConfig['middleware'])) {
                    throw new \InvalidArgumentException("config/http.php 'middleware' must be a list of MiddlewareInterface instances or class-strings.");
                }
                foreach ($httpConfig['middleware'] as $index => $entry) {
                    if ($entry instanceof MiddlewareInterface) {
                        $middleware[] = $entry;
                        continue;
                    }
                    if (\is_string($entry) && $entry !== '' && class_exists($entry) && is_subclass_of($entry, MiddlewareInterface::class)) {
                        /** @var class-string<MiddlewareInterface> $entry */
                        $middleware[] = $entry;
                        continue;
                    }
                    if (\is_string($entry) && $entry !== '' && $psr11->has($entry)) {
                        $resolved = $container->get($entry);
                        if ($resolved instanceof MiddlewareInterface) {
                            $middleware[] = $resolved;
                            continue;
                        }
                    }

                    throw new \InvalidArgumentException(\sprintf(
                        "config/http.php 'middleware'[%s] must be a %s instance, class-string, or registered middleware service.",
                        (string) $index,
                        MiddlewareInterface::class,
                    ));
                }
            }
        }

        return $middleware;
    }

    /**
     * Composes the canonical HTTP {@see RequestHandler} over `$kernel` with its global PSR-15 middleware stack.
     */
    public static function httpHandler(Kernel $kernel, ResponseFactoryInterface $psr17, ?string $root = null): RequestHandler
    {
        return new RequestHandler($kernel, $psr17, self::httpMiddleware($kernel, $psr17, $root));
    }

    /**
     * Returns the kernel's event dispatcher when initialized (always present on a booted `Kernel`;
     * degrades to `null` only on synthetic reflection-constructed test kernels).
     */
    public static function dispatcherOf(Kernel $kernel): ?MilpaEventDispatcherInterface
    {
        $container = $kernel->container();
        if ($container->getContainer()->has(MilpaEventDispatcherInterface::class)) {
            $candidate = $container->get(MilpaEventDispatcherInterface::class);
            if ($candidate instanceof MilpaEventDispatcherInterface) {
                return $candidate;
            }
        }

        try {
            return $kernel->dispatcher();
        } catch (\Error) {
            return null;
        }
    }
}
