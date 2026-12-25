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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\AppRuntime\Support\Capabilities;

/**
 * How THIS session continues — the agent's loop, or the sequence that opened it.
 *
 * It used to say «agent "continue"» always, and that is a model turn: a person who answered a pause `recipe:apply` had
 * opened was told to spend provider requests on a sequence that resumes with one signed call. A hint that names the
 * wrong next step costs more than no hint, because it is followed (greenhouse decisions/0457).
 */
final readonly class SessionContinuation
{
    /** Hold the house a paused sequence resumes in. */
    public function __construct(private SessionHouse $house)
    {
    }

    /** The line that picks the session up. */
    public function hint(string $id, SessionStore $store): string
    {
        $session = $store->load($id);
        // A SEQUENCE PAUSED IN THIS SESSION IS WHAT CONTINUES, whatever the session is called (greenhouse
        // decisions/0550): the agent's `continue` is refused while it holds the session.
        $paused = $session?->pausedSequence;
        if ($paused !== null) {
            $root = $this->house->kernel()?->root() ?? (getcwd() ?: '.');

            return 'the sequence resumes where it paused: `' . RecipeOperations::resumeLine($root, $id, $paused->sequenceId) . '`';
        }
        // The recipe's own convention answers it, so the shape of a recipe's session has ONE owner.
        $recipe = RecipeOperations::recipeInSession($id);
        if ($recipe !== null) {
            return 'the recipe resumes where it paused: `' . Capabilities::cli() . 'recipe:apply --recipe=' . $recipe . ' --sign`';
        }
        // A LEG WITH NO RECEIPT STANDING SIGNS (greenhouse decisions/0522): an unsigned call runs only what reads, so
        // «continue» without `--sign` is runnable only while the session's receipt stands — the hint says which.
        $sign = $session?->sequenceAuthorization() !== null ? '' : ' --sign';

        return 'pick it up with `' . Capabilities::cli() . 'agent "continue" --session=' . $id . $sign . '`';
    }
}
