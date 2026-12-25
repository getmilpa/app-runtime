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

use Milpa\AppRuntime\Agent\PasskeyIntentProof;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Psr\Container\ContainerExceptionInterface;

/**
 * The principal proven for exactly one call — a gpg signature over it, or a passkey session plus a live assertion
 * bound to it — or the refusal that says why there is none.
 *
 * One judge for the acts a person decides about a seat (greenhouse decisions/0493, 0499, 0590, 0597).
 */
final readonly class CallDecider
{
    /** Hold the house a passkey's proof is registered in and the signature of the call. */
    public function __construct(private SessionHouse $house, private CallSignature $signature)
    {
    }

    /**
     * Who decides this call.
     *
     * @param array<string, mixed>                      $call          the arguments the proof must cover, exactly
     * @param string                                    $intentSession the session the passkey challenge was bound to
     * @param 'granted'|'admitted'|'withdrawn'|'minted' $done          what did not happen, for the refusal
     *
     * @return string|array{ok: false, error: string} the principal, as `key:<fingerprint>` or `passkey:<id>`
     */
    public function of(string $operation, array $call, string $intentSession, mixed $assertion, ?ToolContext $authority, string $done): string|array
    {
        $grants = $operation === 'identity:grant';
        $granted = $this->signature->granted();
        if ($granted !== null) {
            $signed = $granted->authorization->arguments;
            unset($signed['assertion']);

            return $granted->authorization->operation === $operation && $signed == $call
                ? 'key:' . $granted->signer->fingerprint
                : ['ok' => false, 'error' => \sprintf('the granted signature does not cover %s — nothing was %s', $grants ? 'granting THIS refusal' : 'THIS ' . $operation, $done)];
        }

        $principal = $authority->principal ?? '';
        if ($authority?->channel !== 'web' || !str_starts_with($principal, 'passkey:')) {
            return ['ok' => false, 'error' => $grants
                ? 'granting a scope requires the signature that names WHO decides; re-run with --sign, or approve it with your passkey in the panel'
                : \sprintf('%s requires the signature that names WHO decides; re-run with --sign, or approve it with your passkey in the panel — nothing was %s', $operation, $done)];
        }

        $proof = $this->proof();
        $grant = $proof !== null && \is_array($assertion) ? $proof->admit($assertion) : null;

        return $grant !== null && $grant->principal === $principal && $grant->admits($operation, $call, $intentSession)
            ? $principal
            : ['ok' => false, 'error' => \sprintf('the passkey did not approve THIS %s — touch your key for it in the panel; nothing was %s', $grants ? 'grant' : $operation, $done)];
    }

    /**
     * Registered by the passkey plugin, or absent. A container also says it has whatever it THINKS it could
     * auto-wire, and the proof's collaborators are not auto-wirable — a door that was never mounted is no proof, not
     * a 500.
     */
    private function proof(): ?PasskeyIntentProof
    {
        try {
            return $this->house->service(PasskeyIntentProof::class);
        } catch (ContainerExceptionInterface) {
            return null;
        }
    }
}
