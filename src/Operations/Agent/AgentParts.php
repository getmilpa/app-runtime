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

/**
 * How the agent operation's collaborators are put together: each part named once, with what it is handed.
 *
 * Parts keep no state — what one invocation remembers lives in {@see TurnMemo}, and what a leg carries in the operation
 * itself — so a part is built when it is asked for and nothing has to be kept in step.
 */
final readonly class AgentParts
{
    /**
     * @param HouseAccess                                                                                                               $house    the app
     * @param TurnMemo                                                                                                                  $memo     what this invocation remembers
     * @param AgentHost                                                                                                                 $host     what the operation lends its parts
     * @param SeatWiring                                                                                                                $seat     the pieces of a seat it owns by name
     * @param \Closure(string): array{0: \Milpa\AppRuntime\Policy\PolicyProvider|null, 1: \Milpa\AppRuntime\Agent\SessionIdentity|null} $identity the policy and the admission of the house at a root
     */
    public function __construct(
        private HouseAccess $house,
        private TurnMemo $memo,
        private AgentHost $host,
        private SeatWiring $seat,
        private \Closure $identity,
    ) {
    }

    /** The app's `agent.*` knobs. */
    public function settings(): LegSettings
    {
        return new LegSettings($this->house);
    }

    /** The skills this app carries. */
    public function skills(): SkillShelf
    {
        return new SkillShelf($this->house);
    }

    /** The specialists this app declares. */
    public function roles(): RoleShelf
    {
        return new RoleShelf($this->house);
    }

    /** Where the agent goes to ask. */
    public function provider(): ProviderAccess
    {
        return new ProviderAccess($this->house);
    }

    /** What the house says about itself. */
    public function report(): HouseReport
    {
        return new HouseReport($this->house, $this->skills());
    }

    /** What the house knows and its agent should read. */
    public function knowledge(): HouseKnowledge
    {
        return new HouseKnowledge($this->house);
    }

    /** The facts of a session a surface asks for. */
    public function facts(): SessionFacts
    {
        return new SessionFacts($this->house, $this->host->sessionStore(...), $this->identity, fn (): SessionClosure => $this->closure());
    }

    /** Whether the work of a session is closed. */
    private function closure(): SessionClosure
    {
        return new SessionClosure($this->host, $this->house, $this->table(), $this->memo);
    }

    /** The tools an agent of this app is handed. */
    public function table(): ToolTable
    {
        return new ToolTable($this->house, $this->settings(), $this->memo);
    }

    /** The tools that exist only inside a session. */
    public function sessionTools(): SessionTools
    {
        return new SessionTools($this->house, $this->notebooks(), $this->table(), $this->settings(), $this->roles(), $this->skills());
    }

    /** What an agent would receive from this app. */
    public function catalogue(): CatalogueView
    {
        return new CatalogueView($this->host, $this->table(), $this->sessionTools());
    }

    /** The one builder of a session's gate. */
    public function gates(): SeatGates
    {
        return new SeatGates($this->host, $this->house, $this->settings(), $this->notebooks(), $this->memo, $this->identity);
    }

    /** The governed door, and what the house says at it. */
    public function door(): SeatDoor
    {
        return new SeatDoor($this->host, $this->house, $this->settings(), $this->refusals(), $this->memo);
    }

    /** The table a session's withdrawn tools leave. */
    public function optionTables(): OptionTables
    {
        return new OptionTables($this->settings());
    }

    /** The one construction of a leg's orchestrator. */
    public function orchestrators(): OrchestratorFactory
    {
        return new OrchestratorFactory($this->house, $this->host);
    }

    /** What must run first, and who renews it. */
    public function obligation(): StandingObligation
    {
        return new StandingObligation($this->settings(), $this->memo->offered);
    }

    /**
     * The builder of a leg's system prompt, over what the operation's own seams say of the house.
     *
     * @param \Closure(): ?string                                  $constitution what the house was founded to be
     * @param \Closure(): ?\Milpa\Resolver\Report\ResolutionReport $architecture its graph as a report
     * @param \Closure(): list<string>                             $provided     the capabilities its plugins declare
     * @param \Closure(): list<string>                             $sections     what each plugin says of its own tools
     */
    public function prompt(\Closure $constitution, \Closure $architecture, \Closure $provided, \Closure $sections): SystemPromptBuilder
    {
        return new SystemPromptBuilder($this->house, $this->settings(), $this->skills(), $this->host->sessions(...), $constitution, $architecture, $provided, $sections);
    }

    /** One turn of the loop. */
    public function turn(): ModelTurn
    {
        return new ModelTurn($this->host, $this->settings(), $this->provider(), $this->table(), $this->seat, new HouseMoves($this->host, $this->house));
    }

    /** One leg, from its entry to its report. */
    public function leg(): LegRunner
    {
        $closure = $this->closure();
        $confinement = new SeatConfinement($this->host, $this->house, $this->seat, $this->gates());
        $children = new ChildLegs($this->host, $this->settings(), $this->seat, $confinement, $this->notebooks(), $this->table(), $this->roles(), $this->skills());

        return new LegRunner(
            $this->memo,
            new LegEntry($this->host, $this->house, $closure, $this->sessionTools(), $this->memo),
            new LegOpening($this->host, $this->house, $this->memo),
            new LegSeat(
                $this->host,
                $this->house,
                $this->settings(),
                $this->seat,
                $confinement,
                $this->notebooks(),
                $this->table(),
                $children,
                new Containment($this->table(), $this->seat, $this->memo),
                new RequestClassifier($this->settings(), $this->host->judge(...)),
            ),
            new LegAttempt($this->host, $this->house, $this->provider()),
            new LegReport($this->host, $this->house, $this->refusals(), $closure),
        );
    }

    /**
     * An invocation over legs run by whoever is named here.
     *
     * @param \Closure(array<string, mixed>, ?\Milpa\Command\InvocationContext, ?\Milpa\ToolRuntime\Contracts\ToolContext): array<string, mixed> $leg
     */
    public function invocation(\Closure $leg): Invocation
    {
        return new Invocation($this->host, $this->house, $this->memo, $leg);
    }

    private function notebooks(): SessionNotebooks
    {
        return new SessionNotebooks($this->host, $this->memo, $this->house);
    }

    private function refusals(): SeatRefusals
    {
        return new SeatRefusals($this->house, $this->host->sessionStore(...));
    }
}
