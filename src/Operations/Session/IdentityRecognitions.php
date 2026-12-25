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

use Milpa\AppRuntime\Identity\IdentityConfig;
use Milpa\AppRuntime\Identity\IdentityEnrolled;
use Milpa\AppRuntime\Identity\IdentityEnrollment;
use Milpa\AppRuntime\Identity\IdentityInvitations;
use Milpa\AppRuntime\Identity\IdentityNotRooted;

/** Whom the house recognizes: a rooted key enrolled, a key revoked, and the one act that mints a root. */
final readonly class IdentityRecognitions
{
    /** Hold the house whose ledger is written and the signature of the call. */
    public function __construct(private SessionHouse $house, private CallSignature $signature)
    {
    }

    /**
     * Recognize a rooted key as an institutional identity — or refuse.
     *
     * The three rights stay separate (greenhouse decisions/0117): the ROOT (config/identity.php, out of band) says
     * whom the house will believe; THIS says which identity it recognizes under that root; the scopes are what policy
     * grants. The first gate is the root, fail-closed: enrollment consumes a root of trust and cannot mint the one
     * that would authorize it. A key the house already has an entry for — live or revoked — may be recognized again;
     * the ledger keeps the state it replaces (decisions/0207), and the act says so.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function enroll(array $input): array
    {
        $fingerprint = CallInput::text($input, 'fingerprint');
        if ($fingerprint === '') {
            return ['ok' => false, 'error' => 'which key? `fingerprint` is required — it must be one the out-of-band root already declared'];
        }
        $scopes = CallInput::scopes($input['scopes'] ?? null);
        if ($scopes === []) {
            return ['ok' => false, 'error' => '`scopes` is required — a recognition with no scopes grants nothing and hides that it grants nothing'];
        }

        $granted = $this->signature->covering(
            'identity:enroll',
            ['fingerprint' => $fingerprint],
            'enrolling an identity requires the signature that names WHO is recognizing it; re-run with --sign',
            'the granted signature does not cover enrolling THIS fingerprint — nothing was recognized',
        );
        if (\is_array($granted)) {
            return $granted;
        }
        $root = $this->house->kernel()?->root();
        if ($root === null) {
            return ['ok' => false, 'error' => 'this app has no root to read its out-of-band signer declaration from'];
        }

        try {
            // The root is the operator's config AND every credential an invitation rooted (decisions/0498).
            $enrolled = (new IdentityEnrollment(IdentityInvitations::rootFor($root)))
                ->enroll($fingerprint, $scopes, 'key:' . $granted->signer->fingerprint);
        } catch (IdentityNotRooted $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        try {
            $report = SessionHouse::ledger($root)->recordAndReport($enrolled);
        } catch (\RuntimeException $e) {
            // The act says what it did — and a write that did not happen is not something it did.
            return ['ok' => false, 'error' => 'nothing was recognized: ' . $e->getMessage()];
        }

        // A list somebody typed saw no capability's contract: what persons had admitted to this key is dropped with
        // the state it belonged to, and the act says how much (greenhouse decisions/0590, rule 13).
        return [
            'ok' => true,
            'fingerprint' => $enrolled->fingerprint,
            'scopes' => $enrolled->scopes,
            'authorized_by' => $enrolled->authorizedBy,
            'history_entries' => $report['history_entries'],
        ]
            + ($report['previously_revoked_by'] === null ? [] : ['previously_revoked_by' => $report['previously_revoked_by']])
            + (($report['admissions_dropped'] ?? 0) > 0 ? ['admissions_dropped' => $report['admissions_dropped']] : []);
    }

    /**
     * Revoke a key the house recognized — or refuse when there is nothing live to revoke.
     *
     * A revocation is a fact laid over the recognition (greenhouse decisions/0117): the enrollment is not erased, so
     * the audit trail survives, but admission stops honoring the key. It needs no root gate — revoking removes
     * recognition, it does not consume the root.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function revoke(array $input): array
    {
        $fingerprint = CallInput::text($input, 'fingerprint');
        if ($fingerprint === '') {
            return ['ok' => false, 'error' => 'which key? `fingerprint` is required — it must be one the house currently recognizes'];
        }

        $granted = $this->signature->covering(
            'identity:revoke',
            ['fingerprint' => $fingerprint],
            'revoking a key requires the signature that names WHO revokes it; re-run with --sign',
            'the granted signature does not cover revoking THIS fingerprint — nothing was revoked',
        );
        if (\is_array($granted)) {
            return $granted;
        }
        $root = $this->house->kernel()?->root();
        if ($root === null) {
            return ['ok' => false, 'error' => 'this app has nowhere to record the revocation'];
        }

        $by = 'key:' . $granted->signer->fingerprint;
        try {
            $revoked = SessionHouse::ledger($root)->revoke($fingerprint, $by);
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was revoked: ' . $e->getMessage()];
        }

        return $revoked
            ? ['ok' => true, 'fingerprint' => $fingerprint, 'revoked_by' => $by]
            : ['ok' => false, 'error' => 'the house did not recognize ' . $fingerprint . ' (never enrolled, or already revoked) — nothing changed'];
    }

    /**
     * First-run self-enrollment: the first signer becomes the root of a house that has none — or refuse.
     *
     * This is the ONLY operation that mints a root, and it is fenced so enrolling never has to be (greenhouse
     * decisions/0119). It fires only when ALL hold: the app opted in (config/identity.php `bootstrap => true`), no
     * root was declared out of band, and nothing was ever recognized. It recognizes the CALLER'S OWN key and no
     * other, and the recognition it writes seals it. Whoever signs first is root — which is why it is opt-in.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function bootstrap(array $input): array
    {
        $scopes = CallInput::scopes($input['scopes'] ?? null);
        if ($scopes === []) {
            return ['ok' => false, 'error' => '`scopes` is required — a root that may do nothing is not a root'];
        }

        $granted = $this->signature->covering(
            'identity:bootstrap',
            [],
            'bootstrapping a root requires the signature that becomes it; re-run with --sign',
            'the granted signature does not cover bootstrapping — nothing was minted',
        );
        if (\is_array($granted)) {
            return $granted;
        }
        $root = $this->house->kernel()?->root();
        $why = $root === null ? 'this app has no root to write its first recognition to' : self::notAGreenfield($root);
        if ($root === null || $why !== null) {
            return ['ok' => false, 'error' => $why];
        }

        $fingerprint = $granted->signer->fingerprint;
        try {
            SessionHouse::ledger($root)->record(new IdentityEnrolled($fingerprint, $scopes, 'bootstrap'));
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was minted: ' . $e->getMessage()];
        }

        return ['ok' => true, 'fingerprint' => $fingerprint, 'scopes' => $scopes];
    }

    /** Why this house takes no first root, or null when it is an empty one that opted in. */
    private static function notAGreenfield(string $root): ?string
    {
        return match (true) {
            !IdentityConfig::bootstrapAllowed($root) => 'this house did not opt into a first-run bootstrap (config/identity.php must declare bootstrap => true)',
            !IdentityConfig::load($root)->isEmpty() => 'this house already declared a root out of band — use identity:enroll, not bootstrap',
            !SessionHouse::ledger($root)->isEmpty() => 'this house is no longer a greenfield — its identity ledger is not empty (a recognition stands, or content the store cannot read), and bootstrap is a one-time act',
            default => null,
        };
    }
}
