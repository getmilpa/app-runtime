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
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Support\ContratoInstalado;

/** What a session says of itself: the listing, one session whole, its timeline and what its agent was given. */
final readonly class SessionReadings
{
    /** Hold the house whose sessions are read and the way one is named. */
    public function __construct(private SessionHouse $house, private SessionTarget $target)
    {
    }

    /**
     * Every session of the app, and where each one stands.
     *
     * @return array{ok: bool, total?: int, sessions?: list<array<string, mixed>>, error?: string}
     */
    public function all(): array
    {
        $store = $this->house->sessions();
        if ($store === null) {
            return SessionTarget::NO_STORE;
        }

        $rows = [];
        // ONE read of the log, not one per session: `load()` in a loop over `ids()` replayed the whole log for each —
        // O(sessions × events) — and with some 2000 sessions that hung `/sessions` for minutes.
        foreach ($store->loadAll() as $id => $session) {
            $rows[] = [
                'session' => $id,
                'goal' => $session->goal,
                'mode' => $session->mode->value,
                'turns' => \count($session->turns),
                // What is happening to it NOW, which is what somebody lists for: a session waiting for an answer
                // looks like a live one when only its goal is shown.
                'state' => $session->endedBecause !== null
                    ? 'terminada'
                    : ($session->question !== null ? 'esperando respuesta' : 'viva'),
                'pending' => \count($session->pendingTodos()),
                'unexplained' => self::unexplained($session),
            ];
        }

        return ['ok' => true, 'total' => \count($rows), 'sessions' => $rows];
    }

    /**
     * Everything known about one session.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function show(array $input): array
    {
        return $this->target->projected($input, self::whole(...));
    }

    /**
     * What happened in a session, translated — the same answer for every surface.
     *
     * It builds nothing: it asks the store for its `timeline()`. One path, not three careful ones, is what keeps the
     * terminal, the browser and the agent from reading different verdicts of one fact.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function timeline(array $input): array
    {
        return $this->target->projected($input, static function (Session $session, SessionStore $store, string $id, array $input): array {
            $since = \is_int($input['since'] ?? null) && $input['since'] > 0 ? $input['since'] : 0;
            $events = $store->timeline($id, $since);

            // THE LAST SEQUENCE IS IN THE ANSWER, so whoever asks again knows from where. A client that works its own
            // cursor out can work it out wrong, and miss facts in silence.
            return ['ok' => true, 'session' => $id, 'since' => max([$since, ...array_filter(array_column($events, 'at'), 'is_int')]), 'events' => $events];
        });
    }

    /**
     * The machine's projection of the observation: the same facts, without one word more.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function observe(array $input): array
    {
        return $this->target->named($input, static function (SessionStore $store, string $id): array {
            $observed = $store->observation($id);

            // A SESSION THAT DOES NOT EXIST IS NOT SHOWN EMPTY: zeros everywhere send somebody to check the app, and
            // «it does not exist» to check the identifier. Painted alike, nobody can tell which.
            return $observed->exists ? ['ok' => true, 'result' => $observed->toArray()] : SessionTarget::missing($id);
        });
    }

    /**
     * How many mutations happened while a card that was still open went untouched.
     *
     * It does not say something is wrong, it says how much was NOT EXPLAINED. Zero is a clean session.
     */
    private static function unexplained(Session $session): int
    {
        return array_reduce($session->todos, static fn (int $worst, Todo $todo): int => $todo->status === TodoStatus::Done
            ? $worst : max($worst, $session->mutations - $todo->mutationsAt), 0);
    }

    /** @return array<string, mixed> */
    private static function whole(Session $session): array
    {
        return [
            'ok' => true,
            'session' => $session->id,
            'goal' => $session->goal,
            'mode' => $session->mode->value,
            'plan' => $session->plan,
            'todos' => array_map(static fn (Todo $t): array => $t->toArray(), $session->todos),
            'permissions' => $session->permissions,
            'turns' => \count($session->turns),
            'compactedThrough' => $session->compactedThrough,
            'question' => $session->question?->toArray(),
            // WHAT WAS LEFT OPEN, AND HOW MUCH CHANGED MEANWHILE. Derived from the state, never read from the closing
            // event: two places that keep the same count diverge, and one that derives it does not.
            'openWork' => array_values(array_map(
                static fn (Todo $t): array => [
                    'id' => $t->id,
                    'text' => $t->text,
                    'status' => $t->status->value,
                    // Through the contract: an older vendor has no `Todo::$origin`, and `?->` guards the dereference
                    // but not the read — the notice it prints destroys the screen of the TUI.
                    'origin' => ContratoInstalado::valorDeEnum($t, 'origin'),
                    'mutationsSince' => max(0, $session->mutations - $t->mutationsAt),
                ],
                array_filter($session->todos, static fn (Todo $t): bool => $t->status !== TodoStatus::Done),
            )),
            // WHAT WAS DECIDED, AND BY WHOM: this is where somebody asks «who authorized this?».
            'decisions' => array_map(
                static fn (array $d): array => [
                    'question' => $d['question'],
                    'answer' => $d['answer'],
                    // `by` keeps its `verified` next to it and is NOT flattened to a string: an id without its level
                    // of trust reads as a proven identity, and half of the time it is not one.
                    'by' => ($d['by'] ?? null) instanceof Principal ? $d['by']->toArray() : null,
                    // Present only when nobody decided: the window closed by itself.
                    'expired' => $d['expired'] ?? null,
                ],
                // An older vendor may have no `decisions`, and `array_map` over null is a TypeError, not a notice.
                ContratoInstalado::arreglo($session, 'decisions'),
            ),
            'endedBecause' => $session->endedBecause,
        ];
    }
}
