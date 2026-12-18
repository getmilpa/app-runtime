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

namespace Milpa\AppRuntime\Agent;

/**
 * Checks whether a standing prompt + goal explicitly names a mutating operation's `namedTarget`
 * on token/identifier boundaries rather than accidental substrings inside unrelated words.
 *
 * @internal
 */
final class TargetNameMatcher
{
    /**
     * Whether `$standing` explicitly names `$value` on token boundaries (or its unqualified PHP class short name).
     */
    public static function matches(string $standing, string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return false;
        }

        return self::namesWholeToken($standing, $trimmed) || self::namesItsShortName($standing, $trimmed);
    }

    /**
     * Matches `$value` case-insensitively on Unicode word/identifier boundaries at alphanumeric edges.
     */
    private static function namesWholeToken(string $standing, string $value): bool
    {
        $prefix = preg_match('/\A[\p{L}\p{N}_]/u', $value) === 1 ? '(?<![\p{L}\p{N}_])' : '';
        $suffix = preg_match('/[\p{L}\p{N}_]\z/u', $value) === 1 ? '(?![\p{L}\p{N}_])' : '';

        return preg_match('/' . $prefix . preg_quote($value, '/') . $suffix . '/iu', $standing) === 1;
    }

    /**
     * Matches the unqualified short name of a fully qualified PHP class name on identifier boundaries.
     */
    public static function namesItsShortName(string $standing, string $value): bool
    {
        if (preg_match('/\A\\\\?(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+([A-Za-z_][A-Za-z0-9_]*)\z/', $value, $match) !== 1) {
            return false;
        }

        return preg_match('/(?<![A-Za-z0-9_])' . preg_quote($match[1], '/') . '(?![A-Za-z0-9_])/iu', $standing) === 1;
    }
}
