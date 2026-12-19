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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Support\MarketplaceJcs;

/** A single in-memory publisher. Only the public key and signed JSON leave sign(). */
final class MarketplaceFixture
{
    public const string DATE = '2026-08-06T10:11:12Z';
    public const string KEY_ID = 'house-2026';
    public const string URL = 'https://catalogue.example.test/registry.json';

    /** @return array<string, mixed> */
    public static function document(): array
    {
        return [
            'schema' => 'milpahq/index@1',
            'generatedAt' => self::DATE,
            'entries' => [[
                'kind' => 'capability',
                'package' => 'example/lens',
                'capability' => [
                    'id' => 'lens', 'title' => 'A magnifying lens', 'unlocks' => ['lens:focus'],
                    'provides' => ['optics'], 'briefing' => 'Try the lens.', 'dev' => false,
                    'operations' => ['Example\Focus'], 'contracts' => ['Example\Lens'],
                ],
                'versions' => ['graduated' => 'v1.2.0', 'latest' => 'v1.3.0'],
                'provenance' => ['publisher' => 'Example', 'repository' => 'https://example.test/lens'],
                'evidence' => ['greenhouse:decisions/9876'],
            ]],
            'cannotSay' => [],
            'invisible' => [],
            'probe' => (object) ['empty' => (object) [], 'numbered' => (object) ['0' => 'zero']],
        ];
    }

    /**
     * @param array<string, mixed>|null $document
     *
     * @return array{string, string} Original wire bytes and public key
     */
    public static function sign(?array $document = null): array
    {
        $document ??= self::document();
        $document['signature'] = ['alg' => 'ed25519', 'keyId' => self::KEY_ID];
        $keys = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keys);
        $public = sodium_crypto_sign_publickey($keys);
        sodium_memzero($keys);
        try {
            $signature = sodium_crypto_sign_detached(MarketplaceJcs::encode($document), $secret);
        } finally {
            sodium_memzero($secret);
        }
        $document['signature']['value'] = base64_encode($signature);

        return [" \n" . json_encode($document, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n", base64_encode($public)];
    }
}
