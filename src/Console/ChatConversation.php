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
use Milpa\AppRuntime\Operations\SessionOperations;

/**
 * What the chat's screen asks of the house: a turn, an answer, another session.
 *
 * The screen assembles no orchestrator and picks no provider: everything goes through the SAME operations `coa agent`
 * and `coa agent:answer` run, because a second way to the same thing is how the terminal and the TUI end up answering
 * differently.
 */
final class ChatConversation
{
    /**
     * Hold the session the chat runs on and how an operation is run from it.
     *
     * @param string                                                        $session the session of the chat; it changes with `/sessions`
     * @param \Closure(string, array<string, mixed>): ?array<string, mixed> $run     an operation by its name, through the chat's door; null when the app declares none
     */
    public function __construct(private readonly ConsoleHouse $house, public string $session, private readonly \Closure $run)
    {
    }

    /**
     * Ask the agent, or attend `/sessions` here before it reaches it.
     *
     * Switching sessions is no question: it changes the subject of the conversation. Sending it to the model would
     * spend a provider call on something the system already knows, and answer it by interpreting instead of doing.
     *
     * @return array{ok: bool, answer?: string, steps?: int, tools?: int, error?: string, hint?: string}
     */
    public function ask(string $prompt): array
    {
        if (str_starts_with($prompt, '/sessions')) {
            return $this->move(trim(mb_substr($prompt, \strlen('/sessions'))));
        }

        /** @var array{ok: bool, answer?: string, steps?: int, tools?: int, compacted?: bool, error?: string, hint?: string, paused?: bool, exhausted?: bool, interrupted?: bool} */
        return ($this->run)('agent', ['prompt' => $prompt, 'session' => $this->session])
            ?? ['ok' => false, 'error' => 'esta app no declara la operación `agent`'];
    }

    /** Move the chat to a session the person picked. */
    public function continue(string $id): void
    {
        $this->session = $id;
    }

    /**
     * The session the chat runs on, re-read on every frame.
     *
     * Re-read and not kept because every turn changes it: a copy in the screen would be the one of a while ago, and an
     * interface that shows an old state with the face of a current one is worse than one that does not show it.
     */
    public function session(): ?Session
    {
        return $this->house->sessions()?->load($this->session);
    }

    /**
     * The open question of a DIRECT sub-agent of the chat's session, or null (Q-P19-Q).
     *
     * Re-read on every call: a child that paused while the person was reading has to appear without reopening anything.
     *
     * @return array{session: string, question: string, options: list<string>, id: string, why: ?string}|null
     */
    public function childQuestion(): ?array
    {
        $store = $this->house->sessions();
        if ($store === null) {
            return null;
        }
        foreach ($store->ids() as $id) {
            $child = str_starts_with($id, $this->session . '.sub-') ? $store->load($id) : null;
            // `parentId` of the stream, not the prefix of the name: the name is the spawner's convention, the filiation
            // is an appended fact — and the fact decides.
            if ($child === null || $child->parentId !== $this->session || $child->question === null) {
                continue;
            }

            return [
                'session' => $id,
                'question' => $child->question->question,
                'options' => $child->question->options,
                // What the screen needs to show a promotion's code and to say which question it answers
                // (greenhouse decisions/0633): the id and the fact, not only the sentence.
                'id' => $child->question->id,
                'why' => $child->question->why,
            ];
        }

        return null;
    }

    /**
     * Answer the question of a sub-agent, by the SAME operation that answers one's own.
     *
     * @param array<string, mixed> $seen what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, granted?: string|null, error?: string}
     */
    public function answerChild(string $child, string $answer, array $seen = []): array
    {
        return $this->decide(['session' => $child, 'answer' => $answer], $seen);
    }

    /**
     * Answer the pending question of the chat's session — `agent:answer` without leaving the TUI.
     *
     * @param array<string, mixed> $seen what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, granted?: string|null, error?: string}
     */
    public function answer(string $answer, array $seen = []): array
    {
        return $this->decide(['session' => $this->session, 'answer' => $answer], $seen);
    }

    /**
     * Counter the question: the free text goes as `counter`, not as `answer` (decisions/0064).
     *
     * @param array<string, mixed> $seen what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, countered?: string, granted?: string|null, error?: string}
     */
    public function counter(string $counter, array $seen = []): array
    {
        return $this->decide(['session' => $this->session, 'counter' => $counter], $seen);
    }

    /**
     * The chat's «yes, but…»: a structural envelope goes to agent:answer as `envelope`, which meets it against the
     * gate's declared ceiling AT THE GATE and runs the same call if it fits (greenhouse evidence/0299, decisions/0067).
     *
     * @param array<string, string> $envelope
     * @param array<string, mixed>  $seen     what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, granted?: string|null, envelope?: array<string, mixed>, tightened?: list<string>, error?: string}
     */
    public function tighten(array $envelope, array $seen = []): array
    {
        return $this->decide(['session' => $this->session, 'envelope' => $envelope], $seen);
    }

    /**
     * The board of the chat's session, from the ONE Live component (greenhouse evidence/0297): folded again on each
     * frame, so it follows the stream — the same fold the web host renders.
     *
     * @return array<string, mixed>
     */
    public function board(): array
    {
        foreach ((new SessionOperations($this->house->container()))->operations() as $operation) {
            if ($operation->name === 'agent:board' && \is_callable($operation->handler)) {
                return ($operation->handler)(['session' => $this->session]);
            }
        }

        return ['ok' => false, 'error' => 'no board'];
    }

    /**
     * What the screen showed, as the answer carries it (greenhouse decisions/0633): the question's id and, for a
     * question that names its bytes, their digest — nothing else rides along.
     *
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $seen
     *
     * @return array{ok: bool, countered?: string, granted?: string|null, envelope?: array<string, mixed>, tightened?: list<string>, error?: string}
     */
    private function decide(array $answer, array $seen): array
    {
        $named = array_filter(
            ['question' => $seen['question'] ?? null, 'digest' => $seen['digest'] ?? null],
            static fn (mixed $value): bool => \is_string($value) && $value !== '',
        );

        /** @var array{ok: bool, countered?: string, granted?: string|null, envelope?: array<string, mixed>, tightened?: list<string>, error?: string} */
        return ($this->run)('agent:answer', $answer + $named)
            ?? ['ok' => false, 'error' => 'esta app no declara la operación `agent:answer`'];
    }

    /**
     * List the sessions, or move to one — the chat's `/sessions`.
     *
     * With no argument it lists what is needed to choose. With an id it moves, and an id that does not exist is said
     * instead of opening an empty session by that name: a silent default would leave somebody talking to a session they
     * believed had a history.
     *
     * @return array{ok: bool, answer?: string, error?: string}
     */
    private function move(string $id): array
    {
        $listed = ($this->run)('agent:sessions', []);
        /** @var list<array<string, mixed>> $sessions */
        $sessions = \is_array($listed['sessions'] ?? null) ? $listed['sessions'] : [];
        if ($id === '') {
            return ['ok' => true, 'answer' => $sessions === []
                ? 'no hay sesiones todavía. Escribe algo y ésta se abre sola.'
                : implode("\n", ['sesiones — escribe `/sessions <id>` para cambiarte:', ...array_map($this->row(...), $sessions)])];
        }
        if (!\in_array($id, array_map(static fn (array $s): string => (string) ($s['session'] ?? ''), $sessions), true)) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}» — `/sessions` te las lista"];
        }
        $this->session = $id;

        return ['ok' => true, 'answer' => "ahora estás en «{$id}». Su plan y sus pendientes ya están aquí."];
    }

    /**
     * Where a session stands, how many cards it has pending and HOW MUCH WAS LEFT UNEXPLAINED.
     *
     * @param array<string, mixed> $session
     */
    private function row(array $session): string
    {
        $unexplained = \is_int($session['unexplained'] ?? null) ? $session['unexplained'] : 0;

        return sprintf(
            '  %-18s %-20s %d pendiente(s)%s%s',
            (string) ($session['session'] ?? '?'),
            (string) ($session['state'] ?? '?'),
            \is_int($session['pending'] ?? null) ? $session['pending'] : 0,
            $unexplained > 0 ? sprintf(' · %d cambio(s) sin explicar', $unexplained) : '',
            ((string) ($session['session'] ?? '')) === $this->session ? '   ← estás aquí' : '',
        );
    }
}
