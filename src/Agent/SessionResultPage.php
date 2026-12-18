<?php

/**
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionEvent;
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
        $budget = SessionTextPager::resolveBudget($input, $budget, 'agent:result');
        if (\is_string($budget)) {
            return ['ok' => false, 'error' => $budget];
        }
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $seq = $input['seq'] ?? null;
        if ($session === '' || !\is_int($seq) || $seq < 1) {
            return ['ok' => false, 'error' => 'session and positive integer seq are required'];
        }
        $stream = $this->sessions->stream($session);
        $event = SessionTextPager::findRecordedCall($stream, $seq);
        if (\is_string($event)) {
            return ['ok' => false, 'error' => $event];
        }
        $call = $event->payload;
        $content = $call['result'] ?? null;
        if (!\is_string($content) || !mb_check_encoding($content, 'UTF-8')) {
            return ['ok' => false, 'error' => 'recorded result must be UTF-8 text'];
        }
        $storedChars = mb_strlen($content, 'UTF-8');
        $declaredChars = $call['resultChars'] ?? null;
        if ($declaredChars !== null && (!\is_int($declaredChars) || $declaredChars < $storedChars)) {
            return ['ok' => false, 'error' => 'recorded result length contradicts its stored text'];
        }
        $callDigest = hash('sha256', json_encode($event->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        $identity = ['v' => 1, 'kind' => 'result', 'session' => $session, 'seq' => $seq,
            'sha256' => hash('sha256', $content), 'call_sha256' => $callDigest];
        // A PAGE THE LEG CANNOT HOLD IS REFUSED, SAYING HOW MUCH IS LEFT (greenhouse decisions/0538 §3): evidence/1071's
        // third leg paged 28.9 KB of old results into a window 2k tokens from its wall, and died on the next call.
        $windowed = $this->tightenToLegWindow($stream, $content, $budget);
        if (\is_array($windowed)) {
            return $windowed;
        }
        $offset = SessionTextPager::resolveOffset(
            $input,
            $identity,
            ['v' => 1, 'kind' => 'result'],
            $content,
            'result',
            'result cursor does not match this session, call and stored result',
            'stored result',
        );
        if (\is_string($offset)) {
            return ['ok' => false, 'error' => $offset];
        }

        return SessionTextPager::paginate(
            $content,
            $offset,
            $windowed,
            $identity,
            [
                'ok' => true,
                'session' => $identity['session'],
                'seq' => $identity['seq'],
                'tool' => $call['tool'],
                'call_ok' => $call['ok'],
                'sha256' => $identity['sha256'],
                'call_sha256' => $identity['call_sha256'],
                'stored_chars' => $storedChars,
                'declared_chars' => $declaredChars,
                'storage_complete' => $declaredChars === null ? null : $declaredChars === $storedChars,
            ],
            'result budget cannot fit recorded-result metadata and one character',
        );
    }

    /**
     * @param list<\Milpa\EventStore\Event> $stream
     *
     * @return ResultBudget|array<string, mixed>
     */
    private function tightenToLegWindow(array $stream, string $content, ResultBudget $budget): ResultBudget|array
    {
        if ($this->leg === null) {
            return $budget;
        }
        $room = $this->leg->roomAfter(self::lastUsage($stream));
        if ($room === null) {
            return $budget;
        }
        $pageChars = LegWindow::pageChars($room);
        if ($pageChars < LegWindow::MIN_PAGE_CHARS) {
            $needed = (int) ceil(min($budget->maxCharacters, mb_strlen($content, 'UTF-8')) / LegWindow::CHARS_PER_TOKEN);

            return [
                'ok' => false,
                'error' => "{$room} tokens left in this leg's window; this page would need about {$needed}. "
                    . 'End the leg with what you have — the next leg starts with room — or read a smaller part of the source.',
                'room_tokens' => $room,
                'needed_tokens' => $needed,
            ];
        }

        return $pageChars < $budget->maxCharacters ? $budget->tightenedTo($pageChars) : $budget;
    }

    /**
     * The provider's count of the leg's last call — the usage of the newest `session.model_returned` that carried one.
     *
     * @param list<\Milpa\EventStore\Event> $stream
     *
     * @return array<string, mixed>
     */
    private static function lastUsage(array $stream): array
    {
        for ($i = \count($stream) - 1; $i >= 0; --$i) {
            $usage = $stream[$i]->type === SessionEvent::ModelReturned->value ? ($stream[$i]->payload['usage'] ?? null) : null;
            if (\is_array($usage) && $usage !== []) {
                return $usage;
            }
        }

        return [];
    }
}
