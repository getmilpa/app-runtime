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

use Milpa\AppRuntime\Config\MachineOverlay;

/**
 * Out-of-band trust for a single catalogue, loaded afresh for every read.
 *
 * The official key travels with the runtime, independent of the registry's web
 * server. An operator can rotate it with capabilities.registry_key, optionally
 * pin registry_key_id, or set the key to an empty string to revoke trust.
 * Pointing registry elsewhere always requires an explicit public key.
 */
final readonly class CapabilityRegistryConfig
{
    public const string DEFAULT_REGISTRY = 'https://milpahq.com/index.json';
    public const string DEFAULT_KEY_ID = 'milpahq-2026';
    public const string DEFAULT_PUBLIC_KEY = 'hIfIKx472nwJUDLYXLRk2bmicXLewfNxKwA8JgFf+c8=';

    private const string VALID_FROM = '2026-12-19T02:37:17Z';
    private const string VALID_UNTIL = '2028-12-19T02:37:17Z';

    private function __construct(
        public string $registry,
        private string $publicKey,
        private ?string $keyId,
    ) {
    }

    /**
     * Read only the public registry policy in config/app.php and its machine overlay.
     * The optional Unix timestamp makes both boundaries of the embedded pin testable.
     */
    public static function load(string $root, ?int $now = null): self
    {
        $file = $root . '/config/app.php';
        $human = is_file($file) ? require $file : [];
        $config = MachineOverlay::sobre(\is_array($human) ? $human : [], $root);
        $settings = $config['capabilities'] ?? [];

        return self::resolve(\is_array($settings) ? $settings : ['registry_key' => ''], $now ?? time());
    }

    /** @param array<string, mixed> $settings */
    private static function resolve(array $settings, int $now): self
    {
        $url = self::setting($settings, 'registry', self::DEFAULT_REGISTRY);
        $embedded = $url === self::DEFAULT_REGISTRY && !\array_key_exists('registry_key', $settings);
        $active = $embedded && $now >= strtotime(self::VALID_FROM) && $now < strtotime(self::VALID_UNTIL);

        return new self(
            self::endpoint($url),
            self::setting($settings, 'registry_key', $active ? self::DEFAULT_PUBLIC_KEY : ''),
            \array_key_exists('registry_key_id', $settings) ? self::setting($settings, 'registry_key_id', '') : ($embedded ? self::DEFAULT_KEY_ID : null),
        );
    }

    /** @param array<string, mixed> $settings */
    private static function setting(array $settings, string $name, string $default): string
    {
        return \array_key_exists($name, $settings) ? (\is_string($settings[$name]) ? $settings[$name] : '') : $default;
    }

    /** Never put a credential-bearing or non-HTTP location in a reporting field. */
    private static function endpoint(string $url): string
    {
        return str_starts_with($url, 'https://') && filter_var($url, \FILTER_VALIDATE_URL)
            && parse_url($url, \PHP_URL_USER) === null ? $url : '';
    }

    /**
     * Only contact an explicitly trusted HTTPS endpoint. A request cannot set
     * the URL or supply a key, and a registry cannot redirect us to another host.
     *
     * @param callable(string): ?string $fetch
     */
    public function fetch(callable $fetch): ?string
    {
        return $this->publicKey !== '' && $this->registry !== '' ? $fetch($this->registry) : null;
    }

    /**
     * A transport failure and an unauthenticated document have different remedies.
     *
     * @return array{verified: false, reason: string}|array{verified: true, key_id: string, signature: array<string, string>}
     */
    public function verify(?string $raw): array
    {
        return $raw === null && $this->publicKey !== ''
            ? ['verified' => false, 'reason' => 'registry_unreachable']
            : MarketplaceIndexVerifier::verifyRawJson((string) $raw, $this->publicKey, $this->keyId);
    }
}
