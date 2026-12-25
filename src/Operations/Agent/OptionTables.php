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
use Milpa\AiGateway\OptionTable;
use Milpa\AppRuntime\Agent\RecordOnlyOptionTable;
use Milpa\AppRuntime\Agent\SessionOptionTable;

/**
 * The table a session's withdrawn tools leave — one authority for who withdraws and for what is left.
 */
final readonly class OptionTables
{
    /** Hold the knob that says whether the SYSTEM also withdraws what its gate refused. */
    public function __construct(private LegSettings $settings)
    {
    }

    /**
     * The table of one session, or null when nothing withdraws from it.
     *
     * An operator's withdrawal is recomposed from the stream even when this turn omits it (greenhouse decisions/0400), and
     * depends on no app setting: `agent.removeRefusedOptions` governs only what the system withdraws after a refusal, and
     * its laboratory value cannot downgrade an explicit prohibition. Without a session there is no table: a withdrawal with
     * nowhere to be written would not survive the first step.
     *
     * @param list<string> $denied what the operator withdraws in this turn
     */
    public function of(?SessionStore $store, string $session, array $denied): ?OptionTable
    {
        if ($store === null || $session === '') {
            return null;
        }
        $table = new SessionOptionTable($store, $session);
        if ($denied !== [] || self::operatorWithdrewBefore($store, $session)) {
            return $table;
        }

        return match ($this->settings->withdrawsRefusedOptions()) {
            false => null,
            'record-only' => new RecordOnlyOptionTable($table),
            default => $table,
        };
    }

    private static function operatorWithdrewBefore(SessionStore $store, string $session): bool
    {
        foreach ($store->stream($session) as $event) {
            if ($event->type === 'session.option_removed'
                && ($event->payload['reason']['code'] ?? null) === 'denied-by-operator'
                && \is_string($event->payload['option'] ?? null) && $event->payload['option'] !== '') {
                return true;
            }
        }

        return false;
    }
}
