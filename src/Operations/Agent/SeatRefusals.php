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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\SeatFrontier;

/**
 * What a session was refused, asked of the seat's frontier: the ONE judge of it (greenhouse decisions/0496, 0510).
 *
 * The stall notice and the debt ask here and never read a refusal's text (decisions/0543). A failure to ask reads as
 * «nothing offered».
 */
final readonly class SeatRefusals
{
    /** @param \Closure(): ?SessionStore $sessionStore where this app keeps its sessions */
    public function __construct(private HouseAccess $house, private \Closure $sessionStore)
    {
    }

    /**
     * The scopes a person can grant now for this session, in the panel.
     *
     * @return list<string>
     */
    public function grantable(string $session): array
    {
        try {
            $open = $session === '' ? [] : ($this->frontier()?->openRefusals($session) ?? []);
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_column($open, 'permission')));
    }

    /**
     * What the turn that just ran was refused in a session a PERSON opened, and nobody can grant (decisions/0609).
     *
     * @return list<array{seq: int, tool: string, plugin: ?string, permission: string, call: array<string, mixed>}>
     */
    public function toAPersonInThisTurn(string $session): array
    {
        try {
            return $this->frontier()?->refusedToAPerson($session, ofTheLastTurn: true) ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function frontier(): ?SeatFrontier
    {
        $kernel = $this->house->kernel();
        $store = ($this->sessionStore)();

        return $kernel === null || $store === null ? null : SeatFrontier::forRoot($kernel->root(), $store, BuiltCapabilities::of($kernel));
    }
}
