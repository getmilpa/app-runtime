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

use Milpa\Agent\PendingQuestion;

/**
 * The question a session waits on, read as the fact its gate wrote in `why`.
 *
 * A promotion's question names the bytes its answer covers (greenhouse decisions/0628, 0633); every other question
 * names none, and what it asks for is an operation.
 */
final readonly class AskedQuestion
{
    /** @var array<array-key, mixed> the fact, or nothing when the question carries prose */
    public array $fact;

    /** Read the fact of a question once. */
    public function __construct(public PendingQuestion $asked)
    {
        $fact = json_decode((string) $asked->why, true);
        $this->fact = \is_array($fact) ? $fact : [];
    }

    /** Whether it asks for leave to run an operation. */
    public function asksForLeave(): bool
    {
        return str_starts_with($this->asked->id, 'perm:');
    }

    /** The digest it names as the bytes its answer covers, or null when it names none. */
    public function digest(): ?string
    {
        return \is_string($this->fact['digest'] ?? null) ? $this->fact['digest'] : null;
    }

    /** The trial it is about, or null when it is about none. */
    public function workspace(): ?string
    {
        $workspace = $this->fact['arguments']['workspace'] ?? null;

        return \is_string($workspace) ? $workspace : null;
    }

    /**
     * What a yes covers, as the answer says it (the first independent review of greenhouse decisions/0628, L7).
     *
     * A yes to a promotion's question admits exactly the changes it showed, of that trial: the gate admits it by
     * their digest alone, and a changed trial is asked again. Saying only the operation's name read as a yes for the
     * rest of the session.
     */
    public function coveredByAYes(string $operation): string
    {
        [$digest, $workspace] = [$this->digest(), $this->workspace()];

        return $digest !== null && $workspace !== null
            ? "{$operation} of trial «{$workspace}», exactly {$digest} (only these changes; a changed trial is asked again)"
            : $operation;
    }

    /**
     * How a board shows it: which question it is, so an answer from there names it (greenhouse decisions/0633).
     *
     * A PROMOTION IS ANSWERED WHERE ITS CODE IS READ (greenhouse decisions/0628): the board shows no code, so it says
     * so instead of offering the answer — the terminal and the Desktop's request show it.
     *
     * @return array{pending_question: string, pending_question_id: string, pending_promotion?: true}
     */
    public function onABoard(): array
    {
        $promotion = \is_array($this->fact['lands'] ?? null) || ($this->fact['operation'] ?? null) === 'sandbox:promote';

        return ['pending_question' => $this->asked->question, 'pending_question_id' => $this->asked->id]
            + ($promotion ? ['pending_promotion' => true] : []);
    }
}
