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
 * What a delegating session hands the sub-agent it opens: the errand, the child's own session, and what it remembers.
 */
final readonly class ChildErrand
{
    /**
     * @param string                                                    $brief          what the parent asked, which is to the child what the person's request is to the parent
     * @param string                                                    $session        the child's own session
     * @param array<int, array{role: string, content: string}>          $history        empty when spawned, the child's window when resumed
     * @param list<string>                                              $first          the tools that must run first in this turn
     * @param list<array{role: string, content: string, class: string}> $declaredWindow the same history, as its session composed it
     */
    public function __construct(
        public string $brief,
        public string $session,
        public array $history,
        public array $first,
        public array $declaredWindow,
    ) {
    }
}
