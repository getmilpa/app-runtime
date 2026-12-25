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

use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SessionLine;
use Milpa\Command\InvocationContext;

/** Which session a call is about: named, found, and open to whoever calls. */
final readonly class SessionTarget
{
    /** What an app without a session store answers. */
    public const array NO_STORE = ['ok' => false, 'error' => 'this app has nowhere to store sessions'];

    /** Hold the house whose sessions are named. */
    public function __construct(private SessionHouse $house)
    {
    }

    /**
     * What a call that names a session nobody opened answers.
     *
     * @return array{ok: false, error: string}
     */
    public static function missing(string $id): array
    {
        return ['ok' => false, 'error' => "no existe la sesión «{$id}»"];
    }

    /**
     * Resolve the store and the name once. Mutations validate their input before loading the projection.
     *
     * @param array<string, mixed>                                                                           $input
     * @param \Closure(SessionStore, string, array<string, mixed>, ?InvocationContext): array<string, mixed> $handle
     *
     * @return array<string, mixed>
     */
    public function named(array $input, \Closure $handle, ?InvocationContext $caller = null): array
    {
        $store = $this->house->sessions();
        $id = CallInput::text($input, 'session');

        return match (true) {
            $store === null => self::NO_STORE,
            $id === '' => ['ok' => false, 'error' => 'falta `session`: cuál'],
            default => $handle($store, $id, $input, $caller),
        };
    }

    /**
     * Project only the reads that need the full session. Observation has its own cheap lookup.
     *
     * @param array<string, mixed>                                                                $input
     * @param \Closure(Session, SessionStore, string, array<string, mixed>): array<string, mixed> $reader
     *
     * @return array<string, mixed>
     */
    public function projected(array $input, \Closure $reader): array
    {
        return $this->named($input, static function (SessionStore $store, string $id) use ($reader, $input): array {
            $session = $store->load($id);

            return $session === null ? self::missing($id) : $reader($session, $store, $id, $input);
        });
    }

    /**
     * Load only after validating the command. Only the session's own line can change it
     * (greenhouse decisions/0495, 0497), including reading or writing a standing goal.
     *
     * @return Session|array{ok: false, error: string, hint?: string}
     */
    public function editable(SessionStore $sessions, string $id, ?InvocationContext $caller, string $act): Session|array
    {
        $session = $sessions->load($id);
        if ($session === null) {
            return $act === 'changed' ? ['ok' => false, 'error' => "unknown session '{$id}'"] : self::missing($id);
        }

        return SessionLine::refusal($sessions, $id, $caller, $act, $this->house->kernel()?->root()) ?? $session;
    }
}
