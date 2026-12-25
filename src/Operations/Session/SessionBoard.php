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
use Milpa\Agent\SessionProjector;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;

/**
 * One session's board: four columns, ALL of them derived from the stream (P19.5).
 *
 * THE BOARD HOLDS NO STATE. What you see is the fold of the stream, re-read on every call: the moment it kept its own
 * copy of which column a card is in, two places would answer «where does this stand?», and the only question left
 * would be when they part.
 *
 * THE COLUMNS ARE THE ENUM. They come from {@see TodoStatus}, so a new state is a column without touching this file,
 * and no state can exist that the board cannot paint.
 *
 * IT APPROVES NOTHING. Moving a card and consenting to an effect are not the same system: a board that did both with
 * one gesture would lose the distinction that makes this auditable.
 */
final readonly class SessionBoard
{
    /** Hold the way a session is named. */
    public function __construct(private SessionTarget $target)
    {
    }

    /**
     * The board of the session a call names.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function show(array $input): array
    {
        return $this->target->projected($input, self::columns(...));
    }

    /** @return array{ok: true, session: string, columns: array<string, list<array<string, mixed>>>, pending_question?: string, pending_question_id?: string, pending_promotion?: true} */
    private static function columns(Session $session, SessionStore $store, string $id): array
    {
        $columns = array_fill_keys(array_column(TodoStatus::cases(), 'value'), []);
        foreach (self::cardsInForce($session) as $todo) {
            // AN OPEN QUESTION HOLDS THE WORK IN FLIGHT: while the session waits for an answer, its in-progress cards
            // are not advancing. DERIVED here, never written to the stream — emitting `todo_changed` would be the
            // system fabricating the agent's bookkeeping. `held_by` says WHY the card sits here, so a surface can
            // tell the derived hold from a block the agent declared.
            $held = $session->question !== null && $todo->status === TodoStatus::InProgress;
            $columns[$held ? TodoStatus::Blocked->value : $todo->status->value][] = self::card($session, $todo) + ($held ? ['held_by' => 'question'] : []);
        }
        foreach (self::turns($session, $store, $id) as [$column, $card]) {
            $columns[$column][] = $card;
        }

        // THE OPEN QUESTION IS ON THE BOARD, because it is work stopped waiting for a person — and a board that does
        // not show it leaves the agent standing without anybody seeing it.
        return ['ok' => true, 'session' => $id, 'columns' => $columns]
            + ($session->question === null ? [] : (new AskedQuestion($session->question))->onABoard());
    }

    /**
     * The cards that speak for the work today; the rest stay in the stream, where they happened.
     *
     * Re-planning is what completes long work, and it is also what stacked copies: measured on a real session, TWENTY
     * pending cards for SIX tasks. Three things make a card step aside, and none of them is a guess at what the agent
     * meant: its plan generation is not the one in force (a plan with no version filters nothing), another card
     * DECLARED that it replaces it, or a later card says the same text. It hides rather than closes: closing would
     * need to know the older one is done, and nobody here does.
     *
     * @return list<Todo>
     */
    private static function cardsInForce(Session $session): array
    {
        $newest = $replaced = [];
        foreach ($session->todos as $todo) {
            $newest[self::normalised($todo->text)] = $todo->id;
            if ($todo->replaces !== null) {
                $replaced[$todo->replaces] = true;
            }
        }
        $generation = $session->planVersion;

        return array_values(array_filter($session->todos, static fn (Todo $todo): bool => !(
            ($generation > 0 && $todo->planVersion > 0 && $todo->planVersion !== $generation)
            || isset($replaced[$todo->id])
            || ($newest[self::normalised($todo->text)] ?? $todo->id) !== $todo->id
        )));
    }

    /** @return array<string, mixed> */
    private static function card(Session $session, Todo $todo): array
    {
        return [
            'id' => $todo->id,
            'text' => $todo->text,
            // THE VERSION TRAVELS: it lets whoever paints know whether a card moved or was only read again.
            'version' => $todo->version,
            'origin' => $todo->origin?->value,
            // HOW MANY MUTATIONS PASSED after this card was touched. `0` is a card up to date; a high number does not
            // say it is wrong, it says it was not explained.
            'unexplained' => max(0, $session->mutations - $todo->mutationsAt),
        ];
    }

    /**
     * THE WORK ITSELF, not only what the agent narrated (greenhouse evidence/0284–0287): ONE card per assistant turn,
     * read from stream order with zero todo calls. A turn is in progress only while it is the current one of a live
     * session — blocked when that turn waits on a question — and every other one is done.
     *
     * @return list<array{0: string, 1: array<string, mixed>}> each card with its column
     */
    private static function turns(Session $session, SessionStore $store, string $id): array
    {
        $cards = [];
        foreach ((new SessionProjector())->boardCards($store->stream($id)) as $projected) {
            $card = $projected['card'];
            if (($card['origin'] ?? '') !== 'turn') {
                continue;
            }
            $status = match (true) {
                $session->endedBecause !== null || ($card['to'] ?? 'done') !== 'doing' => TodoStatus::Done,
                $session->question !== null => TodoStatus::Blocked,
                default => TodoStatus::InProgress,
            };
            $cards[] = [$status->value, [
                'id' => \is_string($card['id'] ?? null) ? $card['id'] : '',
                'text' => \is_string($card['text'] ?? null) ? $card['text'] : '',
                'version' => 1,
                'origin' => 'turn',
                'mutated' => ($card['mutated'] ?? false) === true,
                'unexplained' => 0,
            ]];
        }

        return $cards;
    }

    /**
     * The comparable form of a card's text: same words, no accidents of punctuation or case.
     *
     * Deliberately blunt. A cleverer normaliser would start matching cards that merely resemble each other, and the
     * evidence only covers literal repeats.
     */
    private static function normalised(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9 ]/u', '', mb_strtolower($text)) ?? '');
    }
}
