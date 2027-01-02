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
use Milpa\AppRuntime\Agent\SessionBookkeeping;
use Milpa\AppRuntime\Agent\SessionHouseDebt;

/**
 * The notebook of a session — its plan, its todos, its debt — bound to the session it belongs to.
 *
 * The id is captured, never asked of the model: one the model could name is one it could get wrong, and writing a plan
 * into somebody else's session is not a recoverable mistake.
 */
final readonly class SessionNotebooks
{
    /** Hold the seams that say where the log is, and the memo a run shares its debt producers through. */
    public function __construct(private AgentHost $host, private TurnMemo $memo, private ?HouseAccess $house = null)
    {
    }

    /**
     * The notebook of one session. Only the closed debt producer is shared during a run; what the notebook says and
     * what lasts are never cached.
     *
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting which recorded calls changed the house in a way that lasts
     */
    public function of(SessionStore $store, string $sessionId, ?\Closure $lasting = null): SessionBookkeeping
    {
        $events = $this->host->events();
        $root = $this->host->redactRoot();
        $key = json_encode([spl_object_id($store), $sessionId, $events === null ? null : spl_object_id($events), $root], \JSON_THROW_ON_ERROR);
        $debt = $this->memo->debtProducers[$key] ?? new SessionHouseDebt($store, $sessionId, $events, $root);
        if ($this->memo->debtProducers !== null) {
            $this->memo->debtProducers[$key] = $debt;
        }

        return new SessionBookkeeping($store, $sessionId, $events, $lasting, $root, $debt, $this->house?->admittedWorkResolver($this->memo));
    }
}
