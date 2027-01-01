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
use Milpa\AppRuntime\Agent\ConfinedWork;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * The ONE seam that seats a session's call policy and wraps its registry in trial confinement.
 *
 * Both parent legs ({@see LegSeat}) and sub-agent runs ({@see ChildLegs}) pass through here so
 * neither can ever couple a trial-aware gate with an unconfined registry.
 */
final readonly class SeatConfinement
{
    /** Hold the host seams, container access, policy seating, and house work lookup. */
    public function __construct(
        private AgentHost $host,
        private HouseAccess $house,
        private SeatWiring $seat,
        private SeatGates $gates,
    ) {
    }

    /**
     * Seat the house's call policy for this session and confine the registry through the shared trial router.
     *
     * Restores the call policy immediately if confinement wiring throws before the caller receives the handle.
     */
    public function seat(ToolRegistry $registry, ?SessionStore $store, string $session, Kernel $kernel): SeatedTools
    {
        $giveBack = $this->seat->seatThePolicy($registry, $store, $session);
        try {
            return new SeatedTools($this->confined($registry, $store, $session, $kernel), $giveBack);
        } catch (\Throwable $error) {
            $giveBack();

            throw $error;
        }
    }

    /**
     * WHEN TRIALS ARE ON, the registry the model calls through runs a confined mutation in a disposable copy instead of on
     * the host — with the SAME router the gate composed the call by, so the plan it judged is the plan that runs (greenhouse
     * decisions/0069). WORK IN THE DOMAIN runs in the house, not in a copy, by the same work layer (decisions/0588).
     */
    private function confined(ToolRegistry $registry, ?SessionStore $store, string $session, Kernel $kernel): ToolRegistry
    {
        $router = $this->host->trialRouter($kernel);
        if ($router === null) {
            return $registry;
        }
        $container = $this->house->container;
        $confined = new TrialAwareRegistry(
            $registry,
            $router,
            Operations::all($kernel, $kernel->root()),
            $store,
            $session !== '' ? $session : null,
            static function () use ($container): ?ScreenDrafts {
                $drafts = $container->has(ScreenDrafts::class) ? $container->get(ScreenDrafts::class) : null;

                return $drafts instanceof ScreenDrafts ? $drafts : null;
            },
            // What leaves this leg's process does not pass through the house's boundary, and is not to ask its gate who
            // judges it (greenhouse decisions/0615).
            PluginAuthoringPolicy::judgeOf($kernel->container()),
        );
        $work = $this->gates->houseWork($kernel);
        if ($work !== null) {
            $confined->runsWorkInTheHouse($work, new ConfinedWork($kernel->root(), $router->runner(), HouseAccess::resource('work-run.php')));
        }

        return $confined;
    }
}
