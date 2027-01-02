<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Support;

/**
 * Formats the next-step hint returned after {@see CapabilityInstaller} wires a capability.
 *
 * @internal
 */
final class CapabilityInstallHint
{
    /**
     * Builds the operator-facing hint for a newly installed or newly wired capability.
     *
     * @param list<array<string, mixed>> $wired
     * @param list<string>               $commands {@see Capabilities::commandsAmong()}
     */
    public static function for(bool $fresh, bool $door, array $wired, bool $originsOnly, array $commands): string
    {
        $door = $door || CapabilityRelyingParty::wiresTheDoor($wired);
        $cli = Capabilities::cli();

        return match (true) {
            $fresh && $door => 'the passkey door is declared: run `' . $cli . 'serve` and open the first_passkey invitation this act printed (a signed enable on a house that recognizes nobody mints it; `' . $cli . 'identity:invite --sign` mints another)',
            $commands !== [] => 'run `' . implode('` or `', $commands) . '` to use it',
            $fresh => 'run `' . $cli . 'list` to see the new operations',
            $originsOnly => 'passkey.origins is declared now beside the rpId this house already had, with the origins its door was held to: nothing changes for anyone enrolled. List where else the house is served from there, if anywhere',
            $door => 'it was installed but not declared — the passkey door is declared now: run `' . $cli . 'serve` and open the first_passkey invitation a signed enable prints (`' . $cli . 'identity:invite --sign` mints another)',
            default => 'it was installed but not declared — declared now; run `' . $cli . 'list` to see its operations',
        };
    }
}
