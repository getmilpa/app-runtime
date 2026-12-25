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

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\Command\InvocationContext;

/** What steers a session from now on: how far it goes without asking, and what it is for. */
final readonly class SessionSettings
{
    /** Hold the way a session is named. */
    public function __construct(private SessionTarget $target)
    {
    }

    /**
     * Change how far a session may go without asking.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function mode(array $input, ?InvocationContext $caller): array
    {
        return $this->target->named($input, $this->changeMode(...), $caller);
    }

    /**
     * Set, clear or read the standing goal of a session (greenhouse decisions/0202).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function goal(array $input, ?InvocationContext $caller): array
    {
        return $this->target->named($input, $this->changeGoal(...), $caller);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function changeMode(SessionStore $store, string $id, array $input, ?InvocationContext $caller): array
    {
        $mode = AutonomyMode::tryFrom(\is_string($input['mode'] ?? null) ? $input['mode'] : '');
        if ($mode === null) {
            return ['ok' => false, 'error' => 'unknown mode — valid: ' . implode(', ', array_column(AutonomyMode::cases(), 'value'))];
        }

        $session = $this->target->editable($store, $id, $caller, 'changed');
        if (\is_array($session)) {
            return $session;
        }
        $from = $session->mode;
        $store->setMode($id, $mode);

        return [
            'ok' => true,
            'session' => $id,
            'from' => $from->value,
            'mode' => $mode->value,
            // What NO mode changes is said when the mode changes, which is when somebody could believe otherwise.
            'note' => 'lo que exige firma se sigue deteniendo en cualquier modo',
        ];
    }

    /**
     * Three arms, said rather than guessed: `goal` writes a new one, `clear: true` writes an empty one, and neither
     * reads what stands. A blank `goal` is refused instead of clearing in silence — clearing is a decision, and it
     * has its own word. Writing the goal that already stands appends nothing: the ledger keeps one fact per change,
     * not one per click.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function changeGoal(SessionStore $store, string $id, array $input, ?InvocationContext $caller): array
    {
        $clear = ($input['clear'] ?? false) === true;
        $goal = \is_string($input['goal'] ?? null) ? trim($input['goal']) : null;
        if ($clear && $goal !== null) {
            return ['ok' => false, 'error' => 'pass `goal` or `clear`, not both'];
        }
        if ($goal === '') {
            return ['ok' => false, 'error' => 'an empty `goal` clears nothing: pass `clear: true` to clear it'];
        }

        // The standing goal steers what runs in auto (decisions/0202): reading or writing it is the seat's line's to
        // do (greenhouse decisions/0497), never any holder of `agent:run`.
        $session = $this->target->editable($store, $id, $caller, 'changed');
        if (\is_array($session)) {
            return $session;
        }
        $next = $clear ? '' : $goal;
        if ($next === null || $next === $session->goal) {
            return ['ok' => true, 'session' => $id, 'goal' => $session->goal, 'changed' => false];
        }
        $store->setGoal($id, $next);

        return ['ok' => true, 'session' => $id, 'goal' => $next, 'changed' => true];
    }
}
