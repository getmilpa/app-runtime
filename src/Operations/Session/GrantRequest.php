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

namespace Milpa\AppRuntime\Operations\Session;

/** Which recorded refusal a person decides, and what they repeat knowingly to decide it (greenhouse decisions/0493). */
final readonly class GrantRequest
{
    /** Hold what the call names, already judged by {@see read()}. */
    private function __construct(public string $session, public int $seq, public ?string $existing, public ?string $admits)
    {
    }

    /**
     * Read the request, or say what it lacks.
     *
     * @param array<string, mixed> $input
     *
     * @return self|array{ok: false, error: string}
     */
    public static function read(array $input): self|array
    {
        $session = CallInput::text($input, 'session');
        $seq = $input['seq'] ?? null;
        if ($session === '' || !\is_int($seq)) {
            return ['ok' => false, 'error' => 'which refusal? `session` and an integer `seq` are required'];
        }
        $existing = $input['existing'] ?? null;
        if ($existing !== null && (!\is_string($existing) || $existing === '')) {
            return ['ok' => false, 'error' => '`existing` names one plugin the house has, or is absent; nothing was granted'];
        }
        $admits = $input['admits'] ?? null;
        if ($admits !== null && (!\is_string($admits) || $admits === '')) {
            return ['ok' => false, 'error' => '`admits` is the digest of one contract the frontier shows, or is absent; nothing was admitted'];
        }

        return new self($session, $seq, $existing, $admits);
    }

    /**
     * What the proof must cover, exactly: an informed grant's `existing` is part of the approved call, so a touch for
     * the plain grant never approves write over existing work (decisions/0510) — and so is the digest of the contract
     * an admission approves (decisions/0590).
     *
     * @return array<string, string|int>
     */
    public function call(): array
    {
        return ['session' => $this->session, 'seq' => $this->seq]
            + ($this->existing === null ? [] : ['existing' => $this->existing])
            + ($this->admits === null ? [] : ['admits' => $this->admits]);
    }
}
