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

namespace Milpa\AppRuntime\Operations\Session;

/** The fields of a call, read without trusting their type. */
final class CallInput
{
    /**
     * A trimmed text field, or an empty string when it is absent or is no text.
     *
     * @param array<string, mixed> $input
     */
    public static function text(array $input, string $field): string
    {
        return \is_string($input[$field] ?? null) ? trim($input[$field]) : '';
    }

    /**
     * The scopes a call names: the strings of the list, trimmed, without the blank ones.
     *
     * @return list<string>
     */
    public static function scopes(mixed $raw): array
    {
        $strings = \is_array($raw) ? array_filter($raw, 'is_string') : [];

        return array_values(array_filter(array_map('trim', $strings), static fn (string $scope): bool => $scope !== ''));
    }
}
