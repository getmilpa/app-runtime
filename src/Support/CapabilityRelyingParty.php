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

use Milpa\AppRuntime\Web\PasskeyPlugin;

/**
 * Passkey relying-party detection and verified `config/app.php` declaration for {@see Capabilities}.
 *
 * @internal
 */
final class CapabilityRelyingParty
{
    /**
     * Derives the expected origins for a declared relying-party identifier.
     *
     * @return list<string>
     */
    public static function originsFor(string $rpId): array
    {
        return [$rpId === 'localhost' ? 'http://localhost:8000' : 'https://' . $rpId];
    }

    /**
     * Reports which relying-party key is still missing from `config/app.php`, or null when complete.
     *
     * @param array<string, mixed> $manifest the package's `extra.milpa.capability`
     *
     * @return 'passkey.rpId'|'passkey.origins'|null
     */
    public static function missing(string $root, array $manifest): ?string
    {
        $file = rtrim($root, '/') . '/config/app.php';
        if (($manifest['id'] ?? null) !== 'identity' || !is_file($file)) {
            return null;
        }

        return self::missingPasskeyField(self::loadConfig($file));
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return 'passkey.rpId'|'passkey.origins'|null
     */
    private static function missingPasskeyField(array $config): ?string
    {
        $passkey = $config['passkey'] ?? null;
        if (!\is_array($passkey)) {
            return 'passkey.rpId';
        }
        $rpId = $passkey['rpId'] ?? null;
        if (!\is_string($rpId) || $rpId === '') {
            return 'passkey.rpId';
        }

        return ($passkey['origins'] ?? null) === null ? 'passkey.origins' : null;
    }

    /**
     * Whether requirements wired by an enable act include the passkey door or relying party.
     *
     * @param list<array<string, mixed>> $wired
     */
    public static function wiresTheDoor(array $wired): bool
    {
        foreach ($wired as $entry) {
            if (($entry['relying_party']['written'] ?? false) === true
                || \in_array(PasskeyPlugin::class, (array) ($entry['plugins_declared'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Declares `passkey.rpId` and `passkey.origins` in `config/app.php` when absent and verifies the
     * file loads back identically; reverts any write that fails verification.
     *
     * @return array{rpId: string, written: bool, file: string, origins?: list<string>, error?: string}|null
     */
    public static function declare(string $root, string $rpId = 'localhost'): ?array
    {
        $file = rtrim($root, '/') . '/config/app.php';
        if (!is_file($file)) {
            return null;
        }
        $current = self::loadConfig($file);
        $declared = $current['passkey']['rpId'] ?? null;
        if (\is_string($declared) && $declared !== '') {
            return ($current['passkey']['origins'] ?? null) === null
                ? self::completeOrigins($file, $current, $declared)
                : ['rpId' => $declared, 'written' => false, 'file' => 'config/app.php'];
        }

        return self::insertRelyingPartyBlock($file, $rpId);
    }

    /**
     * @return array{rpId: string, written: bool, file: string, error?: string}
     */
    private static function insertRelyingPartyBlock(string $file, string $rpId): array
    {
        $src = (string) file_get_contents($file);
        $pos = strrpos($src, '];');
        if ($pos === false) {
            return ['rpId' => '', 'written' => false, 'file' => 'config/app.php', 'error' => 'config/app.php does not end with the returned array; declare passkey.rpId by hand'];
        }
        $origins = self::originsFor($rpId);
        $block = "\n    // Declared by `capabilities:enable identity`: the relying-party id passkey assertions bind to, and\n"
            . "    // the exact origins a ceremony may come from. They must equal what the browser's address bar shows\n"
            . "    // (`php bin/coa serve` answers at http://localhost:8000). Change both to your domain before enrolling\n"
            . "    // anyone there.\n"
            . "    'passkey' => ['rpId' => " . var_export($rpId, true) . ", 'origins' => [" . var_export($origins[0], true) . "]],\n";
        file_put_contents($file, substr($src, 0, $pos) . $block . substr($src, $pos));

        $after = self::loadConfig($file);
        if (($after['passkey']['rpId'] ?? null) !== $rpId || ($after['passkey']['origins'] ?? null) !== $origins) {
            file_put_contents($file, $src);

            return ['rpId' => '', 'written' => false, 'file' => 'config/app.php', 'error' => 'the declaration did not load back from config/app.php, so it was reverted; declare passkey.rpId by hand'];
        }

        return ['rpId' => $rpId, 'written' => true, 'file' => 'config/app.php'];
    }

    /**
     * Writes `'origins' => [...]` right beside the single `'rpId' => '<id>'` literal in `config/app.php`.
     *
     * @param array<string, mixed> $before
     *
     * @return array{rpId: string, written: bool, file: string, origins?: list<string>, error?: string}
     */
    private static function completeOrigins(string $file, array $before, string $rpId): array
    {
        $origins = self::originsFor($rpId);
        $line = "'origins' => [" . implode(', ', array_map(static fn (string $o): string => var_export($o, true), $origins)) . ']';
        $cannot = ['rpId' => $rpId, 'written' => false, 'file' => 'config/app.php',
            'error' => "passkey.origins could not be written beside passkey.rpId in config/app.php; add it by hand: {$line}"];

        $src = (string) file_get_contents($file);
        $literal = '/([\'"])rpId\1\s*=>\s*' . preg_quote(var_export($rpId, true), '/') . '/';
        if (preg_match_all($literal, $src, $found, \PREG_OFFSET_CAPTURE) !== 1) {
            return $cannot;
        }
        $at = $found[0][0][1] + \strlen($found[0][0][0]);
        file_put_contents($file, substr($src, 0, $at) . ', ' . $line . substr($src, $at));

        $expected = self::withOriginsInserted($before, $origins);
        if (self::loadConfig($file) !== $expected) {
            file_put_contents($file, $src);

            return $cannot;
        }

        return ['rpId' => $rpId, 'written' => true, 'file' => 'config/app.php', 'origins' => $origins];
    }

    /**
     * @param array<string, mixed> $before
     * @param list<string>         $origins
     *
     * @return array<string, mixed>
     */
    private static function withOriginsInserted(array $before, array $origins): array
    {
        $expected = $before;
        $expected['passkey'] = [];
        foreach ((array) $before['passkey'] as $key => $value) {
            $expected['passkey'][$key] = $value;
            if ($key === 'rpId') {
                $expected['passkey']['origins'] = $origins;
            }
        }

        return $expected;
    }

    /** @return array<string, mixed> */
    private static function loadConfig(string $file): array
    {
        if (\function_exists('opcache_invalidate') && is_file($file)) {
            @opcache_invalidate($file, true);
        }
        try {
            $loaded = (static fn (): mixed => include $file)();
        } catch (\Throwable) {
            return [];
        }

        return \is_array($loaded) ? $loaded : [];
    }
}
