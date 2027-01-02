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

use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\AppRuntime\Auth\TokenVerifier;
use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Console\CommandName;
use Milpa\AppRuntime\Web\PasskeySessionMiddleware;
use Milpa\Auth\Contracts\CredentialVerifier;
use Milpa\Auth\Http\AuthenticateMiddleware;
use Milpa\Command\Operation;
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
     * Boot with a shared event dispatcher. A caller that needs app.debug before executing
     * config/boot.php can pass the exact snapshot returned by config(), including an empty one.
     *
     * @param array<string, mixed>|null $config fully overlaid configuration, or null to read it here
     */
    public static function boot(string $root, ?LoggerInterface $logger = null, #[\SensitiveParameter] ?array $config = null): Kernel
    {
        return self::start($root, $logger, true, $config);
    }

    /**
     * Resolve source tools before a plugin can load a class that no longer satisfies its interface.
     * PHP ends the process on that compile error. A catch around plugin boot cannot recover it.
     * Operations::all installs the authoring policy and retains the configured providers. A missing
     * command still belongs to normal discovery, as do all operations that exercise the application.
     *
     * @internal
     *
     * @return array{Kernel, Operation}|null
     */
    public static function sourceCommand(string $root, string $command): ?array
    {
        $repair = \in_array($command, ['make', 'implement', 'edit'], true);
        $read = \in_array($command, [
            'source:read', 'source:page', 'artifact:list', 'artifact:contract', 'contract:search',
            'package:artifacts', 'test:list', 'test:show', 'discover',
        ], true);
        if ((!$repair && !$read) || !is_file($root . '/config/operations.php')) {
            return null;
        }
        $kernel = self::start($root, null, false);
        // A plugin may register the token store. Skipping it would turn a scoped caller into a local shell.
        if (trim((string) getenv(PresentedToken::ENV)) !== '' && !$kernel->container()->has(TokenVerifier::class . '.repository')) {
            return null;
        }
        $operation = CommandName::find($command, Operations::all($kernel, $root));

        return $operation === null || ($read && $operation->mutating) ? null : [$kernel, $operation];
    }

    /**
     * Read the application settings, then machine overrides and finally secrets, without booting.
     * The result may contain secrets. Keep it in process and pass it straight to boot().
     *
     * @return array<string, mixed>
     */
    public static function config(string $root): array
    {
        $configFile = $root . '/config/app.php';
        $rawConfig = is_file($configFile) ? require $configFile : [];
        /** @var array<string, mixed> $config */
        $config = \is_array($rawConfig) ? $rawConfig : [];

        // Apply machine-managed config and secrets on EVERY surface — CLI, MCP, and HTTP — so
        // `config:set` and `provider:declare` (including `live.secret`) reach web requests just
        // as they reach terminal commands (greenhouse decisions/0267, 0650).
        $config = MachineOverlay::sobre($config, $root);
        $config = SecretOverlay::sobre($config, $root);

        return self::anchorStoragePath($config, $root);
    }

    /**
     * Anchors relative `sqlite`/`file` `storage.path` values to `$root` so CLI, web front controllers
     * (whose CWD is `public/`), and background workers resolve the same storage file regardless of CWD.
     * Absolute paths, `:memory:`, stream/URI schemes, null bytes, and `..` traversal stay untouched.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function anchorStoragePath(array $config, string $root): array
    {
        if ($root === '' || !\is_array($config['storage'] ?? null)) {
            return $config;
        }

        $driver = $config['storage']['driver'] ?? null;
        $path = $config['storage']['path'] ?? null;
        if (
            !\is_string($driver)
            || !\in_array(strtolower(trim($driver)), ['sqlite', 'file'], true)
            || !\is_string($path)
            || $path === ''
        ) {
            return $config;
        }

        $anchored = self::anchorRelativePath($path, $root);
        if ($anchored !== null) {
            $config['storage']['path'] = $anchored;
        }

        return $config;
    }

    private static function anchorRelativePath(string $path, string $root): ?string
    {
        if (
            trim($path) === ''
            || strtolower($path) === ':memory:'
            || str_contains($path, "\0")
            || str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/\A[A-Za-z]:/', $path) === 1
            || str_contains($path, '://')
            || stripos($path, 'file:') === 0
        ) {
            return null;
        }

        $normalized = str_replace('\\', '/', $path);
        if (\in_array('..', explode('/', $normalized), true)) {
            return null;
        }

        while (str_starts_with($normalized, './')) {
            $normalized = substr($normalized, 2);
        }
        $relative = ltrim($normalized, '/');
        if ($relative === '' || $relative === '.') {
            return null;
        }

        return rtrim($root, '/\\') . '/' . $relative;
    }

    /** @return array{container: DIContainerInterface, plugins: list<class-string>} */
    private static function bootDefinition(string $root): array
    {
        // Keep the declaration's local variables separate from the caller's configuration.
        return require $root . '/config/boot.php';
    }

    /** @param array<string, mixed>|null $config */
    private static function start(string $root, ?LoggerInterface $logger, bool $withPlugins, #[\SensitiveParameter] ?array $config = null): Kernel
    {
        $boot = self::bootDefinition($root);
        $config ??= self::config($root);
        $container = $boot['container'];
        $resolvedLogger = $logger ?? self::logger($container);
        $dispatcher = new EventDispatcher($resolvedLogger);
        CapabilityDefaults::beforePlugins($container);
        if ($withPlugins) {
            CapabilityDefaults::beforeRoutes($dispatcher, $container, $root, $config);
        }

        $kernel = Kernel::boot([
            'root' => $root,
            'plugins' => $withPlugins ? $boot['plugins'] : [],
            'config' => $config,
            'container' => $container,
            'logger' => $resolvedLogger,
            'dispatcher' => $dispatcher,
            'toolRegistry' => new ToolRegistry($resolvedLogger, $dispatcher),
        ]);

        // Register the booted Kernel into its own container so post-boot handlers on every surface
        // (CLI, MCP, HTTP) resolve the same application root and catalogue.
        $container->registerService(Kernel::class, $kernel);
        if ($withPlugins) {
            CapabilityDefaults::wire($kernel, $config);
        }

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
        /** @var list<MiddlewareInterface|class-string<MiddlewareInterface>> $middleware */
        $middleware = [new ExceptionMiddleware($psr17, self::logger($container))];

        if (interface_exists(CredentialVerifier::class) && class_exists(AuthenticateMiddleware::class)) {
            $verifier = self::registered($container, CredentialVerifier::class);
            if ($verifier instanceof CredentialVerifier) {
                $middleware[] = new AuthenticateMiddleware($verifier);
            }
        }

        $passkey = self::registered($container, PasskeySessionMiddleware::class);
        if ($passkey instanceof MiddlewareInterface) {
            $middleware[] = $passkey;
        }

        $file = ($root ?? $kernel->root()) . '/config/http.php';
        $http = is_file($file) ? require $file : [];
        $entries = \is_array($http) ? ($http['middleware'] ?? []) : [];
        if (!\is_array($entries)) {
            throw new \InvalidArgumentException("config/http.php 'middleware' must be a list of MiddlewareInterface instances or class-strings.");
        }
        foreach ($entries as $index => $entry) {
            $middleware[] = self::middleware($container, $entry, $index);
        }

        return $middleware;
    }

    /** @return MiddlewareInterface|class-string<MiddlewareInterface> */
    private static function middleware(DIContainerInterface $container, mixed $entry, int|string $index): MiddlewareInterface|string
    {
        if ($entry instanceof MiddlewareInterface) {
            return $entry;
        }
        if (\is_string($entry) && $entry !== '') {
            if (class_exists($entry) && is_subclass_of($entry, MiddlewareInterface::class)) {
                return $entry;
            }
            $resolved = self::registered($container, $entry);
            if ($resolved instanceof MiddlewareInterface) {
                return $resolved;
            }
        }

        throw new \InvalidArgumentException(\sprintf(
            "config/http.php 'middleware'[%s] must be a %s instance, class-string, or registered middleware service.",
            (string) $index,
            MiddlewareInterface::class,
        ));
    }

    /** Look up only explicitly registered services. Avoid autowiring optional middleware. */
    private static function registered(DIContainerInterface $container, string $id): mixed
    {
        return $container->getContainer()->has($id) ? $container->get($id) : null;
    }

    private static function logger(DIContainerInterface $container): LoggerInterface
    {
        $logger = self::registered($container, LoggerInterface::class);

        return $logger instanceof LoggerInterface ? $logger : new NullLogger();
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
        $candidate = self::registered($kernel->container(), MilpaEventDispatcherInterface::class);
        if ($candidate instanceof MilpaEventDispatcherInterface) {
            return $candidate;
        }

        try {
            return $kernel->dispatcher();
        } catch (\Error) {
            return null;
        }
    }
}
