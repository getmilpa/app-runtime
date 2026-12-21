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
 * Composer manifest, lockfile hash, PHPStan include, and autoloader helpers for {@see Capabilities}.
 *
 * @internal
 */
final class CapabilityComposerManifest
{
    /** Top-level header, optional horizontal list and an optional trailing comment. */
    private const string INCLUDES = '~^includes:\h*(?:\[(?<flow>(?:[^\]#\'"\r\n]++|"[^"\r\n]*"|\'[^\'\r\n]*\')*)\]\h*)?(?:#[^\r\n]*)?(?=\r?$)~m';

    /**
     * PHPStan extension NEON paths a capability contributes (relative to app root, under `vendor/`).
     *
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    public static function phpstanExtensionsFor(string $package, array $manifest): array
    {
        $declared = \is_array($manifest['phpstan_extensions'] ?? null)
            ? $manifest['phpstan_extensions']
            : ($package === 'milpa/phpstan-rules' ? ['vendor/milpa/phpstan-rules/extension.neon'] : []);

        $paths = array_map(static fn (string $path): string => ltrim(trim($path), './'), array_filter($declared, 'is_string'));

        return array_values(array_unique(array_filter($paths, self::isSafeVendorNeonPath(...))));
    }

    /**
     * Match complete list entries in the top-level includes block. A hash inside a
     * quoted path belongs to the path. A comment after the closing quote does not.
     *
     * @param list<string> $extensions
     *
     * @return list<string>
     */
    public static function missingExtensions(string $source, array $extensions): array
    {
        if (!preg_match(self::INCLUDES, $source, $header, \PREG_OFFSET_CAPTURE)) {
            return $extensions;
        }

        // Present each inline item as a list entry, leaving commas inside quotes alone.
        $lines = isset($header['flow'])
            ? '- ' . preg_replace('~(?:\'[^\']*\'|"[^"]*")(*SKIP)(*F)|,~', "\n- ", $header['flow'][0])
            : (preg_split('/^(?=[^\s#-])/m', substr($source, $header[0][1] + \strlen($header[0][0])), 2) ?: [''])[0];
        preg_match_all('~^\h*-\h+(?|"([^"\r\n]*)"|\'([^\'\r\n]*)\'|([^\'"#\r\n]*?))\h*(?:#[^\r\n]*)?\r?$~m', $lines, $matches);
        $paths = array_map(static fn (string $path): string => str_starts_with($path, './') ? substr($path, 2) : $path, $matches[1]);

        return array_values(array_diff($extensions, $paths));
    }

    /**
     * Idempotently includes static-analysis NEON extensions in the app's `phpstan.neon` when that file exists.
     *
     * Never invents `phpstan.neon` when the house does not carry one, and never duplicates an entry already included.
     *
     * @param list<string> $extensions relative `vendor/.../*.neon` paths
     *
     * @return list<string> the extensions newly written
     */
    public static function registerPhpstanExtensions(string $root, array $extensions): array
    {
        $file = rtrim($root, '/') . '/phpstan.neon';
        if ($extensions === [] || !is_file($file)) {
            return [];
        }

        $src = (string) file_get_contents($file);
        $toAdd = self::missingExtensions($src, array_values(array_unique($extensions)));
        if ($toAdd === []) {
            return [];
        }

        $paths = array_map(static fn (string $ext): string => str_contains($ext, '#') ? "'{$ext}'" : $ext, $toAdd);
        $eol = str_contains($src, "\r\n") ? "\r\n" : "\n";
        if (!preg_match(self::INCLUDES, $src, $header, \PREG_OFFSET_CAPTURE)) {
            $updated = 'includes:' . $eol . '    - ' . implode($eol . '    - ', $paths) . $eol . $eol . $src;
        } elseif (isset($header['flow'])) {
            $items = implode(', ', $paths) . (trim($header['flow'][0]) === '' ? '' : ', ');
            $updated = substr_replace($src, $items, $header['flow'][1], 0);
        } else {
            $offset = $header[0][1] + \strlen($header[0][0]);
            preg_match('~\A(?:\r?\n\h*(?:#[^\r\n]*)?)*\r?\n(\h*)-\h~', substr($src, $offset), $indent);
            $bullet = $eol . ($indent[1] ?? '    ') . '- ';
            $updated = substr_replace($src, $bullet . implode($bullet, $paths), $offset, 0);
        }

        file_put_contents($file, $updated);

        return $toAdd;
    }

    /**
     * Widens a first-party `^0.x` pin written by Composer into `>=0.x <1.0` and syncs `composer.lock`'s
     * `content-hash` so `composer validate --strict` stays green immediately after enabling a capability.
     *
     * @return string|null the constraint now recorded, or null when nothing was changed
     */
    public static function widenFirstPartyPin(string $package, string $dir): ?string
    {
        if (!str_starts_with($package, 'milpa/')) {
            return null;
        }

        $path = $dir . '/composer.json';
        $manifest = self::read($path);
        $section = \array_key_exists($package, (array) ($manifest['require'] ?? [])) ? 'require' : 'require-dev';
        $current = $manifest[$section][$package] ?? null;
        if (!\is_string($current) || preg_match('/\A\^0\.(\d+(?:\.\d+)*)\z/', $current) !== 1) {
            return null;
        }

        $widened = '>=' . substr($current, 1) . ' <1.0';
        $manifest[$section][$package] = $widened;
        $encoded = json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($encoded === false || file_put_contents($path, $encoded . "\n") === false) {
            return null;
        }

        self::syncComposerLockContentHash($dir, $manifest);

        return $widened;
    }

    /**
     * Updates only `"content-hash"` in `composer.lock` to match Composer's `Locker::getContentHash()`
     * over the updated `composer.json` manifest, leaving every package entry byte-identical.
     *
     * @param array<array-key, mixed> $manifest
     */
    public static function syncComposerLockContentHash(string $dir, array $manifest): void
    {
        $lockPath = $dir . '/composer.lock';
        $lockRaw = is_file($lockPath) ? file_get_contents($lockPath) : false;
        if (!\is_string($lockRaw) || $lockRaw === '') {
            return;
        }

        $updated = preg_replace(
            '/("content-hash"\s*:\s*")([a-f0-9]{32})(")/',
            '${1}' . self::composerContentHash($manifest) . '${3}',
            $lockRaw,
            1,
            $replaced,
        );

        if (\is_string($updated) && $replaced === 1 && $updated !== $lockRaw) {
            file_put_contents($lockPath, $updated);
        }
    }

    /**
     * Computes Composer's canonical `Locker::getContentHash()` digest from a decoded `composer.json`.
     *
     * @param array<array-key, mixed> $manifest
     */
    public static function composerContentHash(array $manifest): string
    {
        $relevantContent = array_intersect_key($manifest, [
            'name' => true,
            'version' => true,
            'require' => true,
            'require-dev' => true,
            'conflict' => true,
            'replace' => true,
            'provide' => true,
            'minimum-stability' => true,
            'prefer-stable' => true,
            'repositories' => true,
            'extra' => true,
        ]);

        // Locker projects these in this order, omitting null but preserving an empty policy.
        foreach (['platform', 'policy'] as $key) {
            if (isset($manifest['config'][$key])) {
                $relevantContent['config'][$key] = $manifest['config'][$key];
            }
        }
        ksort($relevantContent);

        return hash('md5', json_encode($relevantContent, \JSON_THROW_ON_ERROR));
    }

    /**
     * Prepends a fresh Composer ClassLoader over rewritten PSR-4 and classmap files so classes installed
     * moments ago resolve in the running process immediately.
     */
    public static function teachTheRunningLoader(string $vendor): void
    {
        if (!class_exists(\Composer\Autoload\ClassLoader::class)) {
            return;
        }
        $psr4 = is_file($vendor . '/composer/autoload_psr4.php') ? require $vendor . '/composer/autoload_psr4.php' : [];
        $classMap = is_file($vendor . '/composer/autoload_classmap.php') ? require $vendor . '/composer/autoload_classmap.php' : [];
        if (!\is_array($psr4) || !\is_array($classMap) || ($psr4 === [] && $classMap === [])) {
            return;
        }
        $loader = new \Composer\Autoload\ClassLoader($vendor);
        foreach ($psr4 as $prefix => $paths) {
            $loader->setPsr4((string) $prefix, $paths);
        }
        $loader->addClassMap($classMap);
        $loader->register(true);
    }

    /**
     * Read the optional Composer metadata shared by discovery, installation and dependency planning.
     * A missing or malformed document provides no evidence of a package or constraint.
     *
     * @return array<array-key, mixed>
     */
    public static function read(string $path): array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return \is_array($data) ? $data : [];
    }

    private static function isSafeVendorNeonPath(string $path): bool
    {
        return str_starts_with($path, 'vendor/') && str_ends_with($path, '.neon') && !str_contains($path, '..');
    }
}
