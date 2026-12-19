<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AiGateway\{AnswerJudge, AnswerVerdict};
use Milpa\EventStore\EventStoreInterface;

/** Bind the pure diagnostic judgment to this session and retain the raw candidate for replay. */
final readonly class SessionDiagnosticJudge implements AnswerJudge
{
    public const EVENT = 'session.diagnostic_judged';

    public function __construct(private EventStoreInterface $events, private string $session)
    {
    }

    /** Judge and record before the loop decides termination; storage failure cannot accept. */
    public function judge(string $candidate): AnswerVerdict
    {
        return SessionJudgment::record(
            $this->events,
            $this->session,
            self::EVENT,
            $candidate,
            fn (array $rows): AnswerVerdict => DiagnosticJudge::derive($this->session, $rows, $candidate),
        );
    }
}
