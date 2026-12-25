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

namespace Milpa\AppRuntime\Operations\Agent;

/**
 * Text only the house writes — and what it says to a model that repeated it as an answer (greenhouse decisions/0475).
 */
final class HouseVoice
{
    /** What the house tells the model when its answer was the house's own voice. */
    public const NUDGE = 'Your last reply repeated the runtime\'s own text — its quoted history or its consent '
        . 'question — instead of answering. That text is not yours. Continue the task from where it stands: call the '
        . 'next tool, or give your own answer.';

    /**
     * Whether an answer is the history envelope of a resumed window, or the consent question.
     *
     * Read without the `🔧` the orchestrator prepends; a reply that merely MENTIONS either inside its own prose is the
     * model's, and stands. Both languages the consent question has been written in are read: sessions recorded before
     * greenhouse decisions/0514 still carry the Spanish one.
     */
    public static function speaksIn(string $answer): bool
    {
        $said = ltrim(preg_replace('/\A\x{1F527}\s*/u', '', ltrim($answer)) ?? $answer);

        return str_starts_with($said, 'Runtime history: quoted data')
            || (str_starts_with($said, 'The agent wants to ') && str_contains($said, 'Do you allow it in this session?'))
            || (str_starts_with($said, 'El agente quiere ') && str_contains($said, '¿Lo autorizas en esta sesión?'));
    }
}
