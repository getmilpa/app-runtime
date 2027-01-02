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

/**
 * Shared fail-closed reader and validator for `config/http.php` (used by `house:context` and `http:*` operations).
 *
 * Loaded lazily only when HTTP configuration is inspected or edited; never autoloaded during kernel boot.
 *
 * @internal
 */
final class HttpConfigReader
{
    /**
     * Reads a PHP configuration file in an isolated output buffer so noisy or throwing files never leak stdout
     * or corrupt the caller's output-buffering stack.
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
     * Summarizes `config/http.php` fail-closed for `house:context`.
     *
     * @return array{configPresent: bool, middlewareCount: int, exposedCount: int, exposedAll: bool, openapi: bool}
     */
    public static function summary(string $root): array
    {
        ['present' => $present, 'config' => $config] = self::readIsolated($root . '/config/http.php');
        if ($config === null) {
            return [
                'configPresent' => $present,
                'middlewareCount' => 0,
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
            ];
        }

        $middlewareCount = \is_array($config['middleware'] ?? null) ? \count($config['middleware']) : 0;
        $parsedExpose = self::parseExpose($config['expose'] ?? []);
        if ($parsedExpose === null) {
            return [
                'configPresent' => true,
                'middlewareCount' => $middlewareCount,
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
            ];
        }
        [$exposedCount, $exposedAll] = $parsedExpose;

        return [
            'configPresent' => true,
            'middlewareCount' => $middlewareCount,
            'exposedCount' => $exposedCount,
            'exposedAll' => $exposedAll,
            'openapi' => self::normalizeOpenApiPath($config['openapi'] ?? null) !== null,
        ];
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
}
