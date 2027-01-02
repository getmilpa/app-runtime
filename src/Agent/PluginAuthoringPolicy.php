<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AppRuntime\Auth\HostPermissionPolicy;
use Milpa\AppRuntime\Standing\HouseStandingJudge;
use Milpa\AppRuntime\Standing\NotAbsorbed;
use Milpa\AppRuntime\Standing\StandingDecision;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Console\Http\OperationRefusedException;
use Milpa\Console\McpProjector;
use Milpa\Console\OperationBoundary;
use Milpa\Console\OperationPermissionPolicy;
use Milpa\Console\PermissionCallPolicy;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Policy\AuthorizationResult;
use Milpa\ToolRuntime\PolicyGate;
use Milpa\ToolRuntime\ToolDefinition;

/** The house's authoring policy: current permission, concrete write set, and full export. */
final class PluginAuthoringPolicy implements CallPolicy, OperationBoundary
{
    public const BUILD = ['make', 'implement', 'edit', 'test'];

    /** The trial's own doors: each judges the export or the workspace it touches, whatever admitted the run. */
    private const SANDBOX = ['sandbox_promote', 'sandbox_undo', 'sandbox_discard'];

    /** The one mutation a finite caller runs without a word: stopping a standing grant (greenhouse decisions/0615). */
    private const SUSPEND = 'standing_suspend';

    /** The seat's session this policy answers in, when a leg set one ({@see withSeatSession()}); otherwise none. */
    private ?\Milpa\Agent\SessionStore $seatStore = null;

    private ?string $seatSession = null;

    /**
     * The catalogue's operations typed by `permission`, by tool name — shared with every copy of this policy.
     *
     * @var \ArrayObject<string, Operation>
     */
    private \ArrayObject $permissioned;

    /**
     * Every operation of the catalogue, by its identity — shared with every copy of this policy.
     *
     * @var \ArrayObject<string, Operation>
     */
    private \ArrayObject $catalogued;

    /**
     * The identities two DIFFERENT operations of the catalogue answer to, with where each of them is written — shared
     * with every copy of this policy.
     *
     * @var \ArrayObject<string, list<string>>
     */
    private \ArrayObject $twice;

    private readonly AuthoringWriteSetPolicy $writeSet;

    private readonly AuthoringTrialExecutor $trialExecutor;

    private readonly StandingExecutionGate $standingGate;

    /**
     * @param TrialRunner|null                              $runner       who runs an authoring trial; null is the default
     *                                                                    one, built for the first call that needs it
     * @param (\Closure(): ?\Milpa\Agent\SessionStore)|null $sessions
     * @param JudgedPermission|null                         $judged       the HTTP policy's verdict on the permissioned
     *                                                                    operation now running; without it a mutation
     *                                                                    typed by `permission` is judged by its scopes
     * @param (\Closure(): mixed)|null                      $permissions  the host's OperationPermissionPolicy, asked
     *                                                                    for a finite caller of an operation typed by
     *                                                                    `permission`; without it that call is refused
     * @param (\Closure(): ?BuiltCapabilities)|null         $capabilities the capabilities built in this house; without
     *                                                                    them no verb is judged as a built one
     * @param HouseStandingJudge|null                       $standing     the judge of standing grants; without one, the
     *                                                                    house's own over this root's book
     */
    public function __construct(
        private readonly string $root,
        private ?TrialRunner $runner = null,
        private readonly ?\Closure $sessions = null,
        private readonly ?JudgedPermission $judged = null,
        private readonly ?\Closure $permissions = null,
        private readonly ?\Closure $capabilities = null,
        private readonly ?HouseStandingJudge $standing = null,
    ) {
        $this->permissioned = new \ArrayObject();
        $this->catalogued = new \ArrayObject();
        $this->twice = new \ArrayObject();
        $this->writeSet = new AuthoringWriteSetPolicy($this->root);
        $this->trialExecutor = new AuthoringTrialExecutor($this->root, $this->runner(...), $this->sessions, $this->writeSet);
        $this->standingGate = new StandingExecutionGate(
            $this->root,
            $this->standing(...),
            $this->operationNamed(...),
            $this->answeredTwice(...),
        );
        \Milpa\AppRuntime\Standing\OperationPin::processStarted(); // asked here, where a process builds its boundary: the second it started in
    }

    /**
     * Every request installs this boundary and almost none runs a trial, so what a trial runs with is looked for when
     * one is asked for (greenhouse evidence/1325).
     */
    private function runner(): TrialRunner
    {
        return $this->runner ??= new TrialRunner();
    }

    /**
     * The same policy, answering inside one seat's session: a refusal the seat's frontier would offer says who
     * grants it (greenhouse decisions/0543). The judgement does not change — only the sentence of a refusal.
     *
     * A copy of THIS class, never a wrapper: the trial executor reads `instanceof PluginAuthoringPolicy` to confine
     * a call's write set, and a decorator would silently widen it.
     */
    public function withSeatSession(\Milpa\Agent\SessionStore $store, string $session): self
    {
        $copy = clone $this;
        $copy->seatStore = $store;
        $copy->seatSession = $session;

        return $copy;
    }

    /** Install the host boundary for both the CLI catalogue and HTTP/agent projections. */
    public static function install(\Milpa\Interfaces\Di\DIContainerInterface $container, string $root): void
    {
        $events = !$container->has(OperationBoundary::class) && $container->has(MilpaEventDispatcherInterface::class)
            ? $container->get(MilpaEventDispatcherInterface::class) : null;
        $policy = new self(
            $root,
            sessions: static fn () => (new \Milpa\AppRuntime\Operations\AgentOperations($container))->sessionStore(),
            judged: $events instanceof MilpaEventDispatcherInterface ? JudgedPermission::listen($events) : null,
            permissions: static fn (): mixed => $container->has(OperationPermissionPolicy::class) ? $container->get(OperationPermissionPolicy::class) : null,
            capabilities: static fn (): ?BuiltCapabilities => BuiltCapabilities::ofContainer($container),
        );
        if (!$container->has(OperationPermissionPolicy::class)) {
            $container->registerService(OperationPermissionPolicy::class, new HostPermissionPolicy($container));
        }
        if (!$container->has(CallPolicy::class)) {
            $container->registerService(CallPolicy::class, $policy);
        }
        if (!$container->has(OperationBoundary::class)) {
            $container->registerService(OperationBoundary::class, $policy);
        }
    }

    /**
     * Tells the installed boundary which of the catalogue's operations are typed by `permission`, and hands the
     * catalogue back unchanged.
     *
     * Where an operation is written is asked only when two of them answer to one identity: reading it takes a
     * reflection of the handler, and most catalogues have no two.
     *
     * A PART OF THE CATALOGUE TELLS LESS. It cannot say that an identity has only one operation, nor which operations
     * this house has: a process that was told a part keeps what it knew, and where it knew nothing the judge of
     * standing grants still says that this process was never told ({@see verdict()}).
     *
     * @param list<Operation> $operations
     * @param bool            $whole      whether these are all the operations of the house
     *
     * @return list<Operation>
     */
    public static function catalogue(\Milpa\Interfaces\Di\DIContainerInterface $container, array $operations, bool $whole = true): array
    {
        $boundary = $container->has(OperationBoundary::class) ? $container->get(OperationBoundary::class) : null;
        if ($boundary instanceof self) {
            $told = [];
            foreach ($operations as $operation) {
                $told[(new OperationId($operation->name))->canonical][] = $operation;
                if ($operation->permission !== null) {
                    $boundary->permissioned[McpProjector::toolName($operation->name)] = $operation;
                }
            }
            foreach ($told as $identity => $named) {
                $written = \count($named) > 1 ? array_values(array_unique(array_map(self::writtenAt(...), $named))) : [];
                if (\count($written) > 1) {
                    $boundary->twice[$identity] = $written;
                } elseif ($whole) {
                    unset($boundary->twice[$identity]);
                }
                if ($whole) {
                    $boundary->catalogued[$identity] = $named[array_key_last($named)];
                }
            }
        }

        return $operations;
    }

    /**
     * Why no grant is given, or honoured, over this identity — two different operations of this house answer to it —
     * or `null`: one does, or none.
     */
    public function answeredTwice(OperationId|string $operation): ?string
    {
        $id = $operation instanceof OperationId ? $operation : new OperationId($operation);
        $written = $this->twice[$id->canonical] ?? null;

        return $written === null ? null : \sprintf(
            'two operations answer to `%s` in this house (%s): a grant, a judge and a terminal would not mean the same one',
            $id->forCli(),
            implode(', and ', $written),
        );
    }

    /**
     * Whether a leg with trials on runs this operation OUTSIDE its own process, by what the operation declares: as
     * work confined in the house, or rehearsed in a copy ({@see HouseWork::declaresWork()}, {@see TrialRouter::eligible()}).
     */
    public function runsElsewhereOnALeg(Operation $operation): bool
    {
        return HouseWork::declaresWork($operation) || (new TrialRouter($this->root, $this->runner(), ''))->eligible($operation);
    }

    /**
     * The judge of this house — its policy AS THE BOUNDARY every operation runs through — or `null`: it has none.
     */
    public static function judgeOf(\Milpa\Interfaces\Di\DIContainerInterface $container): ?self
    {
        $boundary = $container->has(OperationBoundary::class) ? $container->get(OperationBoundary::class) : null;

        return $boundary instanceof self ? $boundary : null;
    }

    /**
     * Why this house does not judge standing grants BY EVERY DOOR — or `null`: it does.
     */
    public static function whyItDoesNotJudge(\Milpa\Interfaces\Di\DIContainerInterface $container): ?string
    {
        if (self::judgeOf($container) === null) {
            return 'its boundary is not the one that reads them, so a grant here would be a sentence nobody enforces';
        }
        $held = $container->has(CallPolicy::class) ? $container->get(CallPolicy::class) : null;

        return $held instanceof CallPolicy && self::behind($held) === null
            ? 'the call policy this house registered is not the house\'s own — an app\'s, or one around it that this house cannot see through — so no gate of it, a leg\'s or the terminal\'s, would lend what a grant lends'
            : null;
    }

    /**
     * Why this house opens no door to this caller — or `null`: it does.
     */
    public static function closedTo(\Milpa\Interfaces\Di\DIContainerInterface $container, string $root, ?ToolContext $caller): ?string
    {
        $unjudged = StandingLedger::forRoot($root)->exists() ? self::whyItDoesNotJudge($container) : null;
        if ($unjudged === null || ($caller !== null && (!str_starts_with((string) $caller->principal, 'key:') || $caller->hasScope(\Milpa\AppRuntime\Standing\StandingBook::AUTHORITY)))) {
            return null;
        }

        return 'This house keeps a book of standing grants and does not judge them: ' . $unjudged . '. So no seat acts here — a stopped grant would stop nobody. A person acts; or the house\'s own policy and boundary are put back.';
    }

    /**
     * The house's policy behind what a gate holds: itself, or the one the console's guard of permissions wraps —
     * however many of those guards there are — or `null`.
     */
    public static function behind(?CallPolicy $held): ?self
    {
        for ($deep = 0; $held instanceof PermissionCallPolicy && $deep < 8; ++$deep) {
            $held = (new \ReflectionProperty(PermissionCallPolicy::class, 'host'))->getValue($held);
        }

        return $held instanceof self ? $held : null;
    }

    /** Where an operation's handler is written — which tells one operation from another that took its name. */
    private static function writtenAt(Operation $operation): string
    {
        if (!\is_callable($operation->handler)) {
            return 'a handler that cannot be called';
        }
        $handler = new \ReflectionFunction(\Closure::fromCallable($operation->handler));
        $class = $handler->getClosureScopeClass()?->getName();

        return \sprintf('%s, %s:%d', $class ?? 'no class', basename((string) $handler->getFileName()), (int) $handler->getStartLine());
    }

    /**
     * Judge the requested resource and export against this call's current authority.
     *
     * @param array<string, mixed> $arguments
     */
    public function authorize(ToolContext $context, ToolDefinition $tool, array $arguments): AuthorizationResult
    {
        return $this->verdict($context, $tool, $arguments, $this->permissioned[$tool->name] ?? null);
    }

    /** The operation the catalogue holds under this identity, however a surface spells it — or null. */
    public function operationNamed(OperationId|string $operation): ?Operation
    {
        $id = $operation instanceof OperationId ? $operation : new OperationId($operation);

        return $this->catalogued[$id->canonical] ?? null;
    }

    /** The judge of standing grants over this house's book (greenhouse decisions/0615). */
    public function standing(): HouseStandingJudge
    {
        return $this->standing ?? new HouseStandingJudge($this->root);
    }

    /**
     * The verdict for one call; `$permissioned` is the operation behind the tool when it is typed by `permission`.
     *
     * @param array<string, mixed>  $arguments
     * @param StandingDecision|null $decided   set to what the judge of standing grants answered about this call, when
     *                                         some grant has to do with it
     * @param Operation|null        $inHand    the operation that is about to run, when whoever asks holds it — the
     *                                         boundary does; the gate holds only a tool's name
     * @param \Throwable|null       $accident  set to what broke while judging, when the call is denied because of it
     *                                         and not because the house decided so
     */
    private function verdict(ToolContext $context, ToolDefinition $tool, array $arguments, ?Operation $permissioned, ?StandingDecision &$decided = null, ?Operation $inHand = null, ?\Throwable &$accident = null): AuthorizationResult
    {
        try {
            $name = $tool->name;
            $handed = $context;
            $context = HouseStandingJudge::withoutLent($context);
            $lent = $handed !== $context;
            $stopped = $this->standing()->stops($context);
            if ($stopped !== null) {
                return AuthorizationResult::denied($stopped);
            }
            if ($name === 'edit' && array_key_exists('source', $arguments)
                && !$context->hasScope('agent:read') && !$context->hasScope('agent:answer')) {
                throw new OperationRefusedException('Recorded repair requires agent:read or agent:answer.');
            }
            if ($name === 'sandbox_promote' || $name === 'sandbox_undo') {
                $this->writeSet->checkExport($context, $name, $arguments);

                return AuthorizationResult::allowed();
            }
            $told = $this->operationNamed($name);
            $operation = $inHand ?? $told;
            $decided = $operation === null ? null : $this->standing()->decide($context, $operation, $arguments, $this->operationNamed(...), $this->answeredTwice(...));
            if ($decided?->named() === true && $told === null) {
                return AuthorizationResult::denied(\sprintf(
                    'A standing grant names this call of `%s`, and this process was never told which operations this house has — so it cannot say which one measures or watches that grant, and it does not judge what it cannot read. Nothing ran. Make the call where the house tells its catalogue: a terminal, a leg — or start this process again once it does.',
                    (new OperationId($operation->name))->forCli(),
                ));
            }
            if ($decided?->named() === true && !$decided->passes()) {
                $this->standing()->refused($decided);

                return AuthorizationResult::denied((string) $decided->refusal());
            }
            if ($context->hasScope('*')) {
                return AuthorizationResult::allowed();
            }
            if ($lent && $decided?->passes() !== true) {
                $scoped = (new PolicyGate())->authorizeScopes($context, $name, $tool->scopes);
                if (!$scoped->allowed) {
                    return $scoped;
                }
            }
            if ($name === self::SUSPEND && $this->recognizes($context->principal)) {
                return AuthorizationResult::allowed();
            }
            $admissions = $this->admissions();
            $built = $admissions?->seatOf($context->principal) === null ? null : $admissions->verb($name);
            if ($admissions !== null && $built !== null) {
                $missing = $admissions->missing($context->principal, $name);

                return $missing === null
                    ? AuthorizationResult::allowed()
                    : AuthorizationResult::denied($missing->sentence() . $this->whoGrantsIt($name, $arguments));
            }
            if (\in_array($name, self::BUILD, true)) {
                $this->writeSet->writePaths($context, $name, $arguments);
                if (!$this->runner()->available()) {
                    throw new OperationRefusedException('Plugin authoring requires an available write-confined trial; the host cannot execute this call directly.');
                }
            } elseif ($name === 'sandbox_discard') {
                $this->writeSet->checkDiscard($context, $arguments);
            } elseif ($permissioned !== null) {
                return $this->judgePermission($permissioned, $context, $arguments, $accident);
            } elseif ($tool->mutating && $tool->scopes === []) {
                throw new OperationRefusedException("Mutation '{$name}' declares no authority for a finite principal.");
            }

            return AuthorizationResult::allowed();
        } catch (MissingPermission $missing) {
            return AuthorizationResult::denied($missing->getMessage() . $this->whoGrantsIt($tool->name, $arguments, $missing->permission));
        } catch (OperationRefusedException $refused) {
            return AuthorizationResult::denied($refused->getMessage());
        } catch (\Throwable $error) {
            $accident = $error;

            return AuthorizationResult::denied($error->getMessage());
        }
    }

    /**
     * The caller as the tool runtime's gate is to see it for ONE call to this tool (greenhouse decisions/0590).
     *
     * @param array<string, mixed>|null $arguments the arguments of the call, or null when only the tool is asked
     *                                             about (is it offered to this caller)
     */
    public function contextFor(ToolContext $context, string $tool, ?array $arguments = null): ToolContext
    {
        return $this->standingGate->contextFor($context, $tool, $arguments, $this->admissions());
    }

    /**
     * What the house adds to the gate's refusal of a call for a word the caller lacks — or null.
     *
     * @param ToolContext          $seen      the caller as {@see contextFor()} returned it for this call
     * @param list<string>         $scopes    the words the tool declares
     * @param array<string, mixed> $arguments the arguments of the call
     * @param string|null          $said      what the gate answered, when the door has it
     * @param bool                 $written   whether this is the call itself or only a question about it
     */
    public function refusalAtTheGate(ToolContext $seen, string $tool, array $scopes, array $arguments, ?string $said = null, bool $written = true): ?string
    {
        return $this->standingGate->refusalAtTheGate($seen, $tool, $scopes, $arguments, $said, $written);
    }

    /** Whether the house's ledger of identities holds this principal live: a key or a passkey it recognized. */
    private function recognizes(?string $principal): bool
    {
        $key = $principal === null ? null : \Milpa\AppRuntime\Identity\EnrollmentLine::keyOf($principal);
        try {
            return $key !== null && (new \Milpa\AppRuntime\Identity\FileEnrollmentStore($this->root . '/storage/identity/enrollments.json'))->scopesFor($key) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The judge of built verbs over this house's ledger, or null when nobody told this policy what was built. */
    public function admissions(): ?CapabilityAdmissions
    {
        $built = $this->built();

        return $built === null ? null : CapabilityAdmissions::forRoot($this->root, $built);
    }

    /** What this house built, as this policy was told — or null: nobody told it, or the house built nothing. */
    private function built(): ?BuiltCapabilities
    {
        try {
            $built = $this->capabilities === null ? null : ($this->capabilities)();
        } catch (\Throwable) {
            return null;
        }

        return $built instanceof BuiltCapabilities && !$built->isEmpty() ? $built : null;
    }

    /**
     * A finite caller of an operation typed by `permission`: the host's judge decides, and without one nothing runs.
     *
     * @param array<string, mixed> $arguments
     * @param \Throwable|null      $accident  set to what the host's judge threw, when it could not decide
     */
    private function judgePermission(Operation $operation, ToolContext $context, array $arguments, ?\Throwable &$accident): AuthorizationResult
    {
        $judge = $this->permissions === null ? null : ($this->permissions)();
        if (!$judge instanceof OperationPermissionPolicy) {
            return AuthorizationResult::denied(\sprintf(
                "Operation '%s' requires the permission '%s' and this host wired no %s to judge it. Nothing ran.",
                $operation->name,
                $operation->permission,
                OperationPermissionPolicy::class,
            ));
        }

        $asked = new class ($judge) implements OperationPermissionPolicy {
            public ?\Throwable $broke = null;

            public function __construct(private readonly OperationPermissionPolicy $judge)
            {
            }

            public function enforce(Operation $op, ToolContext $caller, array $arguments): AuthorizationResult
            {
                try {
                    return $this->judge->enforce($op, $caller, $arguments);
                } catch (\Throwable $error) {
                    throw $this->broke = $error;
                }
            }
        };
        $verdict = PermissionCallPolicy::judge($asked, $operation, $context, $arguments);
        $accident = $asked->broke;

        return $verdict;
    }

    /**
     * For a refusal the seat's frontier would offer, the sentence that says who grants it — otherwise nothing.
     *
     * @param array<string, mixed> $arguments
     * @param string|null          $lacked    the permission this refusal names, when it names one
     */
    private function whoGrantsIt(string $tool, array $arguments, ?string $lacked = null): string
    {
        if ($this->seatStore === null || $this->seatSession === null) {
            return '';
        }
        try {
            $frontier = SeatFrontier::forRoot($this->root, $this->seatStore, $this->built());
            if ($lacked !== null && $frontier->openedByAPerson($this->seatSession)) {
                return self::toAPersonsSession($lacked);
            }
            $offered = $frontier->wouldOffer($this->seatSession, $tool, $arguments);
        } catch (\Throwable) {
            return '';
        }
        if (($offered['kind'] ?? null) === 'capability') {
            return ' Whoever enrolled this seat admits it, seeing its contract — Agent → Decisions in the panel, or'
                . ' `identity:grant` with the digest the house shows. This is a person\'s decision, not a gap in the'
                . ' house: do not declare HOUSE_DEBT for it. The leg ends here and waits for that admission; after'
                . ' it, `continue` and make this same call again.';
        }

        return $offered === null ? '' : \sprintf(
            ' Whoever enrolled this seat can grant «%s» in the panel (Agent → Decisions). This is a person\'s decision,'
            . ' not a gap in the house: do not declare HOUSE_DEBT for it. The leg ends here and waits for that grant;'
            . ' after it, `continue` runs this same call again.',
            $offered['permission'],
        );
    }

    /**
     * What a session a PERSON opened is told after a refusal for a permission of a plugin (greenhouse decisions/0609, I1).
     */
    public static function toAPersonsSession(string $permission): string
    {
        return \sprintf(
            " A person opened this session, with a passkey, and in this house a seat builds, not a person's session: no one"
            . ' can grant «%1$s» to it. This is how the house is decided, not a gap in the house: do not declare'
            . " HOUSE_DEBT for it, and do not make this call again. What works today is the person's own act — to seat a resident"
            . ' and grant it «%1$s» in the panel (Agent → Decisions) when it asks. Tell the person that.',
            $permission,
        );
    }

    /**
     * The permission a recorded call still lacks under this authority, or null (greenhouse decisions/0493).
     *
     * @param array<string, mixed> $arguments the arguments the call was recorded with
     */
    public function missingPermission(ToolContext $context, string $tool, array $arguments): ?string
    {
        return $this->missing($context, $tool, $arguments)?->permission;
    }

    /**
     * The refusal a recorded call still earns under this authority, with the plugin it targets — or null.
     *
     * @param array<string, mixed> $arguments the arguments the call was recorded with
     */
    public function missing(ToolContext $context, string $tool, array $arguments): ?MissingPermission
    {
        if ($context->hasScope('*')) {
            return null;
        }
        try {
            if (\in_array($tool, self::BUILD, true)) {
                $this->writeSet->writePaths($context, $tool, $arguments);
            } elseif ($tool === 'sandbox_promote' || $tool === 'sandbox_undo') {
                $this->writeSet->checkExport($context, $tool, $arguments);
            } elseif ($tool === 'sandbox_discard') {
                $this->writeSet->checkDiscard($context, $arguments);
            }
        } catch (MissingPermission $missing) {
            return $missing;
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Resolve the exact write set; null preserves the explicitly unrestricted local mode.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<string>|null
     */
    public function writePaths(ToolContext $context, string $name, array $arguments): ?array
    {
        return $this->writeSet->writePaths($context, $name, $arguments);
    }

    /**
     * Resolve attributable plugin paths for an unrestricted complete inline `implement` call, or null.
     *
     * @param array<string, mixed> $executionInput
     *
     * @return list<string>|null
     */
    public function inlineDiagnosticPaths(ToolContext $context, string $executionName, array $executionInput, TrialWorkspace $workspace): ?array
    {
        return $this->writeSet->inlineDiagnosticPaths($context, $executionName, $executionInput, $workspace);
    }

    /**
     * Resolve the target plugin and confined `tests/Plugins/<Plugin>` path for a scoped `test` call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{0: string, 1: string}
     */
    public function resolveScopedTestTarget(array $arguments, ?ToolContext $context = null): array
    {
        return $this->writeSet->resolveScopedTestTarget($arguments, $context);
    }

    /**
     * The operation boundary covers direct CLI/HTTP/MCP execution as well as the agent's registry.
     *
     * @param array<string, mixed> $input
     * @param \Closure(): mixed    $next
     */
    public function execute(Operation $operation, array $input, ?ToolContext $authority, \Closure $next): mixed
    {
        return $this->standingGate->executeWitnessed(
            $operation,
            $input,
            $authority,
            fn (): mixed => $this->governed($operation, $input, $authority, $next),
        );
    }

    /**
     * One run through the boundary, judged — and, for an act a standing grant covers, written down before it
     * runs and looked at again after.
     *
     * @param array<string, mixed> $input
     * @param \Closure(): mixed    $next
     */
    private function governed(Operation $operation, array $input, ?ToolContext $authority, \Closure $next): mixed
    {
        $handed = $authority ?? ToolContext::cli();
        $context = HouseStandingJudge::withoutLent($handed);
        $name = McpProjector::toolName($operation->name);
        $stopped = $this->standing()->stops($context);
        if ($stopped !== null) {
            throw new OperationRefusedException($stopped, 409, 'standing_stopped');
        }
        if ($this->judged?->take($operation) === true && !\in_array($name, [...self::BUILD, ...self::SANDBOX], true)) {
            $named = $this->standing()->decide($context, $operation, $input, $this->operationNamed(...), $this->answeredTwice(...));
            if ($named?->named() === true) {
                throw new OperationRefusedException(\sprintf(
                    'A standing grant names this call of `%s`, and this door — a run the house\'s judge of permissions admitted over HTTP — does not ask the judge of standing grants. Nothing ran. A grant lends words, and this operation asks for a permission: a person gives the grant again over what the operation is now, or makes the call.',
                    (new OperationId($operation->name))->forCli(),
                ), 409, 'standing_conflict');
            }

            return $next();
        }
        $tool = new ToolDefinition(
            $name,
            $operation->description,
            $operation->inputSchema ?? [],
            $operation->handler,
            scopes: $operation->scopes,
            mutating: $operation->mutating,
        );
        $decided = $accident = null;
        $verdict = $this->verdict($handed, $tool, $input, $operation->permission !== null ? $operation : null, $decided, $operation, $accident);
        if (!$verdict->allowed) {
            // A refusal's sentence reaches whoever called, over HTTP too. What an accident says of itself was written
            // for nobody: it denies the call as well, and stays a failure.
            throw $accident === null
                ? new OperationRefusedException((string) $verdict->reason)
                : new \RuntimeException((string) $verdict->reason, 0, $accident);
        }
        if ($decided?->passes() !== true) {
            return $this->trialExecutor->run($operation, $input, $context, $name, $next);
        }

        return $this->standingGate->underAGrant(
            $context,
            $operation,
            $input,
            fn (): mixed => $this->trialExecutor->run($operation, $input, $context, $name, $next),
        );
    }

    /**
     * The judge's boundary for a run that does NOT pass through {@see execute()} in this process.
     *
     * @template T
     *
     * @param array<string, mixed> $input
     * @param \Closure(): T        $run      the run, wherever it happens
     * @param \Closure(T): mixed   $answered what the act itself answered, read out of what the run gave back
     *
     * @return T
     *
     * @throws NotAbsorbed the judge's refusal: nothing ran
     */
    public function crossing(?ToolContext $authority, Operation $operation, array $input, \Closure $run, \Closure $answered): mixed
    {
        return $this->standingGate->crossing($authority, $operation, $input, $run, $answered);
    }

    /**
     * Reject the entire export when any source or destination is outside the current write set.
     *
     * @param list<string> $paths
     */
    public function authorizePaths(ToolContext $context, array $paths, string $source): void
    {
        $this->writeSet->authorizePaths($context, $paths, $source);
    }

    /**
     * Whether the house already has this plugin: its source directory, the one its write scope would open.
     */
    public function pluginExists(string $plugin): bool
    {
        return $this->writeSet->pluginExists($plugin);
    }
}
