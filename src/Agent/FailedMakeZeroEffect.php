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
use Milpa\EventStore\Event;

/**
 * Index recorded stream calls and observations to judge whether a failed `make` attempt proves zero filesystem effect.
 *
 * Fails closed whenever the stream, linked effect observation, complete JSON payload, or explicit file-action list
 * cannot positively prove that zero files were written or left behind.
 *
 * @internal
 */
final readonly class FailedMakeZeroEffect
{
    /**
     * @param array<int, Event> $calls
     * @param array<int, Event> $observations
     */
    private function __construct(
        private array $calls,
        private array $observations,
    ) {
    }

    /**
     * Index recorded tool calls and effect observations by sequence number for constant-time lookup.
     *
     * @param list<Event>|null $stream
     */
    public static function fromStream(?array $stream): self
    {
        $calls = $observations = [];
        foreach ($stream ?? [] as $event) {
            if ($event->type === SessionEvent::ToolCalled->value) {
                $calls[$event->seq] = $event;
            } elseif ($event->type === SessionEvent::EffectObserved->value) {
                $observations[$event->seq] = $event;
            }
        }

        return new self($calls, $observations);
    }

    /**
     * Whether a recorded `make` attempt positively proves zero filesystem effect in the house or trial.
     *
     * @param array<string, mixed> $attempt
     */
    public function provesZeroEffect(array $attempt): bool
    {
        if (($attempt['operation'] ?? null) !== 'make' || ($attempt['succeeded'] ?? true) !== false) {
            return false;
        }
        $seq = $attempt['seq'] ?? null;
        $call = \is_int($seq) ? ($this->calls[$seq] ?? null) : null;
        if ($call === null) {
            return false;
        }
        $obsSeq = $call->payload['effectObservationSeq'] ?? null;
        if ($obsSeq !== null) {
            $obs = \is_int($obsSeq) ? ($this->observations[$obsSeq] ?? null) : null;
            $measured = $obs !== null ? EffectObservation::fromArray($obs->payload['observation'] ?? null) : null;
            if ($measured === null || !$measured->known || $measured->artifacts !== []) {
                return false;
            }
        }
        $raw = $call->payload['result'] ?? null;
        $resultChars = $call->payload['resultChars'] ?? null;
        if (!\is_string($raw) || $raw === '' || ($resultChars !== null && (!\is_int($resultChars) || $resultChars > mb_strlen($raw)))) {
            return false;
        }
        $decoded = json_decode($raw, true);

        return \is_array($decoded) && !self::wroteFiles($decoded);
    }

    /** @param array<mixed> $decoded */
    private static function wroteFiles(array $decoded): bool
    {
        $output = $decoded['output'] ?? null;
        if ($output !== null && !\is_array($output)) {
            return true;
        }
        $scopes = $output !== null ? [$decoded, $output] : [$decoded];
        $hasFilesKey = false;
        foreach ($scopes as $scope) {
            if (($scope['incomplete'] ?? false) === true) {
                return true;
            }
            foreach (['changed', 'workspace_changed', 'artifacts'] as $key) {
                if (\array_key_exists($key, $scope) && $scope[$key] !== []) {
                    return true;
                }
            }
            if (!\array_key_exists('files', $scope)) {
                continue;
            }
            $hasFilesKey = true;
            if (!\is_array($scope['files'])) {
                return true;
            }
            foreach ($scope['files'] as $file) {
                $action = \is_array($file) ? ($file['action'] ?? null) : null;
                if (!\is_string($action) || !\in_array($action, ['unwritten', 'rolled-back', 'would-create'], true)) {
                    return true;
                }
            }
        }

        return !$hasFilesKey;
    }
}
