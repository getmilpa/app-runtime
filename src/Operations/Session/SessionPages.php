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

use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Agent\RunLease;
use Milpa\AppRuntime\Agent\SessionArgumentPage;
use Milpa\AppRuntime\Agent\SessionResultPage;
use Milpa\Runtime\Config;
use Milpa\ToolRuntime\Contracts\ToolContext;

/** The recorded argument and the recorded result of one call, page by page. */
final readonly class SessionPages
{
    /** Hold the house whose sessions recorded the calls. */
    public function __construct(private SessionHouse $house)
    {
    }

    /**
     * One page of a recorded argument.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function argument(array $input, ?ToolContext $authority): array
    {
        $sessions = $this->house->sessions();

        return $sessions === null ? SessionTarget::NO_STORE : (new SessionArgumentPage($sessions))->read($input, $authority?->resultBudget);
    }

    /**
     * One page of a recorded result, sized to the leg that reads it.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function result(array $input, ?ToolContext $authority): array
    {
        $sessions = $this->house->sessions();

        return $sessions === null
            ? SessionTarget::NO_STORE
            : (new SessionResultPage($sessions, $this->runningLeg($input, $authority)))->read($input, $authority?->resultBudget);
    }

    /**
     * The window of the leg paging its OWN session right now, or `null` (greenhouse decisions/0538 §3).
     *
     * Only a call the loop sent carries a result budget, and only a session whose run lease is held has a leg whose
     * last call the stream's newest count describes. A person at a terminal, or a leg reading another session, gets
     * the page as before.
     *
     * @param array<string, mixed> $input
     */
    private function runningLeg(array $input, ?ToolContext $authority): ?LegWindow
    {
        $session = CallInput::text($input, 'session');
        $kernel = $this->house->kernel();
        if ($authority?->resultBudget === null || $session === '' || $kernel === null
            || !RunLease::held($kernel->root(), $session)) {
            return null;
        }

        return LegWindow::of($this->house->service(Config::class));
    }
}
