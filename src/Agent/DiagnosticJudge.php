<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AiGateway\AnswerVerdict;
use Milpa\AiGateway\StructuredOutput;
use Milpa\EventStore\Event;

/** Replay a finite diagnostic from producer results actually present in model input. */
final class DiagnosticJudge
{
    /** Derive without filesystem reads, model claims about evidence, or progress inflation.
     * @param list<Event> $events
     */
    public static function derive(string $session, array $events, string $candidate): AnswerVerdict
    {
        $declaration = DiagnosticContract::read($events, $session);
        if ($events === [] || $declaration === null) {
            throw new \UnexpectedValueException('No diagnostic contract was declared.');
        }
        $c = $declaration['criterion'];
        $outputFormat = DiagnosticContract::outputFormat($c);
        $evidence = ['scope' => 'declared_json_projection', 'declarationSeq' => $declaration['seq'],
            'criterionSha256' => $declaration['sha256'], 'throughSeq' => $events[array_key_last($events)]->seq,
            'pages' => []];
        $verdict = static fn (string $status, string $reason): AnswerVerdict => new AnswerVerdict($status, hash('sha256', $candidate), $reason, $evidence);
        $delivered = self::collectDeliveredPages($events, $c, $outputFormat, $verdict);
        if ($delivered instanceof AnswerVerdict) {
            return $delivered;
        }
        $complete = self::assembleDocument($delivered, $c, $evidence, $verdict);
        if ($complete instanceof AnswerVerdict) {
            return $complete;
        }
        // Rebind after evidence collection; rejected/incomplete verdicts retain their actual reads too.
        $verdict = static fn (string $status, string $reason): AnswerVerdict => new AnswerVerdict($status, hash('sha256', $candidate), $reason, $evidence);
        if ($complete === null) {
            return $verdict('rejected', 'document_not_completely_delivered');
        }
        $document = json_decode($complete);
        if (!$document instanceof \stdClass) {
            return $verdict('indeterminate', 'document_not_json_object');
        }
        $expected = self::expectedProjection((array) $document, $c, $verdict);
        if ($expected instanceof AnswerVerdict) {
            return $expected;
        }

        return self::judgeCandidateReport($candidate, $outputFormat, $expected, $verdict);
    }

    /**
     * @param list<Event>                             $events
     * @param array<string, mixed>                    $c
     * @param \Closure(string, string): AnswerVerdict $verdict
     *
     * @return array<int, array{seq: int, page: array<string, mixed>, arguments: array<string, mixed>, inputSeq: int}>|AnswerVerdict
     */
    private static function collectDeliveredPages(array $events, array $c, ?StructuredOutput $outputFormat, \Closure $verdict): array|AnswerVerdict
    {
        $produced = [];
        $delivered = [];
        foreach ($events as $event) {
            if ($event->type === 'session.tool_called') {
                $p = $event->payload;
                if (($p['mutating'] ?? null) !== false) {
                    return $verdict('rejected', 'execution_outside_diagnostic_scope');
                }
                if (($p['tool'] ?? null) === 'source_page' && ($p['ok'] ?? null) === true
                    && is_string($p['result'] ?? null)) {
                    $page = json_decode($p['result'], true);
                    if (is_array($page) && ($page['path'] ?? null) === $c['path'] && ($page['sha256'] ?? null) === $c['sha256']) {
                        $produced[] = ['seq' => $event->seq, 'page' => $page, 'arguments' => is_array($p['arguments'] ?? null) ? $p['arguments'] : []];
                    }
                }
            }
            if ($event->type !== 'session.model_called') {
                continue;
            }
            if ($outputFormat !== null && ($event->payload['response_format'] ?? null) !== $outputFormat->toArray()) {
                return $verdict('indeterminate', 'output_format_not_observed');
            }
            foreach ($event->payload['messages'] ?? [] as $message) {
                if (!\is_array($message)) {
                    continue;
                }
                foreach (self::deliveredToolPayloads($message) as $rawContent) {
                    $page = json_decode($rawContent, true);
                    foreach ($produced as $read) {
                        if ($page === $read['page'] && !isset($delivered[$read['seq']])) {
                            $delivered[$read['seq']] = $read + ['inputSeq' => $event->seq];
                        }
                    }
                }
            }
        }

        return $delivered;
    }

    /**
     * @param array<int, array{seq: int, page: array<string, mixed>, arguments: array<string, mixed>, inputSeq: int}> $delivered
     * @param array<string, mixed>                                                                                    $c
     * @param array<string, mixed>                                                                                    $evidence
     * @param \Closure(string, string): AnswerVerdict                                                                 $verdict
     */
    private static function assembleDocument(array $delivered, array $c, array &$evidence, \Closure $verdict): string|AnswerVerdict|null
    {
        $body = '';
        $cursor = null;
        $complete = null;
        $total = null;
        foreach ($delivered as $read) {
            $p = $read['page'];
            $args = $read['arguments'];
            if (self::hasInvalidPageProvenance($p, $args, $c, $total)) {
                return $verdict('indeterminate', 'invalid_page_provenance');
            }
            $total = $p['total_bytes'];
            if (self::startsOver($args)) {
                if ($p['offset'] !== 0) {
                    return $verdict('indeterminate', 'invalid_page_origin');
                }
                $body = '';
                $cursor = null;
            } elseif (!self::goesOn($args, $cursor, strlen($body)) || $p['offset'] !== strlen($body)) {
                return $verdict('indeterminate', 'invalid_page_continuation');
            }
            $body .= $p['content'];
            $cursor = $p['next_cursor'];
            $evidence['pages'][] = ['toolSeq' => $read['seq'], 'inputSeq' => $read['inputSeq'],
                'offset' => $p['offset'], 'nextOffset' => $p['next_offset']];
            if ($cursor === null) {
                if (strlen($body) !== $total || hash('sha256', $body) !== $c['sha256']) {
                    return $verdict('indeterminate', 'document_hash_mismatch');
                }
                $complete = $body;
            }
        }

        return $complete;
    }

    /**
     * A read that says no place, or the first byte, starts the document again. A null is neither: no reader serves one.
     *
     * @param array<string, mixed> $args
     */
    private static function startsOver(array $args): bool
    {
        return !array_key_exists('cursor', $args)
            && (!array_key_exists('offset', $args) || $args['offset'] === 0);
    }

    /**
     * Whether a read asked for exactly what follows the bytes already joined: by the cursor the last page gave, or by
     * the offset it ended at. Not by both, which no reader serves, and not when there is no page to follow.
     *
     * @param array<string, mixed> $args
     */
    private static function goesOn(array $args, ?string $cursor, int $joined): bool
    {
        $byCursor = array_key_exists('cursor', $args);
        $byOffset = array_key_exists('offset', $args);
        if ($cursor === null || $byCursor === $byOffset) {
            return false;
        }

        return $byCursor ? $args['cursor'] === $cursor : $args['offset'] === $joined;
    }

    /**
     * @param array<string, mixed> $p
     * @param array<string, mixed> $args
     * @param array<string, mixed> $c
     */
    private static function hasInvalidPageProvenance(array $p, array $args, array $c, ?int $total): bool
    {
        return ($p['ok'] ?? null) !== true || !is_string($p['content'] ?? null)
            || !is_int($p['offset'] ?? null) || !is_int($p['next_offset'] ?? null) || !is_int($p['total_bytes'] ?? null)
            || ($args['path'] ?? null) !== $c['path']
            || $p['next_offset'] !== $p['offset'] + strlen($p['content'])
            || $p['offset'] < 0 || $p['next_offset'] > $p['total_bytes'] || $p['next_offset'] <= $p['offset']
            || ($total !== null && $total !== $p['total_bytes'])
            || self::hasInvalidNextCursor($p);
    }

    /**
     * A page says the cursor of the next one, which is text, or null when it is the last.
     *
     * @param array<string, mixed> $p
     */
    private static function hasInvalidNextCursor(array $p): bool
    {
        return !array_key_exists('next_cursor', $p)
            || ($p['next_cursor'] !== null && !is_string($p['next_cursor']))
            || (($p['next_cursor'] === null) !== ($p['next_offset'] === $p['total_bytes']));
    }

    /**
     * @param array<string, mixed>                    $document
     * @param array<string, mixed>                    $c
     * @param \Closure(string, string): AnswerVerdict $verdict
     *
     * @return array<string, mixed>|AnswerVerdict
     */
    private static function expectedProjection(array $document, array $c, \Closure $verdict): array|AnswerVerdict
    {
        $expected = [];
        foreach ($c['fields'] as $output => $field) {
            if (!array_key_exists($field, $document) || (!is_scalar($document[$field]) && $document[$field] !== null)) {
                return $verdict('rejected', 'required_scalar_missing');
            }
            $expected[$output] = $document[$field];
        }
        foreach ($c['equals'] as $output => [$left, $right]) {
            if (!array_key_exists($left, $document) || !array_key_exists($right, $document)
                || (!is_scalar($document[$left]) && $document[$left] !== null)
                || (!is_scalar($document[$right]) && $document[$right] !== null)) {
                return $verdict('rejected', 'comparison_scalar_missing');
            }
            $expected[$output] = $document[$left] === $document[$right];
        }

        return $expected;
    }

    /**
     * @param array<string, mixed>                    $expected
     * @param \Closure(string, string): AnswerVerdict $verdict
     */
    private static function judgeCandidateReport(
        string $candidate,
        ?StructuredOutput $outputFormat,
        array $expected,
        \Closure $verdict,
    ): AnswerVerdict {
        $raw = trim($candidate);
        if ($outputFormat === null && preg_match('/\A```(?:json)?\s*\n(.*?)\n```\z/s', $raw, $fence)) {
            $raw = $fence[1];
        }
        $report = json_decode($raw);
        if (!$report instanceof \stdClass) {
            return $verdict('rejected', 'report_format');
        }
        $report = (array) $report;
        if (array_filter($report, static fn ($v): bool => !is_scalar($v) && $v !== null) !== []) {
            return $verdict('rejected', 'report_shape_or_types');
        }
        // A valid flat JSON object's scalar tokens expose duplicate members without a second decoder.
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{},:]|[^\s{},:]+/s', $raw, $tokens);
        if (count($tokens[0]) !== 4 * count($report) + 1) {
            return $verdict('rejected', 'duplicate_report_key');
        }
        ksort($report);
        ksort($expected);
        if (array_keys($report) !== array_keys($expected)) {
            return $verdict('rejected', 'report_shape_or_types');
        }
        foreach ($expected as $key => $value) {
            if (get_debug_type($report[$key]) !== get_debug_type($value)) {
                return $verdict('rejected', 'report_shape_or_types');
            }
        }

        return $report === $expected ? $verdict('accepted', 'complete_projection_matches')
            : $verdict('rejected', 'report_disagrees_with_delivered_document');
    }

    /**
     * Extracts raw tool-result strings from both OpenAI (`role: tool`) and Anthropic Messages
     * (`role: user` with `content_blocks` containing `type: tool_result`) intake records.
     *
     * @param array<string, mixed> $message
     *
     * @return list<string>
     */
    private static function deliveredToolPayloads(array $message): array
    {
        $role = $message['role'] ?? null;
        if ($role === 'tool') {
            return \is_string($message['content'] ?? null) ? [$message['content']] : [];
        }
        if ($role !== 'user' || !\is_array($message['content_blocks'] ?? null)) {
            return [];
        }
        $payloads = [];
        foreach ($message['content_blocks'] as $block) {
            $text = self::toolResultBlock($block);
            if ($text !== null) {
                $payloads[] = $text;
            }
        }

        return $payloads;
    }

    private static function toolResultBlock(mixed $block): ?string
    {
        if (!\is_array($block) || ($block['type'] ?? null) !== 'tool_result') {
            return null;
        }

        return \is_string($block['content'] ?? null) ? $block['content'] : null;
    }
}
