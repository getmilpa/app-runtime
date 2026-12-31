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

use Milpa\EventStore\Event;
use Milpa\ToolRuntime\Contracts\ResultBudget;

/**
 * Shared UTF-8 cursor pagination under a {@see ResultBudget} for recorded session text readers
 * ({@see SessionArgumentPage}, {@see SessionResultPage}).
 *
 * @internal
 */
final class SessionTextPager
{
    /**
     * Resolves a single recorded `session.tool_called` event with valid tool/outcome metadata.
     *
     * @param list<Event> $stream
     */
    public static function findRecordedCall(array $stream, int $seq): Event|string
    {
        $selected = array_values(array_filter($stream, static fn (Event $event): bool => $event->seq === $seq));
        if (\count($selected) !== 1 || $selected[0]->type !== 'session.tool_called') {
            return 'seq must identify one recorded tool call in this session';
        }
        $call = $selected[0]->payload;
        if (!\is_string($call['tool'] ?? null) || !\is_bool($call['ok'] ?? null)) {
            return 'recorded call has invalid tool or outcome metadata';
        }

        return $selected[0];
    }

    /**
     * Resolves an effective result budget from optional `max_chars` input and transport budget.
     *
     * @param array<string, mixed> $input
     */
    public static function resolveBudget(array $input, ?ResultBudget $budget, string $operation): ResultBudget|string
    {
        if (\array_key_exists('max_chars', $input)) {
            if (!\is_int($input['max_chars']) || $input['max_chars'] < 256) {
                return 'max_chars must be an integer of at least 256';
            }
            $budget = $budget?->tightenedTo($input['max_chars']) ?? ResultBudget::json($input['max_chars']);
        }

        return $budget ?? "{$operation} needs a transport result budget or explicit max_chars";
    }

    /**
     * Validates where a read goes on: a continuation cursor against `$identity`, or the plain `offset` a page gave as
     * its `next_offset` — one of the two, and either only at a UTF-8 boundary of `$content`.
     *
     * An offset binds nothing, and needs to bind nothing: the call and its text are named beside it on every read, and
     * the page says the text's hash.
     *
     * @param array<string, mixed>      $input
     * @param array<string, int|string> $identity
     * @param array<string, int|string> $required
     */
    public static function resolveOffset(
        array $input,
        array $identity,
        array $required,
        string $content,
        string $label,
        string $mismatchError,
        string $boundaryTarget,
    ): int|string {
        $byCursor = \array_key_exists('cursor', $input);
        if (\array_key_exists('offset', $input)) {
            $offset = $input['offset'];

            return match (true) {
                $byCursor => 'pass either cursor or offset, not both',
                \is_int($offset) && self::isBoundary($content, $offset) => $offset,
                default => "{$label} offset must be an integer from 0 to " . \strlen($content)
                    . ", at a UTF-8 byte boundary of the {$boundaryTarget}: pass the next_offset of the page before",
            };
        }
        if (!$byCursor) {
            return 0;
        }
        $cursor = self::decodeCursor($input['cursor'], $identity, $required);
        if ($cursor === null || !\is_int($cursor['offset'] ?? null)) {
            return "invalid {$label} cursor — pass next_offset as integer offset instead, or omit cursor to start from 0";
        }
        $offset = $cursor['offset'];
        unset($cursor['offset']);
        if ($cursor !== $identity) {
            return $mismatchError;
        }

        return self::isBoundary($content, $offset) ? $offset : "{$label} cursor offset must be a UTF-8 byte boundary inside the {$boundaryTarget}";
    }

    private static function isBoundary(string $content, int $offset): bool
    {
        return $offset >= 0 && $offset <= \strlen($content) && mb_check_encoding(substr($content, 0, $offset), 'UTF-8');
    }

    /**
     * Slices `$content` from `$offset` to the largest UTF-8 prefix whose full page fits `$budget`.
     *
     * @param array<string, int|string> $identity
     * @param array<string, mixed>      $baseFields
     *
     * @return array<string, mixed>
     */
    public static function paginate(
        string $content,
        int $offset,
        ResultBudget $budget,
        array $identity,
        array $baseFields,
        string $tooSmallError,
    ): array {
        $total = \strlen($content);
        $page = static function (string $part) use ($identity, $baseFields, $offset, $total): array {
            $next = $offset + \strlen($part);

            return [
                ...$baseFields,
                'offset' => $offset,
                'next_offset' => $next,
                'total_bytes' => $total,
                'content' => $part,
                'next_cursor' => $next === $total ? null : self::encodeCursor([...$identity, 'offset' => $next]),
            ];
        };
        $remaining = substr($content, $offset);
        $full = $page($remaining);
        if ($budget->fits($full)) {
            return $full;
        }
        $best = self::largestFittingPage($remaining, $budget, $page);

        return $best === null || $best['next_offset'] === $offset
            ? ['ok' => false, 'error' => $tooSmallError]
            : $best;
    }

    /**
     * @param \Closure(string): array<string, mixed> $page
     *
     * @return array<string, mixed>|null
     */
    private static function largestFittingPage(string $remaining, ResultBudget $budget, \Closure $page): ?array
    {
        $low = 0;
        $high = mb_strlen($remaining, 'UTF-8');
        $best = null;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $candidate = $page(mb_substr($remaining, 0, $mid, 'UTF-8'));
            if ($budget->fits($candidate)) {
                $best = $candidate;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $best;
    }

    /** @param array<string, int|string> $cursor */
    private static function encodeCursor(array $cursor): string
    {
        return rtrim(strtr(base64_encode(json_encode($cursor, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @param array<string, int|string> $identity
     * @param array<string, int|string> $required
     *
     * @return array<string, int|string>|null
     */
    private static function decodeCursor(mixed $token, array $identity, array $required): ?array
    {
        $cursor = self::decodeBase64Json($token);
        if ($cursor === null || \count($cursor) !== \count($identity) + 1) {
            return null;
        }

        return self::matchesSchema($cursor, $identity, $required) ? $cursor : null;
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private static function decodeBase64Json(mixed $token): ?array
    {
        if (!\is_string($token) || $token === '' || \strlen($token) > 16384 || preg_match('/[^a-zA-Z0-9_-]/', $token)) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        $decoded = $raw === false ? null : json_decode($raw, true);

        return \is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<mixed, mixed>       $cursor
     * @param array<string, int|string> $identity
     * @param array<string, int|string> $required
     */
    private static function matchesSchema(array $cursor, array $identity, array $required): bool
    {
        foreach ($required as $key => $expected) {
            if (($cursor[$key] ?? null) !== $expected) {
                return false;
            }
        }
        foreach ($identity as $key => $sample) {
            $value = $cursor[$key] ?? null;
            if (\is_int($sample) ? !\is_int($value) : !\is_string($value)) {
                return false;
            }
        }

        return true;
    }
}
