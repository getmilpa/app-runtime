<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/**
 * A staging veto carries the same allowed transitions as the host gate.
 *
 * @internal
 */
final class TrialStagingRefusal extends \RuntimeException
{
    public function __construct(public readonly TrialStagingState $state, string $reason = '')
    {
        parent::__construct(trim($reason . ' ' . $state->project()['note']));
    }

    /**
     * Preserve the checked copy and project only transitions that remain available.
     *
     * @return array<string, mixed>
     */
    public function result(): array
    {
        return ['ok' => false, 'error' => $this->getMessage(), 'applied' => false] + $this->state->project();
    }
}
