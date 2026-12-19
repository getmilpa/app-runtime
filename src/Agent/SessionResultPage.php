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

/** Reads stored tool-result bytes without re-invoking the producer or judging its claims. */
final readonly class SessionResultPage
{
    /**
     * @param LegWindow|null $leg the window of the leg reading its own session right now, or `null` outside a leg
     *                            — then nothing but the result budget bounds a page, as before
     */
    public function __construct(private SessionStore $sessions, private ?LegWindow $leg = null)
    {
    }

    /**
     * Page one immutable recorded call under the caller's actual result budget.
     *
     * A null cursor ends the stored bytes, not necessarily the original producer's output.
     * Unknown or partial storage stays explicit even when every stored byte was returned.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function read(array $input, ?ResultBudget $budget): array
    {
        return RecordedCallPage::read($this->sessions, $input, $budget, 'agent:result', leg: $this->leg);
    }
}
