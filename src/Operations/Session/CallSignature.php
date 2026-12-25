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

use Milpa\ToolRuntime\Identity\GrantedAuthorization;

/** The signature granted to the call in progress, and whether it covers what the call is about to do. */
final readonly class CallSignature
{
    /** Hold the house whose container carries the granted signature. */
    public function __construct(private SessionHouse $house)
    {
    }

    /** The signature this call was granted, or null when it carries none. */
    public function granted(): ?GrantedAuthorization
    {
        return $this->house->service(GrantedAuthorization::class);
    }

    /**
     * Verify the operation and every claim the signature binds, comparing values strictly.
     *
     * It looks redundant — the runner just signed THIS call — and stays on purpose: the operations also run from
     * surfaces that are not the terminal's runner, and a defence that depends on who called it is not a defence.
     * Operations that also admit a passkey's proof use {@see CallDecider}, which binds the entire call.
     *
     * @param array<string, string> $claims
     *
     * @return GrantedAuthorization|array{ok: false, error: string}
     */
    public function covering(string $operation, array $claims, string $missing, string $mismatch): GrantedAuthorization|array
    {
        $granted = $this->granted();
        if ($granted === null) {
            return ['ok' => false, 'error' => $missing];
        }
        $signed = $granted->authorization->arguments;
        $covers = $granted->authorization->operation === $operation;
        foreach ($claims as $name => $value) {
            $covers = $covers && ($signed[$name] ?? null) === $value;
        }

        return $covers ? $granted : ['ok' => false, 'error' => $mismatch];
    }
}
