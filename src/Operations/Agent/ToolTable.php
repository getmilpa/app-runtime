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

use Milpa\AppRuntime\Agent\AdmissionAwareRegistry;
use Milpa\AppRuntime\Agent\AgentTable;
use Milpa\AppRuntime\Agent\ChatProviderDeclaration;
use Milpa\AppRuntime\Agent\LastingCalls;
use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use Psr\Log\NullLogger;

/**
 * The tools an agent of this app is handed: the app's operations, projected exactly as an MCP client sees them.
 *
 * There is no second catalogue of «agent tools» to drift from the first. What is on the table is decided in ONE place
 * ({@see AgentTable}): whoever withdraws, whoever counts and whoever offers call the same rule (greenhouse
 * evidence/0198), and a tool's name comes from the projector, never from a copy of its convention (evidence/0141).
 */
final readonly class ToolTable
{
    /** Hold the way to the app, its knobs, and the memo of this invocation. */
    public function __construct(private HouseAccess $house, private LegSettings $settings, private TurnMemo $memo)
    {
    }

    /**
     * Assemble the registry the agent calls through, or null when no kernel assembled a catalogue.
     *
     * @param list<Operation>      $extra        the operations that exist only for this run, tied to the session in flight
     * @param bool                 $readOnly     leave out what mutates; the session's own notebook is never filtered, because
     *                                           taking it away makes a contained agent illegible and not safer
     * @param bool                 $ownRegistry  start from an empty registry: a sub-agent's `plan` was dropped as a duplicate
     *                                           of its parent's, and landed in the parent's stream
     * @param list<Operation>|null $declarations out: the exact operations selected for projection
     *
     * @param-out list<Operation> $declarations
     */
    public function assemble(array $extra = [], bool $readOnly = false, bool $ownRegistry = false, ?array &$declarations = null): ?ToolRegistry
    {
        $declarations = [];
        if (($kernel = $this->house->kernel()) === null) {
            return null;
        }
        $registry = self::registry($kernel, $ownRegistry);

        // EVERYTHING this app declares, not only what its booted plugins bring: with `kernel->commands()` the agent saw
        // eight tools while `coa` offered twelve.
        $declared = Operations::all($kernel, $kernel->root());
        if ($readOnly) {
            // A tool that is offered is a tool that will be called: a request classified as a read is not offered the
            // ones that mutate, instead of being refused them one by one (Q-P19-F).
            $declared = array_filter($declared, static fn (Operation $op): bool => !$op->mutating);
        }
        $offered = [...array_values($declared), ...$extra];

        $arrow = $this->settings->foundationArrow();
        if ($arrow !== null && $this->settings->hidesWhatTheArrowHolds()) {
            $offered = array_filter($offered, static fn (Operation $op): bool => $arrow->offers(McpProjector::toolName($op->name)));
        }

        // THE OPERATIONS THAT ADJUDICATE A SESSION ARE NOT TOOLS OF THE ADJUDICATED: an agent that can answer «yes» to
        // itself, or raise its own autonomy, is narrating governance. Filtered here, after every branch, and not by
        // `surfaces`: an MCP client with a person behind it answers legitimately.
        $offered = array_values(array_filter($offered, AgentTable::offers(...)));
        $declarations = $offered;

        // Only what is NOT there yet: projecting twice onto one registry throws, and that turned the second call to
        // the agent in the same process into an exception.
        $missing = array_values(array_filter(
            $offered,
            static fn (Operation $op): bool => $registry->getDefinition(McpProjector::toolName($op->name)) === null,
        ));
        if ($missing !== []) {
            (new McpProjector(AppKernel::dispatcherOf($kernel)))->projectAll($missing, $registry, $kernel->container());
        }

        // A SEAT'S CALL TO A BUILT VERB IS JUDGED BY THE HOUSE'S POLICY, NOT BY THE WORD THE VERB DECLARES (greenhouse
        // decisions/0590): this wrapper hands the one call its own words, so the policy's question decides.
        return new AdmissionAwareRegistry($registry);
    }

    /**
     * The registry to project onto. The app's own is CLONED: its registered tools and shared policy stay, but this
     * invocation's closures go into a table of its own — mutating the kernel's would bind later sessions to the first
     * one (greenhouse evidence/1246).
     */
    private static function registry(Kernel $kernel, bool $own): ToolRegistry
    {
        $registry = $own ? null : $kernel->toolRegistry();

        return $registry instanceof ToolRegistry ? clone $registry : new ToolRegistry(new NullLogger());
    }

    /**
     * The tool names of every live operation whose declared effects fall in one of the given classes.
     *
     * Containment by name is worth what the list is worth, and somebody has to remember everything: with five tools
     * withdrawn by name, three of three runs reached for `plugins.lock` (Q-P20-P). A class is resolved against the LIVE
     * catalogue, so an operation added tomorrow is covered the day it exists.
     *
     * @param mixed $classes    comma-separated string or list: mutating|external|irreversible|authority
     * @param int   $undeclared out: how many matched only because nobody classified them
     * @param int   $catalogue  out: how many live operations were considered at all
     *
     * @return list<string>
     */
    public function matchingEffects(mixed $classes, int &$undeclared = 0, int &$catalogue = 0): array
    {
        $wanted = [];
        foreach (\is_string($classes) ? explode(',', $classes) : (\is_array($classes) ? $classes : []) as $class) {
            if (\is_string($class) && trim($class) !== '') {
                $wanted[] = strtolower(trim($class));
            }
        }
        if ($wanted === [] || ($kernel = $this->house->kernel()) === null) {
            return [];
        }

        $names = [];
        foreach (Operations::all($kernel, $kernel->root()) as $op) {
            // WITHDRAW FROM THE TABLE THAT EXISTS, not from the whole catalogue: this once declared thirteen
            // withdrawals while eight tools stopped travelling (greenhouse evidence/0198).
            if (!AgentTable::offers($op)) {
                continue;
            }
            ++$catalogue;
            $effects = $op->effectCeiling();
            foreach ($wanted as $class) {
                if (self::fallsIn($class, $op, $effects)) {
                    $names[] = McpProjector::toolName($op->name);
                    $undeclared += $effects->isFullyClassified() || $op->mutating ? 0 : 1;
                    break;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * UNKNOWN COUNTS AS DENIED in every class: an operation that never declared its effects carries the ceiling of each
     * dimension. The opposite reading turns every undeclared operation into the next `plugins.lock`. A READ IS NOT
     * IRREVERSIBLE — there is nothing to take back.
     */
    private static function fallsIn(string $class, Operation $op, EffectProfile $effects): bool
    {
        return match ($class) {
            // The declared flag is read TOO: an operation that says it mutates is denied, classified or not.
            'mutating' => $op->mutating || $effects->mutation !== Mutation::None,
            'external' => $effects->externality !== Externality::None,
            'irreversible' => !\in_array($effects->reversibility, [Reversibility::Guaranteed, Reversibility::Compensatable, Reversibility::NotApplicable], true),
            'authority' => $effects->authority !== Authority::None && $effects->authority !== Authority::Read,
            default => false,
        };
    }

    /**
     * Which recorded calls changed the house in a way that lasts, by their operation's own declaration — read once per
     * invocation (greenhouse decisions/0523), so every closure reader of a leg gets the same one. Null without a kernel;
     * the readers then keep the recorded `mutating` flag.
     *
     * @return (\Closure(string, array<string, mixed>): ?bool)|null
     */
    public function lastingCalls(): ?\Closure
    {
        if ($this->memo->lastingCalls !== false) {
            return $this->memo->lastingCalls;
        }
        $kernel = $this->house->kernel();
        try {
            return $this->memo->lastingCalls = $kernel === null ? null : LastingCalls::of(Operations::all($kernel, $kernel->root()));
        } catch (\Throwable) {
            return $this->memo->lastingCalls = null;
        }
    }

    /**
     * What of these operations can work in this house now.
     *
     * @param list<Operation> $operations
     */
    public function readiness(array $operations): HouseReadiness
    {
        return ReadinessChecks::in($this->house->container)->of($operations, $this->house->root());
    }

    /**
     * The registry's own summaries, with only the effect declarations the channel that produced each tool carried.
     *
     * The registry stores an omitted boolean and a declared `false` alike. A projected operation preserves its
     * declaration, so its tool publishes both values; a tool registered another way publishes `true`, which cannot be a
     * default, and names what is missing in `cannotSay` — never a reassuring answer nobody gave.
     *
     * With a reading of the house, each tool also says whether it can work here now and what it lacks (greenhouse
     * decisions/0674). A tool whose operation is not known cannot say that either.
     *
     * @param list<Operation>     $declarations the exact operations {@see self::assemble()} selected
     * @param HouseReadiness|null $readiness    by the name of the operation ({@see self::readiness()})
     *
     * @return list<array<string, mixed>>
     */
    public static function summaries(ToolRegistry $registry, array $declarations, ?HouseReadiness $readiness = null): array
    {
        /** @var array<string, Operation|null> $byTool */
        $byTool = [];
        foreach ($declarations as $operation) {
            $name = McpProjector::toolName($operation->name);
            // Two operations can normalize to one tool name; that collision says nothing about which produced it.
            $byTool[$name] = \array_key_exists($name, $byTool) ? null : $operation;
        }

        $tools = [];
        foreach ($registry->getToolSummaries() as $tool) {
            $name = (string) $tool['name'];
            $definition = $registry->getDefinition($name);
            $operation = $byTool[$name] ?? null;
            $cannotSay = [];
            foreach (['mutating', 'requiresConfirmation'] as $flag) {
                $said = $definition !== null && $definition->{$flag} === true;
                if ($said || ($operation !== null && $definition !== null)) {
                    $tool[$flag] = $said;
                } else {
                    $cannotSay[] = $flag;
                }
            }
            if ($operation?->effects !== null) {
                $tool['effects'] = $operation->effects->toArray();
            } else {
                $cannotSay[] = 'effects';
            }
            if ($readiness !== null) {
                $of = $operation === null ? null : $readiness->of($operation->name);
                $of === null ? $cannotSay[] = 'availability' : $tool += $of->row();
            }
            $tools[] = $cannotSay === [] ? $tool : [...$tool, 'cannotSay' => $cannotSay];
        }

        return ChatProviderDeclaration::catalogue($tools);
    }
}
