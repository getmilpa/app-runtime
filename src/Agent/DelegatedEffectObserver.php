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

use Milpa\Agent\EffectObservation;
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\EventStore\Event;
use Milpa\ToolRuntime\ToolResult;

/**
 * Host-side propagation of observed child artifacts and evidence onto the delegating parent call.
 *
 * Mirrors {@see \Milpa\Agent\ProgressReceipt} witness validation strictly: reads only host-recorded
 * `session.effect_observed` facts validly linked by a succeeding non-confirmation `session.tool_called`
 * inside an owned direct child session after the pre-call cursor, and never emits effects for paused,
 * confirmation-pending, or failed delegation outcomes.
 */
final readonly class DelegatedEffectObserver
{
    /** Producer identifier recorded on the parent stream when delegated child effects propagate. */
    public const PRODUCER = 'app-runtime/delegated-effects/v1';

    private function __construct(
        private SessionStore $sessions,
        private string $parentSessionId,
        private string $tool,
        private ?string $expectedChildId,
        private ?int $childBeforeSeq,
    ) {
    }

    /**
     * Capture the child stream's pre-call cursor before `agent_spawn` or `agent_resume` runs.
     *
     * @param array<string, mixed> $arguments
     */
    public static function prepare(SessionStore $sessions, string $parentSessionId, string $tool, array $arguments): self
    {
        if ($tool !== 'agent_resume') {
            return new self($sessions, $parentSessionId, $tool, null, 0);
        }

        $subSession = \is_string($arguments['sub_session'] ?? null) ? trim($arguments['sub_session']) : '';
        if ($subSession === '') {
            return new self($sessions, $parentSessionId, $tool, null, null);
        }

        try {
            $child = $sessions->load($subSession);
            if ($child === null || $child->parentId !== $parentSessionId) {
                return new self($sessions, $parentSessionId, $tool, null, null);
            }
            $last = 0;
            foreach ($sessions->stream($subSession) as $event) {
                $last = max($last, $event->seq);
            }

            return new self($sessions, $parentSessionId, $tool, $subSession, $last);
        } catch (\Throwable) {
            return new self($sessions, $parentSessionId, $tool, null, null);
        }
    }

    /**
     * Collect host-observed child artifacts and evidence produced during this delegation call, or null if none.
     */
    public function observe(ToolResult $result): ?EffectObservation
    {
        if (
            $this->childBeforeSeq === null
            || !$result->success
            || $result->requiresConfirmation()
            || ToolResult::asksForConfirmation($result->data)
            || !\is_array($result->data)
            || ($result->data['ok'] ?? null) !== true
            || ($result->data['paused'] ?? null) === true
        ) {
            return null;
        }

        $childId = \is_string($result->data['sub_session'] ?? null) ? trim($result->data['sub_session']) : '';
        if ($childId === '' || ($this->tool === 'agent_resume' && $childId !== $this->expectedChildId)) {
            return null;
        }

        try {
            $child = $this->sessions->load($childId);
            if ($child === null || $child->parentId !== $this->parentSessionId) {
                return null;
            }
            $stream = $this->sessions->stream($childId);
        } catch (\Throwable) {
            return null;
        }

        [$artifacts, $evidence] = self::collectVerifiedEffects($stream, $this->childBeforeSeq);
        if ($artifacts === [] && $evidence === []) {
            return null;
        }

        return new EffectObservation(self::PRODUCER, true, $artifacts, $evidence);
    }

    /**
     * Walk the complete child stream so witness usage and call ordering match {@see \Milpa\Agent\ProgressReceipt},
     * collecting only verified post-cursor artifacts and evidence.
     *
     * @param list<Event> $stream
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function collectVerifiedEffects(array $stream, int $beforeSeq): array
    {
        /** @var array<int, Event> $observations */
        $observations = [];
        /** @var array<int, true> $usedObservations */
        $usedObservations = [];
        /** @var array<string, true> $artifacts */
        $artifacts = [];
        /** @var array<string, true> $evidence */
        $evidence = [];
        $lastCallSeq = 0;

        foreach ($stream as $event) {
            if ($event->type === SessionEvent::EffectObserved->value) {
                $observations[$event->seq] = $event;

                continue;
            }
            if ($event->type !== SessionEvent::ToolCalled->value) {
                continue;
            }

            $previousCallSeq = $lastCallSeq;
            $lastCallSeq = $event->seq;
            if (($event->payload['awaitingConfirmation'] ?? null) === true) {
                continue;
            }

            $seq = $event->payload['effectObservationSeq'] ?? null;
            if (!\is_int($seq)) {
                continue;
            }

            $witness = $observations[$seq] ?? null;
            $valid = self::isWitnessValid($witness, $event, $previousCallSeq, $usedObservations, $seq);
            $usedObservations[$seq] = true;

            if (
                !$valid
                || $witness === null
                || $event->seq <= $beforeSeq
                || $witness->seq <= $beforeSeq
                || !self::callSucceeded($event->payload)
            ) {
                continue;
            }

            $observation = EffectObservation::fromArray($witness->payload['observation'] ?? null);
            if (!$observation->known || $observation->producer === FileEffectObserver::FINDING_ONLY) {
                continue;
            }
            foreach ($observation->artifacts as $id) {
                $artifacts[$id] = true;
            }
            foreach ($observation->evidence as $id) {
                $evidence[$id] = true;
            }
        }

        $artifactList = array_keys($artifacts);
        $evidenceList = array_keys($evidence);
        sort($artifactList);
        sort($evidenceList);

        return [$artifactList, $evidenceList];
    }

    /**
     * Mirror {@see \Milpa\Agent\ProgressReceipt} witness validation strictly: fail closed on missing,
     * out-of-window, cross-stream, reused, or mismatched observations.
     *
     * @param array<int, true> $usedObservations
     */
    private static function isWitnessValid(
        ?Event $witness,
        Event $call,
        int $previousCallSeq,
        array $usedObservations,
        int $seq,
    ): bool {
        if (
            $witness === null
            || $witness->seq >= $call->seq
            || $witness->seq <= $previousCallSeq
            || $witness->streamId !== $call->streamId
            || isset($usedObservations[$seq])
        ) {
            return false;
        }

        $tool = $call->payload['tool'] ?? null;
        $arguments = $call->payload['arguments'] ?? null;
        if (!\is_string($tool) || $tool === '' || !\is_array($arguments)) {
            return false;
        }

        /** @var array<string, mixed> $arguments */
        return ($witness->payload['tool'] ?? null) === $tool
            && ($witness->payload['argumentsDigest'] ?? null) === EffectObservation::argumentsDigest($arguments);
    }

    /** @param array<string, mixed> $payload */
    private static function callSucceeded(array $payload): bool
    {
        if (($payload['ok'] ?? true) !== true) {
            return false;
        }
        $result = $payload['result'] ?? null;
        if (\is_string($result)) {
            $decoded = json_decode($result, true);
            if (\is_array($decoded) && \is_bool($decoded['ok'] ?? null)) {
                return $decoded['ok'];
            }
        }

        return true;
    }
}
