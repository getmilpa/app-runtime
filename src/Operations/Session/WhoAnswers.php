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

use Milpa\Agent\Principal;
use Milpa\Auth\AuthContext;
use Milpa\Command\InvocationContext;

/**
 * Who is answering a session, with where that is known from and how far it can be trusted.
 *
 * THE SOURCES ARE NOT WORTH THE SAME, AND THEY ARE NEVER MIXED. An authenticated actor has a credential behind it and
 * is marked VERIFIED. Without one — the ordinary case at a terminal — the operating system's user is taken and marked
 * UNVERIFIED, because anybody at that terminal can be that user. Keeping the second as the first would make up a
 * chain of custody.
 */
final readonly class WhoAnswers
{
    /** Hold the house that may have an authenticated actor. */
    public function __construct(private SessionHouse $house)
    {
    }

    /** The principal an answer is written under. */
    public function principal(?InvocationContext $caller): Principal
    {
        // THE CONTEXT RULES when it carries an attributable actor: it comes from the policy that already authorized
        // the call. Deriving it again here would let policy and audit record two principals.
        if ($caller !== null && $caller->isAttributable()) {
            return new Principal((string) $caller->actor, verified: true);
        }
        $actor = $this->house->service(AuthContext::class)?->actor;

        return $actor !== null
            ? new Principal('actor:' . $actor->id, verified: true)
            : Principal::fromTerminal(self::systemUser(), gethostname() ?: null);
    }

    /** The process running this, to go along with the actor and never in its place. */
    public static function process(?InvocationContext $caller): string
    {
        return $caller->executor ?? ((self::systemUser() ?? 'desconocido') . '@' . (gethostname() ?: 'desconocido'));
    }

    /** The operating system's user, when the environment says. */
    private static function systemUser(): ?string
    {
        $user = getenv('USER');
        $user = \is_string($user) && $user !== '' ? $user : getenv('USERNAME');

        return \is_string($user) && $user !== '' ? $user : null;
    }
}
