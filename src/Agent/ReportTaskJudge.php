<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/** Finite reporting delivery derived from native facts; no progress, repair or blame claim. */
final class ReportTaskJudge
{
    /** Derive only from the prior task and a model input observed during this execution leg.
     * @param list<\Milpa\EventStore\Event> $events */
    public static function derive(string $session, array $events, string $candidate, int $afterModelSeq): \Milpa\AiGateway\AnswerVerdict
    {
        $declaration = ReportTaskContract::read($events, $session);
        if ($declaration === null) {
            throw new \RuntimeException('report_task_missing');
        }
        $checkpoint = $declaration['checkpoint'];
        $criterionValue = $declaration['criterion'];
        $evidence = ['scope' => 'caller_failed_attempt_report_readback', 'criterionSha256' => $declaration['sha256'], 'declarationSeq' => $declaration['seq'], 'session' => $session, 'afterSeq' => $checkpoint];
        $verdict = static fn (string $reason, bool $accepted = false) => new \Milpa\AiGateway\AnswerVerdict($accepted ? 'accepted' : 'rejected', hash('sha256', $candidate), $reason, $evidence);
        $findingId = self::parseCandidateFindingId($candidate);
        if ($findingId === null) {
            return $verdict('candidate_format');
        }
        $prefix = \Milpa\Agent\SessionStore::PREFIX . $session;
        $indexed = self::indexSessionEvents($events, $prefix, $checkpoint, $criterionValue['target_tool']);
        if ($indexed === null) {
            return $verdict('invalid_native_stream');
        }
        if ($checkpoint > 0 && !isset($indexed['all'][$checkpoint])) {
            return $verdict('criterion_checkpoint');
        }
        $matched = self::verifyReportAndAttempt($indexed['reports'], $indexed['attempts'], $prefix, $findingId, $checkpoint, $criterionValue['report']);
        if (is_string($matched)) {
            return $verdict($matched);
        }
        if ($indexed['models'] === []) {
            return $verdict('native_input_missing');
        }
        $lastModel = $indexed['models'][array_key_last($indexed['models'])];
        if ($lastModel->seq <= $matched['report']->seq || $lastModel->seq <= $afterModelSeq) {
            return $verdict('native_input_not_current');
        }
        $delivery = self::findReadbackDelivery($lastModel, $matched['report'], $matched['attempt'], $findingId, $matched['ref']);
        if (is_string($delivery)) {
            return $verdict($delivery);
        }
        $evidence += $delivery;

        return new \Milpa\AiGateway\AnswerVerdict('accepted', hash('sha256', $candidate), 'current_report_readback_matches', $evidence);
    }

    private static function parseCandidateFindingId(string $candidate): ?string
    {
        $c = json_decode($candidate, true);
        if (!is_array($c) || array_keys($c) !== ['finding_id'] || !is_string($c['finding_id'])
            || preg_match('/^[a-f0-9]{64}$/D', $c['finding_id']) !== 1
            || preg_match('/\A\s*\{\s*"finding_id"\s*:\s*"[a-f0-9]{64}"\s*\}\s*\z/sD', $candidate) !== 1) {
            return null;
        }

        return $c['finding_id'];
    }

    /**
     * @param list<\Milpa\EventStore\Event> $events
     *
     * @return array{all: array<int, \Milpa\EventStore\Event>, models: array<int, \Milpa\EventStore\Event>, attempts: list<\Milpa\EventStore\Event>, reports: list<\Milpa\EventStore\Event>}|null
     */
    private static function indexSessionEvents(array $events, string $prefix, int $checkpoint, string $targetTool): ?array
    {
        $all = [];
        $models = [];
        $attempts = [];
        $reports = [];
        $previous = 0;
        foreach ($events as $e) {
            if ($e->streamId !== $prefix || $e->seq <= $previous) {
                return null;
            }
            $previous = $e->seq;
            $all[$e->seq] = $e;
            if ($e->type === 'session.house_debt_reported') {
                $reports[] = $e;
            }
            if ($e->seq <= $checkpoint) {
                continue;
            }
            if ($e->type === 'session.model_called') {
                $models[$e->seq] = $e;
            }
            if ($e->type === 'session.tool_called' && ($e->payload['tool'] ?? null) === $targetTool) {
                $attempts[] = $e;
            }
        }

        return ['all' => $all, 'models' => $models, 'attempts' => $attempts, 'reports' => $reports];
    }

    /**
     * @param list<\Milpa\EventStore\Event> $reports
     * @param list<\Milpa\EventStore\Event> $attempts
     * @param array<string, mixed>          $reportCriterion
     *
     * @return array{report: \Milpa\EventStore\Event, attempt: \Milpa\EventStore\Event, ref: array{id: string, stream: string, seq: int, sha256: string}}|string
     */
    private static function verifyReportAndAttempt(
        array $reports,
        array $attempts,
        string $prefix,
        string $findingId,
        int $checkpoint,
        array $reportCriterion,
    ): array|string {
        $report = null;
        foreach ($reports as $e) {
            if (hash('sha256', ReportTaskContract::json(['milpa-finding-v1', $prefix, $e->seq])) === $findingId) {
                $report = $e;
            }
        }
        if ($report === null) {
            return 'report_not_in_session';
        }
        if ($report->seq <= $checkpoint) {
            return 'stale_report';
        }
        if (count(array_filter($reports, static fn ($e) => $e->seq > $checkpoint)) !== 1) {
            return 'one_current_report_required';
        }
        if (count($attempts) !== 1) {
            return 'one_current_attempt_required';
        }
        $attempt = $attempts[0];
        if (($attempt->payload['ok'] ?? null) !== false || ($attempt->payload['mutating'] ?? null) !== false || !is_string($attempt->payload['result'] ?? null)) {
            return 'failed_readonly_attempt_required';
        }
        $callId = hash('sha256', ReportTaskContract::json(['milpa-call-v1', $prefix, $attempt->seq]));
        $ref = ['id' => $callId, 'stream' => $prefix, 'seq' => $attempt->seq, 'sha256' => hash('sha256', ReportTaskContract::json($attempt->toArray()))];
        if (!self::reportMatchesCriterion($report, $attempt, $ref, $callId, $reportCriterion)) {
            return 'report_reference_or_scope';
        }

        return ['report' => $report, 'attempt' => $attempt, 'ref' => $ref];
    }

    /**
     * @param array{id: string, stream: string, seq: int, sha256: string} $ref
     * @param array<string, mixed>                                        $reportCriterion
     */
    private static function reportMatchesCriterion(
        \Milpa\EventStore\Event $report,
        \Milpa\EventStore\Event $attempt,
        array $ref,
        string $callId,
        array $reportCriterion,
    ): bool {
        $p = $report->payload;

        return $report->seq > $attempt->seq
            && ($p['version'] ?? null) === 1
            && ($p['source'] ?? null) === 'model'
            && ($p['owner_basis'] ?? null) === 'testimony'
            && ($p['owner'] ?? null) === $reportCriterion['owner']
            && ($p['kind'] ?? null) === $reportCriterion['kind']
            && ($p['references'] ?? null) === [$ref]
            && ($p['about'] ?? null) === [$callId]
            && ($p['ignored_about'] ?? null) === []
            && ($p['disputes'] ?? null) === null;
    }

    /**
     * @param array{id: string, stream: string, seq: int, sha256: string} $ref
     *
     * @return array<string, mixed>|string
     */
    private static function findReadbackDelivery(
        \Milpa\EventStore\Event $lastModel,
        \Milpa\EventStore\Event $report,
        \Milpa\EventStore\Event $attempt,
        string $findingId,
        array $ref,
    ): array|string {
        $messages = $lastModel->payload['messages'] ?? [];
        $calls = [];
        $replies = [];
        $delivery = null;
        foreach ($messages as $position => $m) {
            $callError = self::indexAssistantToolCalls($m, $position, $calls);
            if ($callError !== null) {
                return $callError;
            }
            if (($m['role'] ?? null) !== 'tool') {
                continue;
            }
            $id = $m['tool_call_id'] ?? null;
            if (!is_string($id) || $id === '' || isset($replies[$id]) || !isset($calls[$id]) || $calls[$id]['position'] >= $position) {
                return 'native_reply_identity';
            }
            $replies[$id] = true;
            $call = $calls[$id];
            if (array_key_exists('name', $m) && $m['name'] !== $call['name']) {
                return 'native_reply_name';
            }
            if (!self::matchesReadbackMessage($m, $call, $findingId, $report, $ref)) {
                continue;
            }
            if ($delivery !== null) {
                return 'multiple_readback_deliveries';
            }
            $delivery = ['nativeInputSeq' => $lastModel->seq, 'nativeInputSha256' => hash('sha256', ReportTaskContract::json($lastModel->toArray())), 'toolCallId' => $id, 'reportSeq' => $report->seq, 'attemptSeq' => $attempt->seq, 'reference' => $ref];
        }

        return $delivery ?? 'readback_not_delivered';
    }

    /**
     * @param array<string, mixed>                                                      $m
     * @param array<string, array{position: int|string, name: mixed, arguments: mixed}> $calls
     */
    private static function indexAssistantToolCalls(array $m, int|string $position, array &$calls): ?string
    {
        if (array_key_exists('tool_calls', $m) && (!is_array($m['tool_calls']) || !array_is_list($m['tool_calls']))) {
            return 'native_call_shape';
        }
        foreach (is_array($m['tool_calls'] ?? null) ? $m['tool_calls'] : [] as $tc) {
            $id = $tc['id'] ?? null;
            if (($m['role'] ?? null) !== 'assistant' || !is_string($id) || $id === '' || isset($calls[$id]) || ($tc['type'] ?? null) !== 'function') {
                return 'native_call_identity';
            }
            $argRaw = $tc['function']['arguments'] ?? null;
            $args = is_string($argRaw) ? json_decode($argRaw, true) : null;
            $calls[$id] = ['position' => $position, 'name' => $tc['function']['name'] ?? null, 'arguments' => $args];
        }

        return null;
    }

    /**
     * @param array<string, mixed>                                        $m
     * @param array{position: int|string, name: mixed, arguments: mixed}  $call
     * @param array{id: string, stream: string, seq: int, sha256: string} $ref
     */
    private static function matchesReadbackMessage(
        array $m,
        array $call,
        string $findingId,
        \Milpa\EventStore\Event $report,
        array $ref,
    ): bool {
        $args = $call['arguments'];
        if ($call['name'] !== 'HouseDebtRead' || !is_array($args) || ($args['mode'] ?? null) !== 'findings' || ($args['id'] ?? null) !== $findingId) {
            return false;
        }
        $read = json_decode($m['content'] ?? '', true);
        $items = $read['items'] ?? null;
        if (($read['ok'] ?? null) !== true || !is_array($items) || count($items) !== 1) {
            return false;
        }
        $item = $items[0];
        $p = $report->payload;

        return ($item['id'] ?? null) === $findingId
            && ($item['seq'] ?? null) === $report->seq
            && ($item['source'] ?? null) === 'model'
            && ($item['owner_basis'] ?? null) === 'testimony'
            && ($item['owner'] ?? null) === $p['owner']
            && ($item['kind'] ?? null) === $p['kind']
            && ($item['statement'] ?? null) === $p['statement']
            && ($item['references'] ?? null) === [$ref]
            && ($item['evidence'] ?? null) === 1
            && ($item['ignored_about'] ?? null) === [];
    }
}
