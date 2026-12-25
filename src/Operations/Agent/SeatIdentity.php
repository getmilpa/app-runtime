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

use Milpa\AppRuntime\Agent\SessionIdentity;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityConfig;
use Milpa\AppRuntime\Policy\PolicyConfig;
use Milpa\AppRuntime\Policy\PolicyProvider;
use Milpa\ToolRuntime\Identity\GnupgSignatureVerifier;

/**
 * The policy a house declares, and the admission of a session's owner built on it (greenhouse decisions/0058).
 */
final class SeatIdentity
{
    /**
     * Read both from the house at this root; either is null when the house has none.
     *
     * Admission exists when there is ANY basis for recognition: a declared policy provider, a declared out-of-band
     * root, or standing enrollments — a key enrolled into the store must be admissible even with an empty root and no
     * policy (greenhouse decisions/0117, evidence/0375, 0384). None of them means the app opts out of identity, and the
     * gate decides by the flag as it always did.
     *
     * @return array{0: PolicyProvider|null, 1: SessionIdentity|null}
     */
    public static function at(string $root): array
    {
        $policy = PolicyConfig::load($root);
        $enrollments = new FileEnrollmentStore($root . '/storage/identity/enrollments.json');
        $optsOut = $policy === null && IdentityConfig::load($root)->isEmpty() && $enrollments->isEmpty();

        return [$policy, $optsOut ? null : new SessionIdentity(new GnupgSignatureVerifier(), $policy, $enrollments)];
    }
}
