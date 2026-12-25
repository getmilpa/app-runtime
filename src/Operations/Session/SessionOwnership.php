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

/**
 * Owning a session: the signed authorization, kept as its ownership assertion (greenhouse decisions/0056).
 *
 * What is stored is the EXACT signed bytes, because every consumer re-verifies them live: a stored grade was forged
 * (evidence/0254), and a re-checked signature was not.
 */
final readonly class SessionOwnership
{
    /** Hold the house whose sessions are owned and the signature of the call. */
    public function __construct(private SessionHouse $house, private CallSignature $signature)
    {
    }

    /**
     * Store the signature of this call as the assertion that names the session's owner.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function own(array $input): array
    {
        $session = CallInput::text($input, 'session');
        if ($session === '') {
            return ['ok' => false, 'error' => 'which session? `session` is required — agent:sessions lists them'];
        }

        $granted = $this->signature->covering(
            'session:own',
            ['session' => $session],
            'owning a session requires the signature that names its owner; re-run with --sign — '
                . 'the signed payload IS the assertion this operation stores',
            'the granted signature does not cover owning THIS session — nothing was stored',
        );
        if (\is_array($granted)) {
            return $granted;
        }
        $sessions = $this->house->sessions();
        if ($sessions === null) {
            return SessionTarget::NO_STORE;
        }

        $sessions->assertOwnership($session, [
            'payload' => $granted->payload,
            'signature' => $granted->signature,
            'fingerprint' => $granted->signer->fingerprint,
            'uid' => $granted->signer->uid,
        ]);

        return [
            'ok' => true,
            'session' => $session,
            'owner' => 'key:' . $granted->signer->fingerprint,
            'note' => 'the signed assertion is stored; every consumer re-verifies it live before trusting it',
        ];
    }
}
