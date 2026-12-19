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

/**
 * Check the publisher's detached Ed25519 signature against a caller-supplied anchor.
 * A signed header binds both the algorithm and the key identity (decision 0654).
 * No value inside an index can select the public key used to verify it.
 */
final class MarketplaceIndexVerifier
{
    /**
     * Verify the original JSON before normalizing any contract fields. The second
     * parse into associative arrays belongs to the consumer, after this check.
     *
     * @return array{verified: false, reason: string}|array{verified: true, key_id: string, signature: array<string, string>}
     */
    public static function verifyRawJson(string $rawJson, string $publicKeyBase64, ?string $expectedKeyId = null): array
    {
        if (!\extension_loaded('sodium')) {
            return ['verified' => false, 'reason' => 'sodium_unavailable'];
        }
        if (trim($publicKeyBase64) === '') {
            return ['verified' => false, 'reason' => 'registry_key_missing'];
        }

        $index = json_decode($rawJson);
        if (!$index instanceof \stdClass || !self::isIndex($index)) {
            return ['verified' => false, 'reason' => 'not_an_index'];
        }

        $signature = $index->signature ?? null;
        if (!$signature instanceof \stdClass || !self::validHeader($signature, $expectedKeyId)
            || !self::matches($index, $signature, $publicKeyBase64)) {
            return ['verified' => false, 'reason' => 'signature_invalid'];
        }

        return ['verified' => true, 'key_id' => $signature->keyId, 'signature' => (array) $signature];
    }

    private static function isIndex(\stdClass $index): bool
    {
        return ($index->schema ?? null) === 'milpahq/index@1'
            && self::dated($index->generatedAt ?? null)
            && \is_array($index->entries ?? null)
            && self::validEntries($index->entries)
            && self::objects($index, 'cannotSay')
            && self::objects($index, 'invisible');
    }

    private static function dated(mixed $date): bool
    {
        if (!\is_string($date) || preg_match('/\A\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/i', $date) !== 1) {
            return false;
        }
        $parsed = date_parse($date);

        return $parsed['warning_count'] === 0 && $parsed['error_count'] === 0;
    }

    /** @param array<array-key, mixed> $entries */
    private static function validEntries(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (!$entry instanceof \stdClass || !CapabilityIndex::packageName($entry->package ?? null)) {
                return false;
            }
        }

        return true;
    }

    private static function objects(\stdClass $index, string $name): bool
    {
        $rows = property_exists($index, $name) ? $index->{$name} : [];

        return \is_array($rows) && !array_filter($rows, static fn (mixed $row): bool => !$row instanceof \stdClass);
    }

    private static function validHeader(\stdClass $signature, ?string $expected): bool
    {
        return \count((array) $signature) === 3 && isset($signature->alg, $signature->value, $signature->keyId)
            && $signature->alg === 'ed25519' && \is_string($signature->value) && \is_string($signature->keyId)
            && preg_match('/[^\s\x{FEFF}]/u', $signature->keyId) === 1
            && ($expected === null || hash_equals($expected, $signature->keyId));
    }

    private static function matches(\stdClass $index, \stdClass $signature, string $publicKey): bool
    {
        $key = self::decode($publicKey, \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $value = self::decode($signature->value, \SODIUM_CRYPTO_SIGN_BYTES);
        $index->signature = (object) ['alg' => $signature->alg, 'keyId' => $signature->keyId];

        try {
            return $key !== null && $value !== null
                && sodium_crypto_sign_verify_detached($value, MarketplaceJcs::encode($index), $key);
        } catch (\InvalidArgumentException|\SodiumException) {
            return false;
        }
    }

    /** @return non-empty-string|null */
    private static function decode(string $encoded, int $length): ?string
    {
        $bytes = base64_decode($encoded, true);

        return \is_string($bytes) && $bytes !== '' && \strlen($bytes) === $length && base64_encode($bytes) === $encoded ? $bytes : null;
    }
}
