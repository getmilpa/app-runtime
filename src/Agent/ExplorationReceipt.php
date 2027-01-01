<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\ProgressReceipt;
use Milpa\EventStore\Event;

/** Bounded source discovery is permission to keep exploring, never evidence of delivery. */
final readonly class ExplorationReceipt
{
    /** Bounded model-call allowance since the last material progress event, preserved across continuations. */
    public const CALL_LIMIT = 12;

    /** Deterministic read-only discovery tools whose structured JSON payloads carry bounded exploration novelty. */
    private const DISCOVERY_TOOLS = [
        'artifact_contract',
        'operation_contract',
        'entity_contract',
        'contract_search',
        'components_catalogue',
        'discover',
        'routes_list',
        'plugins_list',
        'capabilities',
        'house_start',
        'house_context',
    ];

    /** Volatile metadata keys stripped recursively before fingerprinting structured discovery reads. */
    private const VOLATILE_KEYS = [
        'path',
        'workspace',
        'seq',
        'session',
        'cursor',
        'offset',
        'next_offset',
        'elapsed',
        'timestamp',
        'at',
        'generated_at',
    ];

    /** @param list<string> $identities New content fingerprints observed in the last model round. */
    private function __construct(
        public int $calls,
        public int $modelSeq,
        public array $identities,
        public bool $recovering,
    ) {
    }

    /**
     * Derive novelty from successful producer results, never model assertions or argument changes.
     * Paths, cursors and other metadata do not turn repeated content into a new observation.
     *
     * @param list<Event> $events The session's complete stream, in order.
     */
    public static function of(array $events): self
    {
        $last = $events === [] ? 0 : max(0, ...array_map(static fn (Event $event): int => $event->seq, $events));
        $lastProgress = self::lastProgressSeq($events, $last);

        $calls = $modelSeq = $stall = 0;
        $seen = $identities = [];
        foreach ($events as $event) {
            if ($event->type === 'session.progress_stalled') {
                $stall = $event->seq;
            } elseif ($event->type === 'session.model_called') {
                $calls += $event->seq > $lastProgress ? 1 : 0;
                $modelSeq = $event->seq;
                $identities = [];
            } elseif ($event->type === 'session.tool_called') {
                $identity = self::identity($event->payload);
                if ($identity !== null && !isset($seen[$identity])) {
                    $seen[$identity] = true;
                    if ($modelSeq > 0) {
                        $identities[] = $identity;
                    }
                }
            }
        }

        return new self(
            $calls,
            $modelSeq,
            $identities,
            $stall > 0 && ProgressReceipt::of($events, $stall, $last)->progress !== ProgressReceipt::ADVANCING
        );
    }

    /**
     * Sequence number of the last event that advanced material progress, or 0 when none has.
     *
     * @param list<Event> $events
     */
    private static function lastProgressSeq(array $events, int $last): int
    {
        if ($last <= 0 || ProgressReceipt::of($events, 0, $last)->progress !== ProgressReceipt::ADVANCING) {
            return 0;
        }
        $seqs = [];
        foreach ($events as $event) {
            if ($event->seq > 0) {
                $seqs[$event->seq] = $event->seq;
            }
        }
        if ($seqs === []) {
            return 0;
        }
        sort($seqs);
        $lo = 0;
        $hi = \count($seqs) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if (ProgressReceipt::of($events, $seqs[$mid], $last)->progress === ProgressReceipt::ADVANCING) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $seqs[$lo];
    }

    /** New content may defer a first stall only within the fixed session allowance. */
    public function permitsExploration(): bool
    {
        return !$this->recovering && $this->calls < self::CALL_LIMIT && $this->identities !== [];
    }

    /** Telemetry preserves the distinction from material progress.
     * @return array{calls: int, callLimit: int, modelSeq: int, identities: list<string>}
     */
    public function toArray(): array
    {
        return ['calls' => $this->calls, 'callLimit' => self::CALL_LIMIT,
            'modelSeq' => $this->modelSeq, 'identities' => $this->identities];
    }

    /** @param array<string, mixed> $payload A recorded native tool result. */
    private static function identity(array $payload): ?string
    {
        $result = self::decodedReadResult($payload);
        if ($result === null) {
            return null;
        }
        $tool = $payload['tool'] ?? null;
        $field = match ($tool) {
            'source_read', 'source_page' => 'content',
            'skill_load' => 'body',
            default => null,
        };
        if ($field !== null) {
            // A page is an observation, not a claim that the whole source reached the model.
            // Different overlapping pages may contain novelty; the hard call ceiling still applies.
            return ($result['ok'] ?? null) === true && \is_string($result[$field] ?? null) && trim($result[$field]) !== ''
                ? hash('sha256', $result[$field])
                : null;
        }
        if (!\is_string($tool) || !\in_array($tool, self::DISCOVERY_TOOLS, true)
            || (\array_key_exists('ok', $result) && $result['ok'] !== true)) {
            return null;
        }

        return self::structuredFingerprint($tool, $result);
    }

    /**
     * Strip volatile metadata keys recursively, canonicalize key order, and hash `$tool\0$canonicalJson`.
     *
     * @param array<mixed> $result
     */
    private static function structuredFingerprint(string $tool, array $result): ?string
    {
        $payload = $result;
        unset($payload['ok']);
        $stripped = self::stripVolatile($payload);
        if (!\is_array($stripped) || $stripped === []) {
            return null;
        }
        $canonical = json_encode($stripped, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return \is_string($canonical) ? hash('sha256', $tool . "\0" . $canonical) : null;
    }

    private static function stripVolatile(mixed $value): mixed
    {
        if (!\is_array($value) || $value === []) {
            return $value;
        }
        if (array_is_list($value)) {
            $list = [];
            foreach ($value as $item) {
                $hadContent = \is_array($item) && $item !== [];
                $cleaned = self::stripVolatile($item);
                if ($hadContent && $cleaned === []) {
                    continue;
                }
                $list[] = $cleaned;
            }

            return $list;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (\is_string($key) && \in_array($key, self::VOLATILE_KEYS, true)) {
                continue;
            }
            $hadContent = \is_array($item) && $item !== [];
            $cleaned = self::stripVolatile($item);
            if ($hadContent && $cleaned === []) {
                continue;
            }
            $out[$key] = $cleaned;
        }
        ksort($out);

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>|null
     */
    private static function decodedReadResult(array $payload): ?array
    {
        if (($payload['ok'] ?? null) !== true || ($payload['mutating'] ?? null) !== false
            || ($payload['awaitingConfirmation'] ?? false) !== false || !\is_string($payload['result'] ?? null)) {
            return null;
        }
        $result = json_decode($payload['result'], true);

        return \is_array($result) ? $result : null;
    }
}
