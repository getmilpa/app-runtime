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
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\OfferedTools;

/**
 * The tools that must run before anything else — declared, LIFTED, read back, or renewed.
 *
 * THE OBLIGATION OUTLIVES THE TURN. It used to govern only the invocation that carried `--first`, so a session paused
 * for a confirmation came back without it — and Q-P17-L measured what it buys: 21 plans and 14 cards with it, zero
 * without. So it is written to the session and read back. Passing it again REPLACES it, and passing an empty one LIFTS
 * it: the authority that set it can unset it.
 *
 * THE SYSTEM RENEWS IT while a declared plan has work pending, so a long session does not depend on somebody retyping.
 * Never with `plan`, which produced six copies of one card. With a cheap read of the session's own state rather than
 * the board: pointing the renewal at the board bought a live board and COST termination, 2/9 against 6/9 — a turn
 * opened by bookkeeping becomes a bookkeeping turn. `agent.renewalTool` names another tool, or `false` for none.
 */
final readonly class StandingObligation
{
    /** @param OfferedTools|null $offered the names this session is offered, or null when no kernel assembled a catalogue */
    public function __construct(private LegSettings $settings, private ?OfferedTools $offered)
    {
    }

    /**
     * What must run first in this turn.
     *
     * Recorded in the CATALOGUE'S spelling (greenhouse decisions/0550), so the session's own fold discounts a tool when
     * its call lands. An empty but PRESENT request is the lift, appended as a fact so it ends for the session.
     *
     * @param mixed $requested the raw `first` input: null when absent
     *
     * @return list<string>
     */
    public function standing(mixed $requested, string $sessionId, ?SessionStore $store): array
    {
        $declared = $this->offered?->canonical($requested) ?? OfferedTools::listed($requested);
        if ($sessionId === '' || $store === null) {
            return $declared;
        }
        if ($declared !== [] || $requested !== null) {
            $store->requireFirst($sessionId, $declared);

            return $declared;
        }

        $session = $store->load($sessionId);
        $standing = $session->runFirst ?? [];
        if ($session === null || $standing !== [] || !$session->obligationDeclared || ($session->plan ?? '') === '') {
            return $standing;
        }
        $pending = array_filter($session->todos, static fn (Todo $t): bool => $t->status !== TodoStatus::Done);

        return $pending === [] ? [] : $this->settings->renewalTool();
    }
}
