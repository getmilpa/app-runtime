<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Operations;

/**
 * The headers a rehearsed request may carry: what a route reads, and nothing that says who is asking.
 *
 * `route:observe` asks as an anonymous visitor (greenhouse decisions/0549), and that holds in a copy too: a credential,
 * another host, the framing of the message or the word of a proxy would make it somebody else's request, and a header
 * that rewrites the path or the method would make it another one than the receipt names. What is left is refused unless
 * a server could have received it as it is written.
 *
 * The one judge of them: the operation asks it, {@see \Milpa\AppRuntime\Agent\HouseRouteObserver} asks it again before it
 * writes them, and `resources/house-observe.php` loads this file by its path, before any autoloader, when it reads them.
 *
 * @internal
 */
final class ObservedRequestHeaders
{
    private const COUNT_MAX = 16;

    /** The most bytes of one value, and of all the names and values together. */
    private const VALUE_MAX = 1024;
    private const TOTAL_MAX = 8192;

    /** Never sent, however they are written: a credential, a host, framing, what a proxy says of the visitor, another path or method. */
    private const REFUSED = '/\A(?:authorization|cookie|php-auth(?:-.*)?|(?:x-(?:original-)?)?host'
        . '|content-length|transfer-encoding|connection|keep-alive|te|trailer|upgrade|expect'
        . '|forwarded|x-real-ip|(?:(?:x-|true-)?client|cf-connecting)-ip|(?:x-forwarded|proxy)(?:-.*)?'
        . '|x-(?:original|rewrite)-url|x-(?:http-)?method-override|x-http-method)\z/i';

    /**
     * The headers of a request, as they were given — or, as text, why they cannot be sent.
     *
     * @return array<string, string>|string
     */
    public static function read(mixed $given): array|string
    {
        $given = $given instanceof \stdClass ? (array) $given : ($given ?? []);
        if (!\is_array($given) || ($given !== [] && array_is_list($given))) {
            return 'headers must be an object of names and texts: {"<Name>": "<value>"}';
        }
        if (\count($given) > self::COUNT_MAX) {
            return 'headers must be at most ' . self::COUNT_MAX;
        }
        $headers = $seen = [];
        $bytes = 0;
        foreach ($given as $name => $value) {
            $wrong = self::wrong($name, $value) ?? (isset($seen[strtolower((string) $name)]) ? "the header «{$name}» is given twice" : null);
            if ($wrong !== null) {
                return $wrong;
            }
            \assert(\is_string($name) && \is_string($value));
            $seen[strtolower($name)] = true;
            $headers[$name] = $value;
            $bytes += \strlen($name) + \strlen($value);
        }

        return $bytes > self::TOTAL_MAX ? 'headers must be at most ' . self::TOTAL_MAX . ' bytes, names and values together' : $headers;
    }

    /** Why this one is no header of a rehearsal, or null. */
    private static function wrong(int|string $name, mixed $value): ?string
    {
        return match (true) {
            !\is_string($name) || preg_match('/\A[A-Za-z0-9-]+\z/', $name) !== 1 => 'the name of a header is made of letters, digits and dashes',
            strtolower($name) === 'content-type' => 'the type of the body is given in content_type, not in headers',
            preg_match(self::REFUSED, $name) === 1 => "«{$name}» does not travel: a rehearsal asks as an anonymous visitor, so it sends no credential, host, framing or proxy header, and none that rewrites its path or method",
            !\is_string($value) => "headers must be an object of names and texts, and «{$name}» is no text",
            \strlen($value) > self::VALUE_MAX => "the header «{$name}» must be at most " . self::VALUE_MAX . ' bytes',
            preg_match('/\A\P{Cc}*\z/u', $value) !== 1 => "the header «{$name}» must be one line of text, with no control characters",
            default => null,
        };
    }
}
