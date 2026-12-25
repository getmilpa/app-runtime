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

use Milpa\Agent\PendingQuestion;
use Milpa\AppRuntime\Support\Capabilities;

/**
 * A question that holds a session, as each kind of reader needs it: a line for a terminal, a structure for a surface
 * that has somewhere to answer (greenhouse decisions/0254).
 */
final class ParkedQuestion
{
    /**
     * The line that answers it where there is nowhere to type the answer: it names the options the question carries.
     *
     * SIGNED (greenhouse decisions/0522): an unsigned call changes nothing that lasts, and an answer does. A question that
     * names the bytes its answer covers is read before it is answered, and the answer names them (decisions/0633).
     */
    public static function hint(string $session, PendingQuestion $question): string
    {
        $fact = json_decode((string) $question->why, true);
        $digest = \is_array($fact) && \is_string($fact['digest'] ?? null) ? $fact['digest'] : null;

        return ($digest === null ? '' : 'read what it lands with: ' . Capabilities::cli() . 'agent:show --session=' . $session . ' — then ')
            . 'answer with: ' . Capabilities::cli() . 'agent:answer --session=' . $session
            . ' --answer=<' . implode('|', $question->options ?: ['your answer']) . '>'
            . ($digest === null ? '' : ' --digest=' . $digest) . ' --sign';
    }

    /**
     * The question as a surface with buttons reads it. `reason` is the STABLE code, not the prose: a projection that counts
     * pauses by motive should not have to parse a text that gets translated.
     *
     * @return array{id: string, text: string, options: list<string>, why: string|null, reason: string|null, expires_at: string|null}
     */
    public static function forASurface(PendingQuestion $question): array
    {
        return [
            'id' => $question->id,
            'text' => $question->question,
            'options' => $question->options,
            'why' => $question->why,
            'reason' => $question->reason,
            'expires_at' => $question->expiresAt,
        ];
    }
}
