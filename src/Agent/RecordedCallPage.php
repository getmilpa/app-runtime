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

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\Command\Consent\OperationId;
use Milpa\EventStore\Event;
use Milpa\ToolRuntime\Contracts\ResultBudget;

/**
 * The identity and storage metadata of one field of a recorded tool call.
 * SessionTextPager handles the byte offsets and the transport budget.
 *
 * @internal
 */
final readonly class RecordedCallPage
{
    /** @param array<string, mixed> $input */
    private function __construct(
        private array $input,
        private string $session,
        private Event $event,
        private ?string $argument,
    ) {
    }

    /**
     * Read one textual field of exactly one recorded call. A result keeps its storage
     * metadata and leg limit. An argument keeps its name in the original cursor format.
     *
     * @param 'agent:argument'|'agent:result' $operation
     * @param array<string, mixed>            $input
     *
     * @return array<string, mixed>
     */
    public static function read(SessionStore $sessions, array $input, ?ResultBudget $budget, string $operation, ?LegWindow $leg = null): array
    {
        $argumentPage = $operation === 'agent:argument';
        $budget = SessionTextPager::resolveBudget($input, $budget, $operation);
        if (\is_string($budget)) {
            return ['ok' => false, 'error' => $budget];
        }
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $seq = $input['seq'] ?? null;
        $argument = $argumentPage ? ($input['argument'] ?? '') : null;
        if (!self::validKey($session, $seq, $argument)) {
            return ['ok' => false, 'error' => $argumentPage
                ? 'session, positive integer seq and argument name are required'
                : 'session and positive integer seq are required'];
        }
        $stream = $sessions->stream($session);
        $event = self::findTarget($stream, $seq, $argumentPage);

        return \is_string($event)
            ? ['ok' => false, 'error' => $event]
            : (new self($input, $session, $event, $argument))->page($budget, $stream, $leg);
    }

    /** @param list<Event> $stream */
    private static function findTarget(array $stream, int $seq, bool $argumentPage): Event|string
    {
        $event = SessionTextPager::findRecordedCall($stream, $seq);
        if (\is_string($event)) {
            return $event;
        }
        $tool = $event->payload['tool'] ?? null;
        if (!$argumentPage && \is_string($tool) && (new OperationId('agent:result'))->is($tool)) {
            return "seq {$seq} is itself an agent_result lookup; pass the original tool call's seq directly instead of paging an agent_result wrapper";
        }

        return $event;
    }

    /**
     * @phpstan-assert-if-true non-empty-string|null $name
     * @phpstan-assert-if-true positive-int $seq
     */
    private static function validKey(string $session, mixed $seq, mixed $name): bool
    {
        return $session !== '' && \is_int($seq) && $seq > 0 && ($name === null || (\is_string($name) && $name !== ''));
    }

    /** @param array<string, mixed> $call */
    private static function text(array $call, ?string $argument): ?string
    {
        $content = $argument === null ? ($call['result'] ?? null) : ($call['arguments'][$argument] ?? null);

        return \is_string($content) && mb_check_encoding($content, 'UTF-8') ? $content : null;
    }

    /**
     * @param list<Event> $stream
     *
     * @return array<string, mixed>
     */
    private function page(ResultBudget $budget, array $stream, ?LegWindow $leg): array
    {
        $call = $this->event->payload;
        $result = $this->argument === null;
        $content = self::text($call, $this->argument);
        if ($content === null) {
            return ['ok' => false, 'error' => $result ? 'recorded result must be UTF-8 text' : 'argument must name a recorded UTF-8 string'];
        }
        $key = ['session' => $this->session, 'seq' => $this->event->seq] + ($result ? [] : ['argument' => $this->argument]);
        $base = ['ok' => true] + $key + ['tool' => $call['tool'], 'call_ok' => $call['ok']];
        $hashes = ['sha256' => hash('sha256', $content)];
        $extra = [];
        if ($result) {
            $stored = mb_strlen($content, 'UTF-8');
            $declared = $call['resultChars'] ?? null;
            if (!self::consistentLength($declared, $stored)) {
                return ['ok' => false, 'error' => 'recorded result length contradicts its stored text'];
            }
            $extra = ['stored_chars' => $stored, 'declared_chars' => $declared, 'storage_complete' => $declared === null ? null : $declared === $stored];
            $hashes['call_sha256'] = hash('sha256', json_encode($this->event->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
            // Evidence/1071: refuse a page the leg cannot hold, before testing the cursor (decisions/0538 §3).
            $budget = self::tightenToLegWindow($stream, $stored, $budget, $leg);
        }

        return \is_array($budget) ? $budget : $this->slice($content, $budget, $key + $hashes, $base + $hashes + $extra, $result);
    }

    private static function consistentLength(mixed $declared, int $stored): bool
    {
        return $declared === null || (\is_int($declared) && $declared >= $stored);
    }

    /**
     * @param array<string, int|string> $key
     * @param array<string, mixed>      $fields
     *
     * @return array<string, mixed>
     */
    private function slice(string $content, ResultBudget $budget, array $key, array $fields, bool $result): array
    {
        $required = $result ? ['v' => 1, 'kind' => 'result'] : ['v' => 1];
        $identity = $required + $key;
        $offset = SessionTextPager::resolveOffset(
            $this->input,
            $identity,
            $required,
            $content,
            $result ? 'result' : 'argument',
            $result ? 'result cursor does not match this session, call and stored result' : 'argument cursor does not match this session, call and content',
            $result ? 'stored result' : 'argument',
        );

        return \is_string($offset) ? ['ok' => false, 'error' => $offset] : SessionTextPager::paginate(
            $content,
            $offset,
            $budget,
            $identity,
            $fields,
            $result
                ? 'result budget cannot fit recorded-result metadata and one character'
                : 'result budget cannot fit argument metadata and one character',
        );
    }

    /**
     * @param list<Event> $stream
     *
     * @return ResultBudget|array<string, mixed>
     */
    private static function tightenToLegWindow(array $stream, int $storedChars, ResultBudget $budget, ?LegWindow $leg): ResultBudget|array
    {
        $room = $leg?->roomAfter(self::lastUsage($stream));
        if ($room === null) {
            return $budget;
        }
        $pageChars = LegWindow::pageChars($room);
        if ($pageChars < LegWindow::MIN_PAGE_CHARS) {
            $needed = (int) ceil(min($budget->maxCharacters, $storedChars) / LegWindow::CHARS_PER_TOKEN);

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
     * @param list<Event> $stream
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
