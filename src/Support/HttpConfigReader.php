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

use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Kernel;

/**
 * Shared fail-closed reader, middleware auditor, and validator for `config/http.php`.
 *
 * Loaded lazily only when HTTP configuration is inspected or edited; never autoloaded during kernel boot.
 * Inspects middleware and plugin entries strictly by class-string name or `get_class()` without triggering
 * autoloaders (`class_exists(..., true)` is never called).
 *
 * @phpstan-type MiddlewareSummary array{hasCsrf: bool, hasRequestScope: bool, hasTelemetry: bool, hasRateLimit: bool}
 * @phpstan-type HttpSummary array{
 *     configPresent: bool,
 *     middlewareCount: int,
 *     middleware: MiddlewareSummary,
 *     exposedCount: int,
 *     exposedAll: bool,
 *     openapi: bool,
 *     warnings: list<string>,
 * }
 *
 * @internal
 */
final class HttpConfigReader
{
    private const string PASSKEY_PLUGIN = 'Milpa\\AppRuntime\\Web\\PasskeyPlugin';
    private const string CSRF_MIDDLEWARE = 'Milpa\\WebSecurity\\CsrfMiddleware';
    private const string CSRF_GUARD = 'Milpa\\Auth\\Http\\CsrfGuard';
    private const string REQUEST_SCOPE_MIDDLEWARE = 'Milpa\\RequestScope\\RequestScopeMiddleware';
    private const string TELEMETRY_MIDDLEWARE = 'Milpa\\Telemetry\\TelemetryMiddleware';
    private const string RATE_LIMIT_MIDDLEWARE = 'Milpa\\WebSecurity\\RateLimitMiddleware';

    /**
     * Reads a PHP configuration file inside a removable output buffer and discards output still retained
     * in removable buffers opened during the include (cannot suppress output already flushed via explicit
     * `ob_flush()`/`ob_end_flush()`), restoring the caller's output-buffering level on normal return or throw.
     *
     * @return array{present: bool, config: ?array<mixed>}
     */
    public static function readIsolated(string $path): array
    {
        $present = is_file($path);
        if (!$present) {
            return ['present' => false, 'config' => null];
        }

        $config = null;
        $level = ob_get_level();
        ob_start();
        try {
            $config = @include $path;
        } catch (\Throwable) {
            $config = null;
        } finally {
            while (ob_get_level() > $level) {
                $before = ob_get_level();
                $status = ob_get_status();
                if ((($status['flags'] ?? 0) & \PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                    break;
                }
                if (!@ob_end_clean() || ob_get_level() >= $before) {
                    break;
                }
            }
        }

        return ['present' => true, 'config' => \is_array($config) ? $config : null];
    }

    /**
     * Summarizes `config/http.php`, middleware flags, and concrete security gaps fail-closed for `house:context`.
     *
     * @param list<string>|null $bootedPluginClasses booted plugin class names from the active kernel, or null when unbooted
     *
     * @return HttpSummary
     */
    public static function summary(string $root, ?array $bootedPluginClasses = null): array
    {
        ['present' => $present, 'config' => $config] = self::readIsolated($root . '/config/http.php');
        if ($config === null) {
            $middleware = self::middlewareSummary([]);

            return [
                'configPresent' => $present,
                'middlewareCount' => 0,
                'middleware' => $middleware,
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
                'warnings' => self::securityWarnings($root, $middleware, hasExposed: false, activePluginClasses: $bootedPluginClasses),
            ];
        }

        $rawMiddleware = \is_array($config['middleware'] ?? null) ? $config['middleware'] : [];
        $middlewareCount = \count($rawMiddleware);
        $middleware = self::middlewareSummary($rawMiddleware);
        $parsedExpose = self::parseExpose($config['expose'] ?? []);
        if ($parsedExpose === null) {
            return [
                'configPresent' => true,
                'middlewareCount' => $middlewareCount,
                'middleware' => $middleware,
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
                'warnings' => self::securityWarnings($root, $middleware, hasExposed: false, activePluginClasses: $bootedPluginClasses),
            ];
        }
        [$exposedCount, $exposedAll] = $parsedExpose;

        return [
            'configPresent' => true,
            'middlewareCount' => $middlewareCount,
            'middleware' => $middleware,
            'exposedCount' => $exposedCount,
            'exposedAll' => $exposedAll,
            'openapi' => self::normalizeOpenApiPath($config['openapi'] ?? null) !== null,
            'warnings' => self::securityWarnings($root, $middleware, hasExposed: $exposedCount > 0 || $exposedAll, activePluginClasses: $bootedPluginClasses),
        ];
    }

    /**
     * Detects trusted security and observability middleware strictly from exact normalized class-strings
     * or object class names, rejecting whitespace-padded or unknown names and triggering zero autoloading.
     *
     * @return MiddlewareSummary
     */
    public static function middlewareSummary(mixed $raw): array
    {
        $summary = [
            'hasCsrf' => false,
            'hasRequestScope' => false,
            'hasTelemetry' => false,
            'hasRateLimit' => false,
        ];
        if (!\is_array($raw)) {
            return $summary;
        }

        foreach ($raw as $entry) {
            $class = self::classNameOf($entry);
            if ($class === null) {
                continue;
            }
            if ($class === self::CSRF_MIDDLEWARE || $class === self::CSRF_GUARD) {
                $summary['hasCsrf'] = true;
            }
            if ($class === self::REQUEST_SCOPE_MIDDLEWARE) {
                $summary['hasRequestScope'] = true;
            }
            if ($class === self::TELEMETRY_MIDDLEWARE) {
                $summary['hasTelemetry'] = true;
            }
            if ($class === self::RATE_LIMIT_MIDDLEWARE) {
                $summary['hasRateLimit'] = true;
            }
        }

        return $summary;
    }

    /**
     * Emits concrete security/observability wiring warnings when active plugins or installed packages lack
     * their corresponding middleware in `config/http.php`. Never re-includes `config/plugins.php`.
     *
     * @param MiddlewareSummary $middleware
     * @param list<string>|null $activePluginClasses
     *
     * @return list<string>
     */
    public static function securityWarnings(string $root, array $middleware, bool $hasExposed, ?array $activePluginClasses = null): array
    {
        $warnings = [];
        if (!$middleware['hasCsrf'] && self::hasPlugin($activePluginClasses, self::PASSKEY_PLUGIN)) {
            $warnings[] = "PasskeyPlugin mounts cookie sessions without CsrfMiddleware in config/http.php 'middleware'.";
        }

        if ($hasExposed && (!$middleware['hasRequestScope'] || !$middleware['hasTelemetry'])) {
            $installed = Capabilities::installedPackages(rtrim($root, '/\\') . '/vendor');
            if (!$middleware['hasRequestScope'] && isset($installed['milpa/request-scope'])) {
                $warnings[] = "milpa/request-scope is installed without RequestScopeMiddleware in config/http.php 'middleware'.";
            }
            if (!$middleware['hasTelemetry'] && isset($installed['milpa/telemetry'])) {
                $warnings[] = "milpa/telemetry is installed without TelemetryMiddleware in config/http.php 'middleware'.";
            }
        }

        return $warnings;
    }

    /**
     * Computes `http:expose` security warnings before persistence using booted kernel plugins when present,
     * otherwise the already-read declared plugin list (never re-requiring `config/plugins.php`).
     *
     * @param list<string> $declaredPlugins
     *
     * @return list<string>
     */
    public static function exposeWarnings(string $root, mixed $middleware, DIContainerInterface $container, array $declaredPlugins): array
    {
        $activePlugins = $declaredPlugins;
        if ($container->has(Kernel::class)) {
            $kernel = $container->get(Kernel::class);
            if ($kernel instanceof Kernel) {
                $activePlugins = array_column(BootedPlugins::catalogue($kernel), 'class');
            }
        }

        return self::securityWarnings($root, self::middlewareSummary($middleware), hasExposed: true, activePluginClasses: $activePlugins);
    }

    /**
     * Appends pre-computed security warnings to a successful non-preview `http:expose` receipt.
     *
     * @param array<string, mixed> $result
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    public static function appendWarnings(array $result, array $warnings): array
    {
        if ($warnings === []) {
            return $result;
        }

        $note = 'Security: ' . implode(' ', $warnings);
        $result['security_warnings'] = $warnings;
        $result['hint'] = isset($result['hint']) && \is_string($result['hint']) ? $result['hint'] . ' ' . $note : $note;

        return $result;
    }

    /**
     * Validates `config['expose']` fail-closed: must be a list of non-empty unpadded strings, with literal `'*'`
     * denoting wildcard exposure.
     *
     * @return array{0: int, 1: bool}|null
     */
    public static function parseExpose(mixed $raw): ?array
    {
        if (!\is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        $exposedAll = false;
        $explicit = [];
        foreach ($raw as $entry) {
            if (!\is_string($entry) || trim($entry) === '' || $entry !== trim($entry)) {
                return null;
            }
            if ($entry === '*') {
                $exposedAll = true;
                continue;
            }
            $explicit[$entry] = true;
        }

        return [\count($explicit), $exposedAll];
    }

    /**
     * Validates and normalizes a literal GET path for mounting the OpenAPI document, returning null when invalid.
     */
    public static function normalizeOpenApiPath(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if (
            $trimmed === ''
            || !str_starts_with($trimmed, '/')
            || str_contains($trimmed, '?')
            || str_contains($trimmed, '#')
            || str_contains($trimmed, '{')
            || str_contains($trimmed, '}')
            || str_contains($trimmed, '//')
            || preg_match('~\A/[A-Za-z0-9._/-]*\z~', $trimmed) !== 1
        ) {
            return null;
        }

        $normalized = rtrim($trimmed, '/');

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Checks whether `$target` appears in `$plugins` without triggering any autoload.
     *
     * @param list<string>|null $plugins
     */
    private static function hasPlugin(?array $plugins, string $target): bool
    {
        if ($plugins === null) {
            return false;
        }

        foreach ($plugins as $entry) {
            if (self::classNameOf($entry) === $target) {
                return true;
            }
        }

        return false;
    }

    private static function classNameOf(mixed $entry): ?string
    {
        if (\is_object($entry)) {
            return ltrim($entry::class, '\\');
        }
        if (\is_string($entry) && $entry !== '' && $entry === trim($entry)) {
            $normalized = ltrim($entry, '\\');

            return $normalized !== '' ? $normalized : null;
        }

        return null;
    }
}
