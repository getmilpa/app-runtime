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
use Milpa\AppRuntime\Agent\GrantedCall;
use Milpa\AppRuntime\Agent\SeatFrontier;
use Milpa\AppRuntime\Agent\WhoDecided;

/**
 * What a seat's session is told, and what the house keeps, after a person decided its refusal.
 *
 * THE SESSION IS TOLD WHAT CHANGED (greenhouse decisions/0495). A grant changes what the seat may do, not what it
 * knows: a plain «continue» kept retrying what it had invented (evidence/1026). So the house records the fact it just
 * made as a turn the model reads. It asks nothing and grants nothing more. AND WHICH CALL IT WAS GIVEN FOR, as a fact
 * (decisions/0577): the seat's next leg opens with that recorded call instead of asking the model to retype it. The
 * sentence tells the model; the fact tells the house, which never reads a grant out of words.
 */
final readonly class GrantNotice
{
    /** Hold the house whose log keeps the fact. */
    public function __construct(private SessionHouse $house)
    {
    }

    /**
     * Keep which call was granted, then tell the session.
     *
     * @param \Closure(): array<string, string|int> $facts what else the fact carries, asked only when there is a call to keep it with
     * @param string                                $said  the sentence after who decided
     */
    public function leave(SessionStore $store, string $session, int $seq, string $permission, string $by, \Closure $facts, string $said): void
    {
        $log = $this->house->log();
        if ($log !== null) {
            foreach ($store->stream($session) as $call) {
                if ($call->seq === $seq) {
                    GrantedCall::granted($log, $session, $call, $permission, $by, $facts());
                }
            }
        }
        $store->recordTurn($session, 'user', SeatFrontier::NOTICE_PREFIX . WhoDecided::said($by) . $said);
    }
}
