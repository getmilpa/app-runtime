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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\AppRuntime\Config\StreamingSecretRedaction;

/**
 * THE MODEL'S PULSE: what a live surface hears for each REAL piece the model writes.
 *
 * The screen advances by facts and not by a clock (greenhouse evidence/0307): if the model hangs and no piece arrives,
 * nothing beats, which is exactly the honest answer. Reasoning is broadcast to the session's own topic, in batches, so
 * a token does not become a request to the hub (decisions/0190); an answer keeps the `thinking` pulse.
 *
 * THE LIVE VIEW IS REDACTED ACROSS ITS CHUNKS (decisions/0608): the redactor holds the last few characters back, so a
 * secret straddling two batches is caught whole before any of it is let out.
 */
final class ModelPulse
{
    /** At most ~12 beats a second: a repaint per token is work without a frame anybody sees. */
    private const BEAT_SECONDS = 0.08;

    /** A batch of reasoning leaves at this length, or once this much time has passed. */
    private const BATCH_CHARS = 40;
    private const BATCH_SECONDS = 0.05;

    private readonly StreamingSecretRedaction $redactor;
    private float $lastBeat = 0.0;
    private float $lastBatch = 0.0;
    private string $pending = '';

    /** @param \Closure(): ?string $session the session on the wire when a piece arrives, or null for a scripted run */
    public function __construct(private readonly SurfaceBroadcaster $surface, private readonly \Closure $session, ?string $root)
    {
        $this->redactor = new StreamingSecretRedaction($root);
    }

    /** Hear one piece of the model's output, of the kind the gateway names: `reasoning` or `content`. */
    public function hear(string $piece, string $kind = 'content'): void
    {
        $session = ($this->session)();
        if ($kind === 'reasoning') {
            if ($session !== null) {
                $this->pending .= $piece;
                $this->batch($session);
            }

            return;
        }

        // THE REASONING BLOCK ENDS: the pending batch leaves, and ALWAYS the tail the redactor held back — without it
        // the live view loses the end of every thinking block. The flush also resets it: one block, one window.
        if ($session !== null) {
            $safe = ($this->pending !== '' ? $this->redactor->push($this->pending) : '') . $this->redactor->flush();
            $this->pending = '';
            $this->reason($session, $safe);
        }
        $now = microtime(true);
        if ($now - $this->lastBeat >= self::BEAT_SECONDS) {
            $this->lastBeat = $now;
            $this->emit('progress', ['kind' => 'activity', 'activity' => ['state' => 'thinking']]);
        }
    }

    private function batch(string $session): void
    {
        $now = microtime(true);
        if ($now - $this->lastBatch < self::BATCH_SECONDS && mb_strlen($this->pending) < self::BATCH_CHARS) {
            return;
        }
        $this->lastBatch = $now;
        $safe = $this->redactor->push($this->pending);
        $this->pending = '';
        $this->reason($session, $safe);
    }

    private function reason(string $session, string $safe): void
    {
        if ($safe !== '') {
            $this->emit('milpa/sessions/' . $session, ['session' => $session, 'kind' => 'reasoning', 'reasoning' => ['delta' => $safe]]);
        }
    }

    /**
     * Live view is observation, never a gate on the model's turn (greenhouse evidence/1282): a broadcaster that fails
     * loses that pulse, never the run.
     *
     * @param array<string, mixed> $payload
     */
    private function emit(string $topic, array $payload): void
    {
        try {
            $this->surface->broadcast($topic, $payload);
        } catch (\Throwable) {
        }
    }
}
