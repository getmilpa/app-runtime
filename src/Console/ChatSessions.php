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

namespace Milpa\AppRuntime\Console;

use Milpa\Agent\Session;

/** Which session a chat opens on, and the ones a person can pick. */
final readonly class ChatSessions
{
    /** Hold the house whose sessions are listed. */
    public function __construct(private ConsoleHouse $house)
    {
    }

    /**
     * EVERY CHAT IS A NEW SESSION unless the person says otherwise.
     *
     * Everything used to fall in one session called `chat`, and that mixed work that had nothing to do with each other:
     * a plan, its pending cards and the permissions granted for one task stayed in force in another.
     *
     *   coa chat              → a new session
     *   coa chat --continue   → the last one touched
     *   coa chat <id>         → that one, whether it exists or not (naming it creates it)
     *
     * @param \Closure(): ?string $last the last session touched, asked only when the person wants it
     */
    public static function opened(string $asked, \Closure $last): string
    {
        return match (true) {
            self::continues($asked) => $last() ?? self::fresh(),
            $asked !== '' && !str_starts_with($asked, '-') => $asked,
            default => self::fresh(),
        };
    }

    /** Whether what the person typed asks for the last session. */
    public static function continues(string $asked): bool
    {
        return $asked === '--continue' || $asked === '-c';
    }

    /**
     * The last session touched, or null when this app has none.
     *
     * «Last» is by its most recent turn and not by its name. A CHILD IS NOT A CONVERSATION SOMEBODY HAD: the children
     * write in the same stream and are usually the most recent, born in the middle of a turn, and `--continue` once
     * opened a sub-agent's session. A child is resumed with `agent:resume`, another verb and another authority.
     */
    public function last(): ?string
    {
        $last = null;
        $newest = -1;
        // ONE read of the log, not one per session — the same quadratic as the selector (greenhouse evidence/0265).
        foreach ($this->house->sessions()?->loadAll() ?? [] as $id => $session) {
            $seq = self::lastTurn($session);
            if ($session->parentId === null && $seq >= $newest) {
                $newest = $seq;
                $last = $id;
            }
        }

        return $last;
    }

    /**
     * The sessions of this app, from the most recent to the oldest, for `/sessions` to show.
     *
     * @return list<array{id: string, goal: string, turns: int, state: string, seq: int}>
     */
    public function choices(): array
    {
        $rows = [];
        // ONE read of the log, not one per session: `load()` in a loop froze this selector (greenhouse evidence/0265).
        foreach ($this->house->sessions()?->loadAll() ?? [] as $id => $session) {
            $rows[] = [
                'id' => $id,
                'goal' => $session->goal,
                'turns' => \count($session->turns),
                'state' => $session->endedBecause !== null
                    ? 'terminada'
                    : ($session->question !== null ? 'espera respuesta' : 'viva'),
                'seq' => self::lastTurn($session),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => $b['seq'] <=> $a['seq']);

        return $rows;
    }

    /** Where its last turn is in the log; zero when it has none. */
    private static function lastTurn(Session $session): int
    {
        return $session->turns === [] ? 0 : (int) ($session->turns[\count($session->turns) - 1]['seq'] ?? 0);
    }

    /**
     * The id of a new session: the date and a short suffix.
     *
     * Legible on purpose — `chat-0802-a3f1` — because whoever picks it up chooses it from a list. The date orders; the
     * suffix keeps two chats of one day apart.
     */
    private static function fresh(): string
    {
        return 'chat-' . date('md') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    }
}
