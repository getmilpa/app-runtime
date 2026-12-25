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

/**
 * The `session` every operation of a session asks for.
 *
 * WHERE THIS VALUE COMES FROM, said rather than guessed (greenhouse evidence/0098): matching by name fails exactly
 * where it decides work, so the edge is declared ON the parameter that needs it, and a verifier checks it against the
 * catalogue. An annotation nobody verifies is prose with better syntax.
 */
final class SessionParameter
{
    /** The operation whose rows carry it. */
    public const array SOURCE = ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'];

    /** The parameter as a schema property. */
    public const array NAMED = ['type' => 'string', 'description' => 'The session identifier', 'x-milpa-source' => self::SOURCE];
}
