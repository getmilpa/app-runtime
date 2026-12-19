<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AnswerVerdict;
use Milpa\EventStore\CorruptEventException;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;

/**
 * A native judgment binds the exact candidate to the session's complete evidence.
 * A projection that drops model input is insufficient for this read.
 *
 * @internal
 */
final class SessionJudgment
{
    /**
     * Store a verdict only after the full stream and the next position are readable.
     * Corruption can surface in either read. Stop without retrying an append or recording
     * a substitute verdict. Other storage errors still reach the caller.
     *
     * @param \Closure(list<Event>): AnswerVerdict $derive
     */
    public static function record(
        EventStoreInterface $events,
        string $session,
        string $type,
        string $candidate,
        \Closure $derive,
    ): AnswerVerdict {
        try {
            $verdict = $derive((new SessionStore($events))->stream($session));
            $events->append(new Event(
                SessionStore::PREFIX . $session,
                $type,
                ['candidate' => $candidate, 'verdict' => $verdict->toArray()],
                $events->nextSeq(),
            ));

            return $verdict;
        } catch (CorruptEventException) {
            return new AnswerVerdict('indeterminate', hash('sha256', $candidate), 'corrupt_event_evidence');
        }
    }
}
