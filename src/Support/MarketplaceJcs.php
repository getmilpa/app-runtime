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
 * The integer-only JCS profile shared by the publisher and the browser (decision 0654).
 * Decode wire objects as stdClass so {} and {"0":"zero"} keep their object identity.
 *
 * @internal
 */
final class MarketplaceJcs
{
    private const array ESCAPES = [
        '"' => '\"', '\\' => '\\\\', "\x08" => '\b', "\f" => '\f',
        "\n" => '\n', "\r" => '\r', "\t" => '\t',
    ];

    /**
     * Encode the canonical UTF-8 bytes of a marketplace value.
     *
     * @throws \InvalidArgumentException for unsupported values or ill-formed text
     */
    public static function encode(mixed $value): string
    {
        return match (true) {
            $value === null, \is_bool($value) => json_encode($value, \JSON_THROW_ON_ERROR),
            \is_int($value) && abs($value) <= 9007199254740991 => (string) $value,
            \is_string($value) => self::quote($value),
            \is_array($value) && array_is_list($value) => '[' . implode(',', array_map(self::encode(...), $value)) . ']',
            $value instanceof \stdClass, \is_array($value) => self::object((array) $value),
            default => throw new \InvalidArgumentException('Unsupported marketplace value or unsafe integer.'),
        };
    }

    private static function quote(string $text): string
    {
        $escaped = preg_replace_callback(
            '/[\x00-\x1f"\\\\]/u',
            static fn (array $match): string => self::ESCAPES[$match[0]] ?? \sprintf('\u%04x', \ord($match[0])),
            $text,
        );

        return '"' . ($escaped ?? throw new \InvalidArgumentException('Invalid UTF-8 in the index.')) . '"';
    }

    /**
     * UTF-8 sorts by code point. UTF-16 places supplementary characters (surrogate
     * pairs) between U+D7FF and U+E000. A byte above every UTF-8 lead byte sorts
     * the final BMP range after those pairs without requiring a text extension.
     * This projection affects comparisons only. The original keys go on the wire.
     *
     * @param array<array-key, mixed> $object
     */
    private static function object(array $object): string
    {
        $keys = array_map('strval', array_keys($object));
        $order = array_map(
            static fn (string $key): string => preg_replace('/[\x{E000}-\x{FFFF}]/u', "\xff\\0", $key)
                ?? throw new \InvalidArgumentException('Invalid UTF-8 in a property name.'),
            $keys,
        );
        array_multisort($order, \SORT_STRING, $keys);

        return '{' . implode(',', array_map(
            static fn (string $key): string => self::quote($key) . ':' . self::encode($object[$key]),
            $keys,
        )) . '}';
    }
}
