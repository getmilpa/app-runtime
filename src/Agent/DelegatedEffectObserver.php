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
 * Reads only host-recorded `session.effect_observed` facts from an owned direct child session
 * after the pre-call cursor — never trusting tool prose, unowned sessions, failed child calls,
 * finding-only diagnostics, or unknown observations.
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
            || !\is_array($result->data)
            || ($result->data['ok'] ?? null) !== true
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

        $linkedCallSucceeded = self::linkedCallOutcomes($stream, $this->childBeforeSeq);
        /** @var array<string, true> $artifacts */
        $artifacts = [];
        /** @var array<string, true> $evidence */
        $evidence = [];

        foreach ($stream as $event) {
            if ($event->seq <= $this->childBeforeSeq || $event->type !== SessionEvent::EffectObserved->value) {
                continue;
            }
            if (($linkedCallSucceeded[$event->seq] ?? true) !== true) {
                continue;
            }
            $observation = EffectObservation::fromArray($event->payload['observation'] ?? null);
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

        if ($artifacts === [] && $evidence === []) {
            return null;
        }

        $artifactList = array_keys($artifacts);
        $evidenceList = array_keys($evidence);
        sort($artifactList);
        sort($evidenceList);

        return new EffectObservation(self::PRODUCER, true, $artifactList, $evidenceList);
    }

    /**
     * Map each child `effectObservationSeq` after `$beforeSeq` to whether its linked tool call succeeded.
     *
     * @param list<Event> $stream
     *
     * @return array<int, bool>
     */
    private static function linkedCallOutcomes(array $stream, int $beforeSeq): array
    {
        $outcomes = [];
        foreach ($stream as $event) {
            if ($event->seq <= $beforeSeq || $event->type !== SessionEvent::ToolCalled->value) {
                continue;
            }
            $obsSeq = $event->payload['effectObservationSeq'] ?? null;
            if (!\is_int($obsSeq)) {
                continue;
            }
            $outcomes[$obsSeq] = ($event->payload['awaitingConfirmation'] ?? null) !== true
                && self::callSucceeded($event->payload);
        }

        return $outcomes;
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
