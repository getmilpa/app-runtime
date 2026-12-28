<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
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
use Milpa\EventStore\Event;

/**
 * What a judge said of a class inside a trial, once the bytes it judged are the ones the house holds (greenhouse
 * decisions/0673).
 *
 * ── THE DEBT THIS PAYS, MEASURED (greenhouse evidence/1324) ─────────────────────────────────────
 *
 * A class is written in a trial, and the trial's own answer carries what the judge said of it (`output.verified`, or
 * `output.verify.ok`). The record reads verifications at the top of an answer, so a class that was judged and promoted
 * owed a verification that no call could give.
 *
 * ── THE BYTES ARE THE HOUSE'S TO SAY ────────────────────────────────────────────────────────────
 *
 * Three facts are joined, and the house writes the three: the run of the trial recorded with the call that judged, which
 * holds the SHA-256 of each file; the promotion, whose digest names one state of that trial; and every later change. The
 * verification stands while the file the judge read is, byte for byte, the last one that landed, and landed from that
 * same trial. A promotion whose digest matches no recorded state landed bytes nobody can name, and verifies nothing.
 *
 * What was judged is the file, not the name it was asked by: one class can be named short, whole, and by the scaffold that
 * created it, and the three are one file.
 *
 * It takes back what it said when the file changes again: in another promotion, in a trial still open, by an undo, or in
 * a call the house did not record in a trial, which could have changed anything. A discarded trial changed nothing.
 *
 * It reads the stream, not the files: an edit made outside the session is not in it.
 */
final class PromotedVerifications
{
    private const PRODUCERS = ['implement', 'edit', 'make'];

    /** @var array<int, array{operation: string, workspace: string, files: array<string, string>, says: ?string}> seq => what a judge said in a trial, and the digest of each file it read */
    private array $judged = [];

    /** @var array<int, list<string>> seq => the files a call wrote in a trial, judged or not */
    private array $wrote = [];

    /** The last class written straight in the house: the record has no digest of what it left. */
    private int $direct = 0;

    /** @var array<string, array{digest: string, files: array<string, array{sha256: ?string, since: int}>}> workspace => what an open trial holds, and since when */
    private array $trials = [];

    /** @var array<string, int> workspace => seq of its promotion */
    private array $promoted = [];

    /** @var array<string, array{workspace: string, sha256: ?string, seq: int}> path => what last landed there; a null digest is bytes nobody can name */
    private array $house = [];

    /** @var array<int, true> seq of the calls the house recorded in a trial */
    private array $confined = [];

    /** @var array<int, string> seq => trial workspace the call ran inside */
    private array $trialOf = [];

    /** @var array<string, int> workspace => seq of its discard */
    private array $discarded = [];

    /** @var array<string, true> workspaces promoted through a recorded sandbox_promote call */
    private array $promotedByCall = [];

    private function __construct()
    {
    }

    /**
     * Read what was judged in the trials of a session, and what of it landed.
     *
     * @param list<Event>|null $stream the session's own stream; without it nothing is known to have landed
     */
    public static function of(?array $stream): self
    {
        $self = new self();
        $ran = null;
        foreach ($stream ?? [] as $event) {
            $workspace = $event->payload['workspace'] ?? null;
            $workspace = \is_string($workspace) ? $workspace : '';
            if ($event->type === SessionEvent::TrialRunRecorded->value) {
                unset($self->discarded[$workspace]);
                $self->ran($workspace, $event);
                $ran = $workspace;
            } elseif ($event->type === SessionEvent::TrialPromoted->value) {
                $self->landed($workspace, $event);
                $ran = null;
            } elseif ($event->type === SessionEvent::TrialDiscarded->value) {
                unset($self->trials[$workspace]);
                if ($workspace !== '') {
                    $self->discarded[$workspace] = $event->seq;
                }
                $ran = null;
            } elseif ($event->type === SessionEvent::ToolCalled->value) {
                $self->called($event, $ran);
                $ran = null;
            }
        }

        return $self;
    }

    /**
     * Each artifact with what a judge said of it in a trial that was promoted ({@see ofArtifact()}), under `promoted`.
     *
     * @param list<array<string, mixed>> $artifacts
     *
     * @return list<array<string, mixed>>
     */
    public function beside(array $artifacts): array
    {
        return array_map(fn (array $entry): array => ['promoted' => $this->ofArtifact($entry)] + $entry, $artifacts);
    }

    /**
     * Whether every mutating attempt on an unpromoted, unjudged artifact stayed inside trials that were explicitly
     * discarded and never promoted. A discarded trial erased its copy and never touched the house.
     *
     * @param array<string, mixed> $entry
     */
    public function discardedOnly(array $entry): bool
    {
        if (($entry['verification'] ?? null) !== null || ($entry['promoted'] ?? null) !== null) {
            return false;
        }
        $attempts = array_filter(
            \is_array($entry['attempts'] ?? null) ? $entry['attempts'] : [],
            static fn (mixed $attempt): bool => \is_array($attempt)
                && ($attempt['mutating'] ?? false) === true
                && ($attempt['awaitingConfirmation'] ?? null) !== true,
        );
        if ($attempts === []) {
            return false;
        }
        foreach ($attempts as $attempt) {
            $seq = $attempt['seq'] ?? null;
            if (!\is_int($seq)) {
                return false;
            }
            $workspace = $this->trialOf[$seq] ?? null;
            $discardedAt = $workspace !== null ? ($this->discarded[$workspace] ?? null) : null;
            if ($workspace === null
                || $discardedAt === null
                || $discardedAt <= $seq
                || isset($this->trials[$workspace])
                || isset($this->promoted[$workspace])
                || isset($this->promotedByCall[$workspace])) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a judge said of an artifact in a trial that was promoted: `current` while the house holds what it judged,
     * `superseded` with the change that took it back. Null when no promoted trial judged it, or when the record itself
     * holds a later verification.
     *
     * @param array<string, mixed> $entry the artifact as {@see \Milpa\Agent\SessionFacts::workState()} says it
     *
     * @return array{state: 'current'|'superseded', seq: int, operation: string, promotedAt: int, says?: string, changedAt?: int}|null
     */
    private function ofArtifact(array $entry): ?array
    {
        $attempts = array_filter(\is_array($entry['attempts'] ?? null) ? $entry['attempts'] : [], 'is_array');
        $recorded = \is_array($entry['verification'] ?? null) ? ($entry['verification']['seq'] ?? 0) : 0;
        $wrote = array_intersect_key($this->wrote, array_flip(array_filter(array_column($attempts, 'seq'), 'is_int')));
        $last = null;
        foreach (array_reverse($this->judged, true) as $seq => $judged) {
            $promotedAt = $this->promoted[$judged['workspace']] ?? null;
            if ($seq <= $recorded || $promotedAt === null || !\in_array(array_keys($judged['files']), $wrote, true)) {
                continue;
            }
            $said = ['seq' => $seq, 'operation' => $judged['operation'], 'promotedAt' => $promotedAt];
            $changedAt = $this->changedAfter($seq, $judged, $promotedAt) ?? $this->calledAfter($seq, $attempts);
            if ($changedAt === null) {
                return ['state' => 'current'] + $said + ($judged['says'] === null ? [] : ['says' => $judged['says']]);
            }
            $last ??= ['state' => 'superseded'] + $said + ['changedAt' => $changedAt];
        }

        return $last;
    }

    /**
     * When a file the judge read stopped being what it read, or null while every one of them is.
     *
     * @param array{operation: string, workspace: string, files: array<string, string>, says: ?string} $judged
     */
    private function changedAfter(int $seq, array $judged, int $promotedAt): ?int
    {
        foreach ($judged['files'] as $path => $sha256) {
            $held = $this->house[$path] ?? null;
            if ($held === null || $held['workspace'] !== $judged['workspace'] || $held['sha256'] !== $sha256) {
                return $held === null ? $promotedAt : $held['seq'];
            }
            foreach ($this->trials as $trial) {
                $open = $trial['files'][$path] ?? null;
                if ($open !== null && $open['since'] > $seq) {
                    return $open['since'];
                }
            }
        }

        return null;
    }

    /**
     * The first later call that could have changed the artifact with no trial to say what it did.
     *
     * @param array<array-key, array<string, mixed>> $attempts
     */
    private function calledAfter(int $seq, array $attempts): ?int
    {
        foreach ($attempts as $attempt) {
            $later = $attempt['seq'] ?? null;
            if (\is_int($later) && $later > $seq && ($attempt['mutating'] ?? false) === true
                && ($attempt['awaitingConfirmation'] ?? null) !== true && !isset($this->confined[$later])) {
                return $later;
            }
        }

        return $this->direct > $seq ? $this->direct : null;
    }

    /**
     * What a trial holds after a run. A file it already held with the same bytes changed when it first did. A run with no
     * readable report says nothing of the trial, and takes nothing back.
     */
    private function ran(string $workspace, Event $event): void
    {
        $report = $event->payload['report'] ?? null;
        if (!\is_array($report)) {
            return;
        }
        $before = $this->trials[$workspace]['files'] ?? [];
        $files = [];
        foreach ($report as $path => $change) {
            $sha256 = \is_array($change) && \is_string($change['sha256'] ?? null) ? $change['sha256'] : null;
            $files[(string) $path] = isset($before[$path]) && $before[$path]['sha256'] === $sha256 ? $before[$path] : ['sha256' => $sha256, 'since' => $event->seq];
        }
        $this->trials[$workspace] = ['digest' => WhatAPromotionLands::digestOf($report), 'files' => $files];
    }

    /** What a promotion left in the house: the state its digest names, or bytes nobody can name. */
    private function landed(string $workspace, Event $event): void
    {
        $trial = $this->trials[$workspace] ?? ['digest' => '', 'files' => []];
        $named = $trial['digest'] === ($event->payload['diff_digest'] ?? null);
        $paths = \is_array($event->payload['paths'] ?? null) ? array_filter($event->payload['paths'], 'is_string') : [];
        foreach (array_unique([...$paths, ...array_map('strval', array_keys($trial['files']))]) as $path) {
            $this->house[$path] = ['workspace' => $workspace, 'sha256' => $named ? ($trial['files'][$path]['sha256'] ?? null) : null, 'seq' => $event->seq];
        }
        $this->promoted[$workspace] = $event->seq;
        unset($this->trials[$workspace]);
    }

    /** @param string|null $ran the trial the house recorded since the last call: this one ran in it */
    private function called(Event $event, ?string $ran): void
    {
        $payload = $event->payload;
        $tool = $payload['tool'] ?? null;
        $decoded = \is_string($payload['result'] ?? null) ? json_decode($payload['result'], true) : null;
        $readable = \is_array($decoded);
        $result = $readable ? $decoded : [];
        $succeeded = ($payload['ok'] ?? true) === true && ($result['ok'] ?? true) === true;
        $inTrial = $ran !== null
            && ($result['ran_in_house'] ?? null) !== true
            && (!\is_string($result['workspace'] ?? null) || $result['workspace'] === $ran);
        if ($inTrial) {
            $this->confined[$event->seq] = true;
            if ($ran !== '') {
                $this->trialOf[$event->seq] = $ran;
            }
        } elseif ($succeeded && \in_array($tool, self::PRODUCERS, true) && ($payload['mutating'] ?? false) === true && ($payload['awaitingConfirmation'] ?? null) !== true) {
            $this->direct = $event->seq;
        }
        if (!$succeeded) {
            return;
        }
        $this->recordTrialSideEffect($event->seq, $tool, $payload, $readable ? $result : null);
        $output = LandedCalls::keptInATrial($result) && \is_array($result['output'] ?? null) ? $result['output'] : [];
        if ($inTrial && ($result['workspace'] ?? null) === $ran && ($output['ok'] ?? null) === true && \in_array($tool, self::PRODUCERS, true)) {
            $this->answered($event->seq, $tool, $ran, $output);
        }
    }

    /**
     * Record trial discard, call-only promotion, or undo side effects of a succeeded tool call.
     *
     * @param array<string, mixed> $payload
     * @param array<mixed>|null    $result
     */
    private function recordTrialSideEffect(int $seq, mixed $tool, array $payload, ?array $result): void
    {
        $confirmed = ($payload['awaitingConfirmation'] ?? null) !== true;
        if ($tool === 'sandbox_discard' && $confirmed && $result !== null && ($result['ok'] ?? null) === true && \is_string($result['discarded'] ?? null)) {
            unset($this->trials[$result['discarded']]);
            if ($result['discarded'] !== '') {
                $this->discarded[$result['discarded']] = $seq;
            }
        }
        if ($tool === 'sandbox_promote' && $confirmed) {
            $carried = self::promotedWorkspace($payload, $result);
            if ($carried !== null) {
                $this->promotedByCall[$carried] = true;
            }
        }
        if ($tool === 'sandbox_undo' && $result !== null && \is_array($result['undone'] ?? null)) {
            foreach (array_filter($result['undone'], 'is_string') as $path) {
                $this->house[$path] = ['workspace' => '', 'sha256' => null, 'seq' => $seq];
            }
        }
    }

    /**
     * Workspace landed by a succeeded, non-confirmation `sandbox_promote` tool call, or null when nothing landed.
     *
     * @param array<string, mixed> $payload
     * @param array<mixed>|null    $result
     */
    private static function promotedWorkspace(array $payload, ?array $result): ?string
    {
        $asked = \is_array($payload['arguments'] ?? null) ? ($payload['arguments']['workspace'] ?? null) : null;
        if ($result === null) {
            return \is_string($asked) && $asked !== '' ? $asked : null;
        }
        $hasPromoted = \is_array($result['promoted'] ?? null) && $result['promoted'] !== [];
        $already = ($result['code'] ?? null) === 'ALREADY_PROMOTED' || ($result['already_promoted'] ?? null) === true;
        if (!$hasPromoted && !$already) {
            return null;
        }
        $from = \is_array($result['evidence'] ?? null) && \is_array($result['evidence']['from'] ?? null)
            ? ($result['evidence']['from']['workspace'] ?? null)
            : null;
        $workspace = $from ?? ($result['workspace'] ?? $asked);

        return \is_string($workspace) && $workspace !== '' ? $workspace : null;
    }

    /**
     * What a call wrote in its trial, and what its judge said of it.
     *
     * @param array<string, mixed> $output
     */
    private function answered(int $seq, string $tool, string $workspace, array $output): void
    {
        $files = [];
        foreach ($tool === 'make' ? self::created($output, $workspace) : array_filter([$output['file'] ?? null], 'is_string') as $path) {
            $files[$path] = $this->trials[$workspace]['files'][$path]['sha256'] ?? null;
        }
        ksort($files);
        $this->wrote[$seq] = array_keys($files);
        $says = $tool !== 'make' && \is_string($output['verified'] ?? null) && trim($output['verified']) !== '' ? $output['verified'] : null;
        $verified = $tool === 'make' ? \is_array($output['verify'] ?? null) && ($output['verify']['ok'] ?? null) === true : $says !== null;
        $read = array_filter($files, 'is_string');
        if ($verified && $read !== [] && $read === $files) {
            $this->judged[$seq] = ['operation' => $tool, 'workspace' => $workspace, 'files' => $read, 'says' => $says];
        }
    }

    /**
     * What a scaffold created, by its path in the house. What it merged into — the plugin that holds it — is not what its
     * judge was asked about.
     *
     * @param array<string, mixed> $output
     *
     * @return list<string>
     */
    private static function created(array $output, string $workspace): array
    {
        $created = [];
        foreach (\is_array($output['files'] ?? null) ? $output['files'] : [] as $file) {
            if (\is_array($file) && ($file['action'] ?? null) === 'created' && \is_string($file['path'] ?? null)) {
                $parts = explode("/trials/{$workspace}/copy/", $file['path'], 2);
                $created[] = $parts[1] ?? $parts[0];
            }
        }

        return $created;
    }
}
