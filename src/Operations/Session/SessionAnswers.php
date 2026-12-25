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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AffirmativeAnswer;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\Command\InvocationContext;

/**
 * What a person decides about a session that waits: answer its question, counter it, tighten it, or discard it.
 *
 * It asks for no signature because it IS the gate: demanding a consent to give a consent is a stair with no floor.
 * What keeps it honest is that it can only grant what the session had already asked for.
 */
final readonly class SessionAnswers
{
    /** Hold the house, the way a session is named, who answers it, how it continues and the envelope's judge. */
    public function __construct(
        private SessionHouse $house,
        private SessionTarget $target,
        private WhoAnswers $who,
        private SessionContinuation $continuation,
        private EnvelopeAnswer $envelope,
    ) {
    }

    /**
     * Answer the question that paused a session.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function answer(array $input, ?InvocationContext $caller): array
    {
        return self::unattributed($caller, 'contestar', 'autentica la petición: un permiso sin principal no es auditable')
            ?? $this->target->named($input, $this->answerTo(...), $caller);
    }

    /**
     * Discard a session: it stops waiting and nothing can resume it.
     *
     * DISCARDING BELONGS TO THE PERSON, which is why this never enters the agent's catalogue. A child pauses asking
     * for leave; if its parent could discard it, the question a person had to see would disappear unseen, and the
     * record would say the session was closed instead of that a permission was never asked. A parent's control over
     * its child already exists and is enough: not resuming it.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function discard(array $input, ?InvocationContext $caller): array
    {
        return self::unattributed($caller, 'descartar', 'autentica la petición: cerrar una sesión sin principal no es auditable')
            ?? $this->target->named($input, $this->close(...), $caller);
    }

    /**
     * Require attribution before looking up a session on channels that promise it.
     *
     * On a channel with identity — web, MCP — deciding without a verifiable actor would write it under the name of
     * the technical process, and that record reads as audit without being one. The terminal is the honest case and
     * stays allowed: there is no actor there, and the record says so.
     *
     * @return array{ok: false, error: string, hint: string}|null
     */
    private static function unattributed(?InvocationContext $caller, string $act, string $hint): ?array
    {
        return $caller !== null && $caller->channel !== 'cli' && !$caller->isAttributable()
            ? ['ok' => false, 'error' => sprintf('%s por «%s» exige un actor verificado, y esta invocación no lo trae', $act, $caller->channel), 'hint' => $hint]
            : null;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function close(SessionStore $store, string $id, array $input, ?InvocationContext $caller): array
    {
        // THE REASON IS MANDATORY. A session closed without saying why leaves whoever reads the stream tomorrow with
        // an ending and no cause — and it looks identical to work that was finished.
        $because = CallInput::text($input, 'because');
        if ($because === '') {
            return ['ok' => false, 'error' => 'falta `because`: por qué se descarta, y queda en el stream'];
        }

        $session = $this->target->editable($store, $id, $caller, 'discarded');
        if (\is_array($session)) {
            return $session;
        }
        $store->end($id, $because);

        return ['ok' => true, 'session' => $id];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function answerTo(SessionStore $store, string $id, array $input, ?InvocationContext $caller): array
    {
        $answer = CallInput::text($input, 'answer');
        $counter = CallInput::text($input, 'counter');
        $envelope = \is_array($input['envelope'] ?? null) ? $input['envelope'] : null;
        $given = (int) ($answer !== '') + (int) ($counter !== '') + (int) ($envelope !== null);
        if ($given !== 1) {
            return ['ok' => false, 'error' => $given === 0
                ? 'falta `answer`, `counter` o `envelope`: qué contestas, qué contraofertas, o qué aprietas'
                : '`answer`, `counter` y `envelope` son excluyentes: o autorizas/niegas, o contraofertas el valor, o aprietas el sobre'];
        }

        $session = $this->target->editable($store, $id, $caller, 'answered');
        if (\is_array($session)) {
            return $session;
        }
        if ($session->question === null) {
            // Answering what nobody asked is not innocuous: appended alone, it would leave a loose turn the model
            // would read as context on its next leg.
            return [
                'ok' => false,
                'error' => "la sesión «{$id}» no está esperando ninguna respuesta",
                'hint' => 'run it with `php bin/coa agent "…" --session=' . $id . ' --sign`',
            ];
        }

        $question = new AskedQuestion($session->question);
        $mistaken = self::notWhatWasSeen($question, $id, $input);

        return match (true) {
            $mistaken !== null => ['ok' => false, 'error' => $mistaken],
            $envelope !== null => $this->envelope->tighten($store, $id, $question, $envelope, $caller),
            $counter !== '' => $this->counter($store, $id, $question, $counter, $caller),
            default => $this->decide($store, $id, $question, $answer, $caller),
        };
    }

    /**
     * THE ANSWER NAMES WHAT IT SAW (greenhouse decisions/0633), or why it does not cover the question waiting now.
     *
     * `agent:answer` answers the question waiting NOW, and a screen can be showing an older one: a board left open, a
     * request whose «answered» never arrived. So an answer may name the question it was given, and an answer to a
     * question that names its bytes — a promotion, whose yes lands agent-written code and whose no discards the
     * trial — must name those bytes.
     *
     * @param array<string, mixed> $input
     */
    private static function notWhatWasSeen(AskedQuestion $question, string $id, array $input): ?string
    {
        $seen = CallInput::text($input, 'question');
        if ($seen !== '' && $seen !== $question->asked->id) {
            return "the question you were shown («{$seen}») is not the one waiting now («{$question->asked->id}»); nothing was answered — read it again";
        }
        $bytes = $question->digest();
        $named = CallInput::text($input, 'digest');

        return match (true) {
            $bytes === null || $named === $bytes => null,
            $named === '' => "this question names the changes its answer covers, and the answer names none; nothing was answered — read them with agent:show --session={$id} and answer with --digest={$bytes}",
            default => "the changes you were shown ({$named}) are not the ones this question names ({$bytes}); nothing was answered — read them again with agent:show --session={$id}",
        };
    }

    /**
     * COUNTERING IS RE-PROPOSING, NEVER GRANTING (decisions/0064). This path cannot reach `grant()`: it resolves the
     * question — the session can run again —, seeds the person's constraint as a turn the agent reads to RE-PROPOSE,
     * and says `granted: null`. The re-proposed call faces the gate from zero, so a counter cannot raise authority.
     *
     * @return array<string, mixed>
     */
    private function counter(SessionStore $store, string $id, AskedQuestion $question, string $counter, ?InvocationContext $caller): array
    {
        $store->answer($id, $question->asked->id, '⟲ contraoferta: ' . $counter, $this->who->principal($caller), WhoAnswers::process($caller));
        $store->recordTurn(
            $id,
            'user',
            'Contraoferta a «' . $question->asked->question . '»: ' . $counter
                . '. Vuelve a proponer la operación con eso; seguirá requiriendo mi permiso.',
        );

        return [
            'ok' => true,
            'session' => $id,
            'answered' => $question->asked->id,
            'countered' => $counter,
            'granted' => null,
            'hint' => $this->continuation->hint($id, $store),
        ];
    }

    /**
     * A yes to a question of LEAVE grants that operation for the rest of the session. What it grants comes from the
     * question's id and never from what somebody types: nothing the session did not ask for can be authorized.
     *
     * @return array<string, mixed>
     */
    private function decide(SessionStore $store, string $id, AskedQuestion $question, string $answer, ?InvocationContext $caller): array
    {
        $store->answer($id, $question->asked->id, $answer, $this->who->principal($caller), WhoAnswers::process($caller));

        $granted = $question->asksForLeave() && AffirmativeAnswer::is($answer) ? substr($question->asked->id, 5) : null;
        if ($granted !== null) {
            // A PROMOTION'S YES IS NOT A GRANT FOR THE SESSION (the third independent review of greenhouse
            // decisions/0628, L-D): the gate admits it by the digest in this answer alone, so no row says otherwise.
            if ($question->digest() === null) {
                $store->grant($id, $granted);
            }
        } elseif ($question->asked->id === 'perm:sandbox:promote') {
            $this->discardTrial($question, $store, $id);
        }

        return [
            'ok' => true,
            'session' => $id,
            'answered' => $question->asked->id,
            'granted' => $granted === null ? null : $question->coveredByAYes($granted),
            'hint' => $this->continuation->hint($id, $store),
        ];
    }

    /**
     * DISCARD-ON-REJECT (greenhouse decisions/0071, Precondition B; decisions/0641, D): a «no» to a promotion is
     * terminal — the trial is dead — so it is discarded and recorded as `session.trial_discarded` in the answered
     * session. A question that names no trial, or a house with no root to find it in, cleans up nothing and never
     * throws.
     */
    private function discardTrial(AskedQuestion $question, SessionStore $store, string $id): void
    {
        $workspace = $question->workspace();
        $kernel = $workspace === null || $workspace === '' ? null : $this->house->kernel();
        $trial = $kernel === null ? null : TrialWorkspace::open($kernel->root(), $workspace);
        if ($trial === null) {
            return;
        }
        $trial->discard();
        $store->recordTrialDiscard($id, ['workspace' => $workspace]);
    }
}
