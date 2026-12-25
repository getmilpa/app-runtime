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
use Milpa\AiGateway\SecondOpinionGate;
use Milpa\AppRuntime\Agent\ConfinedWork;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Support\ContratoInstalado;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Support\StderrLogger;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * Where a leg sits down to work: its obligation, its gate, its notebook and delegation, what was withdrawn from it, and
 * the registry it calls through.
 */
final readonly class LegSeat
{
    /** Hold what a seat is built from. */
    public function __construct(
        private AgentHost $host,
        private HouseAccess $house,
        private LegSettings $settings,
        private SeatWiring $seat,
        private SeatGates $gates,
        private SessionNotebooks $notebooks,
        private ToolTable $table,
        private ChildLegs $children,
        private Containment $containment,
        private RequestClassifier $classifier,
    ) {
    }

    /**
     * Seat the leg, or say why there is nothing to seat it at.
     *
     * @return SeatedTools|array<string, mixed>
     */
    public function seat(Leg $leg): SeatedTools|array
    {
        $first = $this->host->standingObligation($leg->input['first'] ?? null, $leg->session, $leg->store);
        if ($first !== []) {
            // AND IT IS TOLD, at the FRONT of the brief: with the gate alone the agent takes one step, meets the refusal and
            // stops. Appended instead, it pushed the brief's last stage off the tail in 4 of 8 runs (Q-P20-E).
            $leg->prompt = 'Before anything else, run: ' . implode(', ', $first)
                . ". Until then none of your other calls proceed.\n\n" . $leg->prompt;
        }
        $kernel = $this->house->kernel();
        if ($leg->store !== null && $kernel !== null) {
            $this->govern($leg, $leg->store, $kernel, $first);
        }
        $refused = $this->containment->contain($leg);
        if ($refused !== null) {
            return $refused;
        }
        $this->askASecondReader($leg);

        $leg->classifier = $this->classifier->classify($leg->prompt);
        $registry = $this->seat->tools($leg->sessionTools, $leg->classifier === 'reads');
        if ($registry === null || $kernel === null) {
            return ['ok' => false, 'error' => 'this app exposed no operation as a tool'];
        }

        // THE REFUSAL SAYS WHO GRANTS IT (greenhouse decisions/0543): the call policy answers before the registry does, so
        // it answers as in this seat's session for the leg, and the house's own is put back when the leg ends.
        $giveBack = $this->seat->seatThePolicy($registry, $leg->store, $leg->session);

        return new SeatedTools($this->confined($registry, $leg, $kernel), $giveBack);
    }

    /**
     * The session's gate and the tools bound to it. The id is captured, never asked of the model.
     *
     * @param list<string> $first
     */
    private function govern(Leg $leg, SessionStore $store, Kernel $kernel, array $first): void
    {
        if (($session = $store->load($leg->session)) === null) {
            return;
        }
        // Older stores can lack the field.
        /** @var list<array<string, mixed>> $decisions */
        $decisions = ContratoInstalado::arreglo($session, 'decisions');
        $leg->decisions = $decisions;
        $leg->sessionGate = $this->seat->gate($store, $kernel, $session, $leg->prompt, $first);
        $leg->gate = $leg->sessionGate;

        $notebook = $this->notebooks->of($store, $leg->session, $this->table->lastingCalls())->operations();
        $spawner = $this->children->spawner($store, $kernel, $leg->session, $leg->credential, $leg->steps);
        $leg->sessionTools = [...$notebook, $spawner->operation(), $spawner->resumeOperation(), $spawner->messageOperation(), $spawner->rolesOperation()];
    }

    /**
     * Put a second reader around the gate, for the tools this app lists (`agent.secondOpinion`).
     *
     * AROUND it, never in its place: the syntactic floor decides first and its `no` has no appeal. And it only JUDGES:
     * the session's gate stays the recorder, because a wrapped one once left zero calls in the stream. Its logger is a
     * real one: a judge that is down and silent looks exactly like one that approved.
     */
    private function askASecondReader(Leg $leg): void
    {
        $reviewed = $this->settings->secondOpinion();
        if ($leg->gate === null || $reviewed === [] || !class_exists(SecondOpinionGate::class) || ($judge = $this->host->judge()) === null) {
            return;
        }
        $leg->gate = new SecondOpinionGate(
            $leg->gate,
            $judge,
            $leg->prompt,
            $reviewed,
            $this->settings->observableAlternatives(),
            logger: new StderrLogger(),
            mesa: $leg->table,
        );
    }

    /**
     * WHEN TRIALS ARE ON, the registry the model calls through runs a confined mutation in a disposable copy instead of on
     * the host — with the SAME router the gate composed the call by, so the plan it judged is the plan that runs (greenhouse
     * decisions/0069). WORK IN THE DOMAIN runs in the house, not in a copy, by the same work layer (decisions/0588).
     */
    private function confined(ToolRegistry $registry, Leg $leg, Kernel $kernel): ToolRegistry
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
            $leg->store,
            $leg->session !== '' ? $leg->session : null,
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
