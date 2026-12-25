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

use Milpa\AppRuntime\Agent\OfferedTools;

/**
 * The tools an operator withdraws from a leg — by name or by the class of their effects — and the table that keeps them
 * out of it.
 *
 * Asking in prose does not govern (Q-P20-G: the obligation arrives 8/8 and is obeyed 0/8; withdrawing the option
 * redirects 16/16). It is the same withdrawal, table and record a delegating parent uses; what changes is who asks.
 */
final readonly class Containment
{
    /** Hold the live catalogue a class is resolved against, and the table a withdrawal is written to. */
    public function __construct(private ToolTable $table, private SeatWiring $seat, private TurnMemo $memo)
    {
    }

    /**
     * Withdraw what the operator denied, and tell the agent — or refuse a withdrawal that leaves it nothing.
     *
     * The refusal names its cause: on a catalogue where nobody declared effects, «withdraw what mutates» withdraws
     * EVERYTHING, and an agent that comes back empty for that looks exactly like a broken one. The withdrawal itself is
     * not softened: unknown never reduces controls.
     *
     * @return array<string, mixed>|null
     */
    public function contain(Leg $leg): ?array
    {
        $asked = $leg->input['deny'] ?? null;
        $undeclared = 0;
        $catalogue = 0;
        $denied = array_values(array_unique([
            ...($this->memo->offered?->canonical($asked) ?? OfferedTools::listed($asked)),
            ...$this->table->matchingEffects($leg->input['denyEffects'] ?? null, $undeclared, $catalogue),
        ]));
        if ($denied !== [] && $catalogue > 0 && \count($denied) >= $catalogue) {
            return [
                'ok' => false,
                'error' => "containing by effect class withdrew the whole catalogue ({$catalogue} operations)"
                    . ($undeclared > 0 ? ", {$undeclared} of them because they never declared their effects" : ''),
                'hint' => 'classify the catalogue, or name the tools with --deny instead',
            ];
        }

        $leg->table = $this->seat->optionTable($leg->store, $leg->session, $denied);
        foreach ($denied as $tool) {
            $leg->store?->removeOption($leg->session, $tool, 'denied-by-operator', 'whoever ran this agent excluded it from the brief');
        }
        if ($denied !== []) {
            // AND IT IS TOLD: the fact changes the world and the sentence tells it why. A tool that vanishes without
            // explanation leaves the agent spending steps hunting for it.
            $leg->prompt .= "\n\nThese tools are not in your catalogue for this brief: "
                . implode(', ', $denied) . '. Do not look for them.';
        }

        return null;
    }
}
