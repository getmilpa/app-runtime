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
 * Checks whether a standing prompt + goal names a mutating operation's declared `namedTarget`.
 *
 * @internal
 */
final class TargetNameMatcher
{
    /**
     * Whether `$standing` explicitly names `$value` (or its unqualified PHP class short name).
     */
    public static function matches(string $standing, string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return false;
        }

        return mb_stripos($standing, $trimmed) !== false || self::namesItsShortName($standing, $trimmed);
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
