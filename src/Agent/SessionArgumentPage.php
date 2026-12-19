<?php

/**
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionStore;
use Milpa\ToolRuntime\Contracts\ResultBudget;

/** Pages a recorded textual argument, without copying it into another store or judging its code. */
final readonly class SessionArgumentPage
{
    public function __construct(private SessionStore $sessions)
    {
    }

    /**
     * Read a complete JSON page using the transport bound and immutable call identity.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function read(array $input, ?ResultBudget $budget): array
    {
        return RecordedCallPage::read($this->sessions, $input, $budget, 'agent:argument');
    }
}
