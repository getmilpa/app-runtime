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
        $budget = SessionTextPager::resolveBudget($input, $budget, 'agent:argument');
        if (\is_string($budget)) {
            return ['ok' => false, 'error' => $budget];
        }
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $seq = $input['seq'] ?? null;
        $argument = $input['argument'] ?? null;
        if ($session === '' || !\is_int($seq) || $seq < 1 || !\is_string($argument) || $argument === '') {
            return ['ok' => false, 'error' => 'session, positive integer seq and argument name are required'];
        }
        $event = SessionTextPager::findRecordedCall($this->sessions->stream($session), $seq);
        if (\is_string($event)) {
            return ['ok' => false, 'error' => $event];
        }
        $call = $event->payload;
        $content = $call['arguments'][$argument] ?? null;
        if (!\is_string($content) || !mb_check_encoding($content, 'UTF-8')) {
            return ['ok' => false, 'error' => 'argument must name a recorded UTF-8 string'];
        }
        $identity = ['v' => 1, 'session' => $session, 'seq' => $seq, 'argument' => $argument, 'sha256' => hash('sha256', $content)];
        $offset = SessionTextPager::resolveOffset(
            $input,
            $identity,
            ['v' => 1],
            $content,
            'argument',
            'argument cursor does not match this session, call and content',
            'argument',
        );
        if (\is_string($offset)) {
            return ['ok' => false, 'error' => $offset];
        }

        return SessionTextPager::paginate(
            $content,
            $offset,
            $budget,
            $identity,
            [
                'ok' => true,
                'session' => $identity['session'],
                'seq' => $identity['seq'],
                'argument' => $identity['argument'],
                'tool' => $call['tool'],
                'call_ok' => $call['ok'],
                'sha256' => $identity['sha256'],
            ],
            'result budget cannot fit argument metadata and one character',
        );
    }
}
