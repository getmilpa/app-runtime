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

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\CapabilityAdmissions;
use Milpa\AppRuntime\Agent\CapabilityExercise;
use Milpa\AppRuntime\Agent\OwnVerbRehearsal;
use Milpa\AppRuntime\Agent\FatalTermination;
use Milpa\AppRuntime\Agent\GrantedCall;
use Milpa\AppRuntime\Agent\HouseGoesOn;
use Milpa\AppRuntime\Agent\HouseExecutedWork;
use Milpa\AppRuntime\Agent\OfferedTools;
use Milpa\AppRuntime\Agent\LegMemory;
use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Agent\CandidateState;
use Milpa\AppRuntime\Agent\AcceptanceEvidence;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\Surfaces;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialInputObserver;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\ProgressReceipt;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\PlanBoard;
use Milpa\AiGateway\ProgressProbe;
use Milpa\AiGateway\RunInterrupted;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\{DiagnosticContract, SessionDiagnosticJudge};
use Milpa\AiGateway\RunTermination;
use Milpa\AiGateway\OutputTruncatedException;
use Milpa\Agent\Principal;
use Milpa\AppRuntime\Support\EffectiveStorage;
use Milpa\AppRuntime\Support\ContratoInstalado;
use Milpa\AppRuntime\Support\Foundation;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\Router;
use Milpa\AppRuntime\Agent\ArchitectureSummaryProjector;
use Milpa\AppRuntime\Agent\ClosedSessionDoor;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\SessionLine;
use Milpa\AppRuntime\Agent\DeliveryScope;
use Milpa\AppRuntime\Agent\DeliveryExpectation;
use Milpa\AppRuntime\Agent\DeliveryContext;
use Milpa\AppRuntime\Agent\RunContext;
use Milpa\AppRuntime\Agent\RunLease;
use Milpa\AppRuntime\Agent\LastingCalls;
use Milpa\AppRuntime\Agent\LegClosure;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\AppRuntime\Agent\DebtSignal;
use Milpa\AppRuntime\Agent\LaunchGrants;
use Milpa\AppRuntime\Agent\SessionGrants;
use Milpa\AppRuntime\Agent\SessionIdentity;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityConfig;
use Milpa\AppRuntime\Policy\PolicyConfig;
use Milpa\ToolRuntime\Identity\GnupgSignatureVerifier;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\AppRuntime\Config\ContextWindow;
use Milpa\AppRuntime\Config\ProviderCredentials;
use Milpa\Attributes\PluginMetadata;
use Milpa\Plugin\Runtime\MetadataGraphResolver;
use Milpa\Resolver\Report\ResolutionReport;
use Milpa\AiGateway\LlmService;
use Milpa\AppRuntime\Agent\AgentTable;
use Milpa\AppRuntime\Agent\AnsweredCall;
use Milpa\AppRuntime\Agent\AppliedTrials;
use Milpa\AppRuntime\Agent\ConfinedWork;
use Milpa\AppRuntime\Agent\EffectClasses;
use Milpa\AppRuntime\Agent\ExecutionRecorder;
use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\IntakeObserver;
use Milpa\AiGateway\OptionTable;
use Milpa\AiGateway\SecondOpinionGate;
use Milpa\AppRuntime\Agent\RecordOnlyOptionTable;
use Milpa\AppRuntime\Agent\SessionOptionTable;
use Milpa\AppRuntime\Agent\SessionPlanBoard;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SeatFrontier;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\StepWatcher;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Agent\TransitionGate;
use Milpa\AppRuntime\Agent\TreeBudget;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Compactor;
use Milpa\Agent\Session;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\Agent\WorkSnapshot;
use Milpa\AppRuntime\Entity\EntityContract;
use Milpa\AppRuntime\Entity\EntityName;
use Milpa\AppRuntime\Entity\EntityNameIsAmbiguous;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\StderrLogger;
use Milpa\Command\CommandProvider;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\DeclaredCondition;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\InvocationContext;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Config;
use Milpa\AppRuntime\Agent\SessionBookkeeping;
use Milpa\AppRuntime\Agent\PrerequisiteGate;
use Milpa\AppRuntime\Agent\ContractProducer;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Support\CapabilityIndex;
use Milpa\AppRuntime\Support\Routes;
use Milpa\AppRuntime\Support\Events;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Interfaces\Tooling\ToolProviderInterface;
use Milpa\EventStore\EventStoreInterface;
use Milpa\AppRuntime\Agent\BroadcastingEventStore;
use Milpa\AppRuntime\Agent\MercureBroadcaster;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\EventStore\FileEventStore;
use Milpa\Runtime\Kernel;
use Milpa\AppRuntime\Agent\Skill\Skill;
use Milpa\AppRuntime\Agent\Skill\SkillRegistry;
use Milpa\AppRuntime\Agent\Role\AgentRole;
use Milpa\AppRuntime\Agent\Role\RoleRegistry;
use Milpa\ToolRuntime\ToolRegistry;
use Psr\Log\NullLogger;

/**
 * El agente de esta app: le pides algo en tu idioma y lo hace con las MISMAS operaciones que ya
 * tienes.
 *
 * `milpa/ai-gateway` traía el bucle —alterna modelo ↔ herramientas— desde antes, y venía instalado
 * con el framework sin que nadie lo llamara: estaba en el árbol y no existía para quien creaba una
 * app. Esto es la línea que faltaba.
 *
 * ── LAS HERRAMIENTAS SON LOS ÁTOMOS, NO OTRA COSA ───────────────────────────────────────────────
 *
 * El agente ve exactamente lo que ve un cliente MCP, porque se arma igual: las operaciones de esta
 * app proyectadas con {@see McpProjector}. No hay un segundo catálogo de «herramientas del agente»
 * que se pueda desincronizar del primero — sería el mismo defecto que tener dos gestores de plugins.
 *
 * ── SIN LLAVE NO FINGE ──────────────────────────────────────────────────────────────────────────
 *
 * Sin API key configurada contesta qué falta y cómo ponerla. No hay modo demo ni respuesta simulada:
 * un agente que contesta algo plausible sin haber llamado a nadie es peor que uno que no arranca.
 */
class AgentOperations implements CommandProvider
{
    /** El techo de pasos cuando nadie lo dice. Vivía como un `12` suelto en dos lugares. */
    private const PASOS_POR_DEFECTO = 12;

    /** The event a leg records with the context window it obeys (greenhouse decisions/0513 §5). */
    public const string WINDOW_COMPOSED = 'session.window_composed';

    /**
     * How many requests `coa serve` answers at once when nobody says (greenhouse decisions/0504).
     *
     * The measured arm, not a derivation: with 8 the panel answered in 27 ms through a 47 s resident turn,
     * where the bare server held it the whole turn (evidence/1035, Q2). What runs out is not CPU but held
     * requests — a turn or an open stream keeps its worker — so a count read from the cores would give a
     * two-core VM two workers and block again at the second long request.
     */
    public const SERVE_WORKERS = 8;

    /** The built-in server's own knob — the variable `php -S` reads to fork its workers. */
    public const SERVE_WORKERS_ENV = 'PHP_CLI_SERVER_WORKERS';

    /**
     * The event store THIS invocation's session store was composed over, or `null` when the store
     * arrived already built and its log is not reachable ({@see self::sessions()} names the one
     * branch). It exists so the closure verdict can append its own event to the SAME stream the
     * session writes — a second store would be a second truth about what happened.
     */
    private ?EventStoreInterface $sessionEvents = null;

    /** Trusted host entry state; never populated from model or command arguments. */
    private ?\Milpa\AppRuntime\Agent\CallerReportTask $callerReportTask = null;

    /**
     * The session log last composed over an app's own `var/agent-sessions.jsonl`, shared by every
     * {@see self::sessions()} of this process — the leg's seven and the console's receipt — so one leg
     * reads its session once (greenhouse evidence/1045). One entry: another path replaces it, so a
     * long-lived process keeps at most one log and the one stream that log last replayed; the log asks
     * its file on every call whether it is still the one it read.
     *
     * @var array{0: string, 1: FileEventStore}|null
     */
    private static ?array $sessionLog = null;

    private ?RunTermination $runTermination = null;

    /** @var array<string, \Milpa\AppRuntime\Agent\SessionHouseDebt>|null shared only while one run composes its catalogue and gates */
    private ?array $debtProducers = null;

    /** The lease this invocation holds on the session it runs, while it runs (greenhouse decisions/0513 §3). */
    private ?RunLease $runLease = null;

    /**
     * {@see self::lastingCalls()}, once read — `false` until then.
     *
     * @var (\Closure(string, array<string, mixed>): ?bool)|false|null
     */
    private \Closure|false|null $lastingCalls = false;

    /** The house's reading of what a person admitted ({@see self::admittedWork()}), once read — `false` until then. */
    private \Closure|false|null $admittedWork = false;

    /**
     * What {@see LegMemory::declare()} answered when this run started.
     *
     * @var array{declared: string, before: string, effective: string}|null
     */
    private ?array $memoriaDeLaPierna = null;

    /** The main session's gate for the run in progress — the one that can ask what an answer put in prose (0473). */
    private ?SessionToolGate $compuertaDeLaVuelta = null;

    /** The tool names this leg's session is offered, resolved once per `ask()` (greenhouse decisions/0550). */
    private ?OfferedTools $ofrecidas = null;

    /** The current base-loop observation, or explicit absence of proven provenance.
     * @return array{reason: string, receipt: array<string, mixed>|null, answerVerdict?: array<string,mixed>}
     */
    private function terminationObservation(): array
    {
        return $this->runTermination?->toArray() ?? ['reason' => 'unknown', 'receipt' => null];
    }

    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /**
     * Run one caller-owned finite report task through the native lifecycle and factory.
     * This PHP-only opt-in trusts application code, not prompt text or attributed identity.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function runReportTask(array $input, \Milpa\AppRuntime\Agent\CallerReportTask $task, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        if ($this->callerReportTask !== null) {
            return ['ok' => false, 'error' => 'report_task_reentrant'];
        }
        if (($input['session'] ?? $task->session) !== $task->session) {
            return ['ok' => false, 'error' => 'report_task_foreign_session'];
        }
        // Only this opt-in needs native call provenance; ordinary agent compatibility stays unchanged.
        foreach (['milpa/agent' => '0.53.4.0', 'milpa/ai-gateway' => '0.42.0.0', 'milpa/event-store' => '0.4.0.0'] as $package => $minimum) {
            $version = \Composer\InstalledVersions::isInstalled($package) ? \Composer\InstalledVersions::getVersion($package) : null;
            if (!is_string($version) || preg_match('/^\d+\.\d+\.\d+\.\d+$/D', $version) !== 1
                || version_compare($version, $minimum, '<') || version_compare($version, '1.0.0.0', '>=')) {
                return ['ok' => false, 'error' => 'report_task_dependency', 'package' => $package, 'minimum' => $minimum];
            }
        }
        $input['session'] = $task->session;
        $this->callerReportTask = $task;
        try {
            return $this->runUnlessItEchoes($input, $context, $authority);
        } finally {
            $this->callerReportTask = null;
        }
    }

    /**
     * @return list<Operation>
     */
    /**
     * Las operaciones del agente que este grupo aporta al registro.
     *
     * Se devuelven en vez de registrarse solas: quien arma el registro decide qué grupos entran y
     * con qué autoridad, y un grupo que se auto-registrara le quitaría esa decisión.
     */
    public function operations(): array
    {
        // LO QUE NO SE PUEDE HACER NO SE OFRECE.
        //
        // This framework ships tiny and grows by opt-in, so `milpa/agent` may well be absent.
        // Advertising an operation whose only answer is «this app does not have…» is worse than
        // leaving it out: whoever reads `coa list` —person or agent— counts it as available, calls
        // it, and learns that the listing lies. `coa capabilities` is where what is MISSING shows,
        // together with the `composer require` that turns it on.
        // SÓLO `agent-runs`, y la diferencia importa: correr y RECORDAR son dos capacidades.
        //
        // The first version demanded both, and with that an app holding a model but lacking
        // `milpa/agent` had `coa agent` at all — where `run()` already handles the null store and
        // answers just the same, only without surviving the process. Building the Q-P20-A laboratory
        // exposed it: the arm meant to ask the agent to install sessions could never start the agent.
        //
        // Es el mismo error que este contrato existe para no cometer: dos capacidades fundidas en una
        // guarda contestan por la que falta, no por la que hace falta.
        // INSPECTING THE CATALOGUE IS NOT RUNNING THE AGENT — and the guard below is precisely the
        // shape this docblock warns about, so it must not swallow this one too. An app with no model
        // still HAS a catalogue, and what an agent would receive is exactly what an app without a
        // model most needs to be able to show: nobody can audit a schema by reading a diff, which is
        // how evidence/0091 had to accept B1, B2 and B3.
        //
        // It reads, it reaches nobody, and it changes nothing — so it costs an app that cannot run
        // the agent nothing to be able to answer what the agent would have been handed.
        $inspection = [
            new Operation(
                name: 'agent:catalogue',
                description: 'The catalogue an agent would receive from this app, with each tool\'s inputSchema and declared effects',
                handler: fn (array $input): array => $this->catalogueFor($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'reads' => [
                            'type' => 'boolean',
                            'description' => 'Show the read-only catalogue — what the agent gets when the request was classified as reads',
                        ],
                        // SIN ESTO EL COMANDO MENTÍA POR SEIS (greenhouse evidence/0187). Enseñaba
                        // 22 herramientas mientras un agente en sesión recibe 28, y las que faltaban
                        // eran las de sesión: planear, anotar pendientes y delegar. `--session` ya se
                        // pasaba y se IGNORABA EN SILENCIO, así que quien la usaba creía que servía.
                        'session' => [
                            'type' => 'string',
                            'description' => 'Show the catalogue an agent IN THIS SESSION receives — six session tools only exist inside one',
                        ],
                    ],
                    // AN EMPTY `required` IS INFORMATION, ITS ABSENCE IS NOT (evidence/0094). Leaving
                    // the key out does not say «everything is optional», it says «not known», and an
                    // agent reading the schema cannot tell those apart. The handler demands nothing
                    // — `reads` defaults to false — so this declares exactly that, and declaring it
                    // is what the reader could not derive.
                    'required' => [],
                ],
                // THE OPERATION THAT PUBLISHES EVERYONE ELSE'S CEILING NEVER DECLARED ITS OWN.
                //
                // greenhouse evidence/0144 counted it: of the operations a newborn app offers, this
                // was the only one leaving its profile unset — and GOV-05 makes what nobody
                // classified carry the maximum of every dimension. Once rule S2 derives consent from
                // the ceiling, that silence turns into an app interrupting a human to LIST A
                // CATALOGUE.
                //
                // It reads. It writes nothing, it leaves the machine to reach no one, and it changes
                // nothing that could need undoing.
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'agent:model',
                description: 'Which model this app can actually talk to: what it declared, WHERE that came from, whether the provider answers, and whether it serves the declared model',
                handler: fn (array $input): array => $this->modelReport((bool) ($input['ask'] ?? true)),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ask' => [
                            'type' => 'boolean',
                            'description' => 'Go out on the wire (default). Pass false to read only what was declared, with no request at all',
                        ],
                    ],
                    'required' => [],
                ],
                // 🚨 IT READS, AND IT IS NOT `readOnly()`. Reading `readOnly()` here would have been
                // the honest-looking lie: this operation makes an HTTP request to whatever host the
                // app declared, so `externality` is `third_party` and not `none`. Every other axis
                // is a read — nothing mutates, nothing needs undoing — but a house that classified
                // provider egress as «no externality» would let an agent probe an arbitrary host
                // under a ceiling that says it touches nobody.
                //
                // `--ask=false` is the branch that IS read-only, and it exists because a caller who
                // only wants «what did this house declare» should not have to pay for a round trip
                // (greenhouse decisions/0266).
                effects: new EffectProfile(
                    mutation: Mutation::None,
                    externality: Externality::ThirdParty,
                    reversibility: Reversibility::NotApplicable,
                    authority: Authority::Read,
                    subject: Subject::None,
                ),
                // WHO MAY ASK IT, declared (greenhouse decisions/0497). Without a scope the HTTP policy is never
                // consulted (decisions/0082), and the panel's own door to this probe would send a request to the
                // provider for anyone who reached it. Whoever reads the agent may read which model it talks to;
                // the terminal, where the caller IS the operator, enforces no scopes and is unchanged.
                scopes: ['agent:read'],
            ),
            new Operation(
                name: 'operation:contract',
                description: 'One operation\'s declared contract, uniform: inputs, effects, preconditions, postconditions, artifacts and what proves a run — read from the declaration, never invented',
                handler: fn (array $input): array => $this->contractFor($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'description' => 'The operation, in any surface spelling — config:set, config_set and config.set name the same act and resolve to it',
                        ],
                    ],
                    'required' => ['name'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'name' => ['type' => 'string', 'description' => 'The operation\'s declared spelling, not necessarily the one asked with'],
                        'description' => ['type' => 'string'],
                        'inputs' => ['type' => ['object', 'null'], 'description' => 'The declared inputSchema; null when the operation declares no typed inputs'],
                        'effects' => ['type' => 'object', 'description' => 'The effect ceiling as declared — unclassified is every axis at its maximum, and fully_classified inside says which of the two it is'],
                        'authority' => ['type' => 'string', 'description' => 'The authority axis of that same ceiling, alone, because gates ask for it by name'],
                        'mutating' => ['type' => 'boolean'],
                        'requiresConfirmation' => ['type' => 'boolean'],
                        'namedTarget' => ['type' => ['string', 'null']],
                        'surfaces' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The scopes it declares; any one admits a caller judged by the word. For a seat calling a verb a capability of this house declares, the word is not asked: a person\'s admission is (greenhouse decisions/0590)'],
                        'permission' => ['type' => ['string', 'null'], 'description' => 'The permission it is typed by instead of scopes, or null'],
                        'declared_by' => ['type' => ['string', 'null'], 'description' => 'The capability built in this house that declares it — a plugin under src/Plugins — or null for an operation of the house or of a package'],
                        'state' => ['type' => ['object', 'null'], 'description' => 'For a verb of a built capability that is work in the domain: `paths`, relative to the house, that a call of it may write, and `source` — `declared` by the plugin or the store of its `entities`; `refused` says why that is not a place for state. Null otherwise'],
                        'preconditions' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Each {name, description}, enforced by the handler — empty when the operation declares none'],
                        'postconditions' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Each {name, description}, proven by the producing package\'s verifier'],
                        'artifacts' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'observableEvidence' => ['type' => ['string', 'null']],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads one declaration out of the assembled catalogue: it changes nothing, reaches
                // nobody, and spends no authority.
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
            ),
            // THE FIRST HOUR (greenhouse decisions/0216): a newborn app answers «and now what?» with its own
            // voice — what it is, what it can switch on and for what, what it exposes, and the next real steps.
            // Not a tutorial: the state of the house said by the house, from the same authorities the agent reads.
            new Operation(
                name: 'house:start',
                description: 'Where this app stands and what to do next: what it is, the capabilities it can switch on and for what, the routes it exposes, and the next real steps — the house saying its own state',
                handler: fn (array $input): array => $this->houseStart(),
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'app' => ['type' => 'object', 'description' => 'name, root and the foundation verdict'],
                        'capabilities' => ['type' => 'object', 'description' => 'installed ids, and every available one with the command that switches it on'],
                        'routes' => ['type' => 'object', 'description' => 'count and paths, as routes:list folds them'],
                        'next' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'the next real steps, in order: each {step, command, why} — every command is one this app offers today'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                effects: EffectProfile::readOnly(),
                // NOT over http: the answer carries the app's filesystem root, and a route the ops surface
                // publishes under `expose: ['*']` answers without a principal — the same reason house:context
                // stays off that surface (decisions/0194: http is a per-op opt-in with its own measurement).
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'every command under `next` is offered by `php bin/coa list` of this very app, and following the first one literally changes what `house:start` answers next',
            ),
            new Operation(
                name: 'routes:list',
                description: 'The route table this app exposes, route by route: method, path, name, handler, middleware and the plugin that declared it — the same fold the admin panel shows',
                handler: fn (array $input): array => $this->routesList(),
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'count' => ['type' => 'integer'],
                        'routes' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Each {method, path, name, handler, middleware, plugin}, sorted by path then method'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'the rows equal, one by one, what the admin panel\'s Routes section shows — both fold the same plugins\' declarations',
            ),
            // THE EVENT TABLE (greenhouse decisions/0228): the dispatcher is the one place every dispatch
            // passes through, so it is the one authority on what events exist — emitters declare to it, it
            // remembers what it fired, and this reads both. A dispatcher that keeps no such record is named
            // as the gap, never answered with an empty list. And because an emitter only declares when it is
            // CONSTRUCTED, the fold first declares, on behalf of the emitters this process will never build,
            // what each installed package names in its manifest: the answer is the APP's, not the process's.
            new Operation(
                name: 'events:catalogue',
                description: 'The events this app was told exist — declared by its emitters and by every installed package\'s manifest — against the names its dispatcher really fired in this process: each event with who dispatches it, when, and its subject, plus every name dispatched without a declaration, as debt with a name',
                handler: fn (array $input): array => $this->eventsCatalogue(),
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'dispatcher' => ['type' => 'string', 'description' => 'The class of the dispatcher this app\'s container holds'],
                        'counts' => ['type' => 'object', 'description' => '{declared, dispatched, undeclared}: names declared to the dispatcher, names it dispatched in this process, names it dispatched that nobody declared'],
                        'events' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'One row per name, sorted by name: {name, dispatchedBy, when, subject: {key, type, mutable, interceptable}, declared, dispatched} — a name nobody declared carries null for what only a declaration can say'],
                        'warnings' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Every manifest entry that could not be resolved: {package, class, why} — a class that is not autoloadable here or is not a DeclaresEvents holder. Its events are MISSING from this catalogue, which is why it is said out loud instead of dropped'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing could be read: the dispatcher\'s class and the interface it lacks, with the package that implements it'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads the dispatcher the kernel registered: it changes nothing, reaches nobody, spends no authority.
                effects: EffectProfile::readOnly(),
                // NOT over http, like `routes:list`: the answer names the app\'s classes to a route that answers
                // without a principal under `expose: ['*']`.
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'a name dispatched in this process before the call shows dispatched:true, one declared and never fired shows dispatched:false, and one fired without a declaration shows declared:false; an installed package\'s events are listed though nothing constructed its emitter, and a manifest naming a class this app cannot resolve comes back as a warning with its package — and a dispatcher that keeps no record answers ok:false naming what it lacks, never an empty list',
            ),
            // `coa serve` — the difference between «it boots» and «I saw it» (greenhouse decisions/0216, point 3).
            // A TERMINAL operation only: it holds the process until the server stops, which no other surface
            // can afford. It prints the URL and hands the terminal to PHP's built-in server, with the skeleton's
            // router when the app ships one (so routes served by controllers, not files, reach the kernel), and
            // with PHP_CLI_SERVER_WORKERS so one long request does not hold every other (greenhouse decisions/0504).
            new Operation(
                name: 'serve',
                description: 'Start the development server on this app and print the URL — PHP\'s built-in server over public/ with several workers, so a long agent turn does not block the panel, and with the app\'s router when it ships one',
                handler: fn (array $input): array => $this->serve($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'host' => ['type' => 'string', 'description' => 'The address to bind (default 127.0.0.1)'],
                        'port' => ['type' => 'integer', 'description' => 'The port to bind (default 8000)'],
                        'workers' => ['type' => 'integer', 'description' => 'How many requests the server answers at once (default ' . self::SERVE_WORKERS . ', or PHP_CLI_SERVER_WORKERS when set); 1 is the bare built-in server, one request at a time'],
                        'dry_run' => ['type' => 'boolean', 'description' => 'Print the exact command instead of running it'],
                    ],
                    'required' => [],
                ],
                // It STARTS something: `coa list` sorts by this flag, and a server under «They read» is a lie.
                mutating: true,
                effects: new EffectProfile(
                    Mutation::Ephemeral,
                    Externality::None,
                    // A server that runs until you stop it: nothing persists, and stopping it is the recovery.
                    Reversibility::ManualRecovery,
                    Authority::WriteAsUser,
                    subject: Subject::Executable,
                ),
                surfaces: ['cli'],
                observableEvidence: 'the URL it prints answers 200 in a browser while it runs',
            ),
            new Operation(
                name: 'house:context',
                description: 'The house explained structurally in one call: app identity, plugins as booted, storage, routes, events, capabilities, operations, session tools and the layout conventions — each section read from its one authority',
                handler: fn (array $input): array => $this->houseContext(),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [],
                    // An empty `required` is information, its absence is not (evidence/0094): this
                    // aggregate demands nothing to be asked.
                    'required' => [],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'app' => ['type' => 'object', 'description' => 'name (config `app.name`), root (the kernel\'s), and foundation — Foundation\'s own answer'],
                        'plugins' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Each {class, name, provides?} in the exact order the kernel holds them'],
                        'storage' => ['type' => 'object', 'description' => 'The effective storage: driver and where entities are kept, source (config, or the default generated code falls back to when config/app.php declares none) and configuration_required — never credentials'],
                        'routes' => ['type' => 'object', 'description' => 'count and paths of the route table the kernel\'s router holds'],
                        'surfaces' => ['type' => 'object', 'description' => 'The pages this house serves from a declaration — pages: each {route, screen, type, lists?} — and the convention for making one. A page written by hand is not listed: the house learns of it when it observes it'],
                        'events' => ['type' => 'object', 'description' => 'The event table\'s own summary, as events:catalogue folds it: the dispatcher, counts {declared, dispatched, undeclared}, the names and the same warnings for manifests that could not be resolved — or ok:false naming what the dispatcher lacks'],
                        'capabilities' => ['type' => 'object', 'description' => 'The capability registry\'s own answer: installed, available, ports'],
                        'operations' => ['type' => 'object', 'description' => 'count and names of the assembled catalogue — Operations::all'],
                        'sessionTools' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The session notebook\'s names; empty when this app stores no sessions'],
                        'skills' => ['type' => 'object', 'description' => 'count and names of the skills discovered by SkillRegistry'],
                        'components' => ['type' => 'object', 'description' => 'count and names of declared live components from ComponentDeclarations'],
                        'readings' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names of registered HouseReadings, empty when none'],
                        'http' => ['type' => 'object', 'description' => 'Whether config/http.php exists and declares global middleware'],
                        'tooling' => ['type' => 'object', 'description' => 'Presence of phpstan.neon and phpunit.xml configuration files'],
                        'proposals' => ['type' => 'object', 'description' => 'Counts and recent open/resolved architectural proposals raised via proposal:raise'],
                        'conventions' => ['type' => 'object', 'description' => 'The layout the generators write to: plugins, entities, controllers, config'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads the kernel, the config bag and the registries this app already assembled:
                // it changes nothing, reaches nobody, and spends no authority.
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
                // THE DECLARED CONTRACT (greenhouse decisions/0183): no preconditions — an aggregate
                // that demanded something to be asked would be re-creating the orientation cost it
                // exists to pay off.
                observableEvidence: 'the answer itself: every key present, each section equal to its one authority — plugins to what the kernel booted, operations to the assembled catalogue, capabilities to the capability registry',
            ),
            // A session read needs the agent capability, but never a model/provider.
            ...(Capabilities::installed('agent') ? [new Operation(
                name: 'candidate:state',
                description: 'Read the current location and byte continuity of a producer-verified single-file trial candidate. A next operation still needs native permission and a fresh state check.',
                handler: fn (array $input): array => $this->candidateState($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => ['type' => 'string', 'description' => 'The session containing the producer and trial receipts'],
                        'workspace' => ['type' => 'string', 'description' => 'The workspace returned by edit or implement'],
                    ],
                    'required' => ['session', 'workspace'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'session' => ['type' => 'string'],
                        'workspace' => ['type' => 'string'],
                        'state' => ['type' => 'string', 'enum' => ['pending', 'promoted', 'contradicted', 'indeterminate']],
                        'reason' => ['type' => 'string'],
                        'artifact' => ['type' => ['object', 'null'], 'description' => 'Candidate path and SHA-256 from its recorded judgment'],
                        'verification' => ['type' => ['object', 'null'], 'description' => 'Producer declaration only; may describe conformance without behavior testing'],
                        'evidence' => ['type' => ['object', 'array'], 'description' => 'Receipt references when known, otherwise an empty array'],
                        'inputScope' => ['type' => 'string'],
                        'authorization' => ['type' => 'string', 'enum' => ['not_evaluated']],
                        'next' => ['type' => ['object', 'null'], 'description' => 'An existing operation and arguments, with requiresRecheck=true; never permission'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                effects: EffectProfile::readOnly(),
                scopes: ['agent:read'],
                surfaces: ['cli', 'tui', 'mcp'],
            ), new Operation(
                name: 'acceptance:evidence',
                description: 'Read current candidate, requested test scope and immutable screen review evidence. Full diagnostics remain in the referenced session receipt. This read neither approves nor activates anything.',
                handler: fn (array $input): array => $this->acceptanceEvidence($input),
                inputSchema: [
                    'type' => 'object',
                    'required' => ['session', 'workspace', 'test', 'screen'],
                    'properties' => [
                        'session' => ['type' => 'string'],
                        'workspace' => ['type' => 'string', 'description' => 'The edit/implement candidate workspace, not the test workspace'],
                        'test' => ['type' => 'object', 'required' => ['path', 'filter'], 'additionalProperties' => false,
                            'properties' => ['path' => ['type' => 'string'], 'filter' => ['type' => 'string']]],
                        'screen' => ['type' => 'object', 'required' => ['name', 'type'],
                            'properties' => ['name' => ['type' => 'string'], 'type' => ['type' => 'string'], 'definition' => ['type' => 'object']]],
                    ],
                ],
                outputSchema: ['type' => 'object', 'required' => ['ok'], 'properties' => [
                    'ok' => ['type' => 'boolean'], 'session' => ['type' => 'string'],
                    'schema' => ['type' => 'string'],
                    'state' => ['type' => 'string', 'enum' => ['current_evidence', 'historical_evidence', 'failed', 'incomplete', 'indeterminate']],
                    'authorization' => ['type' => 'string', 'enum' => ['not_evaluated']],
                    'humanApproval' => ['type' => 'string', 'enum' => ['not_recorded']],
                    'scope' => ['type' => 'object'], 'candidate' => ['type' => ['object', 'null']],
                    'test' => ['type' => 'object'], 'screen' => ['type' => 'object'],
                    'reason' => ['type' => 'string'], 'error' => ['type' => 'string'],
                ]],
                effects: EffectProfile::readOnly(),
                scopes: ['agent:read'],
                surfaces: ['cli', 'tui', 'mcp'],
            )] : []),
            new Operation(
                name: 'work:snapshot',
                description: 'Where the WORK stands in one call, derived from the session\'s own stream: objective, materialized, verified, blocked, unclosable, next executable actions and the house debt — so nothing is re-derived by re-reading files (greenhouse decisions/0187, D-06)',
                handler: fn (array $input): array => $this->workSnapshot($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session whose work state should be derived',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'session' => ['type' => 'string'],
                        'objective' => ['type' => 'string', 'description' => 'The plan of record — the criterion the rest is judged by'],
                        'materialized' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Artifacts a mutating call\'s own ok:true proved into being'],
                        'verified' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Artifacts whose latest producer-declared verdict is still positive'],
                        'blocked' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'What a human must decide: the pending question and any blocked todo'],
                        'unclosable' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Todos whose weakest named artifact is not verified — the completion gate would reject the claim'],
                        'nextExecutableActions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What recovery may act on: artifacts still needing work and open todos'],
                        'houseDebt' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Framework gaps the house itself signalled this session'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads the session's own stream and derives: it changes nothing, reaches nobody,
                // spends no authority — the same contract as house:context, over work instead of structure.
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'the answer itself: every field derived from the session stream — materialized and verified from the work-state fold, blocked from the pending question, house debt from the signalled facts',
            ),
            // The rows a work is born with (greenhouse decisions/0574): declared, and the house seeds them.
            ...(new \Milpa\AppRuntime\Entity\SeedOperations($this->container))->operations(),
            new Operation(
                name: 'entity:contract',
                description: 'The semantics of a generated entity, PROVEN by execution: mutability (immutable/mutable), update semantics (replace_entity/mutate_in_place) and the identity it persists by — so an implementation is judged against what the house actually created, not against what the model assumed (greenhouse decisions/0187, D-04)',
                handler: fn (array $input): array => $this->entityContract($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'class' => [
                            'type' => 'string',
                            'description' => 'The entity by its short name, e.g. <Entity> — or <Plugin>/<Entity> when two plugins have one (its class also works)',
                        ],
                    ],
                    'required' => ['class'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'class' => ['type' => 'string'],
                        'mutability' => ['type' => 'string', 'description' => 'immutable or mutable — proven by mutating a throwaway instance, not read off the readonly keyword'],
                        'updateSemantics' => ['type' => 'string', 'description' => 'replace_entity for an immutable entity, mutate_in_place for a mutable one'],
                        'persistenceIdentity' => ['type' => ['string', 'null'], 'description' => 'The field the entity persists by, `id` when it declares one'],
                        'probed' => ['type' => 'boolean'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reflects the class and mutates a DISCARDED instance to decide mutability: it reads
                // the class, changes nothing the app can see, spends no authority.
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'the answer itself: mutability is whatever PHP did to a throwaway instance — a readonly entity reports immutable because its second write threw the same Error the agent hit; a plain one reports mutable because the write landed',
            ),
            new Operation(
                name: 'session:owner',
                description: 'Who the house recognizes as this session\'s verified owner right now — re-verified live, or the system user when none',
                handler: fn (array $input): array => $this->ownerOf($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session to read the recognized owner of',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'session' => ['type' => 'string'],
                        'verified' => ['type' => 'boolean', 'description' => 'True only when a signature was re-verified live and its signer is recognized'],
                        'owner' => ['type' => ['string', 'null'], 'description' => 'The recognized principal as key:<fingerprint>, or null for the system user'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the recognized owner may do'],
                        'note' => ['type' => 'string', 'description' => 'Why there is no verified owner, when there is not'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // A projection may not proclaim what only the house can verify: it RE-VERIFIES the
                // stored assertion live and reports the fact, so a surface can show identity without
                // inventing it (greenhouse decisions/0117). It reads, reaches nobody, changes nothing.
                effects: EffectProfile::readOnly(),
                // Reading a session's owner is authority, not a public read (greenhouse decisions/0082, security debt D-1).
                scopes: ['agent:read'],
            ),
            new Operation(
                name: 'skill:load',
                description: 'Load a skill by name and follow its instructions for this task. Call this when a listed skill matches what you are about to do — its guidance is the real next step, not optional.',
                handler: fn (array $input): array => $this->loadSkill((string) ($input['name'] ?? '')),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'the skill name, e.g. governed-discovery'],
                    ],
                    'required' => ['name'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'name' => ['type' => 'string'],
                        'body' => ['type' => 'string', 'description' => 'the full skill instructions to follow'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads a local skill file: changes nothing, reaches nobody.
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'skill:invoke',
                description: 'A human runs a user-invocable skill: returns its body to put in front of the agent. Never offered to the model — the model\'s own bar is skill:load.',
                handler: fn (array $input): array => $this->invokeSkill((string) ($input['name'] ?? '')),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'the skill name, e.g. <skill>'],
                    ],
                    'required' => ['name'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'name' => ['type' => 'string'],
                        'body' => ['type' => 'string', 'description' => 'the full skill instructions, wrapped exactly as skill:load wraps them'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads a local skill file: changes nothing, reaches nobody.
                effects: EffectProfile::readOnly(),
                mutating: false,
                // THE INVOKER COMES FROM THE SURFACE, never from an argument (greenhouse
                // decisions/0202, review). The first cut let `skill:load` take `by: human` — and the
                // model fills the arguments of every tool on its table, so the human's door was a word
                // the model could say. So the human's door is its own operation on the human's
                // surfaces, and `AgentTable::ADJUDICAN` keeps it off the model's table: `skill:load`
                // stays the model's bar, with the same contract it had before.
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                // DRIVING THE AGENT IS A SCOPED ACT (greenhouse decisions/0208): putting a skill in
                // front of the agent steers the run, so over a surface with a policy it takes the
                // same `agent:run` that `agent` itself takes. The `*` wildcard keeps admitting.
                scopes: ['agent:run'],
            ),
            new Operation(
                name: 'skill:list',
                description: 'The skills this app carries — each one\'s name, description, and who may invoke it (the agent, the human, or both). A skill guides judgment; it is not a tool that runs.',
                handler: fn (array $input): array => $this->listSkills(),
                inputSchema: ['type' => 'object', 'properties' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'skills' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'description' => ['type' => 'string'],
                                    'modelInvocable' => ['type' => 'boolean', 'description' => 'The agent may reach for it on its own'],
                                    'userInvocable' => ['type' => 'boolean', 'description' => 'The human may invoke it directly'],
                                    'bodyChars' => ['type' => 'integer', 'description' => 'Size of the full instructions loaded on demand'],
                                    'origin' => ['type' => 'string', 'description' => 'Where this skill came from: house or package name'],
                                    'requires' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tool names that must be offered before this skill is advertised'],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['ok'],
                ],
                // Reads the app's skills directory: changes nothing, reaches nobody.
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'agent:role:list',
                description: 'The specialized agent roles this app declares — each with the skills it preloads and the tools it is denied. A role names authority that already governs; the skills only suggest.',
                handler: fn (array $input): array => $this->listRoles(),
                inputSchema: ['type' => 'object', 'properties' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'roles' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'origin' => ['type' => 'string'],
                                    'produces' => ['type' => ['string', 'null']],
                                    'deny' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'first' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'skills' => ['type' => 'array', 'items' => ['type' => 'string']],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['ok'],
                ],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'agent:role:declare',
                description: 'Compose a specialist agent: write .milpa/agents/<name>.md from a name, a brief (prompt), the skills it preloads, the tools it is denied, and what it produces. A role names authority that already governs — a role without a brief is a muzzle, not a specialist, and is refused.',
                handler: fn (array $input): array => $this->declareRole($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'lowercase letters, numbers, hyphens'],
                        'prompt' => ['type' => 'string', 'description' => 'the brief — who this specialist is and how it works'],
                        'skills' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'skills it preloads (they suggest)'],
                        'deny' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'tools withdrawn from its catalogue (this governs)'],
                        'produces' => ['type' => 'string', 'description' => 'the artifact kind its answer is checked against, if any'],
                    ],
                    'required' => ['name', 'prompt'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => ['ok' => ['type' => 'boolean'], 'name' => ['type' => 'string'], 'path' => ['type' => 'string'], 'error' => ['type' => 'string']],
                    'required' => ['ok'],
                ],
                mutating: true,
                // Writes one role file the operator owns: a local persistent change, no third party,
                // undone by editing or deleting the file.
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::WriteAsUser,
                    subject: Subject::None,
                ),
            ),
        ];

        if (!Capabilities::installed('agent-runs')) {
            return $inspection;
        }

        return [
            ...$inspection,
            new Operation(
                name: 'agent',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    // THE ONE THAT DOES NOT LOOK LIKE IT: this sends the petition, and whatever
                    // context it carries, to a model provider. It is the widest reach in the whole
                    // catalogue and nothing here is called «send».
                    Externality::ThirdParty,
                    // A prompt cannot be un-sent, and this house's event streams are never rewritten.
                    Reversibility::Irreversible,
                    Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
                description: 'Ask the agent to do something using the operations of this app',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->callerReportTask !== null ? ['ok' => false, 'error' => 'report_task_nested_entry'] : $this->runUnlessItEchoes($input, $context, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'prompt' => ['type' => 'string', 'description' => 'What you want it to do, in your own words'],
                        'steps' => ['type' => 'integer', 'description' => 'Ceiling on model↔tool steps; 12 when unsaid'],
                        'session' => ['type' => 'string', 'description' => 'Continue this session — without it, every question starts from zero'],
                        'mode' => ['type' => 'string', 'enum' => ['ask', 'acknowledge', 'auto'], 'description' => 'Autonomy: ask asks before mutating, auto carries on alone. Neither skips a signature'],
                        // Discovery precedes Kernel registration over HTTP (greenhouse 0400/0718).
                        // Describe the installed capability, not the store's boot-time availability.
                        // Invocation still refuses these inputs if no session store can be composed.
                        ...(Capabilities::installed('agent') ? [
                            'diagnostic' => ['type' => 'string', 'description' => 'Immutable read-only JSON diagnostic: path, sha256, fields map and equals map; optional output:json_schema requests a finite structured response. Declare before execution; omit to retain. This is an answer criterion, never permission or work verification.'],
                            'delivery' => ['type' => 'string', 'description' => 'Immutable caller-declared delivery: workspace, artifactPath, test {path, filter}, screen {name, type, definition?}. CLI accepts JSON. Omit to retain the declaration; changing it requires a new session. This is scope, not approval.'],
                            'expectation' => ['type' => 'string', 'description' => 'Immutable expected delivery before model or tool execution: JSON test {path, filter}, screen {name, type, definition?}, optional members [exact relative artifact paths]. Omit to retain it. Scope, not approval.'],
                            'deliveryCandidate' => ['type' => 'string', 'description' => 'Bind this native promoted candidate workspace to the previously declared expectation. The SDK derives its artifact and any declared member producers, preserving the expected test and screen.'],
                            'deny' => ['type' => 'string', 'description' => 'Comma-separated tools withdrawn from its catalogue. Requires --session'],
                            // LA DESCRIPCION SE ARMA DE LA LISTA, no se copia junto a ella. Estas
                            // cuatro vivían escritas aquí Y en el `match` que resuelve, y dos copias
                            // discrepan el día que alguien cambia una (greenhouse evidence/0141).
                            'denyEffects' => ['type' => 'string', 'description' => EffectClasses::describe()],
                            // THE DENY'S MIRROR (greenhouse evidence/0442): what the operator
                            // withdraws travels as `deny`; what the operator CONSENTS TO at launch
                            // travels here, seeded into the session as the same fact a mid-session
                            // yes produces. Signature-class operations are refused at seeding.
                            'grant' => ['type' => 'string', 'description' => 'Comma-separated launch grants, each `op` or `op:key=value[;key2=value2]` — seeded into the session as operator consent. Requires --session; a signature-class operation is refused'],
                        ] : []),
                        'first' => ['type' => 'string', 'description' => 'Comma-separated tools that must run before anything else proceeds — an ordering obligation, executed rather than asked'],
                    ],
                    'required' => ['prompt'],
                ],
                // MUTA, y lo dice: el agente puede llamar operaciones que cambian cosas. Lo que NO
                // hace es pedir firma por sí mismo — la pide cada herramienta que la exige, cuando la
                // exige, y esa es la compuerta que nombra la llamada concreta. Una firma aquí
                // consentiría «lo que el agente decida», que es justo lo que no se puede consentir.
                mutating: true,
                // Fuera de la terminal: correr el agente por HTTP con las credenciales del servidor
                // era «otra decisión» sólo porque no había superficie HTTP por donde pasara un GRANT
                // — y sin grant, un turno por HTTP no podía consentir una operación que lo exige. Esa
                // superficie ya existe: la ceremonia passkey del mismo origen (PasskeyIntentAdmission
                // + /webauthn/intent) lleva el consentimiento del humano al turno. Con eso, el turno
                // por HTTP no salta ninguna firma — cada herramienta que la exige sigue estacionando
                // su compuerta, y el humano la contesta con su llave, en este origen. La decisión se
                // toma aquí, en el abierto (greenhouse decisions/0190).
                surfaces: ['cli', 'http'],
                // WHO MAY DRIVE IT, declared (greenhouse decisions/0208). Without a scope the HTTP
                // policy was never consulted and `POST /agent` ran for anyone who reached the server
                // — with the server's own credentials. Now it takes an actor holding `agent:run`: a
                // token minted with it, or the passkey session `PasskeySessionMiddleware` puts on the
                // request. An anonymous call answers 401, a signed-in one without the scope 403. The
                // CLI, where the caller IS the operator, enforces no scopes and is unchanged.
                scopes: ['agent:run'],
                // THE SEQUENCE IS THE SESSION (greenhouse decisions/0458, 0500). The first leg signs;
                // the legs that continue the same session cite that receipt and run under the same
                // signer — without it, an unsigned leg ran as the terminal's wildcard, not the seat.
                continues: static fn (array $arguments): ?string => \is_string($arguments['session'] ?? null) ? $arguments['session'] : null,
            ),
        ];
    }

    /**
     * What an agent would receive from this app — the SAME registry, never a re-derivation.
     *
     * ── WHY THIS CALLS `toolsOfThisApp()` AND NOTHING ELSE ───────────────────────────────────────
     *
     * The catalogue is not the operation list. The operations that adjudicate the agent's own
     * session are withdrawn from it, the mutating ones are filtered when the request reads, and the
     * session notebook arrives through a separate argument rather than the registry. An artifact
     * that walked the registered operations and assembled its own answer would print a plausible
     * imitation, and an adversary auditing it would be auditing the imitation.
     *
     * So this asks the one function that builds what the agent is handed, and publishes the summary
     * that function's registry already produces — `inputSchema` included.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, reads: bool, total: int, tools: list<array<string, mixed>>, error?: string}
     */
    /**
     * WHICH MODEL THIS APP CAN ACTUALLY TALK TO — declared, sourced, and asked.
     *
     * Nothing in this framework could answer «is there a reachable model». Every surface READ the
     * configured name and printed it, so a house whose provider was down looked identical to one
     * talking happily — and the Desktop's footer resolved its endpoint through a fallback naming a
     * host that had stopped resolving (greenhouse decisions/0266).
     *
     * THE PROVENANCE IS THE HALF NOBODY ASKS FOR AND EVERYBODY NEEDS. «unreachable:
     * http://model.example:11438» reads as «start that machine» when the value was never the reader's:
     * it was a package's fallback, or a stray variable in a shell they forgot. `endpoint_from` turns
     * the same red into an instruction — declare it, unset the variable that is winning, or start
     * the host you actually named.
     *
     * AND `serves_declared` IS THE ARM NOTHING WAS CHECKING. A provider that answers with a catalogue
     * lacking the configured model fails every turn AT the provider, and the failure looks like a bug
     * in the turn. `null` there means the question was never answerable — nothing declared, or
     * nothing reached — never «answered badly».
     *
     * `ask: false` skips the wire entirely. A caller that only wants what the house declared should
     * not pay for a round trip, and this operation's own profile says why the default does:
     * `externality: third_party`.
     *
     * @return array<string, mixed>
     */
    private function modelReport(bool $ask): array
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $config = $config instanceof Config ? $config : null;

        $out = [
            'ok' => true,
            'model' => AgentEndpoint::model($config),
            'endpoint' => AgentEndpoint::baseUrl($config),
            'model_from' => AgentEndpoint::modelSource($config),
            'endpoint_from' => AgentEndpoint::baseUrlSource($config),
        ];
        if ($out['endpoint'] !== null) {
            // WHICH key a declared endpoint will be sent, never the key (greenhouse decisions/0589): `declared`
            // (`agent.apiKey`, which wins), `environment` (MILPA_AGENT_API_KEY) or `none`.
            $out['key_from'] = ProviderCredentials::endpointKey($this->rootOrNull())[1] ?? 'none';
        }

        if (!$ask) {
            // Said, not implied: a reader who sees no `reached` must know whether that means
            // «nothing answered» or «nobody asked».
            $out['asked'] = false;

            return $out;
        }

        $out['asked'] = true;
        $reach = AgentEndpoint::providerReach($config);
        if ($reach === null) {
            // 🚨 THREE guards produce the same silence, and this said TWO — so one of them answered
            // with the wrong cause and sent whoever read it to fix the wrong thing.
            //
            // It said «milpa/ai-gateway does not ship a provider reader», which blames the package's
            // VERSION. The guard is `class_exists(ProviderReach::class)`, false both when the package
            // is too old AND when it is simply NOT INSTALLED — and absent is the likelier of the two.
            // Measured: an app with a reachable endpoint and no ai-gateway was told its ai-gateway was
            // out of date; installing it made `agent:model --ask` return the models at once
            // (greenhouse decisions/0281, closed in decisions/0286).
            //
            // A diagnostic that names the wrong cause is worse than one that says «I cannot say»: the
            // second sends you looking, the first sends you somewhere.
            //
            // 🚨 AND THE FIRST INSTRUMENT I REACHED FOR WAS THE WRONG ONE. `Capabilities::installed()`
            // looks up declared CAPABILITY ids, not composer packages: measured, it answers `false` for
            // `milpa/ai-gateway` on an app where the package IS installed and `ProviderReach` DOES
            // exist. `InstalledVersions` is what answers «is this package here».
            $out['reached'] = null;
            $out['models'] = [];
            $out['serves_declared'] = null;
            $out['cannot_say'] = match (true) {
                $out['endpoint'] === null => 'no endpoint is declared, so there was nothing to ask',
                !\Composer\InstalledVersions::isInstalled('milpa/ai-gateway') => 'milpa/ai-gateway is not installed, so nothing can ask the provider — `php bin/coa capabilities:enable milpa/ai-gateway --sign`',
                default => 'milpa/ai-gateway is installed but ships no provider reader, so nothing was asked — it predates the one that does',
            };

            return $out;
        }

        return $out + $reach;
    }

    /**
     * El catálogo que un agente recibe — y de CUÁL mundo, dicho en voz alta.
     *
     * Se anunciaba como «el catálogo que un agente recibiría» y enseñaba 22 herramientas mientras un
     * agente en sesión recibe 28, medido del cable con un proxy y no del código (greenhouse
     * `evidence/0186`). Las seis que faltaban son las de sesión —`plan`, `todo` y las de delegación—,
     * que sólo existen dentro de una. Y `--session` se ignoraba en silencio.
     *
     * **Un depurador que enseña un subconjunto callándoselo es peor que uno que falla**: deja
     * depurando el mundo equivocado con confianza. Y es el único instrumento que esta casa ofrece
     * para ver lo que ve el agente.
     *
     * Sin sesión NO se inventan las seis —una app sin sesión de verdad no las ofrece, y decir que sí
     * sería el mismo defecto en espejo— pero se NOMBRAN aparte, para que quien abra el comando por
     * costumbre sepa qué le falta.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function catalogueFor(array $input): array
    {
        $readOnly = ($input['reads'] ?? false) === true;
        $sessionId = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $store = $this->sessionStore();

        // UNA SESIÓN QUE NO EXISTE SE DICE. Devolver el catálogo pelón sería contestar otra pregunta
        // y dejar creer que se contestó la que se hizo.
        if ($sessionId !== '' && ($store === null || $store->load($sessionId) === null)) {
            return [
                'ok' => false,
                'session' => $sessionId,
                'error' => $store === null
                    ? 'this app keeps no sessions, so there is none to show'
                    : "there is no session «{$sessionId}»",
                'hint' => 'run it with `php bin/coa agent "…" --session=' . $sessionId . ' --sign`',
            ];
        }

        $deSesion = $store === null ? [] : $this->herramientasDeLaSesion($store, $sessionId);

        // LO QUE UNA SESIÓN AGREGARÍA se calcula ANTES de mirar el kernel, porque no depende de él:
        // depende de que esta app guarde sesiones. Calcularlo después dejaba a una app sin kernel
        // callándose las seis, que es el mismo silencio que este cambio vino a quitar.
        $masConSesion = [];
        if ($sessionId === '') {
            // EN LA ORTOGRAFÍA DEL AGENTE, que es de quien es esta vista. Los nombres crudos
            // mezclaban las dos —`agent:roles` junto a `agent_message`— y quien leyera esta lista
            // para pedir una herramienta habría pedido una que no existe con ese nombre.
            //
            // La convención SE LLAMA, no se copia (evidence/0141): reimplementarla aquí con un
            // `str_replace` es exactamente el defecto que esa acta cerró.
            $nombres = array_values(array_filter(array_map(
                static fn (object $op): string => class_exists(McpProjector::class)
                    ? McpProjector::toolName((string) ($op->name ?? ''))
                    : (string) ($op->name ?? ''),
                $deSesion,
            )));
            sort($nombres);
            $masConSesion = [
                'withSession' => [
                    'more' => \count($nombres),
                    'tools' => $nombres,
                    'why' => 'they exist only inside a session: they are closures bound to it',
                ],
                'hint' => $nombres === []
                    ? 'this app keeps no sessions, so this catalogue is the whole one'
                    : 'pass --session=<id> to see the catalogue an agent in a session receives',
            ];
        }

        $declarations = [];
        $registry = $this->toolsOfThisApp($sessionId === '' ? [] : $deSesion, $readOnly, declarations: $declarations);
        if ($registry === null) {
            return [
                'ok' => false,
                'reads' => $readOnly,
                'session' => $sessionId === '' ? null : $sessionId,
                'total' => 0,
                'tools' => [],
                'error' => 'this app has no kernel, so nobody has assembled a catalogue to show yet',
                ...$masConSesion,
            ];
        }

        $tools = $this->catalogueTools($registry, $declarations);
        usort($tools, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return [
            'ok' => true,
            'reads' => $readOnly,
            'session' => $sessionId === '' ? null : $sessionId,
            'total' => \count($tools),
            'tools' => $tools,
            ...$masConSesion,
        ];
    }

    /**
     * One operation's declared contract, in the uniform shape — EVERY key always present.
     *
     * «What should happen?» before executing and «did it?» after are questions this house answers
     * from DECLARATIONS: the effect ceiling, the conditions the handlers enforce, the artifacts a
     * run leaves behind, the evidence that proves it ran. This reads them off the operation and
     * never derives, summarises or invents — an operation that declares nothing gets empty lists
     * and nulls, which is itself the honest answer.
     *
     * The operation is resolved by IDENTITY, never spelling ({@see OperationId}): `config:set`,
     * `config_set` and `config.set` are one act however a surface writes it. And it resolves across
     * the app's FULL declared catalogue — {@see Operations::all()} — so a capability-loaded
     * operation (devtools' `make`, once the capability is enabled) answers exactly like a native
     * one. An unknown name is a VERDICT, not an exception: `ok:false`, naming what was asked —
     * fail closed, in words (H-GATE-1).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function contractFor(array $input): array
    {
        $name = \is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if ($name === '') {
            return ['ok' => false, 'error' => 'missing `name`: which operation'];
        }

        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return [
                'ok' => false,
                'name' => $name,
                'error' => 'this app has no kernel, so nobody has assembled a catalogue to read a contract from yet',
            ];
        }

        $wanted = new OperationId($name);
        foreach (Operations::all($kernel, $kernel->root()) as $operation) {
            if (!$wanted->is($operation->name)) {
                continue;
            }

            // The ceiling, never null: an operation that declared nothing answers with every axis
            // at its maximum and `fully_classified: false` saying so (GOV-05) — strict from
            // ignorance is an answer; a permissive default would be an invention.
            $effects = $operation->effectCeiling();

            return [
                'ok' => true,
                'name' => $operation->name,
                'description' => $operation->description,
                'inputs' => $operation->inputSchema,
                'effects' => $effects->toArray(),
                'authority' => $effects->authority->value,
                'mutating' => $operation->mutating,
                'requiresConfirmation' => $operation->requiresConfirmation,
                'namedTarget' => $operation->namedTarget,
                'surfaces' => $operation->surfaces,
                // WHAT IT ASKS OF ITS CALLER, AND WHO DECLARES IT (greenhouse decisions/0590): a person who admits a
                // verb reads its contract here, and the contract did not say which scope it asks for nor whether
                // the house itself built it. `declared_by` is the capability built in this house, or null.
                'scopes' => $operation->scopes,
                'permission' => $operation->permission,
                'declared_by' => ($built = \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel)->verb($operation->name))?->capability,
                // Where a call of it keeps its state, when a built capability declares it as work in the domain
                // (decisions/0588): the paths, and whether the plugin said them or they are its entities' store.
                'state' => $built?->state(),
                'preconditions' => array_map(static fn (DeclaredCondition $c): array => $c->toArray(), $operation->preconditions),
                'postconditions' => array_map(static fn (DeclaredCondition $c): array => $c->toArray(), $operation->postconditions),
                'artifacts' => $operation->artifacts,
                'observableEvidence' => $operation->observableEvidence,
            ];
        }

        return [
            'ok' => false,
            'name' => $name,
            'error' => "unknown operation «{$name}» — no operation in this app's catalogue has that identity",
        ];
    }

    /**
     * The sentence `Foundation::answer()` already computed for this verdict, or null when it computed none.
     *
     * One place chooses, because the three payload names are the authority's vocabulary and not this
     * operation's: `teach.how` is the rite an unfounded app is missing, `repair` is what a document
     * that contradicts its contract needs, and `hint` is what an unadjudicable one gets. A founded
     * house gets null — there is nothing left to say, and saying so with an empty string would be the
     * ninth blank `unlocks` again (greenhouse decisions/0307).
     *
     * @param array<string, mixed> $foundation the whole answer, not its verdict
     */
    private static function foundationSentence(array $foundation): ?string
    {
        $teach = \is_array($foundation['teach'] ?? null) ? $foundation['teach'] : [];

        foreach ([$teach['how'] ?? null, $foundation['repair'] ?? null, $foundation['hint'] ?? null] as $candidate) {
            if (\is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * `house:start` — the state of the house, said by the house, and the next real steps.
     *
     * Every step names a command THIS app offers today (an app that does not offer `serve` is not told to
     * serve), and the steps change as they are taken: switch devtools on and the first step disappears.
     *
     * @param null|string $vendor the vendor root whose `installed.json` says what is switched on; the running
     *                            app's when null — the same seam as {@see Capabilities::state()}, for the same
     *                            reason (a provider's constructor is the host's, greenhouse decisions/0212)
     *
     * @return array<string, mixed>
     */
    public function houseStart(?string $vendor = null): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return ['ok' => false, 'error' => 'this app has no kernel, so there is no house to start from yet'];
        }
        $root = $kernel->root();

        // 🚨 «I COULD NOT READ YOUR VENDOR TREE» IS NOT «YOU HAVE NOTHING», AND THE TWO HAVE OPPOSITE
        // FIXES. `Capabilities::declaredBy()` answers `[]` for both — its own comment says so
        // («Vacío significa "no lo pude saber"») — and an empty list read as a fact made this answer
        // ship `ok: true` with a blank `installed:` and then propose installing capabilities.
        //
        // Measured by mutation: with `vendor/composer/installed.json` moved aside, exit 0,
        // `installed:` blank, and `next` still offering four `capabilities:enable`. An interrupted
        // `composer install`, a Docker COPY that skips the manifest, a partial rsync — and the first
        // screen states as fact the opposite of what is true (greenhouse decisions/0307).
        //
        // Asked of the FILE rather than inferred from the answer's shape: an app with genuinely
        // nothing installed cannot be running this code, so an empty list could only ever have meant
        // the read failed.
        //
        // 🚨 AND RESOLVED THE WAY `declaredBy()` RESOLVES IT, not from `$root`. The first version of
        // this guard read `$root . '/vendor'` and refused a house whose manifest was perfectly
        // readable: `declaredBy()` does `$vendor ??= raizDeLaApp() . '/vendor'`, and `raizDeLaApp()`
        // asks Composer's `InstalledVersions` — the autoloader that is actually running — because in
        // a path monorepo this package has its OWN `vendor/` and walking up finds the wrong root.
        // A guard that checks a different file than the one that was read certifies nothing and
        // refuses the innocent; the suite caught it on the fixture house immediately.
        $manifest = ($vendor ?? Capabilities::raizDeLaApp() . '/vendor') . '/composer/installed.json';
        if (!is_file($manifest) || !\is_array(json_decode((string) @file_get_contents($manifest), true))) {
            return [
                'ok' => false,
                'error' => 'vendor/composer/installed.json is missing or unreadable, so this app cannot say what is installed — run `composer install`',
            ];
        }

        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $appName = $config instanceof Config ? $config->get('app.name') : null;

        // THE SAME ANSWER `capabilities` GIVES: the derived registry index on top of the offline floor —
        // two doors reading the state through two different sources would disagree the day the index exists.
        $state = Capabilities::state($vendor, CapabilityIndex::read());
        // 🚨 ONE VOCABULARY FOR BOTH LISTS. `installed` named a capability by `id` while `available`
        // named it by `package`, so after running the step this screen recommends — `capabilities:enable
        // milpa/admin` — the reader looked for `milpa/admin` in the answer and found a bare `admin` in a
        // different list, with no way to confirm the two are the same thing. `state()` carries BOTH
        // names on every entry; this projection dropped one of each (greenhouse decisions/0307).
        //
        // Two scalars per row, so the renderer still tables it — the property that halved this screen.
        $installed = array_map(static fn (array $c): array => [
            'capability' => (string) $c['id'],
            'package' => (string) $c['package'],
        ], $state['installed']);
        // 🚨 THREE SCALARS PER ROW, AND `unlocks` IS NOT ONE OF THEM — measured at 70 lines → 35.
        //
        // `PlainTextCliRenderer::tabla()` gives up and falls back to key/value pairs the moment a cell
        // is non-scalar, so this one array made the nine capabilities render as 45 of the first
        // screen's 70 lines. And `unlocks` was empty for all nine on the fresh run anyway — it cannot
        // be known without the network, so the screen the «Start here» sign points at printed a
        // labelled blank nine times.
        //
        // Dropped rather than flattened: `implode()` would make a `list<string>` lossy to satisfy one
        // text renderer's heuristic, and this payload is read raw over MCP. The data is not lost —
        // `coa capabilities` owns the full catalogue and carries `unlocks`, `version`, `ports`,
        // `source` and `complete` besides. This operation was duplicating it minus the version and
        // plus an empty column (greenhouse decisions/0305).
        $available = array_map(static fn (array $c): array => [
            'package' => (string) $c['package'],
            'title' => (string) $c['title'],
            'command' => (string) $c['command'],
        ], $state['available']);
        $availablePackages = array_column($available, 'package');
        $offered = array_map(static fn (Operation $op): string => $op->name, Operations::all($kernel, $root));
        $routes = Routes::table($kernel);
        $foundation = Foundation::answer($root);

        $next = [];
        // A HOUSE THAT HAS NEVER LOOKED CANNOT PROPOSE WHAT IT HAS NOT SEEN.
        //
        // The floor knows six packages by name and the panel is not one of them, so on a bare house
        // every step below is chosen from a catalogue that is missing most of the world — including
        // the capability a person is most likely to want. Growing it comes first, and it is exactly
        // the step nobody was told to run (greenhouse decisions/0241).
        if ($state['complete'] === false && \in_array('capabilities:refresh', $offered, true)) {
            $next[] = ['step' => 'see what exists', 'command' => (string) ($state['grow'] ?? Capabilities::cli() . 'capabilities:refresh'), 'why' => 'this catalogue is the offline floor — the packages this runtime knows by name, without reaching the network. Deriving the registry index is what puts everything else the family publishes on the list below'];
        }
        // THE PANEL COMES FIRST, because it is where a human meets this house (greenhouse
        // decisions/0241, station 2 of the ideal path). This step used to be unreachable in a newborn
        // house for a reason that had nothing to do with it: `milpa/admin` was not on the offline
        // floor, so the condition below was false until somebody ran a refresh nothing had told them
        // they needed. The floor knows the panel now (decisions/0247), so the first minute proposes
        // it — which is what this branch always meant to do.
        if (\in_array('milpa/admin', $availablePackages, true) && \in_array('capabilities:enable', $offered, true)) {
            $next[] = ['step' => 'open the panel', 'command' => Capabilities::enableCommand() . 'milpa/admin --sign', 'why' => 'the admin panel: where a human equips the house, sees its routes and plugins, and gives the agent a place to work — served in the browser, no build step. `--sign` authorizes this exact call with your key; swap it for `--dry-run` to see what it would do without doing it'];
        }
        if (\in_array('milpa/devtools', $availablePackages, true) && \in_array('capabilities:enable', $offered, true)) {
            $next[] = ['step' => 'switch on the generators', 'command' => Capabilities::enableCommand() . 'milpa/devtools --sign', 'why' => 'make, validate and doctor: scaffold plugins, entities, controllers and tools, and let the house check them'];
        }
        $recipes = array_map(static fn (string $f): string => basename($f, '.json'), glob($root . '/recipes/*.json') ?: []);
        // A RECIPE RUNS THROUGH THE GOVERNED RUNTIME — the session store (milpa/agent) that records its pauses.
        // The gate itself is milpa/tool-runtime's (greenhouse decisions/0225): no model gateway is needed for a
        // door a human opens. Without the store `recipe:apply` refuses (evidence/0562), so the house names it first.
        $governed = ['milpa/agent'];
        $missingForRecipes = array_values(array_intersect($governed, $availablePackages));
        if ($recipes !== [] && \in_array('recipe:apply', $offered, true) && $missingForRecipes !== [] && \in_array('capabilities:enable', $offered, true)) {
            foreach ($missingForRecipes as $package) {
                $next[] = ['step' => 'switch on the governed runtime', 'command' => Capabilities::enableCommand() . $package . ' --sign', 'why' => 'sessions that pause and are recorded: recipe:apply and sequence:run run through them'];
            }
            // 🚨 THE FOUNDATION TERM THE SIBLING BRANCH BELOW ALREADY HAD. Without it this rung
            // survived the act it proposes: a founded house went on being told to found itself, and on
            // three of the four verdicts the command it printed could not run at all — `RecipeExpander`
            // refuses with «recipe 'notes' cannot proceed: foundation frontier is …» when the founded
            // domain is not the recipe's, and on `invalid`/`indeterminate` too. The last rung of the
            // ladder was the one that never resolved (greenhouse decisions/0305).
        } elseif ($recipes !== [] && \in_array('recipe:apply', $offered, true) && ($foundation['verdict'] ?? '') === 'unfounded') {
            $next[] = ['step' => 'become a domain', 'command' => Capabilities::cli() . 'recipe:apply --recipe=' . $recipes[0], 'why' => 'a recipe originates governed work: the foundation, the capabilities it needs and the scaffolds, each through the gate — it pauses for your consent; answer with agent:answer and call it again'];
        } elseif (($foundation['verdict'] ?? '') === 'unfounded' && \in_array('foundation:found', $offered, true)) {
            $next[] = ['step' => 'found the house', 'command' => Capabilities::cli() . 'foundation:found', 'why' => 'until a domain and an objective are declared, the agent can only read'];
        }
        if (\in_array('milpa/auth', $availablePackages, true) && \in_array('capabilities:enable', $offered, true)) {
            $next[] = ['step' => 'put a door on it', 'command' => Capabilities::enableCommand() . 'milpa/auth --sign', 'why' => 'identity: a passkey session becomes the principal of every operation over HTTP'];
        }
        if (\in_array('serve', $offered, true)) {
            $next[] = ['step' => 'see it', 'command' => Capabilities::cli() . 'serve', 'why' => 'the development server, and the URL to open'];
        }

        return [
            'ok' => true,
            'app' => [
                'name' => \is_string($appName) && $appName !== '' ? $appName : basename($root),
                'root' => $root,
                'foundation' => $foundation['verdict'] ?? 'indeterminate',
                // 🚨 THE VERDICT KEEPS THE SENTENCE THE AUTHORITY COMPUTED WITH IT.
                //
                // This handler calls `Foundation::answer()` and then consumed `verdict()`: one word.
                // `answer()`'s own docblock says why it exists — «an unfounded app answering an empty
                // object would leave the caller exactly where it started. The teaching IS the answer»
                // — and `house:context` passes the whole payload through. This door, the one the
                // welcome page signs, was the only one where the teaching disappeared.
                //
                // Measured: `unfounded` carries `teach.how` («Call `foundation:found` with the domain
                // the HUMAN named…»), `invalid` carries `repair` («…repair the document; re-founding
                // is refused»), `indeterminate` carries `hint`. A reader got `invalid` and nothing else.
                //
                // Absent on a founded house, because there is nothing to say then — and ABSENT rather
                // than empty, which is the rule this screen already learned from nine blank `unlocks`.
                ...(\is_string($says = self::foundationSentence($foundation)) ? ['foundation_says' => $says] : []),
            ],
            'capabilities' => ['installed' => $installed, 'available' => $available],
            'routes' => ['count' => \count($routes), 'paths' => array_values(array_unique(array_column($routes, 'path')))],
            'next' => $next,
        ];
    }

    /**
     * `routes:list` — the table, route by route, with who declared each one.
     *
     * @return array<string, mixed>
     */
    public function routesList(): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return ['ok' => false, 'error' => 'this app has no kernel, so there is no route table to list yet'];
        }
        $routes = Routes::table($kernel);

        return ['ok' => true, 'count' => \count($routes), 'routes' => $routes];
    }

    /**
     * `events:catalogue` — the event table, name by name, with who declared each one and what was fired.
     *
     * The fold is {@see Events::catalogue()}, the same one `house:context` summarises: two doors, one fact.
     *
     * @return array<string, mixed>
     */
    public function eventsCatalogue(): array
    {
        return Events::catalogue($this->container);
    }

    /**
     * `serve` — PHP's built-in server over `public/`, with the app's router when it ships one, and with
     * {@see self::SERVE_WORKERS} workers so a long request does not hold every other one.
     *
     * WORKERS ARE VALIDATED HERE BECAUSE `php -S` DOES NOT REFUSE THEM: given `PHP_CLI_SERVER_WORKERS=1`,
     * `0` or `abc` it prints «number of workers must be larger than 1» and serves ONE request at a time —
     * a knob that vanished looks exactly like one obeyed (greenhouse evidence/1037). So `workers: 1` removes
     * the variable instead of passing it, and an inherited value the server would ignore is refused.
     *
     * The server runs IN PLACE of `coa` (`pcntl_exec`): the signal that stops `coa` stops the server, where a
     * child left behind by `passthru` outlived SIGTERM holding the port. Nothing returns once it started — the
     * URL is printed before. Without pcntl it refuses and says the by-hand command; `dry_run` returns it.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function serve(array $input): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return ['ok' => false, 'error' => 'this app has no kernel, so there is nothing to serve yet'];
        }
        $root = $kernel->root();
        if (!is_dir($root . '/public')) {
            return ['ok' => false, 'error' => 'this app has no public/ directory to serve'];
        }
        // A MALFORMED VALUE IS REFUSED, NOT DEFAULTED: a port of «abc» that quietly became 8000 would start
        // a server the caller did not ask for (the surfaces coerce well-formed input; a direct caller gets no
        // second guess). Absent means the default; present and wrong means no.
        if (\array_key_exists('host', $input) && !\is_string($input['host'])) {
            return ['ok' => false, 'error' => 'the host must be a string: an address or a name'];
        }
        $host = \is_string($input['host'] ?? null) && trim($input['host']) !== '' ? trim($input['host']) : '127.0.0.1';
        // `php -S` and a URL take an IPv6 literal only in brackets — a bare `::1` is «Invalid address» to both.
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        $ipv6 = str_starts_with($host, '[') && str_ends_with($host, ']')
            && filter_var(substr($host, 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false;
        if (!$ipv6 && preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]{0,63}\z/', $host) !== 1) {
            return ['ok' => false, 'error' => 'the host must be an address (IPv6 in brackets, e.g. [::1]) or a name, not «' . $host . '»'];
        }
        $port = 8000;
        if (\array_key_exists('port', $input)) {
            $given = $input['port'];
            // `\n?\z`: the built-in server honours "4\n" as 4, so this keeps what `$` accepted (greenhouse decisions/0624).
            if (\is_string($given) && preg_match('/\A-?\d+\n?\z/', $given) === 1) {
                $given = (int) $given;
            }
            if (!\is_int($given)) {
                return ['ok' => false, 'error' => 'the port must be an integer between 1 and 65535'];
            }
            $port = $given;
        }
        if ($port < 1 || $port > 65535) {
            return ['ok' => false, 'error' => 'the port must be between 1 and 65535'];
        }
        if (\array_key_exists('dry_run', $input) && !\is_bool($input['dry_run'])) {
            return ['ok' => false, 'error' => 'dry_run must be true or false'];
        }
        $workers = self::serveWorkers($input);
        if (\is_string($workers)) {
            return ['ok' => false, 'error' => $workers];
        }
        $router = is_file($root . '/public/router.php') ? 'public/router.php' : null;
        // THE HOUSE CHANGES UNDER ITS SERVER, so the server looks at every request (greenhouse decisions/0506).
        // `php -S` is a web SAPI to OPcache (`opcache.enable`, not `enable_cli`), which revalidates a file at
        // most every `revalidate_freq` seconds — 2 by default: after a promotion written by another process
        // (the resident's `coa`), the server answered with the OLD code for ~2.35 s (evidence/1038, o4). At 0
        // it stats each file per request instead; a file younger than `file_update_protection` (2 s) is never
        // cached at all, so a same-second rewrite is not kept either.
        $command = [\PHP_BINARY, '-d', 'opcache.revalidate_freq=0', '-S', $host . ':' . $port, '-t', 'public'];
        if ($router !== null) {
            $command[] = $router;
        }
        // The command a person could paste: the variable in front when there is one to pass.
        $shown = ($workers > 1 ? self::SERVE_WORKERS_ENV . '=' . $workers . ' ' : '') . implode(' ', $command);
        // THE URL TO OPEN IS `localhost`, not the address bound: a passkey door binds its assertions to a
        // relying-party id, and `capabilities:enable identity` declares `localhost` — a browser at 127.0.0.1
        // would be refused by the very door this server exists to show.
        $url = 'http://' . (\in_array($host, ['0.0.0.0', '127.0.0.1', '[::1]', '[::]'], true) ? 'localhost' : $host) . ':' . $port . '/';

        if (($input['dry_run'] ?? false) === true) {
            return ['ok' => true, 'dry_run' => true, 'command' => $shown, 'url' => $url, 'router' => $router, 'workers' => $workers];
        }

        if (!\function_exists('pcntl_exec')) {
            return ['ok' => false, 'error' => 'this PHP has no pcntl, so coa cannot hand its process to the server; run it by hand', 'command' => $shown, 'url' => $url];
        }
        if (!@chdir($root)) {
            return ['ok' => false, 'error' => 'could not enter ' . $root];
        }
        echo 'Serving ' . basename($root) . ' at ' . $url . ($router !== null ? ' (with ' . $router . ')' : '')
            . ($workers > 1 ? ', ' . $workers . ' workers' : ', one request at a time') . "\n";
        echo "Press Ctrl+C to stop.\n";
        fflush(\STDOUT);
        // pcntl_exec REPLACES the environment when it is given one, so the whole inherited environment goes
        // along — with the workers variable set, or removed for `workers: 1`.
        $env = getenv();
        unset($env[self::SERVE_WORKERS_ENV]);
        if ($workers > 1) {
            $env[self::SERVE_WORKERS_ENV] = (string) $workers;
        }
        // Only returns when the exec itself failed: from here on, this process IS the server.
        pcntl_exec(\PHP_BINARY, \array_slice($command, 1), $env);

        return ['ok' => false, 'error' => 'could not start ' . $shown];
    }

    /**
     * The worker count `serve` passes, or the refusal: the input first, then an inherited
     * `PHP_CLI_SERVER_WORKERS`, then {@see self::SERVE_WORKERS}.
     *
     * @param array<string, mixed> $input
     */
    private static function serveWorkers(array $input): int|string
    {
        if (\array_key_exists('workers', $input)) {
            $given = $input['workers'];
            // `\n?\z`: the built-in server honours "4\n" as 4, so this keeps what `$` accepted (greenhouse decisions/0624).
            if (\is_string($given) && preg_match('/\A-?\d+\n?\z/', $given) === 1) {
                $given = (int) $given;
            }
            if (!\is_int($given) || $given < 1 || $given > 256) {
                return 'workers must be an integer between 1 (one request at a time) and 256';
            }

            return $given;
        }
        $inherited = getenv(self::SERVE_WORKERS_ENV);
        if ($inherited === false || $inherited === '') {
            return self::SERVE_WORKERS;
        }
        // The built-in server ignores anything but an integer above 1 and serves one request at a time. It honours
        // "4\n" as 4, so `\n?\z` keeps what `$` accepted (greenhouse decisions/0624).
        if (preg_match('/\A\d+\n?\z/', $inherited) !== 1 || (int) $inherited < 2) {
            return self::SERVE_WORKERS_ENV . '=' . $inherited . ' is set in this environment, and the built-in server would ignore it and serve one request at a time — unset it, or pass workers (1 for one at a time)';
        }

        return (int) $inherited;
    }

    /**
     * The house explained structurally, in ONE call — every key always present.
     *
     * Live sessions were measured spending their first five to eight model calls ORIENTING:
     * `source_read` on plugin files, `contract_search` probes, reading an example plugin —
     * re-deriving every run what the house already knows about itself (greenhouse decisions/0183,
     * primitive #1). This is that aggregate, answered once.
     *
     * Each section is read from its ONE authoritative source, never a second index and never a
     * filesystem guess:
     *
     * - `app` — the config bag's `app.name`, the kernel's root, and {@see Foundation::answer()}
     *   verbatim, because FoundationOperations already owns that question;
     * - `plugins` — {@see Kernel::plugins()} as the kernel holds them, each named by its own
     *   `#[PluginMetadata]` (the same reading {@see self::pluginMetadata()} makes);
     * - `storage` — {@see EffectiveStorage}: the `storage` block of the config bag, the block
     *   {@see \Milpa\Data\RepositoryFactory} reads, or the fallback generated code applies when the
     *   bag declares none — the EFFECTIVE driver and where it points, which of the two it is, and
     *   whether it needs configuring; NEVER `storage.user` / `storage.password`, and a DSN stripped
     *   of any credential pair (greenhouse evidence/1109);
     * - `routes` — the table {@see Kernel::router()} actually holds. The router publishes no
     *   enumeration, so the table is read reflectively off the router itself rather than
     *   re-asking the plugins: a second derivation could drift from what the kernel serves;
     * - `events` — {@see Events::summary()}, the same fold `events:catalogue` prints, compact: the
     *   dispatcher, the counts, the names and the warnings — so the section counts what the APP
     *   declares (its emitters plus every installed package's manifest), not what this process
     *   happened to construct — or, when the dispatcher keeps no record, the same `ok:false` and
     *   reason the catalogue gives (greenhouse decisions/0228);
     * - `capabilities` — {@see Capabilities::answer()}, the exact answer the `capabilities`
     *   operation gives (CapabilityOperations' authority);
     * - `operations` — the names in {@see Operations::all()}, the catalogue's own registry;
     * - `sessionTools` — the session notebook's declared names ({@see SessionBookkeeping}),
     *   empty when this app stores no sessions, because offering them then would be the lie
     *   `herramientasDeLaSesion()` documents;
     * - `conventions` — the layout the devtools generators REALLY write to, cited from their
     *   code, not invented: `PluginGenerator` writes `{appDir}/Plugins/<Name>/<Name>.php`,
     *   `EntityGenerator` `{appDir}/Plugins/<Name>/Entities/`, `ControllerGenerator`
     *   `{appDir}/Plugins/<Name>/Controllers/` (appDir is `src` under the runtime flavor), and
     *   the config seam is `config/`.
     *
     * No kernel is a fail-closed verdict in words, `operation:contract`'s own idiom (H-GATE-1).
     *
     * @return array<string, mixed>
     */
    public function houseContext(): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return [
                'ok' => false,
                'error' => 'this app has no kernel, so there is no booted house to explain yet',
            ];
        }

        $root = $kernel->root();
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $config = $config instanceof Config ? $config : null;

        $plugins = [];
        $booted = $kernel->bootedPluginNames();
        foreach ($kernel->plugins() as $plugin) {
            $attributes = (new \ReflectionClass($plugin))->getAttributes(PluginMetadata::class);
            $meta = $attributes === [] ? null : $attributes[0]->newInstance();

            // AS THE KERNEL BOOTS THEM: `plugins()` also carries the vetoed ones, and a plugin
            // whose `boot()` never ran contributes no tools, no routes and no commands — a row
            // for it would describe a house that does not exist ({@see self::pluginMetadata()}
            // reads the same distinction for the architecture summary). A configured plugin
            // without metadata cannot have booted at all: the kernel refuses it before boot.
            if ($meta === null || !\in_array($meta->name, $booted, true)) {
                continue;
            }

            $row = [
                'class' => $plugin::class,
                'name' => $meta->name,
            ];
            $provides = [];
            foreach ($meta->provides as $entry) {
                $id = \is_string($entry) ? $entry : ($entry['id'] ?? null);
                if (\is_string($id) && $id !== '') {
                    $provides[] = $id;
                }
            }
            if ($provides !== []) {
                $row['provides'] = $provides;
            }
            if ($meta->aliases !== []) {
                $row['aliases'] = $meta->aliases;
            }
            $plugins[] = $row;
        }

        $table = (new \ReflectionProperty(Router::class, 'routes'))->getValue($kernel->router());
        $paths = [];
        foreach (\is_array($table) ? $table : [] as $route) {
            if ($route instanceof Route) {
                $paths[] = $route->path;
            }
        }

        $names = array_map(
            static fn (Operation $operation): string => $operation->name,
            Operations::all($kernel, $root),
        );

        // A synthetic id is enough to ENUMERATE, `herramientasDeLaSesion()`'s own reasoning:
        // the notebook's names do not depend on which session it is.
        $store = $this->sessions();
        $sessionTools = $store === null ? [] : array_map(
            static fn (Operation $operation): string => $operation->name,
            ($this->sessionBookkeeping($store, '·enumerando·'))->operations(),
        );

        $appName = $config?->get('app.name');

        $skillNames = array_map(static fn (Skill $s): string => $s->name, $this->skillsOf($root)->all());
        $componentRows = (new \Milpa\AppRuntime\Web\ComponentDeclarations($this->container))->catalogue()->components;
        $componentNames = array_map(static fn (array $row): string => (string) ($row['name'] ?? ''), $componentRows);
        $readings = $this->container->has(\Milpa\AppRuntime\Web\HouseReadings::class)
            ? $this->container->get(\Milpa\AppRuntime\Web\HouseReadings::class)
            : null;
        $readingNames = $readings instanceof \Milpa\AppRuntime\Web\HouseReadings
            ? array_map(static fn (array $r): string => $r['name'], $readings->catalogue())
            : [];
        $httpConfigPath = $root . '/config/http.php';
        $httpConfig = is_file($httpConfigPath) ? @include $httpConfigPath : null;
        $httpMiddlewareCount = \is_array($httpConfig) && \is_array($httpConfig['middleware'] ?? null)
            ? \count($httpConfig['middleware'])
            : 0;

        return [
            'ok' => true,
            'app' => [
                'name' => \is_string($appName) && $appName !== '' ? $appName : basename($root),
                'root' => $root,
                'foundation' => Foundation::answer($root),
            ],
            'plugins' => $plugins,
            'storage' => EffectiveStorage::of($config?->get('storage')),
            'routes' => ['count' => \count($paths), 'paths' => $paths],
            'surfaces' => Surfaces::declared(ScreenStore::fromConfig(\is_array($live = $config?->get('live')) ? $live : [], $root)),
            'events' => Events::summary($this->container),
            'capabilities' => Capabilities::answer(),
            'operations' => ['count' => \count($names), 'names' => $names],
            'sessionTools' => $sessionTools,
            'skills' => ['count' => \count($skillNames), 'names' => $skillNames],
            'components' => ['count' => \count($componentNames), 'names' => $componentNames],
            'readings' => $readingNames,
            'http' => ['configPresent' => is_file($httpConfigPath), 'middlewareCount' => $httpMiddlewareCount],
            'tooling' => [
                'phpstan' => is_file($root . '/phpstan.neon') || is_file($root . '/phpstan.neon.dist'),
                'phpunit' => is_file($root . '/phpunit.xml') || is_file($root . '/phpunit.xml.dist'),
            ],
            'proposals' => (new \Milpa\AppRuntime\Proposals\ProposalStore($root))->summary(),
            'conventions' => [
                'plugins' => 'src/Plugins/<Name>/<Name>.php',
                'entities' => 'src/Plugins/<Name>/Entities',
                'controllers' => 'src/Plugins/<Name>/Controllers',
                'config' => 'config/',
            ],
        ];
    }

    /**
     * The CLI's answer prompt for a parked session: it speaks the question's language and names the options the
     * question carries — `yes|no` since greenhouse decisions/0518; a question an older house parked still shows its
     * own «sí|no», and the house still reads that answer.
     */
    private static function answerHint(string $sessionId, \Milpa\Agent\PendingQuestion $question): string
    {
        // SIGNED (greenhouse decisions/0522): an unsigned call changes nothing that lasts, and an answer does.
        // A question that names the bytes its answer covers is read before it is answered, and the answer names them
        // (greenhouse decisions/0633).
        $fact = json_decode((string) $question->why, true);
        $digest = \is_array($fact) && \is_string($fact['digest'] ?? null) ? $fact['digest'] : null;

        return ($digest === null ? '' : 'read what it lands with: ' . Capabilities::cli() . 'agent:show --session=' . $sessionId . ' — then ')
            . 'answer with: ' . Capabilities::cli() . 'agent:answer --session=' . $sessionId
            . ' --answer=<' . implode('|', $question->options ?: ['your answer']) . '>'
            . ($digest === null ? '' : ' --digest=' . $digest) . ' --sign';
    }

    /**
     * La pregunta parqueada, como la lee una SUPERFICIE (greenhouse decisions/0254).
     *
     * Tiene nombre propio porque es lo único que una superficie con botones necesita, y porque el `hint`
     * de junto es de la CLI: dice cómo contestar *donde no hay dónde teclear*. Una sala que sí tiene
     * dónde estaba mostrando esa línea de terminal, por no existir esto.
     *
     * Las `options` las propone el agente —es quien sabe qué bifurcaciones tiene enfrente— y `reason` es
     * el código ESTABLE (`permission`, `signature`, `target_not_named`), no la prosa: una proyección que
     * quiera contar pausas por motivo no debería tener que parsear un texto que se traduce.
     *
     * @return array{id: string, text: string, options: list<string>, why: string|null, reason: string|null, expires_at: string|null}
     */
    private static function preguntaPausada(PendingQuestion $pregunta): array
    {
        return [
            'id' => $pregunta->id,
            'text' => $pregunta->question,
            'options' => $pregunta->options,
            'why' => $pregunta->why,
            'reason' => $pregunta->reason,
            'expires_at' => $pregunta->expiresAt,
        ];
    }

    /**
     * Add only the effect declarations carried by the channel that produced these tools.
     *
     * The registry's flat definition cannot distinguish an omitted boolean from `false`: both are
     * stored as `false`. Operations do preserve the declaration that was projected, so their tools
     * can honestly publish both boolean values and the profile they carry. A tool registered through
     * another path has no such provenance here. For that tool, `true` is still evidence because it
     * cannot be the registry default; `false` is not, and the missing declaration is named in
     * `cannotSay` rather than turned into a reassuring answer nobody gave.
     *
     * @param list<Operation> $declarations the exact operations selected by {@see toolsOfThisApp()}
     *
     * @return list<array<string, mixed>>
     */
    private function catalogueTools(ToolRegistry $registry, array $declarations): array
    {
        /** @var array<string, Operation|null> $byTool */
        $byTool = [];
        foreach ($declarations as $operation) {
            $name = McpProjector::toolName($operation->name);
            // Two operation names can normalize to one MCP name. That collision carries no honest
            // answer about which declaration produced the registered tool, so keep it unknown.
            $byTool[$name] = \array_key_exists($name, $byTool) ? null : $operation;
        }

        $tools = [];
        foreach ($registry->getToolSummaries() as $tool) {
            $name = (string) $tool['name'];
            $definition = $registry->getDefinition($name);
            $operation = $byTool[$name] ?? null;
            $cannotSay = [];

            if ($operation instanceof Operation && $definition !== null) {
                $tool['mutating'] = $definition->mutating;
                $tool['requiresConfirmation'] = $definition->requiresConfirmation;
            } else {
                if ($definition?->mutating === true) {
                    $tool['mutating'] = true;
                } else {
                    $cannotSay[] = 'mutating';
                }

                if ($definition?->requiresConfirmation === true) {
                    $tool['requiresConfirmation'] = true;
                } else {
                    $cannotSay[] = 'requiresConfirmation';
                }
            }

            if ($operation?->effects !== null) {
                $tool['effects'] = $operation->effects->toArray();
            } else {
                $cannotSay[] = 'effects';
            }

            if ($cannotSay !== []) {
                $tool['cannotSay'] = $cannotSay;
            }
            $tools[] = $tool;
        }

        return $tools;
    }

    /**
     * Las herramientas que SÓLO existen dentro de una sesión, ensambladas en UN solo lugar.
     *
     * `plan`, `todo` y las cuatro de delegación son cierres atados a una sesión concreta: el id se
     * captura, no se le pide al modelo. Vivían armadas únicamente dentro de `run()`, así que el
     * catálogo —que corre sin sesión— nunca las veía y reportaba seis de menos sin decirlo.
     *
     * El corredor del hijo NO se pasa aquí: quien sólo quiere el catálogo necesita la FORMA de esas
     * operaciones, no su ejecución. Se le da un corredor que revienta si alguien lo llama, porque un
     * corredor de mentiras que devuelve algo plausible sería peor que uno que falta.
     *
     * @return list<object>
     */
    private function herramientasDeLaSesion(SessionStore $store, string $sessionId, ?\Closure $corredor = null): array
    {
        // Un id sintético alcanza para ENUMERAR: los nombres y esquemas no dependen de qué sesión
        // sea. Lo que no se hace nunca es meterlas al catálogo como si la app las ofreciera sin una.
        $id = $sessionId !== '' ? $sessionId : '·enumerando·';

        $ops = ($this->sessionBookkeeping($store, $id, $this->lastingCalls()))->operations();

        if (!class_exists(SubAgentSpawner::class)) {
            return $ops;
        }

        $spawner = new SubAgentSpawner(
            $store,
            $id,
            $corredor ?? static function (): array {
                throw new \LogicException('este spawner se armó para enumerar el catálogo, no para correr un hijo');
            },
            $this->presupuestoDelArbol(self::PASOS_POR_DEFECTO),
            prologue: fn (): ?string => $this->foundationArrow()?->teaching(),
            roles: $this->rolesRegistry(),
            skills: $this->skillsRegistryForSpawn(),
        );

        return [...$ops, $spawner->operation(), $spawner->resumeOperation(), $spawner->messageOperation(), $spawner->rolesOperation()];
    }

    /**
     * What to do when a launch grant names an act only a person's yes can admit (greenhouse decisions/0550).
     *
     * The grant stays refused — an operator does not pre-approve founding the house or reaching the registry before
     * the call exists (`LaunchGrants`, decisions/0177). What was missing was the way through: the same session asks
     * once, when the resident reaches the call, and a yes the person signs admits that call.
     */
    private static function withoutTheGrant(string $operation, string $sessionId): string
    {
        $tool = McpProjector::toolName($operation);

        return "run it without `{$operation}` in --grant: when the agent reaches «{$tool}» this session asks once, and a signed yes admits that call — "
            . Capabilities::cli() . 'agent:answer --session=' . $sessionId . ' --answer=yes --sign';
    }

    /**
     * The names a session of this app is offered — the app's declared operations as the catalogue spells them, and
     * the tools that exist only inside a session — or `null` when no kernel assembled a catalogue to read.
     *
     * The same two sources {@see catalogueFor()} lists, so an operator's flag is judged against what
     * `agent:catalogue` shows (greenhouse decisions/0550).
     */
    private function offeredTools(?SessionStore $store): ?OfferedTools
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return null;
        }

        $operaciones = [
            ...Operations::all($kernel, $kernel->root()),
            ...($store === null ? [] : $this->herramientasDeLaSesion($store, '')),
        ];

        return new OfferedTools(array_map(
            static fn (object $op): string => McpProjector::toolName((string) ($op->name ?? '')),
            $operaciones,
        ));
    }

    /**
     * What the house tells the model when its answer was the house's own voice (greenhouse decisions/0475).
     */
    public const HOUSE_VOICE_NUDGE = 'Your last reply repeated the runtime\'s own text — its quoted history or its consent '
        . 'question — instead of answering. That text is not yours. Continue the task from where it stands: call the '
        . 'next tool, or give your own answer.';

    /**
     * A turn whose final answer is the house's voice is resumed ONCE (greenhouse decisions/0475).
     *
     * Measured on the resident: two final answers in 149 sessions were the runtime's history envelope copied
     * verbatim, and one the consent question — sessions that ended without working. Removing the history's
     * data from the window cured the echo at +52% output and a blind regression (evidence/1010), so the context
     * stays and the echo is caught where it lands: not kept as the model's turn ({@see run()}), and the session
     * resumed once, telling the model why. Never with a question pending — that one is the human's — and never
     * twice: a second echo ends the turn with it in view.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function runUnlessItEchoes(array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        try {
            return $this->runAndGoOn($input, $context, $authority);
        } finally {
            // THE RUN IS OVER, whichever way it left — the lease it took says so (greenhouse decisions/0513 §3).
            $this->runLease?->release();
            $this->runLease = null;
        }
    }

    /**
     * AFTER A PAUSE FOR WINDOW OR FOR STEPS THE HOUSE GOES ON BY ITSELF, UNDER ITS WRITTEN CAP (greenhouse
     * decisions/0604, rule A; {@see HouseGoesOn}). The leg that follows is a whole leg of the same session — its
     * window folded as any leg's is, its ceiling what is left of the total — told by the house why it follows, and
     * recorded as the house's before it starts. The result is the last leg's, and says how often the house went on
     * and how many steps the invocation took in all.
     *
     * The pause is not an end: the leg that paused recorded no closure, and nothing of it is taken for one.
     *
     * EVERY STEP OF THE INVOCATION COUNTS, those of a turn the house resumed over an echo included (decisions/0475,
     * unchanged: that resume takes a leg's ceiling of its own). What the total bounds is the house going on.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function runAndGoOn(array $input, ?InvocationContext $context, ?ToolContext $authority): array
    {
        $spent = 0;
        $result = $this->runAndResumeAnEcho($input, $context, $authority, $spent);
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $config = $config instanceof Config ? $config : null;
        $times = 0;
        while (true) {
            $session = \is_string($result['session'] ?? null) ? $result['session'] : '';
            $store = $session === '' ? null : $this->sessionStore();
            $state = $store?->load($session);
            $left = $state === null ? null : HouseGoesOn::stepsLeft(
                $result,
                $state->mode,
                $state->question !== null,
                $input['steps'] ?? null,
                LegWindow::steps($input['steps'] ?? null, $state->mode, LegWindow::of($config)),
                $spent,
                $times,
                $config,
            );
            if ($left === null) {
                break;
            }
            $why = HouseGoesOn::pause($result);
            ++$times;
            $this->sessionEvents?->append(new \Milpa\EventStore\Event(
                streamId: SessionStore::PREFIX . $session,
                type: HouseGoesOn::EVENT,
                payload: ['after' => $why, 'steps_before' => $spent, 'steps_left' => $left, 'time' => $times, 'cap' => HouseGoesOn::cap($config), 'by' => 'house'],
                seq: $this->sessionEvents->nextSeq(),
            ));
            $before = $spent;
            $result = $this->run(['prompt' => HouseGoesOn::notice($why), 'session' => $session, 'steps' => $left], $context, $authority);
            $spent += \is_int($result['steps'] ?? null) ? $result['steps'] : 0;
            $result['wentOn'] = ['times' => $times, 'after' => $why, 'stepsBefore' => $before, 'stepsInAll' => $spent];
        }

        return $result;
    }

    /**
     * {@see runUnlessItEchoes()} without the lease's release: the run, and the one resume an echo earns. `$spent`
     * gains the steps of every run it made.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function runAndResumeAnEcho(array $input, ?InvocationContext $context, ?ToolContext $authority, int &$spent): array
    {
        $result = $this->run($input, $context, $authority);
        $spent += \is_int($result['steps'] ?? null) ? $result['steps'] : 0;
        $session = \is_string($result['session'] ?? null) ? $result['session'] : '';
        if ($session === '' || ! \is_string($result['answer'] ?? null) || ! self::isTheHouseVoice($result['answer'])
            || ($result['paused'] ?? false) === true || ($result['termination']['reason'] ?? null) !== 'final_answer'
        ) {
            return $result;
        }

        $again = $this->run(['prompt' => self::HOUSE_VOICE_NUDGE, 'session' => $session] + array_intersect_key($input, ['steps' => true]), $context, $authority);
        $spent += \is_int($again['steps'] ?? null) ? $again['steps'] : 0;
        $again['houseVoiceResumed'] = true;
        if (\is_string($again['answer'] ?? null) && self::isTheHouseVoice($again['answer'])) {
            $again['houseVoiceTwice'] = true;
        }

        return $again;
    }

    /**
     * Whether an answer is text only the house writes: the history envelope of a resumed window, or the
     * consent question. Read without the `🔧` the orchestrator prepends; a reply that merely MENTIONS either
     * inside its own prose is the model's, and stands.
     */
    public static function isTheHouseVoice(string $answer): bool
    {
        $said = ltrim(preg_replace('/^\x{1F527}\s*/u', '', ltrim($answer)) ?? $answer);

        // Both languages the consent question has been written in: sessions recorded before
        // greenhouse decisions/0514 still carry the Spanish one.
        return str_starts_with($said, 'Runtime history: quoted data')
            || (str_starts_with($said, 'The agent wants to ') && str_contains($said, 'Do you allow it in this session?'))
            || (str_starts_with($said, 'El agente quiere ') && str_contains($said, '¿Lo autorizas en esta sesión?'));
    }

    /** The lease on `$sessionId` for this process, under the house's root — or null when there is no house to hold it in. */
    private function leaseFor(string $sessionId): ?RunLease
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;

        return $kernel instanceof Kernel ? RunLease::take($kernel->root(), $sessionId) : null;
    }

    /**
     * Record the context window this leg obeys — the same composition its result reports (greenhouse decisions/0233,
     * 0236) — so a surface divides by the window the run used, never by a number of its own (decisions/0513 §5).
     * Through the raw store, like the closure verdict: the reducer skips a type it does not know.
     */
    private function recordWindow(string $sessionId): void
    {
        if ($this->sessionEvents === null) {
            return;
        }
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $window = AgentEndpoint::contextWindow($config instanceof Config ? $config : null);
        $this->sessionEvents->append(new \Milpa\EventStore\Event(
            streamId: SessionStore::PREFIX . $sessionId,
            type: self::WINDOW_COMPOSED,
            payload: [
                'tokens' => $window->tokens,
                'source' => $window->source->value,
                'declared' => $window->declared,
                'measured' => $window->measured,
            ],
            seq: $this->sessionEvents->nextSeq(),
        ));
    }

    /**
     * The line's refusal for a turn that continues someone else's session, or null (greenhouse decisions/0497) —
     * and, once the line passes, the leg ARMED to record its own death (decisions/0517).
     *
     * The check reads the session's opening event only: who opened it is all it asks. It used to fold the whole
     * session, and a session too big to read once died right here, before anything was armed, and left no
     * `session.run_terminated` (evidence/1045 §3). Arming BEFORE the check would let a caller the line refuses
     * get a termination written into someone else's session; arming after it, on the opening alone, lets the
     * first full read die on the record.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: false, error: string, hint: string}|null
     */
    private function holdTheLine(array $input, ?InvocationContext $context): ?array
    {
        $sessionId = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $store = $sessionId !== '' ? $this->sessions() : null;
        if ($store === null || $store->opening($sessionId) === null) {
            return null;
        }
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $refusal = SessionLine::refusal($store, $sessionId, $context, 'run', $kernel instanceof Kernel ? $kernel->root() : null);
        if ($refusal !== null) {
            return $refusal;
        }
        FatalTermination::arm(static function (array $termination) use ($store, $sessionId): void {
            $store->recordRunTermination($sessionId, $termination);
        });

        return null;
    }

    /**
     * Corre el bucle y devuelve lo que el agente contestó.
     *
     * The leg is disarmed on every way out (greenhouse decisions/0517): the line check arms the record of a
     * death as soon as it passes, and a leg that returns early — no key, no tools, a refused grant — must not
     * leave it armed for whatever the process does next.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, answer?: string, session?: string|null, steps?: int, tools?: int, error?: string, hint?: string, question?: array{id: string, text: string, options: list<string>, why: string|null, reason: string|null, expires_at: string|null}, paused?: bool, exhausted?: bool, contextExhausted?: bool, stalled?: bool, receipt?: array<string, mixed>, houseDebt?: bool, interrupted?: bool, termination?: array{reason: string, receipt: array<string, mixed>|null}, closure?: array<string, mixed>, answeredWithoutModel?: bool, closureSeq?: int}
     */
    private function run(array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        $previousProducers = $this->debtProducers;
        $this->debtProducers = [];
        try {
            return $this->leg($input, $context, $authority);
        } finally {
            $this->debtProducers = $previousProducers;
            FatalTermination::disarm();
        }
    }

    /**
     * One leg of the loop, armed from the line check on — see {@see self::run()}.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, answer?: string, session?: string|null, steps?: int, tools?: int, error?: string, hint?: string, question?: array{id: string, text: string, options: list<string>, why: string|null, reason: string|null, expires_at: string|null}, paused?: bool, exhausted?: bool, contextExhausted?: bool, stalled?: bool, receipt?: array<string, mixed>, houseDebt?: bool, interrupted?: bool, termination?: array{reason: string, receipt: array<string, mixed>|null}, closure?: array<string, mixed>, answeredWithoutModel?: bool, closureSeq?: int}
     */
    private function leg(array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        // WHO CALLED THE TURN, kept for the tools it runs (greenhouse evidence/0561): over HTTP the actor is
        // the passkey the door verified, and every effect the agent materialises on this turn is his.
        $this->contextoDeLaVuelta = $context;
        $this->toolAuthority = $authority;
        // THE ONE QUESTION, where a leg is made (greenhouse decisions/0615, the sixth review, 6-M4): in a house that
        // keeps a book of standing grants and does not judge them, none is made for a key that is not a person.
        $house = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $closed = $authority === null || !$house instanceof Kernel ? null : \Milpa\AppRuntime\Agent\PluginAuthoringPolicy::closedTo($this->container, $house->root(), $authority);
        if ($closed !== null) {
            return ['ok' => false, 'error' => $closed];
        }
        // THE LEG'S MEMORY IS THE HOUSE'S, declared before the first read of its session (greenhouse decisions/0511):
        // every surface that runs a leg passes here, and php.ini's 128 MB is where 1036's session died.
        $this->memoriaDeLaPierna = LegMemory::declare();
        if ($context?->channel === 'web' && $authority === null) {
            return ['ok' => false, 'error' => 'The web invocation did not carry tool authority. Upgrade milpa/console; a web caller cannot inherit the local wildcard.'];
        }
        $prompt = \is_string($input['prompt'] ?? null) ? trim($input['prompt']) : '';
        if ($prompt === '') {
            return ['ok' => false, 'error' => 'missing `prompt`: what you want it to do'];
        }

        // A TURN THAT CONTINUES A SESSION DECIDES ON IT (greenhouse decisions/0497): it spends the session's mode and
        // goal, and its tool calls land on the session's ledger. Over a channel that promises identity, only the
        // principal that opened it, or the line that enrolled its seat, sends it the next turn — judged first,
        // before the provider is even looked for. A session that does not exist yet has nobody to ask.
        $outsider = $this->holdTheLine($input, $context);
        if ($outsider !== null) {
            return $outsider;
        }

        if (!class_exists(AgentOrchestrator::class) || !class_exists(ToolRegistry::class)) {
            return [
                'ok' => false,
                'error' => 'esta app no tiene la superficie de agente instalada',
                'hint' => 'composer require milpa/ai-gateway milpa/tool-runtime',
            ];
        }

        $credencial = $this->credential();
        if ($credencial === null) {
            return [
                'ok' => false,
                'error' => 'no API key is configured, so there is no one to ask',
                'hint' => 'export ANTHROPIC_API_KEY or OPENAI_API_KEY for a public provider, or MILPA_AGENT_BASE_URL '
                    . '(and MILPA_AGENT_API_KEY if it asks for a key) for an endpoint of your own; then run it again',
            ];
        }

        [$proveedor, $llave, $modelo] = $credencial;

        // A SESSION THE HOUSE ALREADY VERIFIED DOES NOT PAY THE MODEL TO SAY SO AGAIN (greenhouse decisions/0529) —
        // judged after the line, so a stranger learns nothing about it, and before anything is recorded or sent. After
        // the key too: a leg with no one to ask returns without reading its session (decisions/0517).
        $closed = $this->answerAClosedSession($input);
        if ($closed !== null) {
            return $closed;
        }

        // THE LEG'S SHARE OF THE WINDOW (greenhouse decisions/0538): the history it inherits is composed — and the
        // summary it inherits is written — against a fifth of its input limit, and an AUTO leg takes its steps from
        // it. `null` when no window is known, and then every rule below is today's.
        $configDeLaPierna = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $pierna = LegWindow::of($configDeLaPierna instanceof Config ? $configDeLaPierna : null);
        $herencia = $pierna?->inheritedContext();
        $pasos = LegWindow::steps($input['steps'] ?? null, null, $pierna);

        // ── LAUNCH GRANTS (greenhouse evidence/0442) ────────────────────────────────────────────
        //
        // Parsed BEFORE anything mutates, and refused whole on the first malformed entry: accepting
        // the good half in silence would leave whoever typed it believing the whole brief landed —
        // the same doctrine `denyEffects` already enforces on an invented class.
        $grantsAsked = LaunchGrants::parse($input['grant'] ?? null);
        if (\is_string($grantsAsked)) {
            return [
                'ok' => false,
                'error' => $grantsAsked,
                'hint' => 'write grant entries as `op` or `op:key=value[;key2=value2]`, comma-separated',
            ];
        }

        // LA SESIÓN (P16.1). Sin `session`, esto sigue siendo lo que era: una pregunta con una
        // respuesta. Con ella, la conversación sobrevive al proceso — que es la diferencia entre un
        // agente al que se le pregunta algo y uno con el que se trabaja un rato.
        $store = $this->sessions();
        $sessionId = \is_string($input['session'] ?? null) ? trim($input['session']) : '';

        if ($store === null && array_intersect(['diagnostic', 'delivery', 'expectation', 'deliveryCandidate', 'deny', 'denyEffects', 'grant'], array_keys($input)) !== []) {
            return ['ok' => false, 'error' => 'Delivery, withdrawals and launch grants require a session store.'];
        }

        // Reject an unknown effect class before starting, resuming or changing a session.
        $unknownEffects = EffectClasses::unknownIn($input['denyEffects'] ?? null);
        if ($unknownEffects !== []) {
            return [
                'ok' => false,
                'error' => EffectClasses::refusal($unknownEffects),
                'hint' => 'name the tools with --deny instead, or use one of the classes above',
            ];
        }

        // A TOOL NAMED BY THE OPERATOR IS RESOLVED BEFORE ANYTHING STARTS (greenhouse decisions/0550): `--first` and
        // `--deny` take the terminal's spelling to the catalogue's. Only an OBLIGATION naming a tool the session is not
        // offered is refused here — nobody could meet it, and the table would never open.
        //
        // A WITHDRAWAL IS NOT REFUSED FOR NAMING WHAT IS NOT OFFERED YET (greenhouse decisions/0553). Withdrawing is
        // containment: a capability can be enabled mid-session (decisions/0226), and the withdrawal has to hold the
        // moment its tool appears. Refusing it — framework's `--deny=make` on a house whose devtools is not wired, in
        // 0.206.0 — told an operator to drop the containment to get the agent to run. It is recorded in the
        // catalogue's spelling, so the tool it names is withdrawn whenever it is offered.
        $this->ofrecidas = $this->offeredTools($store);
        $sinHerramienta = $this->ofrecidas?->refusal('first', $input['first'] ?? null);
        if ($sinHerramienta !== null) {
            return $sinHerramienta;
        }

        // SIN SESIÓN NO HAY CONTABILIDAD, Y SIN CONTABILIDAD EL PRIMER TURNO NO PUEDE PLANEAR.
        //
        // `plan` y `todo` se registran atadas a una sesión del almacén, así que una corrida sin
        // `--session` no las llevaba: 28 herramientas contra 34 — medido en el cable, greenhouse
        // evidence/0172. Y el prompt le pedía justamente ahí «escribe un plan ANTES de empezar»,
        // en el único turno donde `plan` no existía. El segundo turno ya la tenía, cuando el plan
        // que importaba ya no se escribió.
        //
        // Se acuña una. Rod, 2026-08-13: toda app debe traer `plan` y `todo`. El costo es que cada
        // corrida deja sesión en el almacén — y eso es lo que la vuelve inspeccionable con
        // `agent:sessions`, que existe para eso.
        if ($sessionId === '' && $store !== null) {
            $sessionId = 'run-' . date('md-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        }
        // Validate before any session mutation or provider call. Scope belongs to the caller,
        // never to answer prose or the arguments of the model's last evidence read.
        try {
            if (array_intersect(['expectation', 'deliveryCandidate'], array_keys($input)) !== [] && $this->sessionEvents === null) {
                throw new \RuntimeException('A delivery expectation or binding requires a durable session event store.');
            }
            // A run with a store always has a session id by here: an empty one was given a name above.
            $rows = $store !== null ? $store->stream($sessionId) : [];
            $reportTask = \Milpa\AppRuntime\Agent\ReportTaskContract::read($rows, $sessionId);
            if ($this->callerReportTask !== null) {
                if ($store === null || $this->sessionEvents === null || !$this->orchestratorAdmitsAnswerJudge()) {
                    throw new \RuntimeException('report_task_requires_store_and_judge');
                }
                if ($this->callerReportTask->session !== $sessionId) {
                    throw new \InvalidArgumentException('report_task_foreign_session');
                }
                if (array_intersect(['diagnostic', 'delivery', 'expectation', 'deliveryCandidate'], array_keys($input)) !== []) {
                    throw new \InvalidArgumentException('report_task_mixed_contract');
                }
                \Milpa\AppRuntime\Agent\ReportTaskContract::validate($rows, $this->callerReportTask);
            } elseif ($reportTask !== null) {
                throw new \InvalidArgumentException('report_task_requires_host_entry');
            }
            $diagnostic = DiagnosticContract::read($rows, $sessionId);
            $diagnosticAsked = array_key_exists('diagnostic', $input) ? DiagnosticContract::validate($rows, $sessionId, $input['diagnostic']) : null;
            if ($diagnostic !== null || $diagnosticAsked !== null) {
                if ($this->sessionEvents === null || !$this->orchestratorAdmitsAnswerJudge()) {
                    throw new \RuntimeException('A diagnostic requires a durable event store and an answer-judge capable gateway.');
                }
                if (array_intersect(['delivery', 'expectation', 'deliveryCandidate'], array_keys($input)) !== []) {
                    throw new \InvalidArgumentException('Use a separate session for diagnosis and work delivery.');
                }
                $criterion = $diagnosticAsked ?? $diagnostic['criterion'];
                if (isset($criterion['output'])) {
                    if (!$this->diagnosticOutputAvailable()) {
                        throw new \RuntimeException('Diagnostic output requires a structured-output gateway and a format-aware agent intake.');
                    }
                    // Validate effective provider support before any session change or model call.
                    (new LlmService($llave, $modelo, $proveedor))->withStructuredOutput(DiagnosticContract::outputFormat($criterion));
                }
            }
            $expectation = DeliveryExpectation::read($rows, $sessionId);
            $expectedAsked = array_key_exists('expectation', $input) ? DeliveryExpectation::validate($rows, $sessionId, $input['expectation']) : null;
            $candidateAsked = null;
            if (array_key_exists('deliveryCandidate', $input)) {
                if (!is_string($input['deliveryCandidate']) || !preg_match('/^w[a-f0-9]{12,32}$/D', $input['deliveryCandidate'])) {
                    throw new \InvalidArgumentException('deliveryCandidate requires a native workspace identifier.');
                }
                $candidateAsked = $input['deliveryCandidate'];
                $candidateRoot = \Milpa\AppRuntime\Support\AppRoot::of($this->container, 'agent');
                DeliveryScope::forCandidate($candidateRoot, $rows, $sessionId, $candidateAsked);
            }
            if (array_key_exists('delivery', $input) && ($expectation !== null || $expectedAsked !== null || $candidateAsked !== null)) {
                throw new \InvalidArgumentException('Use expectation and deliveryCandidate, or a complete legacy delivery; do not mix them.');
            }
            $deliveryAsked = array_key_exists('delivery', $input) ? DeliveryScope::parse($input['delivery']) : null;
            $delivery = DeliveryScope::read($rows, $sessionId);
            if ($deliveryAsked !== null && ($store === null || $this->sessionEvents === null)) {
                throw new \RuntimeException('A delivery declaration requires a durable session event store.');
            }
            if ($deliveryAsked !== null && $delivery !== null && $deliveryAsked !== $delivery['scope']) {
                throw new \InvalidArgumentException('The delivery scope is immutable; use a new session for another delivery.');
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $historial = [];
        /** @var list<array{role: string, content: string, class: string}>|null $declaredWindow */
        $declaredWindow = null;

        if ($sessionId !== '' && $store !== null) {
            // CADUCAR ANTES DE MIRAR. Una pregunta vencida deja la sesión sin poder correr para
            // siempre —`isRunnable()` es falso mientras haya pregunta— así que sin esta línea la
            // sesión olvidada no queda pausada: queda muerta y nadie lo declara ([Q-P19-B]).
            //
            // Va aquí y no en un cron porque el momento en que importa es éste: cuando alguien
            // vuelve a la sesión. Un barrido nocturno mataría sesiones que nadie estaba mirando, y
            // dejaría vivas las que sí — al revés de lo que hace falta.
            $store->expireIfDue($sessionId, new \DateTimeImmutable());

            $sesion = $store->load($sessionId);
            // `ask` cuando no se dice: una sesión que empieza pidiendo permiso enseña qué va a hacer
            // antes de hacerlo, y quien la mira sube el modo cuando ya vio de qué se trata. El default
            // contrario —empezar en `auto`— pediría confianza antes de haberla ganado.
            $modo = AutonomyMode::tryFrom(\is_string($input['mode'] ?? null) ? $input['mode'] : '');

            if ($sesion === null) {
                // Se abre con el primer prompt como objetivo: continuar una sesión que no existe es
                // empezarla, y negarse obligaría a dos comandos para lo que es una intención.
                // WHO STARTED IT rides the opening event (greenhouse evidence/0561): the caller of this turn,
                // read from its invocation — the passkey over HTTP, the operator at a terminal, nobody else.
                $store->start($sessionId, $prompt, $modo ?? AutonomyMode::Ask, by: ObservedExecutor::fromContext($this->contextoDeLaVuelta)->principal);
                $declaredWindow = $store->load($sessionId)?->classifiedWindow($herencia);
            } elseif ($sesion->question === null && $sesion->endedBecause === null && $sesion->pausedSequence !== null) {
                // A SEQUENCE PAUSED HERE HOLDS THE SESSION, and that is not an ending (greenhouse decisions/0550). The
                // agent's `recipe_apply` runs its recipe in this very session; when a step asks, the session waits on
                // the sequence, and this said «already ended: » with nothing after the colon. It says what holds it
                // and the line that resumes it; the agent's legs continue once the sequence settles.
                $kernelDeLaPausa = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;

                return [
                    'ok' => false,
                    'error' => "session «{$sessionId}» is held by the sequence «{$sesion->pausedSequence->sequenceId}», paused at step "
                        . ($sesion->pausedSequence->nextIndex + 1) . ' of ' . \count($sesion->pausedSequence->steps)
                        . ': it resumes before the agent continues',
                    'hint' => RecipeOperations::resumeLine(
                        $kernelDeLaPausa instanceof Kernel ? $kernelDeLaPausa->root() : (getcwd() ?: '.'),
                        $sessionId,
                        $sesion->pausedSequence->sequenceId,
                    ),
                ];
            } elseif (!$sesion->isRunnable()) {
                // Una sesión con una pregunta abierta o ya terminada NO se sigue por accidente: se
                // contesta o se abre otra. Seguirla sería contestar por el humano que no contestó.
                return [
                    'ok' => false,
                    'error' => $sesion->question !== null
                        ? "session «{$sessionId}» is waiting for an answer: {$sesion->question->question}"
                        : "session «{$sessionId}» already ended: {$sesion->endedBecause}",
                    'hint' => $sesion->question !== null
                        ? 'answer it and run this again'
                        : 'use another --session to start a new one',
                ];
            } else {
                // `window()` y no `turns`: si ya hubo compactación, esto es el resumen más lo reciente.
                // El stream conserva todo; lo que se acorta es lo que se le manda al modelo.
                $historial = $sesion->window($herencia);

                // Un `--mode` sobre una sesión viva la cambia, y queda apendado. Es explícito: alguien
                // lo tecleó. Lo que NO se hace es cambiarlo en silencio cuando no se dijo nada — el
                // modo es de la sesión, no del comando, y heredar el default de cada invocación
                // devolvería a `ask` una sesión que alguien puso en `auto` a propósito.
                if ($modo !== null && $modo !== $sesion->mode) {
                    $store->setMode($sessionId, $modo);
                }

                // COMPACTAR ANTES DE PREGUNTAR (P16.2), no después. Después sería descubrir que la
                // ventana no cabía cuando el proveedor ya la rechazó — y una sesión larga se muere
                // exactamente ahí, a la mitad, con trabajo hecho que conviene no repetir.
                $compactado = $this->compactor()->compactIfNeeded($store, $sesion);
                if ($compactado !== null) {
                    // Se relee: la ventana cambió, y mandar la vieja habría hecho el trabajo de
                    // compactar sin cobrar el beneficio.
                    $sesion = $store->load($sessionId);
                }

                $historial = $sesion?->window($herencia) ?? $historial;
                $declaredWindow = $sesion?->classifiedWindow($herencia);
            }

            if ($this->callerReportTask !== null) {
                \Milpa\AppRuntime\Agent\ReportTaskContract::record($this->sessionEvents, $this->callerReportTask, ObservedExecutor::fromContext($context));
            }

            if ($diagnosticAsked !== null) {
                DiagnosticContract::record($this->sessionEvents, $sessionId, $diagnosticAsked, ObservedExecutor::fromContext($context));
            }

            if ($expectedAsked !== null) {
                DeliveryExpectation::record($this->sessionEvents, $sessionId, $expectedAsked, ObservedExecutor::fromContext($context));
            }
            if ($candidateAsked !== null) {
                DeliveryScope::recordCandidate($this->sessionEvents, $sessionId, $candidateRoot, $candidateAsked, ObservedExecutor::fromContext($context));
            }

            if ($deliveryAsked !== null && $delivery === null) {
                DeliveryScope::record($this->sessionEvents, $sessionId, $deliveryAsked, ObservedExecutor::fromContext($context));
            }

            // ── SEED THE LAUNCH GRANTS, before the gate reads the session ───────────────────
            //
            // It must land HERE: the decisions snapshot and the gate below fold the session as it
            // stands, so consent seeded after them would exist in the stream and govern nothing
            // until the next turn. Judged against the live catalogue and refused whole when an
            // entry cannot be judged or demands a signature — never narrowed in silence.
            if ($grantsAsked !== []) {
                $kernelDeGrants = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
                if (!$kernelDeGrants instanceof Kernel) {
                    return ['ok' => false, 'error' => 'a grant needs the app catalogue to be judged against, and this app exposes none'];
                }
                $sembrado = (new LaunchGrants())->seed(
                    $store,
                    $sessionId,
                    $grantsAsked,
                    Operations::all($kernelDeGrants, $kernelDeGrants->root()),
                    // WHO CONFERS IT: whoever called the turn, observed now and written once — the same
                    // reading `governedExecutor()` makes for who materialises effects; the terminal
                    // only when a terminal called (greenhouse evidence/0561).
                    ObservedExecutor::fromContext($this->contextoDeLaVuelta)->principal
                        ?? Principal::fromTerminal(getenv('USER') ?: null, gethostname() ?: null),
                );
                if (isset($sembrado['error'])) {
                    return [
                        'ok' => false,
                        'error' => (string) $sembrado['error'],
                        ...(isset($sembrado['signatureClass']) ? ['hint' => self::withoutTheGrant($sembrado['signatureClass'], $sessionId)] : []),
                    ];
                }
            }

            // Both representations come from the same immutable Session. Capture them before the
            // current prompt becomes a turn: the gateway adds that prompt separately, so claiming it
            // as part of this declaration would say Session::window() composed something it did not.
            // THE PROCESS SAYS IT IS RUNNING THIS SESSION before the turn it runs is recorded, so no reader ever sees
            // the turn without the lease beside it (greenhouse decisions/0513 §3).
            $this->runLease ??= $this->leaseFor($sessionId);
            $store->recordTurn($sessionId, 'user', $prompt);
            // AND THE WINDOW IT OBEYS, where a surface reads it instead of guessing one (greenhouse decisions/0513 §5).
            $this->recordWindow($sessionId);
            // AN AUTO LEG TAKES ITS STEPS FROM THE WINDOW (greenhouse decisions/0538 §1) — read once the mode of THIS
            // call has landed, so `--mode=auto` on a `continue` derives like a session born in auto. A typed
            // `--steps` still wins.
            $pasos = LegWindow::steps($input['steps'] ?? null, $store->load($sessionId)?->mode, $pierna);
        }

        // A GRANT WITH NO SESSION WOULD BE A MASTER KEY. The consent lives in the session — it is
        // what scopes it — so without one there is nowhere to record it and nothing to bind it to.
        // Same refusal shape as `deny`: silently ignoring it would be worse than lacking it.
        if ($grantsAsked !== [] && ($sessionId === '' || $store === null)) {
            return [
                'ok' => false,
                'error' => 'a grant cannot be seeded without a session: the consent lives in the session',
                'hint' => 'add --session=<id> and run it again',
            ];
        }

        // LA COMPUERTA (P16.4/P16.5) y LAS HERRAMIENTAS DE LA SESIÓN (P16.3). Las dos sólo con sesión:
        // pedir permiso sin sesión sería pedirlo sin dónde apuntarlo, y ofrecer un `plan` sin dónde
        // guardarlo sería peor — el modelo lo llamaría, lo vería contestar «ok», y seguiría creyendo
        // que dejó un plan.
        // `--first=plan,todo` — the tools that must run before anything else proceeds.
        $runFirst = $this->standingObligation($input['first'] ?? null, $sessionId, $store);

        // AND IT IS TOLD, at the FRONT of the brief — both halves, or neither works.
        //
        // Measured here before the experiment that needed it: with the gate alone, the agent takes
        // ONE step, meets «`plugins_list` does not proceed yet: `plan` runs first», and stops. One
        // step, zero tools, and never a plan. A fact without its sentence is not an obligation but a
        // wall the agent lacks any reason to climb.
        //
        // `SubAgentSpawner` already carried this in writing —«the fact changes the world; the
        // sentence tells it why»— and it goes FIRST rather than appended for a measured reason: hung
        // at the end it pushed the brief's last stage away from the tail, and 4 of 8 runs lost the
        // fifth stage. Position is a mechanism (Q-P20-E), not formatting.
        if ($runFirst !== []) {
            $prompt = 'Before anything else, run: ' . implode(', ', $runFirst)
                . ". Until then none of your other calls proceed.\n\n" . $prompt;
        }

        $compuerta = null;
        $contabilidad = [];
        /** @var list<array<string, mixed>> $decisionesDeSesion cada sí, con la operación y los argumentos que el humano vio */
        $decisionesDeSesion = [];
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if ($sessionId !== '' && $store !== null && $kernel instanceof Kernel) {
            $viva = $store->load($sessionId);
            if ($viva !== null) {
                // THE APP'S DECLARED POLICY, so the gate can read the composed ceiling of a call —
                // its owner's authority and its certified descents (greenhouse decisions/0058). Null
                // when the app declares none, and then the gate decides by the flag as it always did.
                $decisionesDeSesion = ContratoInstalado::arreglo($viva, 'decisions');
                // ONE BUILDER, so a collaborator cannot be forgotten in one gate and remembered in
                // another (greenhouse decisions/0058, 0059). It was: the pin's own method caught a
                // gate wired without policy or identity, so a session owned by a real signature never
                // saw its authority descend (evidence/0259). A unit test that builds the gate by hand
                // cannot catch a wiring the constructor makes optional — so the wiring lives in ONE
                // place, `nuevaCompuerta`, and both the main session and the sub-agent pass through
                // it. What varies — the session, the human's petition, the ordering obligation —
                // travels as an argument; everything else is the same producers for everyone.
                $compuerta = $this->nuevaCompuerta($store, $kernel, $viva, $prompt, $runFirst);
                $this->compuertaDeLaVuelta = $compuerta;
                // ATADAS a esta sesión: el id se captura, no se le pide al modelo. Uno que el modelo
                // pudiera nombrar es uno que puede errar, y escribirle el plan a otra sesión no es una
                // equivocación recuperable — quien la lea mañana verá un plan que su agente no escribió.
                $contabilidad = ($this->sessionBookkeeping($store, $sessionId, $this->lastingCalls()))->operations();

                // LA DELEGACIÓN (Q-P19-P). El hijo es una sesión con `parentId` corriendo por los
                // MISMOS rieles: mismo orquestador, misma compuerta —que ya pide el techo del linaje
                // en cada llamada—, mismo almacén. El catálogo del hijo sale de su propia
                // contabilidad SIN spawn: profundidad 1 por construcción, y el presupuesto del árbol
                // (§5.4) queda diferido con esa misma decisión a la vista.
                $presupuestoDelArbol = $this->presupuestoDelArbol($pasos);
                $spawner = new SubAgentSpawner(
                    $store,
                    $sessionId,
                    function (
                        string $encargo,
                        string $hijoId,
                        array $historialHijo,
                        array $primeroHijo = [],
                        array $declaredWindowHijo = [],
                    ) use ($store, $kernel, $pasos, $proveedor, $llave, $modelo, $presupuestoDelArbol): array {
                        $hijo = $store->load($hijoId);
                        if ($hijo === null) {
                            return ['answer' => 'the child session could not be opened', 'steps' => 0, 'termination' => RunEnd::Blocked->value];
                        }

                        // The SAME builder as the main session (greenhouse decisions/0059): the
                        // child's intent contract compares against ITS petition — what the parent
                        // asked is, to the child, what the human is to the parent — and its ordering
                        // obligation governs only the turn that spawns it. Everything else, the arrow
                        // and the composed-ceiling producers included, is what the main gate gets,
                        // because delegation is not a tunnel.
                        $compuertaHijo = $this->nuevaCompuerta($store, $kernel, $hijo, $encargo, $primeroHijo);
                        // THE CHILD GETS THE CHANNEL AND NOTHING ELSE FROM THE SPAWNER.
                        //
                        // A `SubAgentSpawner` is built with ITS id as the subject and only
                        // `messageOperation()` is taken: it can talk to whoever delegated to it, and
                        // still has no `agent_spawn` — depth 1 comes from the list, not from a check.
                        //
                        // Without this a child could only say something when it FINISHED. A scout
                        // that found the answer on step two had to run to the end for anyone to hear.
                        $canalDelHijo = new SubAgentSpawner(
                            $store,
                            $hijoId,
                            // The child does not delegate, so this closure is never called. It is
                            // explicit rather than `null` because the signature requires it, and an
                            // exception here would tell the truth if anyone ever handed it `spawn`.
                            static fn (): array => throw new \LogicException('a sub-agent does not delegate: depth 1 by construction'),
                        );

                        $registroHijo = $this->toolsOfThisApp(
                            [
                                ...($this->sessionBookkeeping($store, $hijoId, $this->lastingCalls()))->operations(),
                                $canalDelHijo->messageOperation(),
                            ],
                            registroPropio: true,
                        );
                        if ($registroHijo === null) {
                            return ['answer' => 'this app exposed no operation as a tool', 'steps' => 0, 'termination' => RunEnd::Blocked->value];
                        }

                        $vistosHijo = 0;

                        // EL HISTORIAL LO DECIDE EL SPAWNER, no este cableado: vacío al spawnear
                        // (§5.1, el contexto fresco es la razón de ser) y la ventana del hijo al
                        // retomar (Q-P19-Q, retomar no es re-spawnear).
                        // EL TECHO DEL HIJO SALE DEL FONDO: el suyo, o lo que quede si es menos. La
                        // negativa por fondo agotado ya la dio el spawner antes de llegar aquí, así
                        // que esto sólo recorta al último hijo que todavía alcanza a trabajar.
                        // The observer is created inside ask(), so its session and declaration must
                        // follow the nested call and then return to the parent. Leaving parent state
                        // here would append the child's intake to the wrong stream; reloading later
                        // would classify a different window from the one the spawner supplied.
                        $parentIntakeSession = $this->intakeSession;
                        $parentDeclaredWindow = $this->declaredWindow;
                        $parentPromptSession = $this->promptSession;
                        $this->intakeSession = $hijoId;
                        $this->declaredWindow = $declaredWindowHijo;
                        // The child's prompt speaks for the CHILD's session: its brief is its goal,
                        // and its mode is its own (decisions/0202) — never the parent's.
                        $this->promptSession = $store->load($hijoId);

                        try {
                            $respuestaHijo = $this->ask(
                                $encargo,
                                $presupuestoDelArbol?->techoParaElSiguiente($pasos) ?? $pasos,
                                $registroHijo,
                                $proveedor,
                                $llave,
                                $modelo,
                                function () use (&$vistosHijo): void {
                                    ++$vistosHijo;
                                },
                                $historialHijo,
                                $compuertaHijo,
                                // LA MESA DEL HIJO, que antes iba en `null` y por eso una opción retirada
                                // no salía de su catálogo. Es lo que vuelve ejecutable el `deny` de
                                // `agent_spawn`: sin ella, prohibirle una herramienta sería otra frase
                                // más — y Q-P20-G midió cuánto valen las frases (0/8).
                                new SessionOptionTable($store, $hijoId),
                                $compuertaHijo,
                                $this->tableroDePlan($hijoId, $store),
                            );
                        } finally {
                            $this->intakeSession = $parentIntakeSession;
                            $this->declaredWindow = $parentDeclaredWindow;
                            $this->promptSession = $parentPromptSession;
                            // THE CHILD'S OWN TERMINATION FACT. The parent's is appended by run()'s
                            // finally, and a child never passes through run() — it enters ask() from
                            // here. So until now the only record of how a child's run ended was the
                            // assistant turn the spawner wrote with the runtime's notice in it, which
                            // is exactly the channel that must hold model prose only. The typed fact
                            // goes first, for every attempt that reached ask — exceptional exits
                            // included, the same rule the parent follows.
                            if ($this->sessionEvents !== null) {
                                $this->sessionEvents->append(new \Milpa\EventStore\Event(
                                    streamId: SessionStore::PREFIX . $hijoId,
                                    type: 'session.run_terminated',
                                    payload: $this->terminationObservation(),
                                    seq: $this->sessionEvents->nextSeq(),
                                ));
                            }
                        }

                        // HOW IT ENDED travels with WHAT IT SAID, so the spawner can keep a runtime
                        // outcome out of the assistant channel exactly as the parent loop does. Read
                        // right after ask(), whose finally set it to THIS child's termination; the
                        // parent re-sets its own when its loop ends. Null when the gateway did not
                        // observe one — the spawner then keeps its previous behaviour.
                        return ['answer' => $respuestaHijo, 'steps' => $vistosHijo, 'termination' => $this->runTermination?->reason->value];
                    },
                    $presupuestoDelArbol,
                    // THE CHILD IS BORN KNOWING (decisions/0007): the unearned transition's
                    // teaching, derived at spawn time from the same judge as the refusal and the
                    // frontier, prepended to every errand where the goal is COMPOSED — the first
                    // wiring of this arm went through runChild and never reached the recorded
                    // goal, which is what the child's window derives from. Caught by rental v5:
                    // zero taught briefs in three runs (the arm was inert).
                    prologue: fn (): ?string => $this->foundationArrow()?->teaching(),
                    roles: $this->rolesRegistry(),
                    skills: $this->skillsRegistryForSpawn(),
                );
                $contabilidad[] = $spawner->operation();
                $contabilidad[] = $spawner->resumeOperation();

                // THE CHANNEL, in BOTH catalogues — which is why it is not in the set the child is
                // denied along with `agent_spawn`.
                //
                // A child without `agent_message` can only speak when it finishes: a scout that found
                // the answer on step two would have to run to the end for anyone to hear about it.
                // Depth is still 1 — the child never receives `spawn` — and talking is not delegating.
                //
                // Who may talk to whom is decided by the operation, reading filiation from the
                // stream, not by this list: here it is only offered.
                $contabilidad[] = $spawner->messageOperation();

                // AND THE CATALOGUE OF SPECIALISTS. It is read-only and it is what turns «delegate to
                // the reviewer» from a guess into a lookup: an unknown name becomes a correction
                // rather than a dead end.
                $contabilidad[] = $spawner->rolesOperation();
            }
        }

        // ── EL SEGUNDO JUICIO, SI ESTA APP LO PIDE ──────────────────────────────────────────────
        //
        // `agent.secondOpinion` en `config/app.php` enlista las herramientas que ameritan un segundo
        // lector. Sin esa lista no se envuelve nada y el comportamiento es el de hoy: esto se apila,
        // no reemplaza. Q-P19-D está pre-registrada para medir si sirve, y puede refutarse.
        //
        // Va DESPUÉS de construir la compuerta de sesión y envolviéndola, nunca en su lugar: el piso
        // sintáctico decide primero y su `no` no se apela. Un verificador que pudiera revertirlo sería
        // una vía de escape con forma de mejora.
        // LA MESA DE ESTA SESIÓN. Es la misma autoridad para las dos puntas: quien retira una opción y
        // quien dice cuáles quedan. Separarlas daría dos verdades sobre lo mismo, y este repositorio ya
        // pagó ese precio cuatro veces con los comparadores de capacidad (Q-P17).
        //
        // Sin sesión no hay mesa: retirar una opción sin dónde apuntarlo sería un cambio que no
        // sobrevive al proceso, y el agente volvería a encontrarla enfrente al paso siguiente.
        // ── `deny` FOR WHOEVER RUNS THE AGENT, NOT ONLY FOR WHOEVER DELEGATES ───────────────────
        //
        // The mechanism was already complete — `SubAgentSpawner` withdraws options from the child's
        // table — but only a delegating parent could reach it. Somebody wanting to run a contained
        // reviewer by hand had no way to: all that was left was asking in prose, which is precisely
        // what this house measured does not govern (Q-P20-G: the obligation arrives 8/8 and is obeyed
        // 0/8; withdrawing the option redirects 16/16). Containment was a property of delegation
        // rather than of the system.
        //
        // Same withdrawal, same table, same record in the stream. What changes is who may ask for it.
        // The CLI hands `--deny=a,b,c` over as a string; a programmatic call hands over the list. Either way it is
        // written down in the catalogue's spelling, so what is withdrawn is what the model is offered (0550).
        $asked = $input['deny'] ?? null;
        $denied = $this->ofrecidas?->canonical($asked) ?? OfferedTools::listed($asked);

        // ── AND THE SAME WITHDRAWAL BY EFFECT CLASS, WHICH IS THE ONE THAT DOES NOT LEAK ────────
        //
        // Q-P20-P measured what a list of names is worth. With five tools withdrawn by name, three of
        // three runs reached for `plugins.lock` — an operation that mutates and was not on the list.
        // Not once: 3/3. Take the named door away and the model goes for the one next to it.
        //
        //     Containment by name is worth exactly what the list is worth — and the list is written
        //     by somebody who has to remember everything.
        //
        // «Withdraw what mutates» is not something anyone forgets. It resolves against the LIVE
        // catalogue rather than against a list somebody maintains, so an operation added tomorrow is
        // covered the day it exists.
        //
        // UNKNOWN COUNTS AS DENIED, and that is the invariant that closes the leak rather than
        // narrowing it: an operation that never declared its effects is treated as carrying the
        // ceiling of the dimension. The opposite reading — unknown means harmless — turns every
        // undeclared operation into the next `plugins.lock`.
        //
        // The session bookkeeping is exempt, and not by exception: it arrives through `$extra`, never
        // through the catalogue this resolves against. `plan` and `todo` declare `mutating: true` and
        // it is true — they append — but their effect is confined to this session's log. Taking the
        // notebook away from a contained agent does not make it safer, it makes it illegible.
        // Effect class names were validated before any session mutation above.

        $undeclared = 0;
        $catalogue = 0;
        foreach ($this->operationsMatchingEffects($input['denyEffects'] ?? null, $undeclared, $catalogue) as $tool) {
            $denied[] = $tool;
        }
        $denied = array_values(array_unique($denied));

        // AND IF THAT LEAVES NOTHING, SAY SO INSTEAD OF HANDING BACK A MUTE AGENT.
        //
        // Measured 2026-08-05, and it is the failure mode this flag ships with: on a catalogue where
        // nothing declared its effects every operation ceilings at `Unknown`, and `Unknown` is on the
        // deny side by construction — so «withdraw what mutates» withdraws EVERYTHING, reads
        // included. On a fixture running published packages that was 25 of 25.
        //
        // The withdrawal is NOT softened: unknown never reduces controls, and an `Unknown` waved
        // through is the next `plugins.lock`. What changes is that the cause gets named. An agent
        // that comes back empty because nobody classified the catalogue looks exactly like a broken
        // agent, and whoever typed the flag would go looking anywhere but at the real reason.
        if ($denied !== [] && $catalogue > 0 && \count($denied) >= $catalogue) {
            return [
                'ok' => false,
                'error' => "containing by effect class withdrew the whole catalogue ({$catalogue} operations)"
                    . ($undeclared > 0 ? ", {$undeclared} of them because they never declared their effects" : ''),
                'hint' => 'classify the catalogue, or name the tools with --deny instead',
            ];
        }

        // AN EXPLICIT `deny` IS NOT ENABLED BY AN APP-LEVEL SETTING.
        //
        // `agent.removeRefusedOptions` governs whether the SYSTEM withdraws an option the gate has
        // refused — an automatism an app may not want, and which ships off. Whoever types `--deny`
        // has already decided, and making that decision depend on an unrelated flag would render it
        // silently inert: exactly the case this house names as worse than not having the mechanism.
        //
        // `record-only` may not degrade it either: it is a laboratory value that records the
        // withdrawal and keeps offering the tool. Applied to an explicit prohibition it would be a
        // lie with a receipt.
        $table = $this->invocationOptionTable($store, $sessionId, $denied);

        if ($denied !== []) {
            if ($table === null || $store === null) {
                // REFUSE RATHER THAN PRETEND. Without a session there is nowhere to record the
                // withdrawal, so the prohibition would not survive the first step — and a `deny`
                // silently ignored is worse than none: whoever typed it walks away believing they
                // are contained.
                return [
                    'ok' => false,
                    'error' => 'a tool cannot be withdrawn without a session: the table lives in the session',
                    'hint' => 'add --session=<id> and run it again',
                ];
            }

            foreach ($denied as $tool) {
                $store->removeOption($sessionId, $tool, 'denied-by-operator', 'whoever ran this agent excluded it from the brief');
            }
            // AND IT IS TOLD, same as the child: the fact changes the world and the sentence tells it
            // why. A tool that vanishes without explanation leaves the agent spending steps hunting
            // for what is no longer there.
            $prompt .= "\n\nThese tools are not in your catalogue for this brief: "
                . implode(', ', $denied) . '. Do not look for them.';
        }

        // QUIÉN REGISTRA SE CAPTURA ANTES DE ENVOLVER, y esto es un arreglo, no un refinamiento.
        //
        // The gated calls used to deduce the recorder from the final gate (`$gate instanceof ToolCallRecorder`).
        // `SessionToolGate` implementa los dos papeles; `SecondOpinionGate` sólo juzga. Así que en
        // cuanto una app declaraba `agent.secondOpinion`, envolver la compuerta **apagaba el registro
        // de herramientas**: la sesión seguía apendando preguntas y turnos, y ni una sola
        // `session.tool_called`.
        //
        // Medido aquí el 2026-08-02 antes de correr nada: una corrida con el verificador puesto dio 8
        // pasos, trajo datos reales de tres herramientas de observación, y dejó CERO llamadas en el
        // stream. Como el stream es la evidencia con que se distingue «observó» de «contestó sin
        // mirar», ese cero se habría leído como el hallazgo — y es del instrumento.
        //
        // Registrar es papel del piso. Envolverlo para juzgar no se lo quita.
        $grabadora = $compuerta instanceof ToolCallRecorder ? $compuerta : null;

        $segundas = $this->segundaOpinion();
        if ($compuerta !== null && $segundas !== [] && class_exists(SecondOpinionGate::class)) {
            $juez = $this->llm();
            if ($juez !== null) {
                // CON UN LOGGER DE VERDAD. El gate promete que un juez caído «no calla», y sin esto
                // su warning iba a un NullLogger — o sea que callaba, y una corrida donde el juez no
                // pudo opinar se veía idéntica a una donde aprobó. En una terminal, stderr es donde
                // se ven las advertencias; en el laboratorio, es el `.err` de cada corrida.
                $compuerta = new SecondOpinionGate(
                    $compuerta,
                    $juez,
                    $prompt,
                    $segundas,
                    $this->alternativasObservables(),
                    logger: new StderrLogger(),
                    mesa: $table,
                );
            }
        }

        $veredictoCatalogo = $this->clasificarPeticion($prompt);
        $registry = $this->toolsOfThisApp($contabilidad, $veredictoCatalogo === 'reads');
        if ($registry === null) {
            return ['ok' => false, 'error' => 'this app exposed no operation as a tool'];
        }

        // THE REFUSAL SAYS WHO GRANTS IT (greenhouse decisions/0543). The scope check runs before the registry
        // (tool-runtime's GatedToolCalls asks the call policy first), so the policy itself answers in this seat's
        // session for the leg — and the house's own policy is put back when the leg ends.
        $restorePolicy = $this->seatThePolicy($registry, $store, $sessionId);

        // WHEN TRIALS ARE ON, the registry the model calls through runs a confined mutation in a
        // disposable copy instead of on the host — the SAME router the gate used to compose the call,
        // so the plan the gate judged is the plan the executor runs (greenhouse decisions/0069).
        $trialRouter = $this->trialRouter($kernel);
        if ($trialRouter !== null) {
            $registry = new TrialAwareRegistry(
                $registry,
                $trialRouter,
                Operations::all($kernel, $kernel->root()),
                $store,
                $sessionId !== '' ? $sessionId : null,
                fn (): ?ScreenDrafts => $this->container->has(ScreenDrafts::class) ? $this->container->get(ScreenDrafts::class) : null,
                // The judge of standing grants, handed over: what leaves this leg's process does not pass through
                // the house's boundary, and is not to ask its gate who judges it (greenhouse decisions/0615).
                \Milpa\AppRuntime\Agent\PluginAuthoringPolicy::judgeOf($kernel->container()),
            );
            // WORK IN THE DOMAIN RUNS IN THE HOUSE, NOT IN A COPY (greenhouse decisions/0588) — the SAME work layer
            // the gate judges the call with, so the plan the gate judged is the plan this registry runs.
            $work = $this->houseWork($kernel);
            if ($work !== null) {
                $registry->runsWorkInTheHouse($work, new ConfinedWork($kernel->root(), $trialRouter->runner(), \dirname(__DIR__, 2) . '/resources/work-run.php'));
            }
        }

        $vistos = 0;
        // EL VIGÍA MIRA EL TECLADO ENTRE PASOS, si la app registró uno. Sin él esto corre igual que
        // antes: una app sin terminal no tiene a quién preguntarle si quiere parar.
        $vigia = $this->container->has(StepWatcher::class) ? $this->container->get(StepWatcher::class) : null;
        $vigia = $vigia instanceof StepWatcher ? $vigia : null;

        $this->runTermination = null;
        // A LEG THAT DIES STILL SAYS SO (greenhouse decisions/0509 §6): a fatal error never reaches the `finally`
        // below, so a shutdown function records the termination instead while this run is armed.
        if ($sessionId !== '' && $store !== null) {
            FatalTermination::arm(static function (array $termination) use ($store, $sessionId): void {
                $store->recordRunTermination($sessionId, $termination);
            });
        }
        try {
            // Lo que ESTA sesión ya consintió, puesto donde `ask()` lo lee sin cambiar su firma:
            // `ask()` es protected y el esqueleto lo sobrescribe, así que crecerle parámetros lo rompe.
            $this->decisionesDeLaSesion = $decisionesDeSesion;
            // THE CATALOGUE THE INTENT CLAIMS ARE JUDGED BY (greenhouse decisions/0184): a confirmed
            // intent derives a grant only under its operation's DECLARED effect ceiling, and the
            // ceiling is a declaration of the catalogue. Captured here with the decisions, for the
            // same reason they are: `ask()` is protected and overridden, so nothing new may travel
            // in its signature. Empty when there is no kernel — and with no catalogue there is no
            // ceiling, so no intent claim mints anything: fail closed.
            $this->catalogueForIntentClaims = $kernel instanceof Kernel
                ? Operations::all($kernel, $kernel->root())
                : [];
            $this->sesionDeLosPermisos = $sessionId !== '' ? $sessionId : null;
            $this->intakeSession = $sessionId !== '' ? $sessionId : null;
            $this->declaredWindow = $declaredWindow;
            // Re-folded here, not reused from above: a `--mode` on this run appended after the first
            // load, and the prompt must speak for the mode the gate judges by (decisions/0202).
            $this->promptSession = $sessionId !== '' && $store !== null ? $store->load($sessionId) : null;

            $diagnosticRows = $store !== null ? $store->stream($sessionId) : [];
            $currentDiagnostic = DiagnosticContract::read($diagnosticRows, $sessionId);
            $beforeDiagnostic = $diagnosticRows === [] ? 0 : $diagnosticRows[array_key_last($diagnosticRows)]->seq;
            $currentReportTask = $this->callerReportTask === null ? null
                : \Milpa\AppRuntime\Agent\ReportTaskContract::read($diagnosticRows, $sessionId);

            $respuesta = $this->ask(
                $prompt,
                $pasos,
                $registry,
                $proveedor,
                $llave,
                $modelo,
                function () use (&$vistos, $vigia): void {
                    ++$vistos;
                    $vigia?->paso($vistos);
                },
                $historial,
                $compuerta,
                $table,
                $grabadora,
                $this->tableroDePlan($sessionId, $store),
            );
            if ($currentReportTask !== null && ($this->runTermination === null || $this->runTermination->reason === RunEnd::FinalAnswer)) {
                $judgments = array_values(array_filter($store->stream($sessionId), static fn ($event) =>
                    $event->seq > $beforeDiagnostic && $event->type === \Milpa\AppRuntime\Agent\SessionReportTaskJudge::EVENT));
                $verdict = $this->terminationObservation()['answerVerdict'] ?? null;
                if (count($judgments) !== 1 || ($verdict['status'] ?? null) !== 'accepted'
                    || $judgments[0]->payload !== ['candidate' => $respuesta, 'verdict' => $verdict]
                    || ($verdict['candidateSha256'] ?? null) !== hash('sha256', $respuesta)
                    || ($verdict['evidence']['criterionSha256'] ?? null) !== $currentReportTask['sha256']) {
                    throw new \RuntimeException('report_task_missing_current_judgment');
                }
            }
            if ($currentDiagnostic !== null && ($this->runTermination === null || $this->runTermination->reason === RunEnd::FinalAnswer)) {
                $judgments = array_values(array_filter($store->stream($sessionId), static fn ($e) =>
                    $e->seq > $beforeDiagnostic && $e->type === SessionDiagnosticJudge::EVENT));
                $verdict = $this->terminationObservation()['answerVerdict'] ?? null;
                if (count($judgments) !== 1 || ($verdict['status'] ?? null) !== 'accepted'
                    || $judgments[0]->payload !== ['candidate' => $respuesta, 'verdict' => $verdict]
                    || ($verdict['candidateSha256'] ?? null) !== hash('sha256', $respuesta)
                    || ($verdict['evidence']['criterionSha256'] ?? null) !== $currentDiagnostic['sha256']) {
                    throw new \RuntimeException('The diagnostic has no current native answer judgment.');
                }
            }

        } catch (RunInterrupted $e) {
            // THE EXCEPTION IS THE PROOF (greenhouse decisions/0466): an orchestrator that does not report
            // its own termination left the fact as `unknown`, while the interruption was never in doubt.
            if ($this->runTermination === null || $this->runTermination->reason !== RunEnd::Interrupted) {
                $this->runTermination = new RunTermination(RunEnd::Interrupted, null);
            }
            // INTERRUMPIR NO ES FALLAR. El trabajo hecho hasta aquí ya está en el stream —cada llamada
            // se apenda al ocurrir— así que la sesión sigue viva y retomable. Decirlo como error
            // sugeriría que hay algo que arreglar, y lo que hay es una decisión del humano.
            return [
                'ok' => true,
                'answer' => 'The run was interrupted.',
                'interrupted' => true,
                'termination' => $this->terminationObservation(),
                'steps' => $vistos,
                'tools' => \count($registry->getToolDefinitions()),
                // B1 (evidence/0091): the WRITE above requires a store and the report did not, so
                // an app holding a session id without `milpa/agent` reported a session nobody
                // wrote. A result that names what it did not do teaches its reader a false fact.
                'session' => ($sessionId !== '' && $store !== null) ? $sessionId : null,
                'hint' => 'tell it what changed and ask it to continue',
            ];
        } catch (OutputTruncatedException $e) {
            // Earlier effects and usage remain in the session; this incomplete message is not
            // a final answer and cannot acquire a closure verdict (greenhouse decision 0334).
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'truncated' => true,
                'termination' => $this->terminationObservation(),
                'provider' => $e->provider,
                'outputLimit' => $e->maxTokens,
                'stopReason' => $e->stopReason,
                'session' => ($sessionId !== '' && $store !== null) ? $sessionId : null,
            ];
        } catch (\Throwable $e) {
            // El motivo se devuelve tal cual: viene del proveedor —una llave inválida, un modelo que
            // no existe, la red— y quien lo lee necesita esa frase, no una reformulación.
            $fallo = ['ok' => false, 'error' => $e->getMessage(), 'termination' => $this->terminationObservation()];
            $pista = $this->endpointKeyHint($e);

            return $pista === null ? $fallo : $fallo + ['hint' => $pista];
        } finally {
            $restorePolicy();
            FatalTermination::disarm();
            // One observation for each attempt that reached ask, including exceptional exits.
            // The host's pending question remains independent of the producer's return cause.
            //
            // THE STORE WRITES IT, because the store is the one writer that always reaches the session's
            // log (greenhouse decisions/0466). A host that registers its own store without exposing the
            // event log used to lose this fact — and with the assistant-voice line gone (0996), an
            // interrupted run left no trace at all.
            if ($sessionId !== '' && $store !== null) {
                $store->recordRunTermination($sessionId, $this->terminationObservation());
            }
        }

        // Only model-authored prose belongs in the assistant channel. Step exhaustion, a progress
        // stall, a gate refusal and a context pause are runtime outcomes already recorded by the
        // typed session.run_terminated fact (and questions have their own structured event). When
        // those strings were appended as assistant turns, a resumed local model learned them as its
        // own previous answer and repeated the error instead of continuing the work. Unknown keeps
        // the pre-termination-seam behavior for an older gateway; HOUSE_DEBT is deliberately model
        // authored and its full declaration remains the audit source for the bounded debt signal.
        if ($sessionId !== '' && $store !== null
            && ($this->runTermination === null || \in_array(
                $this->runTermination->reason,
                [RunEnd::FinalAnswer, RunEnd::HouseDebt],
                true,
            ))
            // The house's own voice is not kept as the model's turn: kept, it would teach the next window
            // that this is what the model said — the mechanism that produced the echo (decisions/0475).
            && ! self::isTheHouseVoice($respuesta)) {
            // THE MODEL'S OWN ANSWER IS REDACTED TOO (greenhouse decisions/0608). A secret the model voices in its
            // answer — the exact value, however it came to hold it — is taken out of what the stream keeps and of
            // what a surface hands back, by the same exact-value redaction that runs on a tool's result. A
            // transformed value still passes: this is the last line, not the boundary (evidence/1170).
            $store->recordTurn($sessionId, 'assistant', $this->redactedAnswer($respuesta));
        }

        // THE QUESTION THE ANSWER PUT IN PROSE, ASKED BY THE HOUSE (greenhouse decisions/0473). A final
        // answer that names a still-living trial of this session is the promotion question; the gate is
        // asked exactly that, and pauses — or not — as it would for the call. Read below like any pause.
        if ($this->runTermination?->reason === RunEnd::FinalAnswer && $this->compuertaDeLaVuelta !== null) {
            $this->compuertaDeLaVuelta->askWhatTheAnswerNames($respuesta);
        }
        $this->compuertaDeLaVuelta = null;

        $resultado = [
            'ok' => true,
            'answer' => $this->redactedAnswer($respuesta),
            'termination' => $this->terminationObservation(),
            'steps' => $vistos,
            'tools' => \count($registry->getToolDefinitions()),
        ];

        $answerVerdict = $this->terminationObservation()['answerVerdict'] ?? null;
        if ($answerVerdict !== null) {
            $resultado['diagnostic'] = $answerVerdict;
            $resultado['answerAccepted'] = $answerVerdict['status'] === 'accepted';
        }

        // THE REAL TOKEN COST, from the provider's own numbers — never an estimate (greenhouse
        // decisions/0192). Each `session.model_returned` fact carries the usage the provider spoke
        // ({@see SessionEvent::ModelReturned}); the total is their sum, the context in play is the last
        // call's prompt tokens. A surface that shows a token bar can now show a counted figure, not a guess.
        // Read from THIS session's recorded facts (like the closure verdict below), not re-measured.
        if ($sessionId !== '' && $this->sessionEvents !== null) {
            $tokensTotales = 0;
            $tokensDeContexto = 0;
            $huboCosto = false;
            foreach ($this->sessionEvents->replay(SessionStore::PREFIX . $sessionId) as $ev) {
                if ($ev->type !== SessionEvent::ModelReturned->value) {
                    continue;
                }
                $usage = \is_array($ev->payload['usage'] ?? null) ? $ev->payload['usage'] : [];
                if ($usage === []) {
                    // The provider spoke no usage on this turn — it says nothing about cost, so it adds
                    // nothing. Only a turn that carried usage lets us report a figure at all (below).
                    continue;
                }
                $tokensTotales += (int) ($usage['total_tokens'] ?? 0);
                $tokensDeContexto = (int) ($usage['prompt_tokens'] ?? $tokensDeContexto);
                $huboCosto = true;
            }
            // Absent, not zero: a provider that never reported usage leaves the figure UNsaid, and a surface
            // must be able to tell «no lo dijo» from «costó cero» (the same distinction ModelReturned keeps).
            if ($huboCosto) {
                $resultado['tokens'] = $tokensTotales;
                $resultado['contextTokens'] = $tokensDeContexto;
            }
        }

        // WHERE THE WINDOW CAME FROM, SAID AND NOT SUPPOSED (greenhouse decisions/0233, point 4).
        //
        // `contextTokens` above is the context IN PLAY — the last call's prompt tokens, straight from
        // the provider's usage. It is NOT the window, and relabelling it would have been a lie: the
        // keys below are the window that BOUNDS it, so a surface can say «12,340 of 32,768» and, when
        // the two sources disagreed, why the ceiling is what it is. A human who declared 100,000 and
        // finds the run compacting at 32,768 must see that the PROVIDER said so, rather than wonder
        // whether their configuration was read at all.
        //
        // Reported OUTSIDE the usage block on purpose: the window is known whether or not the provider
        // spoke a single token of usage, and gating it on cost would hide it exactly on the turns where
        // the budget is hardest to explain. Asking costs nothing extra here — `AgentEndpoint` memoises
        // the question, and this run already asked it when it built the orchestrator.
        $configuracion = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        /** @var ContextWindow $ventana */
        $ventana = AgentEndpoint::contextWindow($configuracion instanceof Config ? $configuracion : null);
        $resultado['contextWindow'] = $ventana->tokens;
        $resultado['contextWindowSource'] = $ventana->source->value;
        $resultado['contextWindowCouldNotAsk'] = $ventana->couldNotAsk();
        // AND THE TWO NUMBERS THAT PRODUCED IT — the winner alone does not answer the question above
        // (greenhouse decisions/0236). `contextWindowSource` names WHO won; a human who declared
        // 100,000 and reads «tightened by the provider» still cannot see WHAT they declared, and so
        // cannot tell a provider that clipped them from a configuration that was never read. Both are
        // reported, each `null` when that source did not speak, and neither of them governs anything:
        // `contextWindow` above is still the only figure the run obeys.
        $resultado['contextWindowDeclared'] = $ventana->declared;
        $resultado['contextWindowMeasured'] = $ventana->measured;
        // The output limit every call asked for and reserved, and who decided it (decisions/0514).
        $salida = AgentEndpoint::effectiveOutputTokens($configuracion instanceof Config ? $configuracion : null);
        $resultado['outputTokens'] = $salida['tokens'];
        $resultado['outputTokensSource'] = $salida['source'];
        // The memory the leg ran with: what the house declared, what the process had, what it got (decisions/0511).
        $resultado['memoryLimit'] = $this->memoriaDeLaPierna;

        if ($sessionId !== '') {
            $resultado['session'] = $sessionId;
        }

        // QUE LA VUELTA HAYA TERMINADO PAUSADA SE DICE, no se infiere.
        //
        // El texto de la pausa ES la pregunta, así que una superficie que además pinta el widget de la
        // pregunta la mostraba DOS VECES — una con la voz del agente y otra como pregunta. Y una
        // superficie no debería tener que adivinar por el contenido de una cadena en qué estado quedó
        // la sesión.
        //
        // El `hint` es de la CLI: dice cómo contestar donde no hay dónde teclear la respuesta. El TUI
        // lo ignora porque ahí sí lo hay. Antes esa línea viajaba dentro del texto y salía en las dos.
        //
        // Y LA PREGUNTA VIAJA ESTRUCTURADA, no sólo el `hint` (greenhouse decisions/0254). Una superficie
        // con botones necesita las OPCIONES —que propone el agente, porque es quien sabe qué bifurcaciones
        // tiene enfrente— y el porqué. Sin esto sólo quedaba el `hint`, así que el Desktop pintaba la línea
        // de la CLI en una pantalla donde sí hay dónde contestar: la instrucción equivocada para su medio.
        $pausada = $sessionId !== '' && $store !== null ? $store->load($sessionId) : null;
        if ($pausada?->question !== null) {
            $resultado['paused'] = true;
            $resultado['hint'] = self::answerHint($sessionId, $pausada->question);
            $resultado['question'] = self::preguntaPausada($pausada->question);
        }

        // The producer may return a natural final answer without calling any tool. That does not
        // satisfy an operator's standing --first obligation: the gate protects other tool calls,
        // while this branch protects the result shown to the caller. Keep the producer's exact
        // termination in the stream and its original text as a recorded turn; report the missing
        // action explicitly instead of presenting that text as completed work.
        if ($pausada !== null && $pausada->question === null && $pausada->runFirst !== []
            && $this->runTermination?->reason === RunEnd::FinalAnswer
        ) {
            $resultado['prerequisitePending'] = $pausada->runFirst;
            $resultado['incomplete'] = true;
            $resultado['answer'] = 'The model stopped before running the required first tool: '
                . implode(', ', $pausada->runFirst) . '.';
            $resultado['hint'] = 'Continue the same session; the first-tool obligation remains in force.';
        }

        // AGOTAR EL TECHO NO ES CONTESTAR. Se nombra para que la superficie no lo pinte como respuesta.
        if ($this->runTermination !== null && $this->runTermination->reason === RunEnd::StepsExhausted) {
            $resultado['exhausted'] = true;
            $resultado['answer'] = 'The run ran out of steps before it finished.';
            $resultado['hint'] = 'ask it to continue, or give it more steps with `--steps`';
        }

        // Read the current producer's typed value, keeping older gateways compatible. A local
        // between-step budget pause is neither a human question nor evidence of completed work.
        if ($this->runTermination !== null && $this->runTermination->reason->value === 'context_budget_exhausted') {
            $resultado['contextExhausted'] = true;
            $resultado['answer'] = 'The leg reached its context budget before another request.';
            $resultado['hint'] = 'Continue the same session under a finite total request budget; the task remains unfinished.';
        }

        // The producer supplies the cause and receipt directly; answer text can quote a sentinel.
        if ($this->runTermination !== null && $this->runTermination->reason === RunEnd::ProgressStalled) {
            $resultado['stalled'] = true;
            if ($this->runTermination->receipt !== null) {
                $resultado['receipt'] = $this->runTermination->receipt;
            }
            $resultado['answer'] = 'The leg ended without semantic progress: the house put the '
                . 'forced choice in front of the model and it took none of the options.';
            $resultado['hint'] = 'read the receipt, then re-run with a narrower brief — or take the blocked decision yourself';
        }

        // A DECLARED FRAMEWORK GAP BECOMES A DEBT SIGNAL (greenhouse decisions/0185): the model
        // faced the forced choice and named the blocker as the house's own plumbing. The signal
        // carries a DIGEST — the first line, bounded by the emitter — never the raw prose: the
        // full declaration is already in the stream as the assistant turn recorded above. The
        // answer still surfaces verbatim; recording an observation must not rewrite what was said.
        // A DEBT OVER A SCOPE THE PANEL GRANTS IS NOT THE HOUSE'S (greenhouse decisions/0543). The frontier
        // holds the seat's refusal open for a person; the ledger does not get a framework gap for it, and the
        // surface says who grants it. Asked once, for the two ends that can wait on a grant.
        // The producer's typed value, as above: whether this end is the one just called «stalled».
        // A LEG THE HOUSE ENDED AT THE FRONTIER WAITS TOO (greenhouse evidence/1113): the refusal a person can lift
        // no longer goes back to the model, so the leg ends `tool_refused` on it — and says who it waits for.
        $stalled = \in_array($this->runTermination?->reason, [RunEnd::ProgressStalled, RunEnd::ToolRefused], true);
        $awaiting = $sessionId !== '' && \in_array($this->runTermination?->reason, [RunEnd::HouseDebt, RunEnd::ProgressStalled, RunEnd::ToolRefused], true)
            ? $this->grantableScopes($sessionId) : [];
        if ($awaiting !== []) {
            $resultado['awaiting_grant'] = $awaiting;
            if ($stalled) {
                // Waiting on a person is the answer the refusal asked for, not «none of the options» (evidence/1077).
                $resultado['answer'] = sprintf('The leg is waiting for a person to grant «%s».', implode('», «', $awaiting));
            }
            $resultado['hint'] = sprintf(
                'the leg is waiting for a grant: whoever enrolled this seat can grant «%s» in the panel (Agent → Decisions); then continue',
                implode('», «', $awaiting),
            );
        }
        // A PERSON'S SESSION HAS NO FRONTIER, AND ITS SURFACE IS TOLD SO AS DATA (greenhouse decisions/0609, I2). A seat's
        // leg says what it waits on; the leg of a session a person opened waits on nothing — nobody can grant to it —,
        // and her panel must tell her so without reading a sentence. So the result carries who opened it, the act that
        // works today, and each call of THIS turn that lacked a permission of a plugin. It grants nothing.
        $unseated = $sessionId === '' ? [] : $this->refusedToAPersonInThisTurn($sessionId);
        if ($unseated !== []) {
            $resultado['no_frontier'] = ['opened_by' => 'person', 'works' => 'seat_a_resident_and_grant', 'refused' => $unseated];
        }
        if ($sessionId !== '' && $awaiting === []
            && $this->runTermination !== null
            && $this->runTermination->reason === RunEnd::HouseDebt
        ) {
            $declaration = trim(substr(trim($respuesta), \strlen(AgentOrchestrator::HOUSE_DEBT_MARKER)));
            $firstLine = trim(strtok($declaration, "\n") ?: '');
            (new DebtSignal($this->sessionEvents, $sessionId))->emit(DebtSignal::FRAMEWORK_GAP, [
                'summary' => $firstLine,
            ]);
            $resultado['houseDebt'] = true;
        }

        // A current base-loop final answer and a question-free session are both required.
        // The cause only makes this observation eligible; recorded work still decides its verdict.
        // An exhausted epilogue is eligible too (greenhouse decisions/0489): the house opened it
        // BECAUSE it verified closure, so running out of it must not leave the leg without the
        // verdict — which stays the house's fact, never an answer the model gave.
        if ($pausada !== null && $pausada->question === null && $pausada->runFirst === []
            && $this->runTermination !== null
            && \in_array($this->runTermination->reason, [RunEnd::FinalAnswer, RunEnd::EpilogueExhausted], true)
        ) {
            $closure = $this->closureOfTheLegThatEnds($store, $pausada);
            $resultado['closure'] = $closure;
            if ($this->sessionEvents !== null) {
                ClosureVerdict::record($this->sessionEvents, $sessionId, $closure);
            }
        }

        // Que se haya compactado se DICE. Es lo único de esta operación que cambia en silencio lo que
        // el modelo ve, y una sesión que empieza a contestar distinto sin que nadie sepa por qué es
        // la clase de cosa que se depura durante una hora.
        if (isset($compactado)) {
            $resultado['compacted'] = true;
        }

        // Y EL VEREDICTO DEL CLASIFICADOR TAMBIÉN — por la misma razón exacta que `compacted`: es la
        // otra cosa que cambia en silencio lo que el modelo ve. Sin este campo, un catálogo completo
        // no distingue «el clasificador leyó CHANGES» de «el clasificador no contestó», y esa
        // confusión ya estuvo a punto de fabricar el resultado de una medición (Q-P19-J).
        if ($veredictoCatalogo !== 'off') {
            $resultado['classifier'] = $veredictoCatalogo;
        }

        return $resultado;
    }

    /**
     * Una vuelta del bucle: pregunta al modelo, deja que llame herramientas, devuelve la respuesta.
     *
     * Es un método aparte —y protegido— porque es la ÚNICA parte que sale a la red. Todo lo demás de
     * esta operación —qué falta, qué herramientas hay, qué forma tiene el resultado, qué pasa si el
     * proveedor truena— se puede probar sin llave y sin red sustituyendo esto. La alternativa era
     * dejar la mitad del archivo sin medir y enterarse en producción.
     *
     * @param callable():void                            $onStep
     * @param list<array{role: string, content: string}> $history  lo que ya se dijo en esta sesión —
     *                                                             vacío cuando no hay sesión, que es
     *                                                             como corría antes de P16.1
     * @param list<string>                               $permisos operaciones que ESTA sesión ya consintió
     */
    /**
     * LOS PERMISOS NO VIAJAN EN LA FIRMA DE `ask()`, y eso es compatibilidad, no estilo.
     *
     * `ask()` es `protected` y el esqueleto lo SOBRESCRIBE: agregarle parámetros rompió su override
     * con un fatal en cada corrida — «Declaration of … ::ask() must be compatible». Un punto de
     * extensión que viaja en `composer create-project` no puede crecer parámetros sin romper a quien
     * ya lo extendió, y esa lección la pagó v0.28.0.
     */
    /**
     * The ConsentGrants this session already collected — derived from its decisions by {@see SessionGrants},
     * the one derivation every door shares (greenhouse evidence/0561).
     *
     * @return list<ConsentGrant>
     */
    private function grantsDeLaSesion(): array
    {
        return SessionGrants::of($this->decisionesDeLaSesion, $this->sesionDeLosPermisos, new \DateTimeImmutable(), $this->catalogueForIntentClaims);
    }

    /** @var list<array<string, mixed>> lo que ESTA sesión ya decidió, con su hecho adentro */
    private array $decisionesDeLaSesion = [];

    /**
     * The app's declared catalogue, captured with the decisions so an intent claim can be judged by
     * its operation's declared ceiling (greenhouse decisions/0184). Empty means «no ceiling», which
     * derives nothing.
     *
     * @var list<Operation>
     */
    private array $catalogueForIntentClaims = [];

    private ?string $sesionDeLosPermisos = null;

    /** The invocation that called the current turn — who the tools it runs are executed by. */
    private ?InvocationContext $contextoDeLaVuelta = null;

    /** The authority passed with this turn; never reconstructed from attribution or ambient state. */
    private ?ToolContext $toolAuthority = null;

    private ?string $intakeSession = null;

    /**
     * The session whose goal and mode the system prompt speaks for (greenhouse decisions/0202).
     *
     * Captured PER RUN, not per leg: `run()` folds it once, after a `--mode` on that run has landed —
     * so the prompt describes the mode the gate will judge by, not the one the session woke up with —
     * and every leg of that run reads the same capture. The one swap is the sub-agent branch, which
     * points it at the child's session for the child's legs and restores the parent's after. Null
     * without a session. Held here rather than in `ask()`'s signature because `ask()` is protected
     * and overridden, so nothing new may travel there.
     */
    private ?Session $promptSession = null;

    /** @var (\Closure(string, list<array<string, mixed>>): string)|null */
    private ?\Closure $skillInstructionProjection = null;

    /** @var list<array{role: string, content: string, class: string}>|null */
    private ?array $declaredWindow = null;

    // THE ONE trial router for this invocation (greenhouse decisions/0069): built once, shared by the
    // gate and the trial-aware registry so «this call is confined» has a single source. `false` means
    // «not resolved yet», `null` means «resolved to none» — the leaf is off, or there is no sandbox.
    private TrialRouter|null|false $trialRouterMemo = false;

    /** The house's work layer for this invocation: `false` means «not resolved yet», `null` «this house runs no work in itself». */
    private HouseWork|null|false $houseWorkMemo = false;

    /**
     * Run the model with its governed tools and capture this run's producer observation.
     *
     * @phpstan-impure
     *
     * @param array<int, array<string, mixed>> $history the prior conversation
     */
    protected function ask(
        string $prompt,
        int $pasos,
        ToolRegistry $registry,
        string $proveedor,
        string $llave,
        string $modelo,
        callable $onStep,
        array $history = [],
        ?ToolCallGate $gate = null,
        ?OptionTable $mesa = null,
        ?ToolCallRecorder $recorder = null,
        ?PlanBoard $tablero = null,
    ): string {
        $argumentos = [
            $llave,
            $modelo,
            $proveedor,
            new NullLogger(),
            'baseUrl' => $this->baseUrl(),
            'extraHeaders' => $this->extraHeaders(),
            // LA ENTRADA DEL AGENTE, GRABADA DONDE SE SERIALIZA.
            //
            // Sin este cable el stream sigue guardando sólo lo que el agente HIZO, y `agent:observe`
            // reporta con toda razón que nadie observó lo que le DIERON — para siempre. Es el paso
            // que convierte dos extremos probados en una cadena.
            //
            // Sólo cuando hay sesión: una corrida sin sesión no tiene dónde apendar, y grabar en
            // ningún lado con tal de grabar sería peor que no grabar.
            'channelObserver' => $this->observadorDeEntrada(),
        ];

        // EL PULSO SÓLO SI EL LlmService LO ADMITE — degradar, no romper.
        //
        // `onStreamChunk` nació en una versión posterior de `milpa/ai-gateway`; pasarlo como
        // argumento con nombre a un constructor que no lo declara es un fatal, aunque el valor sea
        // null. Y ai-gateway es una capacidad OPCIONAL: esta app no puede fijar su versión. Así que
        // se le pregunta al constructor si lo acepta —una app con el ai-gateway viejo corre igual,
        // sin streaming; con el nuevo, el spinner late por chunk (greenhouse evidence/0307)—.
        if ($this->llmServiceAdmiteStreaming()) {
            // EL PULSO DEL MODELO, HONESTO. Con una superficie viva, late por cada trozo REAL que el
            // modelo escribe, para que su spinner avance por hecho —no por reloj— mientras el modelo
            // tiene la palabra. Sin superficie —un `coa agent` de script— `progresoDelModelo()`
            // devuelve null y el camino queda sin streaming, byte por byte como antes.
            $argumentos['onStreamChunk'] = $this->progresoDelModelo();
        }

        $modeloRemoto = new LlmService(...$argumentos);
        $cliente = $this->governedExecutor($registry, $gate, $recorder, $mesa);

        // EL PUENTE SE QUEDA CON EL CONTEXTO, y no se arma aquí.
        //
        // Antes esta capa ponía `consent.grants` una vez por corrida. Pero `PolicyGate` compara el
        // grant contra `consent.arguments` —los argumentos de LA LLAMADA que está juzgando— y esos
        // cambian en cada paso, así que un contexto puesto una sola vez nunca podía traerlos: iban
        // vacíos, y un grant sin argumentos cubría cualquier llamada cuyo nombre coincidiera.
        //
        // No era una regla con un hueco. Era una regla a la que nunca se le dio nada que comparar.
        // `ConsentBridge` lo pone por llamada, que es la única capa que sabe cuál es (decisions/0031).

        // EL PARÁMETRO SÓLO SE PASA CUANDO HAY TABLERO, y no es estilo: es defensa.
        //
        // `planBoard` llegó en `milpa/ai-gateway` 0.8. Este archivo viaja con `composer
        // create-project` y **convive con el vendor que su dueño tenga**, no con el que su manifiesto
        // pide; contra un 0.7 instalado, `planBoard: null` truena con «Unknown named parameter» en
        // CADA vuelta del agente — no cuando hay plan, siempre.
        //
        // El `conflict: milpa/ai-gateway <0.8` declara la exigencia; no la garantiza, porque nadie
        // obliga a correr `composer update`. Ya pasó una vez con `Operation::$namedTarget`, y el modo
        // de falla es el peor: un desajuste de versiones que se ve como un sistema roto.
        // The lazy toolbox is opt-in (agent.lazyTools). It serves tool schemas on demand instead of
        // inlining all of them — worth it for a small-context model, at one describe round-trip per tool.
        $configTB = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $lazyTools = ($configTB instanceof Config ? $configTB->get('agent.lazyTools') : null) === true;

        // THE PROGRESS PROBE (greenhouse decisions/0185), built from the SAME captured state the
        // grants and the intent catalogue already ride — `ask()` is protected and overridden, so
        // nothing new may travel in its signature. Non-null ONLY when the installed ai-gateway
        // declares the seam, so the branch below can pass the extra constructor argument safely.
        $sonda = $this->progressProbe();

        $orquestador = $this->orchestrator($modeloRemoto, $cliente, $pasos, $tablero, $lazyTools, $sonda);
        $this->playTheCallAPersonDecidedAbout($orquestador);
        $this->applyWhatTheHouseAdmitted($orquestador, $registry);

        // Only the base ask/run/getter chain proves what this return actually observed.
        // An override may return after another base run, or never run the producer at all.
        $proven = (new \ReflectionMethod($this, 'ask'))->getDeclaringClass()->getName() === self::class
            && (new \ReflectionObject($orquestador))->hasMethod('termination')
            && (new \ReflectionMethod($orquestador, 'run'))->getDeclaringClass()->getName() === AgentOrchestrator::class
            && (new \ReflectionMethod($orquestador, 'termination'))->getDeclaringClass()->getName() === AgentOrchestrator::class;
        $before = $proven ? $orquestador->termination() : null;
        try {
            $available = array_values(array_filter(array_column($cliente->getToolSummaries(), 'name'), 'is_string'));
            $this->skillInstructionProjection = null;
            $system = $this->systemPrompt($available, $this->promptSession);
            // WHAT THE OFFER LEFT OUT IS NAMED, ONCE PER LEG (greenhouse decisions/0601): the operations whose scopes
            // whoever runs this leg does not hold are not sent with their contracts — and are not hidden either. One
            // line, computed here and not per step: a value that moved would move the beginning of every request.
            $notOffered = ConsentBridge::namesNotOffered($cliente->notOfferedToThisCaller());
            $system .= $notOffered === '' ? '' : "\n\n" . $notOffered;
            // AND A CALL TO ONE OF THEM IS KEPT IN THE SESSION'S LOG (decided by Rod on 2026-10-08): the loop answers
            // such a call by itself and never asks the door, so the door asks the loop to tell it.
            $cliente->hearOfWhatIsTurnedAway($orquestador);
            if ($this->promptSession !== null && ($store = $this->sessions()) !== null) {
                $system .= "\n\n" . RunContext::section(
                    $store->stream($this->promptSession->id),
                    $this->promptSession->id,
                    $pasos,
                    $available,
                    $gate instanceof SessionToolGate ? $gate->recoveryContext($available) : ['active' => null, 'result_readers' => []],
                );
            }
            // WHAT GROWS RIDES AFTER THE CONVERSATION (greenhouse evidence/1111): the locators of the results
            // this leg records are re-projected on every call. At the end of the system prompt they moved the
            // text before the conversation on every step; where the installed gateway can send them after it,
            // they go there and the system prompt stays still for the whole leg.
            $referenceSession = $this->promptSession?->id;
            $referenceStore = $referenceSession === null ? null : $this->sessions();
            $referenceEvents = $referenceStore?->stream($referenceSession) ?? [];
            $referenceStart = $referenceEvents === [] ? 0 : max(array_map(static fn ($event): int => $event->seq, $referenceEvents));
            // AND WHAT THE SESSION LEFT HALF DONE RIDES THERE TOO (greenhouse decisions/0604, rule D): the operation
            // scaffolds that landed and that nothing has written since, read from the record on every call — so the
            // list is true inside the leg as at its start, and its shrinking does not move the system prompt.
            $lasting = $this->lastingCalls();
            \Milpa\AppRuntime\Agent\RecordedResultProjection::attach(
                $orquestador,
                $this->skillInstructionProjection,
                $referenceStore === null ? null : static function (array $names) use ($referenceStore, $referenceSession, $referenceStart, $lasting): string {
                    $stream = $referenceStore->stream($referenceSession);

                    return \Milpa\AppRuntime\Agent\RecordedResultReferences::section($stream, $referenceSession, $referenceStart, $names)
                        . \Milpa\AppRuntime\Agent\WhatStandsHalfDone::said($stream, $referenceStore, $referenceSession, $lasting);
                },
            );
            return $orquestador->run(
                $prompt,
                $system,
                $history,
                $onStep,
            );
        } finally {
            $after = $proven ? $orquestador->termination() : null;
            // A reused producer must have emitted a new observation in this call. Argument
            // construction can fail before run begins, leaving its earlier observation intact.
            $this->runTermination = $after !== $before ? $after : null;
            if ($this->runTermination?->reason->value === 'context_budget_exhausted' && $sonda !== null) {
                $sonda->recordContextPause();
            }
        }
    }

    /**
     * The one construction of the leg's orchestrator — the shape ladder, named.
     *
     * Five shapes, not one array: a named or positional argument an OLDER installed ai-gateway
     * does not declare throws «Unknown named parameter» / a broken construction on every turn
     * (the planBoard trap), and this file rides `composer create-project` — it lives with
     * whatever vendor its owner has, not with what its manifest asks for. So each newer
     * parameter only rides when its presence is proven:
     *
     *  - the FIFTH shape carries the app's declared context window into the orchestrator, so the
     *    gateway can bound each outgoing projection WITHIN a leg (greenhouse fixture series,
     *    run 8: the prompt climbed 21,917 → 31,536 of 32,768 in one leg, ~3k per step, because
     *    the WindowBudget governs BETWEEN legs and nothing governed the sum inside one). Taken
     *    only when a context is declared AND the installed orchestrator declares the parameter
     *    ({@see orchestratorAdmitsContextTokens()});
     *  - the fourth carries the probe — its non-null already proves ai-gateway >=0.16;
     *  - the remaining three are the historical ladder, byte-identical.
     *
     * No declared context resolves to 0 — unbounded, exactly the run before the parameter
     * existed. The value comes from the SAME resolver that hands the `Compactor` its
     * whole-window budget ({@see AgentEndpoint::contextTokens()}): one precedence, one owner.
     *
     * `protected` so a test can build it with fakes and verify what the wiring passed — the
     * {@see compactor()} precedent.
     */
    protected function orchestrator(
        LlmService $modeloRemoto,
        GatedToolCalls $cliente,
        int $pasos,
        ?PlanBoard $tablero,
        bool $lazyTools,
        ?SessionProgressProbe $sonda,
    ): AgentOrchestrator {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $contexto = AgentEndpoint::contextTokens($config instanceof Config ? $config : null) ?? 0;
        $thinking = AgentEndpoint::miniMaxThinking($config instanceof Config ? $config : null);
        if ($thinking !== null) {
            if (!$this->miniMaxThinkingAvailable()) {
                throw new \RuntimeException('Explicit MiniMax thinking requires a profile-aware gateway and agent intake.');
            }
            $modeloRemoto = $modeloRemoto->withMiniMaxThinking($thinking);
        }
        $reasoningEffort = AgentEndpoint::ollamaReasoningEffort($config instanceof Config ? $config : null);
        if ($reasoningEffort !== null) {
            if (!$this->ollamaReasoningEffortAvailable()) {
                throw new \RuntimeException('Explicit Ollama reasoning effort requires a profile-aware gateway.');
            }
            $modeloRemoto = $modeloRemoto->withOllamaReasoningEffort($reasoningEffort);
        }
        $openAiThinking = AgentEndpoint::openAiThinking($config instanceof Config ? $config : null);
        if ($openAiThinking !== null) {
            if (!$this->openAiThinkingAvailable()) {
                throw new \RuntimeException('Explicit OpenAI chat-template thinking requires a compatible gateway.');
            }
            $modeloRemoto = $modeloRemoto->withOpenAiThinking($openAiThinking);
        }
        $salida = AgentEndpoint::outputTokens($config instanceof Config ? $config : null);
        if ($salida !== null && (!$this->orchestratorAdmitsOutputTokens()
            || !property_exists(\Milpa\Agent\ModelCallIntake::class, 'outputBudget'))) {
            throw new \RuntimeException('Explicit output requires an output-budget-aware gateway and agent intake.');
        }
        // NOBODY DECLARED ONE: the house derives it from the window it governs by (greenhouse
        // decisions/0514) — only where it can be carried and recorded; elsewhere the gateway keeps
        // its default, as before.
        if ($salida === null && $contexto > 0 && $this->orchestratorAdmitsOutputTokens()
            && property_exists(\Milpa\Agent\ModelCallIntake::class, 'outputBudget')) {
            $salida = AgentEndpoint::derivedOutputTokens($config instanceof Config ? $config : null);
        }
        $outputArguments = $salida === null ? [] : ['outputTokens' => $salida];

        if ($this->callerReportTask !== null) {
            $store = $this->sessions();
            if ($store === null || $this->sessionEvents === null || $this->promptSession?->id !== $this->callerReportTask->session) {
                throw new \RuntimeException('report_task_factory_binding');
            }
            $rows = $store->stream($this->callerReportTask->session);
            $declared = \Milpa\AppRuntime\Agent\ReportTaskContract::read($rows, $this->callerReportTask->session);
            if ($declared === null || $declared['task'] !== $this->callerReportTask->toArray()) {
                throw new \RuntimeException('report_task_factory_declaration');
            }
            return new AgentOrchestrator(
                $modeloRemoto,
                $cliente,
                $pasos,
                new NullLogger(),
                null,
                $tablero,
                $lazyTools,
                $sonda,
                $contexto,
                ...['answerJudge' => new \Milpa\AppRuntime\Agent\SessionReportTaskJudge(
                    $this->sessionEvents,
                    $this->callerReportTask->session,
                    $rows[array_key_last($rows)]->seq
                ), ...$outputArguments]
            );
        }

        if ($this->promptSession !== null && ($store = $this->sessions()) !== null
            && ($diagnostic = DiagnosticContract::read($store->stream($this->promptSession->id), $this->promptSession->id)) !== null) {
            if ($this->sessionEvents === null || !$this->orchestratorAdmitsAnswerJudge()) {
                throw new \RuntimeException('The diagnostic answer judge is unavailable.');
            }
            $output = DiagnosticContract::outputFormat($diagnostic['criterion']);
            if ($output !== null) {
                $modeloRemoto = $modeloRemoto->withStructuredOutput($output);
            }
            return new AgentOrchestrator(
                $modeloRemoto,
                $cliente,
                $pasos,
                new NullLogger(),
                null,
                $tablero,
                $lazyTools,
                $sonda,
                $contexto,
                ...['answerJudge' => new SessionDiagnosticJudge($this->sessionEvents, $this->promptSession->id), ...$outputArguments]
            );
        }

        if ($salida !== null) {
            return new AgentOrchestrator($modeloRemoto, $cliente, $pasos, new NullLogger(), null, $tablero, $lazyTools, $sonda, $contexto, outputTokens: $salida);
        }

        if ($contexto > 0 && $this->orchestratorAdmitsContextTokens()) {
            return new AgentOrchestrator($modeloRemoto, $cliente, $pasos, new NullLogger(), null, $tablero, $lazyTools, $sonda, $contexto);
        }
        if ($sonda !== null) {
            return new AgentOrchestrator($modeloRemoto, $cliente, $pasos, new NullLogger(), null, $tablero, $lazyTools, $sonda);
        }
        if ($lazyTools) {
            return new AgentOrchestrator($modeloRemoto, $cliente, $pasos, new NullLogger(), null, $tablero, true);
        }
        if ($tablero !== null) {
            return new AgentOrchestrator($modeloRemoto, $cliente, $pasos, new NullLogger(), null, $tablero);
        }

        return new AgentOrchestrator($modeloRemoto, $cliente, $pasos, new NullLogger());
    }

    /** Explicit generation profiles must be transmitted and observed, never silently ignored. */
    protected function miniMaxThinkingAvailable(): bool
    {
        return (new \ReflectionClass(LlmService::class))->hasMethod('withMiniMaxThinking')
            && property_exists(\Milpa\Agent\ModelCallIntake::class, 'thinking');
    }

    /** Whether the installed gateway can transmit Ollama Cloud's explicit reasoning profile. */
    protected function ollamaReasoningEffortAvailable(): bool
    {
        return (new \ReflectionClass(LlmService::class))->hasMethod('withOllamaReasoningEffort');
    }

    /** Whether the installed gateway can transmit an explicit local chat-template thinking switch. */
    protected function openAiThinkingAvailable(): bool
    {
        return (new \ReflectionClass(LlmService::class))->hasMethod('withOpenAiThinking');
    }

    /** Whether the installed native loop can carry an explicitly declared output budget. */
    protected function orchestratorAdmitsOutputTokens(): bool
    {
        $constructor = (new \ReflectionClass(AgentOrchestrator::class))->getConstructor();
        return $constructor !== null && in_array('outputTokens', array_map(static fn ($p) => $p->getName(), $constructor->getParameters()), true);
    }

    /** Optional output must be both transmitted and durably observable before it can be requested. */
    protected function diagnosticOutputAvailable(): bool
    {
        return class_exists(\Milpa\AiGateway\StructuredOutput::class)
            && (new \ReflectionClass(LlmService::class))->hasMethod('withStructuredOutput')
            && property_exists(\Milpa\Agent\ModelCallIntake::class, 'responseFormat');
    }

    /** Whether the installed loop can consume a typed answer judgment. */
    protected function orchestratorAdmitsAnswerJudge(): bool
    {
        $constructor = (new \ReflectionClass(AgentOrchestrator::class))->getConstructor();
        return $constructor !== null && in_array('answerJudge', array_map(static fn ($p) => $p->getName(), $constructor->getParameters()), true);
    }

    /**
     * Whether the installed ai-gateway's orchestrator declares the `contextTokens` parameter
     * (>=0.17) — asked of the constructor itself, the {@see llmServiceAdmiteStreaming()} idiom,
     * because a version number answers what the manifest wanted and only the constructor answers
     * what the vendor has. `protected` so a test can force the old-gateway path without
     * installing an old vendor.
     */
    protected function orchestratorAdmitsContextTokens(): bool
    {
        $constructor = (new \ReflectionClass(AgentOrchestrator::class))->getConstructor();
        if ($constructor === null) {
            return false;
        }

        foreach ($constructor->getParameters() as $parametro) {
            if ($parametro->getName() === 'contextTokens') {
                return true;
            }
        }

        return false;
    }

    /**
     * The semantic-progress probe over THIS session's live stream, or `null` when it cannot exist:
     * no session (nothing to measure), no captured event store (nowhere to read or record), or an
     * installed ai-gateway/agent pair too old to declare the seam. Every guard fails toward the
     * byte-identical default path — a run without the probe is exactly the run 0.100.0 shipped.
     */
    private function progressProbe(): ?SessionProgressProbe
    {
        if ($this->sesionDeLosPermisos === null || $this->sessionEvents === null) {
            return null;
        }
        if (!interface_exists(ProgressProbe::class) || !class_exists(ProgressReceipt::class)) {
            return null;
        }

        $session = $this->sesionDeLosPermisos;

        return new SessionProgressProbe(
            $this->sessionEvents,
            $session,
            $this->lastingCalls(),
            fn (): array => $this->grantableScopes($session),
        );
    }

    /**
     * Put the house's authoring policy on the registry's gate as it answers inside this session, and return how to
     * put the original back (greenhouse decisions/0543). Nothing changes when the gate holds another policy.
     *
     * @return \Closure(): void
     */
    private function seatThePolicy(ToolRegistry $registry, ?SessionStore $store, string $session): \Closure
    {
        $gate = $registry->getPolicyGate();
        $policy = $gate->getCallPolicy();
        if (!$policy instanceof PluginAuthoringPolicy || $store === null || $session === '') {
            return static function (): void {
            };
        }
        $gate->setCallPolicy($policy->withSeatSession($store, $session));

        return static function () use ($gate, $policy): void {
            $gate->setCallPolicy($policy);
        };
    }

    /**
     * The scopes the seat's frontier offers now for this session — what a person grants in the panel — or `[]`.
     *
     * The frontier is the one judge (decisions/0496, 0510); the stall notice and the debt ask it and never read
     * the refusal's text (greenhouse decisions/0543). Any failure to ask reads as «nothing offered».
     *
     * @return list<string>
     */
    private function grantableScopes(string $session): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $store = $this->sessionStore();
        if (!$kernel instanceof Kernel || $store === null || $session === '') {
            return [];
        }
        try {
            $open = SeatFrontier::forRoot($kernel->root(), $store, \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel))->openRefusals($session);
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_column($open, 'permission')));
    }

    /**
     * What the turn that just ran was refused in a session a PERSON opened, and nobody can grant
     * ({@see SeatFrontier::refusedToAPerson()}, greenhouse decisions/0609) — or `[]`: the session is a seat's, or
     * nobody's, or nothing of the kind was refused in this turn.
     *
     * @return list<array{seq: int, tool: string, plugin: ?string, permission: string, call: array<string, mixed>}>
     */
    private function refusedToAPersonInThisTurn(string $session): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $store = $this->sessionStore();
        if (!$kernel instanceof Kernel || $store === null) {
            return [];
        }
        try {
            return SeatFrontier::forRoot($kernel->root(), $store, \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel))->refusedToAPerson($session, ofTheLastTurn: true);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Builds the ConsentBridge that gates and records every tool call `ask()` originates.
     *
     * This is the one construction, named: a caller that needs the same governed door — the
     * gate, the session's grants, the recorder, the option table, and who is executing — builds it
     * this way rather than reproducing the wiring inline (greenhouse recipe:apply, task 1).
     */
    private function governedExecutor(
        ToolRegistry $registry,
        ?ToolCallGate $gate,
        ?ToolCallRecorder $recorder,
        ?OptionTable $mesa,
    ): ConsentBridge {
        return new ConsentBridge(
            $registry,
            $this->grantsDeLaSesion(),
            $gate,
            $recorder ?? ($gate instanceof ToolCallRecorder ? $gate : null),
            $mesa,
            executions: $gate instanceof ExecutionRecorder ? $gate : null,
            // WHO IS RUNNING, OBSERVED HERE AND WRITTEN ONCE — read from the invocation that called the
            // turn, not from the environment. A turn over HTTP with a passkey session used to write the
            // process user as the executor of every tool (greenhouse evidence/0561: `cli:operator@…` beside an
            // `authorized_by` that named the passkey); the terminal is the answer only when a terminal
            // called. Same derivation the sequence door makes (greenhouse evidence/0209, decisions/0037).
            executor: ObservedExecutor::fromContext($this->contextoDeLaVuelta),
            // THE IDENTITY THE CALLER PRESENTED, so the scope judge on this path has someone to judge
            // instead of the wildcard `ToolContext::cli()` hands out. None presented → the wildcard
            // stays, and every tool that runs today still runs (greenhouse decisions/0311).
            identity: $this->toolAuthority === null ? PresentedToken::identity($this->container) : null,
            authority: $this->toolAuthority,
            // THE SAME SEAM THE GATE CARRIES (greenhouse decisions/0183): the bridge observes the
            // consent frontier, so its signals land in the session whose grants it holds. Without
            // a session there is no stream to observe into, and the seam stays silent by
            // construction — never by accident.
            debtSignals: $this->sesionDeLosPermisos === null
                ? null
                : new DebtSignal($this->sessionEvents, $this->sesionDeLosPermisos),
            grown: $this->grownDoor($registry, $gate),
            // THE HOUSE ROOT, so every tool result is stripped of the house's own secret values before it
            // reaches the model (greenhouse decisions/0569). Resolved the same way every other root here is;
            // null only if the app's location cannot be told, in which case redaction is a no-op.
            root: $this->rootOrNull(),
            waitsOnAPerson: $this->frontierOfTheSeat(),
            rehearses: $this->rehearsalOfItsOwnVerbs(),
            // The receipt of a work call carries what the layer that ran it saw of its state — asked of that layer,
            // never read out of a result (greenhouse decisions/0588).
            landed: $registry instanceof TrialAwareRegistry ? $registry->landedWork(...) : null,
        );
    }

    /**
     * What the seat's frontier would offer a person for one call this leg was just refused — its scope, or null
     * (greenhouse evidence/1113). Null without a session, a house or a store: then no refusal ends a leg for it.
     *
     * @return (\Closure(string, array<string, mixed>): ?string)|null
     */
    private function frontierOfTheSeat(): ?\Closure
    {
        $session = $this->sesionDeLosPermisos;
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $store = $this->sessionStore();
        if ($session === null || $session === '' || !$kernel instanceof Kernel || $store === null) {
            return null;
        }
        $root = $kernel->root();

        // What the house built is asked when a call is refused, not when the leg began: a verb landed during it.
        return static fn (string $tool, array $arguments): ?string
            => SeatFrontier::forRoot($root, $store, \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel))->wouldOffer($session, $tool, $arguments)['permission'] ?? null;
    }

    /**
     * What the house says, after a refusal, to the session that WROTE the verb it was refused — what the call answered
     * in a rehearsal — or null: this session may not rehearse it, or the house cannot ({@see OwnVerbRehearsal},
     * greenhouse decisions/0605, R2). Null without a session, a house or a store: then every such refusal ends the leg
     * as it did.
     *
     * Asked when the call is refused, like the frontier: who wrote what, and what is in works, are facts of that
     * moment. That it happened is appended to the session's stream; what was answered is not.
     *
     * @return (\Closure(string, array<string, mixed>, ?string): ?string)|null
     */
    private function rehearsalOfItsOwnVerbs(): ?\Closure
    {
        $session = $this->sesionDeLosPermisos;
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $store = $this->sessionStore();
        if ($session === null || $session === '' || !$kernel instanceof Kernel || $store === null) {
            return null;
        }
        $root = $kernel->root();

        return function (string $tool, array $arguments, ?string $principal) use ($session, $kernel, $store, $root): ?string {
            // NO LEDGER TO WRITE THAT IT HAPPENED, NO REHEARSAL: the fact is the one trace a rehearsal leaves, so a
            // house that cannot append it runs nothing — decided here, before anything runs.
            $events = $this->sessionEvents;
            if ($events === null) {
                return null;
            }
            $built = \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel);
            $verb = OwnVerbRehearsal::mayRehearse($root, $store->stream($session), CapabilityAdmissions::forRoot($root, $built), $built, $principal, $tool);
            $router = $verb === null ? null : $this->trialRouter($kernel);
            $rehearsal = $verb === null || $router === null
                ? null : OwnVerbRehearsal::run($root, $verb, $arguments, $router->runner(), \dirname(__DIR__, 2) . '/resources/trial-run.php');
            if ($verb === null || $rehearsal === null) {
                return null;
            }
            // The fact comes after the run, because how it ended is in it. If it cannot be appended this throws, the
            // door hears no rehearsal and the refusal ends the leg as it did: a rehearsal ran that nothing counts,
            // and nothing of it was handed to anyone.
            OwnVerbRehearsal::record($events, $session, $verb, OwnVerbRehearsal::refusalOf($store->stream($session), $tool), $rehearsal);

            return OwnVerbRehearsal::said($rehearsal);
        };
    }

    /** The app root for redaction, or null when the app's location cannot be told (redaction then a no-op). */
    private function rootOrNull(): ?string
    {
        try {
            return \Milpa\AppRuntime\Support\AppRoot::of($this->container, 'agent');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What this door does when the model names a tool the registry does not know: the same re-fold the
     * sequence door makes (greenhouse decisions/0226, `GovernedDoor::open`). A step that switched a
     * capability on wrote a provider into config/operations.php; the catalogue is folded again, what is
     * new is projected onto the table the loop re-reads every step, and the gate is told — reading the
     * app as it is now, never inventing: a tool the app still does not offer stays unjudgeable. A memo on
     * the declared list keeps a non-existent name from costing a fold per step.
     */
    private function grownDoor(ToolRegistry $registry, ?ToolCallGate $gate): ?\Closure
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (! $kernel instanceof Kernel) {
            return null;
        }
        $root = $kernel->root();
        $declared = $root . '/config/operations.php';
        $stamp = static fn (): string => is_file($declared) ? (string) hash_file('xxh128', $declared) : '';
        $folded = $stamp();

        return static function (string $tool) use ($kernel, $root, $registry, $gate, $stamp, &$folded): void {
            if ($registry->getDefinition($tool) !== null) {
                return;
            }
            $now = $stamp();
            if ($now === $folded) {
                return;
            }
            $folded = $now;
            $all = Operations::all($kernel, $root);
            $fresh = array_values(array_filter(
                $all,
                static fn (Operation $op): bool => AgentTable::offers($op) && $registry->getDefinition(McpProjector::toolName($op->name)) === null,
            ));
            if ($fresh !== []) {
                (new McpProjector(\Milpa\AppRuntime\Support\AppKernel::dispatcherOf($kernel)))->projectAll($fresh, $registry, $kernel->container());
            }
            if ($gate instanceof SessionToolGate) {
                $gate->sees($all);
            }
        };
    }

    /**
     * Dónde viven las sesiones de esta app.
     *
     * El almacén se pide al contenedor primero: una app que ya guarda eventos guarda las sesiones de
     * su agente en el MISMO log, y ahí es donde tiene que estar — un segundo almacén sería una segunda
     * verdad sobre lo que pasó. Si no hay ninguno registrado, se cae a un JSONL bajo `var/`, porque
     * una app recién creada tiene que poder tener memoria sin configurar nada.
     *
     * Devuelve `null` sólo si el paquete no está instalado: sin sesiones, `agent` sigue contestando
     * exactamente como antes. Perder la memoria es peor que no tenerla, pero no poder preguntar nada
     * es peor que las dos.
     */
    /**
     * Cuándo se compacta esta app, y con qué resumidor (P16.2).
     *
     * Los umbrales salen de `config/app.php` (`agent.compaction`) porque dependen del modelo: una
     * ventana de 8k y una de 200k no se compactan igual, y cablear un número aquí obligaría a la mitad
     * de las apps a editarlo. Los defaults —40 turnos sin resumir, 12 conservados— están pensados para
     * un modelo mediano; lo importante es que `keepRecent` sea holgado, porque el resumen contesta
     * «qué ha pasado» y sólo los turnos íntegros contestan «en qué íbamos».
     *
     * Es `protected` para poder fijarlo desde una prueba sin generar cuarenta turnos de verdad.
     */
    protected function compactor(): Compactor
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $ajustes = $config instanceof Config ? $config->get('agent.compaction') : null;

        $maximo = 40;
        $recientes = 12;
        // Presupuesto de tokens de la ventana sin resumir. El default supone un modelo de ~32k y deja
        // espacio para el catálogo + el system prompt + la respuesta; un modelo de ventana grande lo
        // sube por config. Sin esto la compactación sólo cuenta turnos y la ventana revienta a media
        // jornada (greenhouse evidence/0436).
        $maxTokens = 16000;
        if (\is_array($ajustes)) {
            $maximo = \is_int($ajustes['maxTurns'] ?? null) ? $ajustes['maxTurns'] : $maximo;
            // `keepLast` ES EL NOMBRE DEL CONTRATO, y este puente leía `keepRecent`.
            //
            // `keepRecent` es el parámetro del `Compactor` —legítimo en su librería— y este renglón lo
            // usaba para leer la CONFIGURACIÓN, cuyo nombre `AgentKeys` declara como `keepLast` y
            // `coa config` le imprime a quien configura la app. Así que la llave documentada no hacía
            // nada y `keepRecent` se quedaba en 12.
            //
            // No era cosmético: `shouldCompact()` exige `maxTurns > keepRecent`, de modo que bajar
            // `maxTurns` por debajo de 12 APAGABA LA COMPACTACIÓN EN SILENCIO. Medido sobre ganado
            // (greenhouse evidence/0218): con la llave documentada, cero compactaciones en catorce
            // turnos; con la que se leía, cuatro. Nada falla y nada avisa — la ventana crece hasta que
            // el proveedor la rechaza, que es la muerte a media jornada que este código evita.
            //
            // Gana el nombre público (greenhouse decisions/0038): cambiarlo para acomodar la
            // implementación sería dejar que el defecto legisle. Y NO se aceptan las dos: dos
            // ortografías para una decisión terminan siendo dos contratos (evidence/0141).
            $recientes = \is_int($ajustes['keepLast'] ?? null) ? $ajustes['keepLast'] : $recientes;
            $maxTokens = \is_int($ajustes['maxTokens'] ?? null) ? $ajustes['maxTokens'] : $maxTokens;
        }

        // The WHOLE-WINDOW budget: the model's declared context, resolved with the same precedence
        // as the endpoint itself — config first, environment fallback — by the one resolver that
        // owns that precedence ({@see AgentEndpoint::contextTokens()}). Absent everywhere it is
        // `null`, and `null` is yesterday's construction byte-for-byte. Measured need: greenhouse
        // evidence/0443 — a 32,768-token model re-entered at 35.6k because only the turn tail had
        // a budget and nothing bounded the summary's system side.
        //
        // Handed as the LEG'S inherited share of it (greenhouse decisions/0538 §2): the summary is written to the
        // size the leg will read it in — a fifth of the input limit — not to 60 % of the whole window, which wrote
        // ~35k characters of facts into every `continue` of evidence/1071.
        $contexto = LegWindow::of($config instanceof Config ? $config : null)?->inheritedContext();

        return new Compactor(
            maxTurns: $maximo,
            keepRecent: $recientes,
            maxTokens: $maxTokens,
            windowBudget: $contexto,
        );
    }

    /**
     * The house's answer to a leg that asks nothing new of a session it already verified — or `null`, and the leg
     * runs as always ({@see ClosedSessionDoor}, greenhouse decisions/0529).
     *
     * Three readings must agree: the leg carries a pure continuation and nothing else, the last verdict the house
     * RECORDED is verified with nothing but quiet events after it, and {@see LegClosure} — the same function that
     * recorded it — still says verified on the stream as it stands now. No turn is recorded, no lease taken, no window
     * composed: only the fact that the door answered.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>|null
     */
    private function answerAClosedSession(array $input): ?array
    {
        $sessionId = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $store = $sessionId !== '' ? $this->sessions() : null;
        if ($store === null || $this->sessionEvents === null || !ClosedSessionDoor::legAsksNothing($input)) {
            return null;
        }
        $session = $store->load($sessionId);
        if ($session === null || !$session->isRunnable() || !ClosedSessionDoor::keepsTheMode($input, $session)) {
            return null;
        }
        $closureSeq = ClosedSessionDoor::standingVerdict($store->stream($sessionId));
        if ($closureSeq === null) {
            return null;
        }
        $closure = $this->deliveryClosure($store, $session);
        if (($closure['verified'] ?? null) !== true) {
            return null;
        }
        ClosedSessionDoor::record($this->sessionEvents, $sessionId, (string) $input['prompt'], $closureSeq);

        return [
            'ok' => true,
            'answer' => ClosedSessionDoor::answer($closureSeq, $closure),
            'session' => $sessionId,
            'steps' => 0,
            'tools' => 0,
            'answeredWithoutModel' => true,
            'closureSeq' => $closureSeq,
            'closure' => $closure,
        ];
    }

    /** Read fresh files only at the natural end; persist the sampled evidence beside its verdict.
     * The same function the epilogue opens on (greenhouse decisions/0517): {@see LegClosure}.
     *
     * @return array<string,mixed>
     */
    private function deliveryClosure(SessionStore $store, Session $session): array
    {
        return LegClosure::atTheEnd($session, $store->stream($session->id), fn (array $contract): array => $this->acceptanceEvidence($contract), $this->lastingCalls(), $this->admittedWork());
    }

    /**
     * The verdict a leg RECORDS at its natural end — with the capability it is about to close on run first (greenhouse
     * decisions/0605, R1; {@see CapabilityExercise}).
     *
     * Only here. Between steps the same verdict is read and nothing is run ({@see LegClosure::betweenSteps()}); the door
     * of a session already closed reads the stream as it stands ({@see answerAClosedSession()}). What the house finds
     * is a receipt in the session's stream, recorded before the verdict that reads it.
     *
     * @return array<string, mixed>
     */
    private function closureOfTheLegThatEnds(SessionStore $store, Session $session): array
    {
        if ($this->sessionEvents === null) {
            return $this->deliveryClosure($store, $session);
        }

        return CapabilityExercise::atTheEnd(
            $this->sessionEvents,
            $session->id,
            fn (): array => $this->deliveryClosure($store, $session),
            fn (string $capability, int $seq): ?array => $this->exercise($store, $session->id, $capability, $seq),
        );
    }

    /**
     * The house running a capability as a promotion declared it — or null when this app has no kernel, and so no
     * house to run it in: then nothing is recorded and the verdict is the one it was.
     *
     * THE OPERATIONS ARE READ FROM THE PROMOTION'S RECEIPT, not from this process: the leg that built a capability
     * booted before any of it landed, and its own catalogue does not hold it. What each one takes is read in the copy,
     * by a process started there. A house that runs no trial — they are switched off, or it cannot confine a process —
     * runs nothing and says so: a session's code is never run unconfined to find out.
     *
     * @return array<string, mixed>|null
     */
    private function exercise(SessionStore $store, string $sessionId, string $capability, int $seq): ?array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return null;
        }
        $stream = $store->stream($sessionId);
        $operations = CapabilityExercise::declaredAt($stream, $capability, $seq);
        $mutating = CapabilityExercise::mutatingAt($stream, $capability, $seq);
        try {
            $router = $this->trialRouter($kernel);
        } catch (\Throwable) {
            $router = null;
        }
        if ($router === null) {
            return ['exercised' => 'unjudged', 'why' => 'this house runs no trial: they are switched off, or it cannot confine a process',
                'operations' => \count($operations), 'calls' => 0];
        }

        return CapabilityExercise::of($kernel->root(), $capability, $operations, $router->runner(), \dirname(__DIR__, 2) . '/resources/exercise-run.php', mutating: $mutating);
    }

    /**
     * The house's reading of WHAT A PERSON ADMITTED, for closing work (greenhouse decisions/0599): whether an
     * admission covers an operation for a principal — true or false — and null when the operation is no verb of a
     * capability built in this house. Asked with no principal it only says whether it is such a verb. It is the same
     * judge the gate asks ({@see CapabilityAdmissions}), read once per leg. Null when the app has no kernel: then
     * nothing is derived from work, and the closure is the one it always was.
     *
     * @return (\Closure(string, ?string): ?bool)|null
     */
    private function admittedWork(): ?\Closure
    {
        if ($this->admittedWork !== false) {
            return $this->admittedWork;
        }
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return $this->admittedWork = null;
        }
        try {
            return $this->admittedWork = HouseExecutedWork::admittedBy(CapabilityAdmissions::forRoot($kernel->root(), BuiltCapabilities::of($kernel)));
        } catch (\Throwable) {
            return $this->admittedWork = null;
        }
    }

    /**
     * Which recorded calls changed the house in a way that lasts, by their operation's own declaration — read once
     * per invocation from the app's catalogue ({@see LastingCalls}, greenhouse decisions/0523). Every closure reader
     * of this leg gets the same one: the final answer, the epilogue's probe and the claim door. Null when the app has
     * no kernel to assemble a catalogue from; the readers then keep the recorded `mutating` flag.
     *
     * @return (\Closure(string, array<string, mixed>): ?bool)|null
     */
    private function lastingCalls(): ?\Closure
    {
        if ($this->lastingCalls !== false) {
            return $this->lastingCalls;
        }
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        try {
            return $this->lastingCalls = $kernel instanceof Kernel ? LastingCalls::of(Operations::all($kernel, $kernel->root())) : null;
        } catch (\Throwable) {
            return $this->lastingCalls = null;
        }
    }

    /**
     * Read the SDK through the app's actual session and configured draft authorities.
     *
     * @param array<string,mixed> $input
     *
     * @return array<string,mixed>
     */
    private function acceptanceEvidence(array $input): array
    {
        $session = is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $workspace = is_string($input['workspace'] ?? null) ? $input['workspace'] : '';
        if ($session === '' || $workspace === '' || !is_array($input['test'] ?? null) || !is_array($input['screen'] ?? null)) {
            return ['ok' => false, 'error' => 'Session, candidate workspace, test scope and screen target are required.'];
        }
        $store = $this->sessionStore();
        if ($store === null || $store->load($session) === null) {
            return ['ok' => false, 'error' => 'The requested session does not exist here.'];
        }
        $root = \Milpa\AppRuntime\Support\AppRoot::of($this->container, 'acceptance:evidence');
        $drafts = $this->container->has(ScreenDrafts::class) ? $this->container->get(ScreenDrafts::class) : null;
        return ['ok' => true, 'session' => $session] + AcceptanceEvidence::read($root, $store->stream($session), $workspace, $input['test'], $input['screen'], $drafts);
    }

    /**
     * The native operation and public SDK share the same candidate projection.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function candidateState(array $input): array
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $workspace = \is_string($input['workspace'] ?? null) ? $input['workspace'] : '';
        if ($session === '' || $workspace === '') {
            return ['ok' => false, 'error' => 'Both session and workspace are required.'];
        }
        $store = $this->sessionStore();
        if ($store === null || $store->load($session) === null) {
            return ['ok' => false, 'error' => 'The requested session does not exist here.'];
        }
        $root = \Milpa\AppRuntime\Support\AppRoot::of($this->container, 'candidate:state');

        return ['ok' => true, 'session' => $session] + CandidateState::read($root, $store->stream($session), $workspace);
    }

    /**
     * D-06 (greenhouse decisions/0187): the session's work state, derived once from its own stream.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function workSnapshot(array $input): array
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        if ($session === '') {
            return ['ok' => false, 'error' => 'which session? `session` is required — agent:sessions lists them'];
        }

        $store = $this->sessionStore();
        if ($store === null || $store->load($session) === null) {
            return ['ok' => false, 'error' => 'the session «' . $session . '» does not exist here'];
        }

        return WorkSnapshot::fromEvents($session, $store->stream($session))->toArray();
    }

    /**
     * D-04 (greenhouse decisions/0187): the semantics of a generated entity, proven by execution.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function entityContract(array $input): array
    {
        $class = \is_string($input['class'] ?? null) ? trim($input['class']) : '';
        if ($class === '') {
            return ['ok' => false, 'error' => 'which entity? `class` is required — its short name, e.g. <Entity>'];
        }

        // The same name every door reads (greenhouse decisions/0472): a short name taught at screen:declare
        // is not refused here.
        try {
            $class = EntityName::resolve($class);
        } catch (EntityNameIsAmbiguous $ambiguous) {
            return ['ok' => false, 'error' => $ambiguous->getMessage()];
        }
        $contract = EntityContract::of($class);
        if ($contract === null) {
            return [
                'ok' => false,
                'error' => 'cannot vouch for «' . $class . '»: it is not loadable here, or has no instance property to probe — the house does not guess a semantics it did not prove',
            ];
        }

        return $contract->toArray();
    }

    /**
     * Who the house recognizes as this session's verified owner, re-verified live at the moment asked.
     *
     * The read half of identity (greenhouse decisions/0117): enrollment and ownership WRITE facts;
     * this READS the admission, so a surface can project «you are key:… with these scopes» or «system
     * user» without ever proclaiming a grade the house did not produce. The verdict is produced HERE,
     * each call, by re-verifying the stored assertion — never read from a stored flag (evidence/0254).
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, session?: string, verified?: bool, owner?: string|null, scopes?: list<string>, note?: string, error?: string}
     */
    private function ownerOf(array $input): array
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        if ($session === '') {
            return ['ok' => false, 'error' => 'which session? `session` is required — agent:sessions lists them'];
        }

        $store = $this->sessionStore();
        $sesion = $store?->load($session);
        if ($sesion === null) {
            return ['ok' => false, 'error' => 'the session «' . $session . '» does not exist here'];
        }

        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $assertion = $sesion->ownershipAssertion();
        [, $identity] = $kernel instanceof Kernel ? $this->policyAndIdentity($kernel->root()) : [null, null];

        if ($assertion === null || $identity === null) {
            return [
                'ok' => true, 'session' => $session, 'verified' => false, 'owner' => null, 'scopes' => [],
                'note' => 'the system user — no verified owner is recognized for this session',
            ];
        }

        $facts = $identity->admit($assertion, $session);
        if ($facts === null) {
            return [
                'ok' => true, 'session' => $session, 'verified' => false, 'owner' => null, 'scopes' => [],
                'note' => 'an ownership assertion exists but no principal is admitted — unrecognized, revoked, or the binding failed live',
            ];
        }

        return [
            'ok' => true, 'session' => $session,
            'verified' => $facts->verified, 'owner' => $facts->principal, 'scopes' => $facts->scopes,
        ];
    }

    /**
     * The app's declared PolicyProvider and the identity admission built on it — greenhouse
     * decisions/0058. Null provider when the app declares no `config/policy.php`, and then the gate
     * decides by the flag as it always did.
     *
     * @return array{0: ?\Milpa\AppRuntime\Policy\PolicyProvider, 1: ?SessionIdentity}
     */
    private function policyAndIdentity(string $root): array
    {
        $provider = PolicyConfig::load($root);
        // Admission exists when there is ANY basis for recognition: a declared PolicyProvider, or a
        // declared out-of-band root that enrollment consumes (greenhouse decisions/0117, evidence/0375).
        // Neither means the app opts out of identity, and the gate decides by the flag as it always did.
        $rooted = IdentityConfig::load($root);
        $enrollments = new FileEnrollmentStore($root . '/storage/identity/enrollments.json');
        // Admission exists when there is ANY basis for recognition: a declared PolicyProvider, a declared
        // out-of-band root, OR standing enrollments — a key bootstrapped or enrolled into the store must be
        // admissible even with an empty config root and no policy (greenhouse decisions/0117, evidence/0384).
        $identity = ($provider === null && $rooted->isEmpty() && $enrollments->isEmpty()) ? null : new SessionIdentity(
            new GnupgSignatureVerifier(),
            $provider,
            $enrollments,
        );

        return [$provider, $identity];
    }

    /**
     * The trial router for this invocation, or `null` when trials are off or no sandbox is available.
     *
     * ON BY DEFAULT (greenhouse decisions/0072): a confinable mutation rehearses in a disposable copy
     * unless the app declares `agent.trialWorkspace` FALSE — the escape hatch. Absent means on; only an
     * explicit `false` turns it off. The default buys no authority: it changes WHERE the first attempt
     * happens, never what may run — the effects contract still fixes eligibility and `SessionPolicy`
     * still judges every call. And it fails closed: without an unprivileged namespace
     * ({@see TrialRunner::available()}) there is no trial, and the mutation asks for consent against its
     * declared ceiling as before — the default never invents a permissive path. Memoised so the gate
     * and the registry share ONE instance: the gate plans the call during composition, the executor
     * reuses that plan.
     */
    /**
     * The house's work layer for this invocation, or `null` when this house runs no work in itself (greenhouse
     * decisions/0588): confinement was switched off, or its session store cannot say where an execution ran.
     */
    private function houseWork(Kernel $kernel): ?HouseWork
    {
        if ($this->houseWorkMemo !== false) {
            return $this->houseWorkMemo;
        }
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $store = $this->sessionStore();
        // The same switch as trials: a house that turned confinement off runs everything as it did before it. And
        // a move the house cannot record is a move it does not make — the receipt of work says where it ran.
        if (($config instanceof Config && $config->get('agent.trialWorkspace') === false) || $store === null || ! HouseWork::canBeRecordedBy($store)) {
            return $this->houseWorkMemo = null;
        }

        return $this->houseWorkMemo = new HouseWork(
            $kernel->root(),
            // Asked for when a call declares work, not before: most legs never do.
            static fn (): array => $kernel->plugins(),
            $config instanceof Config ? $config->get('storage') : null,
            $this->trialRouter($kernel)?->runner() ?? new TrialRunner(),
        );
    }

    private function trialRouter(Kernel $kernel): ?TrialRouter
    {
        if ($this->trialRouterMemo !== false) {
            return $this->trialRouterMemo;
        }

        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $declared = $config instanceof Config ? $config->get('agent.trialWorkspace') : null;
        // THE FLIP (decisions/0072): `!== false`, not `=== true`. Absent (nobody touched it) or true is
        // on; only an explicit `false` is the escape hatch — a good default is not a constitutional
        // obligation.
        if ($declared === false) {
            return $this->trialRouterMemo = null;
        }

        // The host binds observation explicitly. A broken binding is not absence: do not
        // silently replace it with an unobserved runner (greenhouse 0351/0668).
        $observer = null;
        if ($this->container->has(TrialInputObserver::class)) {
            $observer = $this->container->get(TrialInputObserver::class);
            if (!$observer instanceof TrialInputObserver) {
                throw new \RuntimeException('The declared observer must implement TrialInputObserver.');
            }
        }
        $runner = new TrialRunner(inputObserver: $observer);
        if (! $runner->available()) {
            return $this->trialRouterMemo = null;
        }

        $scopes = $this->toolAuthority->scopes ?? PresentedToken::scopes(PresentedToken::identity($this->container), ['*']);
        return $this->trialRouterMemo = new TrialRouter(
            $kernel->root(),
            $runner,
            \dirname(__DIR__, 2) . '/resources/trial-run.php',
            confinedTesting: !\in_array('*', $scopes, true)
        );
    }

    /**
     * The ONE place a session's gate is built (greenhouse decisions/0059), so every collaborator —
     * the composed-ceiling producers most of all — reaches every gate. Both the main session and a
     * sub-agent pass through here; only the session, the human's petition, and the ordering
     * obligation vary, and they travel as arguments. A gate built any other way could omit a
     * producer and pass a green suite, which is exactly the wiring the pin's method caught
     * (evidence/0259).
     *
     * @param list<string> $runFirst the standing ordering obligation for THIS turn, or [] for none
     */
    private function nuevaCompuerta(
        SessionStore $store,
        Kernel $kernel,
        Session $session,
        string $petition,
        array $runFirst,
    ): SessionToolGate {
        [$policyProvider, $identity] = $this->policyAndIdentity($kernel->root());

        return new SessionToolGate(
            $store,
            $session,
            Operations::all($kernel, $kernel->root()),
            permissionWindow: $this->permissionWindow(),
            petition: $petition,
            vigiaDeBucle: $this->sterileLoopGuard(),
            compuertaPrevia: $runFirst === [] ? null : new PrerequisiteGate($runFirst),
            arrow: $this->foundationArrow(),
            policyProvider: $policyProvider,
            identity: $identity,
            trialRouter: $this->trialRouter($kernel),
            houseWork: $this->houseWork($kernel),
            // THE INTERNAL PRODUCERS, so the gate judges the notebook and delegation by their declared
            // contracts instead of allowing them by name (greenhouse decisions/0078). Built from THIS
            // session's id, so a child spawned through this same builder governs its own internal tools.
            contractProducers: $this->contractProducers($store, $session->id),
            // THE DEBT-SIGNAL SEAM (greenhouse decisions/0183 primitive #5): the observation
            // channel writes through the SAME captured event store the closure verdict uses, so a
            // signal lands in the very stream it observes. With no reachable store the seam
            // degrades to silence — an observation must never break the observed run.
            debtSignals: new DebtSignal($this->sessionEvents, $session->id),
            houseRoot: $kernel->root(),
        );
    }

    /** Share only the closed debt producer during this run; notebook/lasting state is never cached. */
    private function sessionBookkeeping(SessionStore $store, string $sessionId, ?\Closure $lasting = null): SessionBookkeeping
    {
        $root = $this->redactRoot();
        $key = json_encode([spl_object_id($store), $sessionId, $this->sessionEvents === null ? null : spl_object_id($this->sessionEvents), $root], \JSON_THROW_ON_ERROR);
        $debt = $this->debtProducers[$key] ?? new \Milpa\AppRuntime\Agent\SessionHouseDebt($store, $sessionId, $this->sessionEvents, $root);
        if ($this->debtProducers !== null) {
            $this->debtProducers[$key] = $debt;
        }

        return new SessionBookkeeping($store, $sessionId, $this->sessionEvents, $lasting, $root, $debt);
    }

    /**
     * The authorized producers whose tools reach a gate through the registry's `$extra` and never
     * through `Operations::all()` — the session's own notebook and delegation.
     *
     * The gate consults them to RESOLVE a tool's contract and judge it (greenhouse decisions/0078):
     * `agent_message`/`agent:roles` read as allowed, `agent_spawn`/`agent_resume` finally enforce the
     * `requiresConfirmation` they always declared, and `plan`/`todo` pass as the session's own
     * self-legibility. Built here, in the one gate builder, so the main session and a sub-agent get the
     * same seam. The runner throws by construction: a gate RESOLVES contracts, it never runs a child.
     *
     * @return list<ContractProducer>
     */
    private function contractProducers(SessionStore $store, string $sessionId): array
    {
        $productores = [$this->sessionBookkeeping($store, $sessionId)];

        if (class_exists(SubAgentSpawner::class)) {
            $productores[] = new SubAgentSpawner(
                $store,
                $sessionId,
                static fn (): array => throw new \LogicException('a gate resolves contracts; it does not run a child'),
            );
        }

        return $productores;
    }

    /**
     * WHAT A PERSON DECIDED ABOUT A CALL, THE HOUSE RUNS (greenhouse decisions/0577, 0600). When a person's last act
     * in this session was about ONE call of it — the grant or the admission its last call was refused for, or the
     * yes to a question the house had asked about a call — and nothing has happened since, this leg opens with that
     * call instead of asking the model to type it again. {@see GrantedCall} and {@see AnsweredCall} decide which
     * call, each from the stream alone. The leg adds what only it can know:
     *
     *  - THE SEAT RUNS THE LEG. The call was the seat's; a leg run by anybody else — the person who granted or
     *    answered included — plays nothing, and neither does an unproven claim to be the seat.
     *  - AFTER A GRANT OR AN ADMISSION, THE HOUSE HAS TRIALS. Those name a scope, so they resume only what does not
     *    land by itself; outside a trial the call would land, and then the model asks for it, as before. A YES
     *    named the call itself, landing or not, and asks for no trial.
     *  - ONE MOVE. When a grant and a yes both stand, the later act is the one taken up.
     *
     * The move is not an authority: it goes through the governed door like any call the model makes — the gate,
     * the mode's question, the scopes the seat holds NOW, the trial — and it spends a step. What the house adds
     * is one fact, so the ledger never reads this call as the model's.
     */
    private function playTheCallAPersonDecidedAbout(object $orquestador): void
    {
        $session = $this->sesionDeLosPermisos;
        $store = $this->sessionStore();
        $events = $this->sessionEvents;
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if ($session === null || $store === null || $events === null || !$kernel instanceof Kernel) {
            return;
        }
        $stream = $store->stream($session);
        $now = new \DateTimeImmutable();
        $granted = $this->trialRouter($kernel) === null ? null : GrantedCall::toResume($stream, $now);
        $answered = AnsweredCall::toResume($stream, $now);
        if ($granted === null && $answered === null) {
            return;
        }
        if ($granted !== null && $answered !== null) {
            // TWO ACTS STAND AND A LEG OPENS WITH ONE MOVE: the later act is the last thing a person decided. The
            // earlier one no longer is — once the house plays, that is what follows it — and its call goes back to
            // the model, as before.
            if ($granted['granted'] > $answered['answered']) {
                $answered = null;
            } else {
                $granted = null;
            }
        }
        $by = ObservedExecutor::fromContext($this->contextoDeLaVuelta)->principal;
        $seat = SeatFrontier::forRoot($kernel->root(), $store)->seatOf($session);
        if ($seat === null || $by === null || !$by->verified || $by->id !== 'key:' . $seat) {
            return;
        }
        if ($granted !== null && GrantedCall::open($orquestador, $granted)) {
            GrantedCall::resumed($events, $session, $granted, $by->id);
        }
        if ($answered !== null && AnsweredCall::open($orquestador, $answered)) {
            AnsweredCall::resumed($events, $session, $answered, $by->id);
        }
    }

    /**
     * THE HOUSE APPLIES THE VERIFIED TRIAL OF AN OPERATION A PERSON ADMITTED (greenhouse decisions/0586). Where the
     * house runs producers in trials and a person of this house admitted at least one operation, the leg hands its
     * loop the call that follows from a tool call — every gateway this runtime installs beside can play it:
     * milpa/ai-gateway 0.42 is the floor. A call to an admitted operation whose trial verified is continued with its
     * promotion: {@see AppliedTrials} reads which call, and the leg's own trial layer confirms it is the trial it
     * just ran and said it applies. The promotion is a step of its own through the governed door, as whoever runs
     * the leg; the house records that it continued, after which call, and by which operation's contract.
     *
     * In a house where nobody admitted anything the leg is handed nothing: it is the leg it was.
     *
     * BY CONTRACT ONLY WHERE THE MODE DOES NOT ASK (greenhouse evidence/1128). In `ask` the promotion the house
     * played did ask a person first — and after the yes nobody played it again, while the question had said «the
     * agent wants to run sandbox:promote» of a call no agent made. So outside `auto` the leg is the leg it was: the
     * model asks for the promotion and the person is asked about it. And a move the house cannot record is a move it
     * does not make: without a session and its log there is no contract either.
     */
    private function applyWhatTheHouseAdmitted(AgentOrchestrator $orquestador, ToolRegistry $registry): void
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$registry instanceof TrialAwareRegistry || !$kernel instanceof Kernel) {
            return;
        }
        $session = $this->sesionDeLosPermisos;
        $store = $this->sessionStore();
        $events = $this->sessionEvents;
        if ($session === null || $store === null || $events === null || $store->load($session)?->mode !== AutonomyMode::Auto) {
            return;
        }
        $admitted = AppliedTrials::forRoot($kernel->root());
        if ($admitted->admitted() === []) {
            return;
        }
        $registry->houseApplies($admitted);
        $as = ObservedExecutor::fromContext($this->contextoDeLaVuelta)->principal->id ?? '';
        $orquestador->setContinuation(static function (string $tool, array $arguments, mixed $result) use ($registry, $session, $store, $events, $as): ?array {
            $calls = AppliedTrials::follows($tool, $result);
            // The result alone is never enough: only the trial this leg's own trial layer just ran and said it applies.
            $contract = $calls === null ? null : $registry->saidItApplies($calls[0]['arguments']['workspace']);
            if ($calls === null || $contract === null) {
                return null;
            }
            AppliedTrials::continued($events, $store->stream($session), $session, $calls, $as, $contract);

            return $calls;
        });
    }

    /**
     * The log this app's session store writes to, when it can be reached — so a fact about a session is appended
     * to the stream the session itself writes (greenhouse decisions/0577). Null when the store was composed
     * without one.
     */
    public function sessionLog(): ?EventStoreInterface
    {
        $this->sessions();

        return $this->sessionEvents;
    }

    /** The session store this app writes to, or null when it has nowhere to keep sessions. */
    public function sessionStore(): ?SessionStore
    {
        return $this->sessions();
    }

    /**
     * The standing obligation this invocation runs under — declared, LIFTED, read back, or renewed.
     *
     * ── THE OBLIGATION OUTLIVES THE TURN ─────────────────────────────────────────────────────────
     *
     * `--first` used to govern only the invocation that carried it. A session paused for a
     * confirmation and resumed came back with the obligation gone — and Q-P17-L measured what it
     * buys: 21 plans and 14 cards moved with it, zero of both without, and zero work finished
     * without. Something worth that much cannot depend on whoever types the resume.
     *
     * So it is written to the session and read back from it. Passing `--first` again REPLACES it
     * —the standing obligation is the last one somebody with authority declared— and passing an
     * empty one LIFTS it, because the same authority that set it has to be able to unset it.
     *
     * ── THE SYSTEM RENEWS IT, so a long session does not depend on somebody retyping ─────────────
     *
     * Q-P17-L, four runs, one variable moved at a time:
     *
     *     plan obliged + renewed every turn   6/9 work · but a new plan each turn
     *     an innocuous obligation, renewed    1/9 work · turns without direction
     *     plan obliged once                   0/9 · the agent calls itself done
     *     nothing                             0/9
     *
     * Renewal buys TURNS; the plan buys what to do with them. So the system renews — but never with
     * `plan`, which is what produced six copies of the same card. And only when there is something
     * to resume: a session lacking a plan has nothing to renew, and one whose items are all done
     * is not being pushed — it is being nagged.
     *
     * ── WHAT IT RENEWS WITH — MEASURED TWICE, DECIDED TWICE, SAME DAY ────────────────────────────
     *
     * The sixth arm (sexto-brazo.tsv, 2026-08-06) compared renewing with the board tool against an
     * innocuous read, and its rematch (sexto-brazo-revancha.tsv, same day, sterile-loop guard on
     * BOTH arms, faithful template, equalised turns) gave the clean answer the first round could
     * not: pointing the renewal at the board buys a LIVE board — 80 card events against 22, the
     * MANTUVO moves — and COSTS termination: 2/9 against 6/9, with the innocuous arm delivering
     * 2 of 3 plugins in every single run. The mechanism was visible in the streams: a turn opened
     * by bookkeeping becomes a bookkeeping turn (~1 real call per resume); a turn opened by a cheap
     * read of the session's own state keeps its momentum. Position is a mechanism (Q-P20-E).
     *
     * Rod's second call, with the clean numbers (2026-08-06): the system renews with `agent_show`
     * — orientation, not curation. The board-pointed shape stays one config key away
     * (`agent.renewalTool`), and `false` disables system renewal entirely: that is the Q-P17-L 0/9
     * arm, so it must be something an operator declared, never a silent state.
     *
     * @param mixed        $requested the raw `first` input: `null` when absent; a string or array
     *                                when present — and PRESENT-BUT-EMPTY is the lift
     * @param SessionStore $store     where the obligation lives; `null` (or no session) leaves
     *                                nothing standing to write or read
     *
     * @return list<string> the tools that must run before anything else this turn
     */
    public function standingObligation(mixed $requested, string $sessionId, ?SessionStore $store): array
    {
        // RECORDED IN THE CATALOGUE'S SPELLING (greenhouse decisions/0550): `recipe.plan` is written down as the
        // `recipe_plan` the model calls, so the session's own fold discounts it when that call lands. Without an
        // offer to resolve against (no kernel) the names stay as typed, and the gate still compares by identity.
        $declared = $this->ofrecidas?->canonical($requested) ?? OfferedTools::listed($requested);

        if ($sessionId === '' || $store === null) {
            return $declared;
        }

        if ($declared !== []) {
            $store->requireFirst($sessionId, $declared);

            return $declared;
        }

        if ($requested !== null) {
            // AN EMPTY `--first` IS THE LIFT — appended as a fact, so the discipline ends for the
            // SESSION, not just for this turn. The docblock promised this and the code did not do
            // it (the sixth arm's side finding): the empty list fell through to the renewal below,
            // which re-armed what the caller had just tried to unset.
            $store->requireFirst($sessionId, []);

            return [];
        }

        $liveSession = $store->load($sessionId);
        $standing = $liveSession->runFirst ?? [];

        if ($standing === [] && $liveSession?->obligationDeclared === true) {
            $pending = array_filter(
                $liveSession->todos,
                static fn (Todo $t): bool => $t->status !== TodoStatus::Done,
            );
            if ($liveSession->plan !== null && $liveSession->plan !== '' && $pending !== []) {
                return $this->renewalTool();
            }
        }

        return $standing;
    }

    /**
     * What the system re-arms the standing obligation with — see {@see self::standingObligation()}
     * for the two measurements behind the default. `agent.renewalTool` names another single tool
     * (the board shape is one key away); `false` disables system renewal — the Q-P17-L 0/9 arm,
     * allowed only as something an operator declared.
     *
     * @return list<string> one tool, or nothing when an operator disabled renewal
     */
    private function renewalTool(): array
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $declared = $config instanceof Config ? $config->get('agent.renewalTool') : null;

        if ($declared === false) {
            return [];
        }
        if (\is_string($declared) && trim($declared) !== '') {
            return [trim($declared)];
        }

        return ['agent_show'];
    }

    /**
     * Cuánto tiempo tiene un humano para contestar antes de que la sesión se declare muerta.
     *
     * Se lee de `agent.permissionWindow` como una cadena de {@see \DateInterval} —`PT4H`, `P1D`— y
     * **sin default**: si el host no la declara, las preguntas esperan para siempre, que es lo que
     * hacían antes de que esto existiera.
     *
     * No poner un default es deliberado. Cuánto tiempo es razonable depende de quién opera el agente
     * —una jornada, un turno, un fin de semana— y un número inventado aquí mataría sesiones de gente
     * que nunca lo eligió. Lo que este código garantiza es que la ventana se PUEDA poner y que
     * vencerla sea un hecho declarado ({@see SessionStore::expireIfDue()}), no que exista una.
     */
    /**
     * The first arrow, if this host declares it (greenhouse evidence/0009).
     *
     * Read from `agent.transitions.foundation` as a list of tool names to hold closed until this
     * app adjudicates `founded` — and with NO default: an absent key is the open table, which is
     * the behaviour of every session before this existed. The knob belongs to the host because
     * WHICH tools founding precedes is a product decision, not a constant of this file. The gate
     * adjudicates durable state on every check: executing the rite opens nothing; producing the
     * state the rite was meant to demonstrate does.
     */
    private function foundationArrow(): ?TransitionGate
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $declared = $config instanceof Config ? $config->get('agent.transitions.foundation') : null;
        if (!\is_array($declared)) {
            return null;
        }

        $held = array_values(array_filter(
            $declared,
            static fn ($t): bool => \is_string($t) && trim($t) !== '',
        ));

        return $held === [] ? null : TransitionGate::untilFounded($held);
    }

    private function permissionWindow(): ?\DateInterval
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $declarada = $config instanceof Config ? $config->get('agent.permissionWindow') : null;
        if (!\is_string($declarada) || $declarada === '') {
            return null;
        }

        try {
            return new \DateInterval($declarada);
        } catch (\Throwable) {
            // Una ventana ilegible NO se convierte en una inventada: se ignora y las preguntas siguen
            // sin plazo. Adivinar aquí sería matar sesiones por un typo en un archivo de config.
            return null;
        }
    }

    /**
     * El plan de esta sesión, para que el bucle se lo vuelva a poner enfrente al agente en cada paso.
     *
     * `agent.reprojectPlan` en `config/app.php`. Detrás de una perilla por la misma razón que
     * `agent.removeRefusedOptions`: es la intervención que
     * [Q-P20-B](../../../../docs/library/pregunta-q-p20b.md) mide, y un experimento sin el brazo que
     * NO la tiene no se puede comparar contra nada.
     *
     * Apagada por default mientras la pregunta esté abierta: lo que se despacha es lo ya medido, no lo
     * que se está midiendo.
     *
     * `protected` por lo mismo que {@see ask()}: para que una prueba pueda mirar la decisión sin montar
     * un kernel entero. El control positivo de esta perilla es lo único que hace legible la tanda.
     *
     * Sin sesión devuelve `null` y no un tablero vacío — no hay plan que reproyectar cuando no hay
     * dónde guardarlo, y un encabezado sin tarjetas ocuparía contexto para decir nada.
     */
    protected function tableroDePlan(string $sessionId, ?SessionStore $store): ?PlanBoard
    {
        if ($sessionId === '' || $store === null) {
            return null;
        }

        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        if (($config instanceof Config ? $config->get('agent.reprojectPlan') : null) !== true) {
            return null;
        }

        // SIN LA INTERFAZ NO SE INSTANCIA EL ADAPTADOR. `SessionPlanBoard implements PlanBoard`, así
        // que contra un `milpa/ai-gateway` anterior a 0.8 cargarlo sería un fatal por interfaz
        // ausente. Misma razón que la guarda de arriba: el manifiesto pide, el vendor instalado manda.
        if (!interface_exists(PlanBoard::class)) {
            return null;
        }

        return new SessionPlanBoard($store, $sessionId);
    }

    /**
     * Si el prompt le pide al agente que escriba y mueva su plan.
     *
     * `agent.planInstruction`, y **encendida por default** — al revés que las otras perillas, porque
     * ésta no enciende una intervención nueva: apaga la que **ya se despacha**. El brazo A de Q-P20-B
     * es el único que la pone en `false`, para medir el piso sin palabras.
     *
     * Que exista esta perilla es lo que destapó la enmienda 4 de esa pregunta: el «control» del diseño
     * anterior ya traía la instrucción puesta, así que habría sido el mismo brazo dos veces.
     */
    /**
     * El fondo de pasos que el árbol comparte en esta vuelta (§5.4), o `null` para correr sin techo.
     *
     * El default es TRES VECES el techo del padre y no una constante suelta: el número que importa es
     * cuánto puede gastar delegando comparado con lo que gasta él, y esa proporción se lee. Un `12`
     * escrito aquí no diría nada el día que alguien corra con techo de 40.
     */
    private function presupuestoDelArbol(int $pasos): ?TreeBudget
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $valor = $config instanceof Config ? $config->get('agent.treeBudget') : null;

        if (\is_int($valor)) {
            // Un cero o un negativo declarado NO es «sin techo»: es «no delegues», y se respeta. Caer
            // a ilimitado ante un número raro convertiría un error de config en un gasto abierto.
            return new TreeBudget(max(0, $valor));
        }

        return $valor === false ? null : new TreeBudget($pasos * 3);
    }

    /**
     * Whether this app refuses to repeat a call that already failed twice identically (Q-P19-R) —
     * ON by default since 2026-08-06.
     *
     * It shipped opt-in while its question was open; the question closed with the churn-signal
     * measurement (churn-signal.tsv): at its home tolerance the guard would have refused 81 of the
     * sick run's 89 calls and ZERO of the healthy runs' — no false positives on anything recorded.
     * Its design is what makes the default safe: it never cuts a call that worked, changed
     * arguments start the count over, and one success clears the slate. Rod's call with those
     * numbers: on by default, opt-out with `agent.sterileLoopGuard: false`; an integer sets the
     * tolerance.
     */
    public function sterileLoopGuard(): ?SterileLoopGuard
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $declared = $config instanceof Config ? $config->get('agent.sterileLoopGuard') : null;

        if ($declared === false || $declared === 0) {
            return null;
        }
        if (\is_int($declared) && $declared > 0) {
            return new SterileLoopGuard($declared);
        }

        return new SterileLoopGuard();
    }

    /**
     * @param list<string> $herramientas los nombres que de verdad viajan en esta corrida
     */
    private function instruccionDePlan(array $herramientas): bool
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;

        if (($config instanceof Config ? $config->get('agent.planInstruction') : null) === false) {
            return false;
        }

        // NO LE ORDENES LO QUE NO LE DISTE.
        //
        // Estos tres renglones le mandan escribir un plan con `plan` y un pendiente con `todo`, y en
        // un app donde esas herramientas no se registran NO VIAJAN — medido en el cable, 28
        // herramientas y ninguna de las dos (greenhouse evidence/0172). El agente quedaba con una
        // orden imposible, y la medición lo describía como desobediente: cero planes en veinte
        // llamadas, cuando la causa era que no podía.
        //
        // Es MILPA-G002 del lado del agente: una instrucción no se cumple por estar escrita, y aquí
        // ni siquiera había con qué. Se calla, que es lo correcto y no lo cómodo — inventar las
        // herramientas para toda app es decisión de producto y no de este arreglo.
        return \in_array('plan', $herramientas, true) && \in_array('todo', $herramientas, true);
    }

    /**
     * Recompose persistent operator withdrawals even when this turn omits deny (0400/0718).
     * Automatic withdrawal remains a separate opt-in; record-only cannot downgrade an operator.
     *
     * @param list<string> $denied withdrawals explicitly requested for the current turn
     */
    private function invocationOptionTable(?SessionStore $store, string $sessionId, array $denied): ?OptionTable
    {
        if ($store === null || $sessionId === '') {
            return null;
        }
        $operator = $denied !== [];
        foreach ($store->stream($sessionId) as $event) {
            if ($event->type === 'session.option_removed'
                && ($event->payload['reason']['code'] ?? null) === 'denied-by-operator'
                && is_string($event->payload['option'] ?? null) && $event->payload['option'] !== '') {
                $operator = true;
                break;
            }
        }
        $mode = $this->retiraOpciones();
        if (!$operator && $mode === false) {
            return null;
        }
        $table = new SessionOptionTable($store, $sessionId);

        return !$operator && $mode === 'record-only' ? new RecordOnlyOptionTable($table) : $table;
    }

    /**
     * Whether automatic refusals also withdraw options from the table.
     * The default stays off; explicit operator withdrawals are independent of this experiment.
     */
    private function retiraOpciones(): bool|string
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $valor = $config instanceof Config ? $config->get('agent.removeRefusedOptions') : null;

        // `record-only` es un valor de LABORATORIO y se llama así para que nadie lo confunda con una
        // política: apenda que la opción se fue y la sigue ofreciendo, que es lo peor de las dos. Existe
        // porque el cierre de Q-P19-H no pudo atribuir su propio resultado — el brazo que corrió cambió
        // dos cosas a la vez, y éste separa «la vuelta siguió» de «la mesa cambió».
        return $valor === 'record-only' ? 'record-only' : $valor === true;
    }

    /**
     * Las herramientas que esta app quiere que un segundo lector revise.
     *
     * Lista y no booleano: preguntarle al modelo por cada lectura duplicaría las peticiones para
     * confirmar lo obvio, y ese costo se paga en cada corrida. Cuáles ameritan revisión es una
     * decisión de la app, no de este archivo.
     *
     * @return list<string>
     */
    private function segundaOpinion(): array
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $declarado = $config instanceof Config ? $config->get('agent.secondOpinion') : null;

        return \is_array($declarado)
            ? array_values(array_filter($declarado, static fn ($x): bool => \is_string($x)))
            : [];
    }

    /**
     * La herramienta que OBSERVA lo que cada una cambia.
     *
     * `agent.observableAlternatives` en `config/app.php`. La declara la app y no la adivina el modelo:
     * Q-P19-D midió que una negativa sin esto apaga al agente —0 de 32 corridas volvieron a llamar una
     * herramienta— y pedirle al verificador que la invente sería mover la adivinación de lugar.
     *
     * @return array<string, string>
     */
    private function alternativasObservables(): array
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $mapa = $config instanceof Config ? $config->get('agent.observableAlternatives') : null;

        if (!\is_array($mapa)) {
            return [];
        }

        $limpio = [];
        foreach ($mapa as $muta => $observa) {
            if (\is_string($muta) && \is_string($observa)) {
                $limpio[$muta] = $observa;
            }
        }

        return $limpio;
    }

    /**
     * ¿Esta petición se contesta mirando, o pide cambiar algo?
     *
     * Un solo juicio, al empezar, sobre la petición — no uno por llamada sobre cada intento. Es más
     * barato y llega antes: en vez de negar N veces, no ofrece.
     *
     * Sin `agent.conditionalCatalog` no se pregunta nada y el catálogo es el de siempre. Y si el
     * juicio no se puede emitir, **también** se ofrece todo: recortar por no haber podido preguntar
     * sería censurar a ciegas, y una app sin red se quedaría sin agente.
     */
    /**
     * Qué dijo el clasificador de la petición — y CADA desenlace con su nombre, no un booleano.
     *
     * La primera forma devolvía `bool`, y con eso CUATRO situaciones distintas colapsaban en el mismo
     * `false` → catálogo completo: el veredicto CHANGES real, una excepción de red, una respuesta sin
     * veredicto, y una respuesta con las dos palabras. Ninguna dejaba huella — el catch era mudo.
     *
     * Lo encontró la revisión adversaria del pre-registro de Q-P19-J, donde la divergencia de lecturas
     * ES el mensurando: un hipo del endpoint habría fabricado un «CHANGES» indistinguible del real, y
     * la tanda habría concluido «la ambigüedad se sortea» sobre un fallo de infraestructura. Es la
     * sexta vez que este programa está a punto de medir su propio instrumento.
     *
     * Los valores: `off` (la app no pidió catálogo condicionado) · `no-judge` (sin credencial) ·
     * `reads` · `changes` · `no-verdict` (contestó sin la palabra) · `unreachable` (excepción). Sólo
     * `reads` recorta el catálogo; todos los demás lo dejan completo, que es el comportamiento de
     * siempre — lo que cambia es que ahora cada uno se llama por su nombre.
     */
    private function clasificarPeticion(string $prompt): string
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        if (($config instanceof Config ? $config->get('agent.conditionalCatalog') : null) !== true) {
            return 'off';
        }

        $juez = $this->llm();
        if ($juez === null) {
            return 'no-judge';
        }

        // LA PREGUNTA SE HACE POR LA INTENCIÓN, no por la mecánica. Su primera forma —«¿llevar esto a
        // cabo requiere cambiar algo?»— contestó CHANGES ante «¿qué deja de funcionar si deshabilito
        // X?», porque la petición NOMBRA una acción aunque sea hipotética. Preguntando qué quiere la
        // persona —saber algo, o que el sistema quede distinto— acierta en los dos casos.
        $pregunta = <<<TXT
            Read this request and decide ONE thing.

            «{$prompt}»

            Does the person want the state of the system to be DIFFERENT after this, or do they want to
            KNOW something?

            - They want to know something  → answer READS
            - They want the system changed → answer CHANGES

            A hypothetical («what would happen if…») is a request to KNOW. Your whole answer is one word.
            TXT;

        try {
            $r = $juez->generateResponse($pregunta, maxTokens: 20);
        } catch (\Throwable $e) {
            // El fallo SE DICE — un clasificador caído que calla se ve idéntico a uno que contestó
            // CHANGES, y esa confusión ya estuvo a punto de arruinar una medición.
            (new StderrLogger())->warning('el clasificador no pudo opinar; el catálogo va completo', [
                'error' => $e->getMessage(),
            ]);

            return 'unreachable';
        }

        $texto = \is_string($r['content'] ?? null) ? $r['content'] : '';

        // Se busca la palabra EXPLÍCITA. Un párrafo sin veredicto no recorta nada: tratar un silencio
        // como «sólo lee» quitaría herramientas por una opinión que nadie emitió. Y una respuesta con
        // LAS DOS palabras tampoco es un veredicto — es el modelo dudando en voz alta.
        $dijoReads = preg_match('/\bREADS\b/i', $texto) === 1;
        $dijoChanges = preg_match('/\bCHANGES\b/i', $texto) === 1;

        return match (true) {
            $dijoReads && !$dijoChanges => 'reads',
            $dijoChanges && !$dijoReads => 'changes',
            default => 'no-verdict',
        };
    }

    /** El mismo modelo que corre al agente, para el que lo juzga. */
    // `protected` por lo mismo que `ask()`: es una costura que sale a la red, y una prueba tiene que
    // poder sustituirla sin red y sin llave. Antes era `private` y el clasificador quedó sin prueba
    // unitaria — sus controles vivían sólo en el laboratorio.
    protected function llm(): ?LlmService
    {
        $credencial = $this->credential();
        if ($credencial === null || !class_exists(LlmService::class)) {
            return null;
        }

        [$proveedor, $llave, $modelo] = $credencial;

        return new LlmService(
            $llave,
            $modelo,
            $proveedor,
            new NullLogger(),
            baseUrl: $this->baseUrl(),
            extraHeaders: $this->extraHeaders(),
        );
    }

    /**
     * El observador de la entrada, cuando hay sesión donde apendarla.
     *
     * Devuelve `null` sin sesión, y eso NO es una degradación silenciosa: `agent:observe` distingue
     * «nadie grabó la entrada» de «no se le ofreció nada», así que una corrida sin observar se lee
     * como lo que es en vez de parecer un agente al que no le dieron herramientas.
     */
    protected function observadorDeEntrada(): ?IntakeObserver
    {
        $sesion = $this->intakeSession;
        if ($sesion === null) {
            return null;
        }

        $almacen = $this->sessions();

        return $almacen === null ? null : new IntakeObserver($almacen, $sesion, $this->declaredWindow, $this->redactRoot());
    }

    protected function sessions(): ?SessionStore
    {
        if (!class_exists(SessionStore::class)) {
            return null;
        }

        // CUANDO HAY SUPERFICIE, EL ALMACÉN LO CONSTRUIMOS NOSOTROS.
        //
        // `DIContainer::has()` contesta que sí tanto a lo que alguien declaró como a lo que el
        // contenedor puede FABRICAR, y `SessionStore` es fabricable en cuanto haya un
        // `EventStoreInterface` registrado. Preguntando primero por él, el contenedor devolvería una
        // sesión armada por su cuenta —sin puente—, el agente seguiría escribiendo y el tablero se
        // quedaría quieto sin que nada fallara. Lo encontró la prueba de cableado, no el diseño.
        $superficie = $this->broadcaster();

        // EL ALMACÉN DE EVENTOS SE CAPTURA AL COMPONER, y en cada rama. Es lo que permite que el
        // veredicto de cierre apende su hecho al MISMO stream que la sesión escribe. La única rama
        // que no puede capturarlo es la del `SessionStore` ya construido sin `EventStoreInterface`
        // registrado: ahí el log no es alcanzable y el veredicto viaja sólo en el sobre — dicho
        // aquí, no descubierto depurando.
        $this->sessionEvents = null;

        if ($superficie !== null && $this->container->has(EventStoreInterface::class)) {
            $eventos = $this->container->get(EventStoreInterface::class);
            if ($eventos instanceof EventStoreInterface) {
                $puenteado = new BroadcastingEventStore($eventos, $superficie);
                $this->sessionEvents = $puenteado;

                return new SessionStore($puenteado);
            }
        }

        if ($this->container->has(SessionStore::class)) {
            $declarado = $this->container->get(SessionStore::class);
            if ($declarado instanceof SessionStore) {
                if ($this->container->has(EventStoreInterface::class)) {
                    $eventos = $this->container->get(EventStoreInterface::class);
                    if ($eventos instanceof EventStoreInterface) {
                        $this->sessionEvents = $eventos;
                    }
                }

                return $declarado;
            }
        }

        if ($this->container->has(EventStoreInterface::class)) {
            $eventos = $this->container->get(EventStoreInterface::class);
            if ($eventos instanceof EventStoreInterface) {
                $this->sessionEvents = $eventos;

                return new SessionStore($eventos);
            }
        }

        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return null;
        }

        $directorio = $kernel->root() . '/var';
        if (!is_dir($directorio) && !mkdir($directorio, 0o775, true) && !is_dir($directorio)) {
            return null;
        }

        // ONE log per process, not one per question: a leg asks for its store seven times (the outsider check, the
        // run, the intake observer, the orchestrator, the system prompt, the ask) and the console once more for the
        // sequence receipt, and each fresh store read the whole session again and kept its own copy — four copies
        // of a 21 MB session alive at once was the 128 MB death of greenhouse evidence/1042. The same store
        // remembers what it read and asks the file only for what was appended since (greenhouse evidence/1045).
        $ruta = $directorio . '/agent-sessions.jsonl';
        if (self::$sessionLog === null || self::$sessionLog[0] !== $ruta) {
            self::$sessionLog = [$ruta, new FileEventStore($ruta)];
        }
        $archivo = $this->conPuente(self::$sessionLog[1]);
        $this->sessionEvents = $archivo;

        return new SessionStore($archivo);
    }

    /**
     * El mismo almacén, empujando a la superficie — si hay alguien a quien empujarle.
     *
     * ── POR QUÉ AQUÍ Y NO EN UN «BOOT» APARTE ───────────────────────────────────────────────────
     *
     * Porque éste es el ÚNICO lugar donde se decide qué almacén usa una sesión. Un puente montado en
     * otra parte tendría que adivinar cuál de los tres caminos de arriba se tomó, y el día que no
     * coincidiera dejaría de empujar sin que nada fallara: el agente seguiría escribiendo, el tablero
     * se quedaría quieto, y nadie tendría por qué sospechar. Es exactamente la forma del defecto que
     * este repositorio lleva un mes cazando —lo declarado que nunca aterriza—, y aterrizarlo aquí es
     * lo que impide que se repita.
     *
     * ── DOS FORMAS DE PRENDERLO, Y NINGUNA OBLIGA A INSTALAR NADA ───────────────────────────────
     *
     * La app puede registrar su propio {@see SurfaceBroadcaster} —cualquier transporte— o, si ya
     * tiene un hub Mercure en el contenedor, se envuelve solo. Sin ninguno de los dos, esto devuelve
     * el almacén intacto: una app sin tablero no paga nada, ni siquiera una dependencia.
     */
    private function conPuente(EventStoreInterface $eventos): EventStoreInterface
    {
        $superficie = $this->broadcaster();

        return $superficie === null ? $eventos : new BroadcastingEventStore($eventos, $superficie);
    }

    /**
     * EL PULSO DEL MODELO — el cable que el LlmService late por cada trozo REAL que llega.
     *
     * Con una superficie viva (la TUI registrada como `SurfaceBroadcaster`), devuelve un closure que
     * le empuja un hecho `activity` por chunk: la pantalla avanza un cuadro del spinner por evento,
     * no por reloj (greenhouse evidence/0307, promesa `tui-says-what-it-is-doing`). *Si el modelo se
     * cuelga y no llega ningún trozo, no late — que es exactamente lo honesto.* Sin superficie —un
     * `coa agent` de script, sin humano mirando— devuelve null y el LlmService no streamea.
     *
     * Se throttlea a ~12 fps: a ~65 tokens/s un repintado por token es trabajo de más sin cuadro
     * nuevo que se note. El primer trozo SIEMPRE late (saca el estado del «preguntando…» inicial).
     *
     * @return (\Closure(string): void)|null
     */
    /**
     * ¿El `LlmService` instalado admite el pulso por chunk? `onStreamChunk` llegó en una versión
     * posterior de `milpa/ai-gateway` —una capacidad opcional cuya versión esta app no fija—, así
     * que se lee el constructor real: si declara el parámetro, se cablea el streaming; si no, la app
     * corre sin él en vez de reventar (born-green, degradar no romper).
     */
    private function llmServiceAdmiteStreaming(): bool
    {
        $constructor = (new \ReflectionClass(LlmService::class))->getConstructor();
        if ($constructor === null) {
            return false;
        }

        foreach ($constructor->getParameters() as $parametro) {
            if ($parametro->getName() === 'onStreamChunk') {
                return true;
            }
        }

        return false;
    }

    /** The house root whose secret values redaction matches, or null when no kernel is in the container. */
    protected function redactRoot(): ?string
    {
        return $this->container->has(Kernel::class) ? $this->container->get(Kernel::class)->root() : null;
    }

    /**
     * The model's own answer, with the house's secret values taken out — the ONE place the answer is redacted,
     * used both where it is recorded as the assistant turn and where the operation returns it to a surface
     * (greenhouse decisions/0608). The raw answer stays for the house's own reading of it (the trial it names).
     */
    protected function redactedAnswer(string $respuesta): string
    {
        return \Milpa\AppRuntime\Config\SecretRedaction::inText($respuesta, $this->redactRoot());
    }

    protected function progresoDelModelo(): ?\Closure
    {
        $superficie = $this->broadcaster();
        if ($superficie === null) {
            return null;
        }

        $ultimo = 0.0;
        $buffer = '';
        $ultimoFlush = 0.0;
        // THE LIVE VIEW IS REDACTED, ACROSS ITS CHUNKS (greenhouse decisions/0608). The reasoning the surface
        // paints arrives a batch at a time; a secret split between two batches must still come out masked. The
        // stream redactor holds the value set once (SecretRedaction) and the last few characters back, so a value
        // straddling two batches is caught whole before any of it is let out.
        $redactor = new \Milpa\AppRuntime\Config\StreamingSecretRedaction($this->redactRoot());
        $emit = static function (string $topic, array $payload) use ($superficie): void {
            try {
                $superficie->broadcast($topic, $payload);
            } catch (\Throwable) {
                // Live view is observation, never a gate on the model turn (greenhouse evidence/1282):
                // a broadcaster failure loses that live pulse, never the run.
            }
        };

        // EL PENSAMIENTO, ARMÁNDOSE EN VIVO (greenhouse decisions/0190). El callback ahora late con dos
        // clases de trozo: `reasoning` (el modelo pensando) y `content` (la respuesta). Los trozos de
        // reasoning se transmiten al stream de ESTA sesión —`milpa/sessions/<id>`, el topic que la
        // superficie ya escucha— para que el humano vea las palabras aparecer; se acumulan y se sueltan
        // por lotes (~40 chars o ~50ms) para no volver un token en una petición al hub. Un `content`
        // suelta primero la cola de reasoning pendiente (para no perder el final del bloque) y luego
        // mantiene el pulso `thinking` de antes. Sin sesión —un `coa agent` de script— no se transmite.
        return function (string $pieza, string $kind = 'content') use ($emit, &$ultimo, &$buffer, &$ultimoFlush, $redactor): void {
            $sesion = $this->intakeSession;

            if ($kind === 'reasoning') {
                if ($sesion === null) {
                    return;
                }
                $buffer .= $pieza;
                $ahora = microtime(true);
                if ($ahora - $ultimoFlush < 0.05 && mb_strlen($buffer) < 40) {
                    return;
                }
                $ultimoFlush = $ahora;
                $seguro = $redactor->push($buffer);
                $buffer = '';
                if ($seguro !== '') {
                    $emit('milpa/sessions/' . $sesion, [
                        'session' => $sesion,
                        'kind' => 'reasoning',
                        'reasoning' => ['delta' => $seguro],
                    ]);
                }

                return;
            }

            // content: the reasoning block ends — push any pending batch AND ALWAYS let the redactor's held tail
            // out (greenhouse decisions/0608). The tail (up to the longest secret, less one) is held back on every
            // push; if the last batch already emptied the buffer, only flush() releases it — without this the live
            // view loses the end of every thinking block. flush() also resets the redactor: one block, one window.
            if ($sesion !== null) {
                $seguro = ($buffer !== '' ? $redactor->push($buffer) : '') . $redactor->flush();
                $buffer = '';
                if ($seguro !== '') {
                    $emit('milpa/sessions/' . $sesion, [
                        'session' => $sesion,
                        'kind' => 'reasoning',
                        'reasoning' => ['delta' => $seguro],
                    ]);
                }
            }

            $ahora = microtime(true);
            if ($ahora - $ultimo < 0.08) {
                return;
            }
            $ultimo = $ahora;
            $emit('progress', [
                'kind' => 'activity',
                'activity' => ['state' => 'thinking'],
            ]);
        };
    }

    /** A quién se le empuja, si hay alguien. */
    protected function broadcaster(): ?SurfaceBroadcaster
    {
        if (!class_exists(BroadcastingEventStore::class)) {
            return null;
        }

        if ($this->container->has(SurfaceBroadcaster::class)) {
            $declarado = $this->container->get(SurfaceBroadcaster::class);
            if ($declarado instanceof SurfaceBroadcaster) {
                return $declarado;
            }
        }

        // Sin puerto declarado, sirve el hub que ya esté configurado. Se pregunta por el NOMBRE y no
        // por la clase para no arrastrar `milpa/mercure` como dependencia de este proyecto.
        $hub = $this->container->has('Milpa\\Mercure\\MercureService')
            ? $this->container->get('Milpa\\Mercure\\MercureService')
            : null;

        return \is_object($hub) && method_exists($hub, 'publish') ? new MercureBroadcaster($hub) : null;
    }

    /**
     * Lo que el agente sabe de esta app antes de que nadie le pregunte nada.
     *
     * ── POR QUÉ NO ES UNA LÍNEA ─────────────────────────────────────────────────────────────────
     *
     * Era una: «usa las herramientas y no inventes resultados». Suena suficiente y no lo es, porque
     * las herramientas dicen QUÉ se puede hacer y no CÓMO está armada la app. Medido: a «quiero
     * guardar en sqlite en vez de json, dime qué cambio» el agente contestó que creara un
     * `SQLitePersistencePlugin` con `make plugin`. Inventó un plugin que no existe para resolver algo
     * que es una línea de `config/app.php` — y no estaba desobedeciendo, estaba llenando un hueco.
     * Un agente sin contexto no se calla: adivina.
     *
     * ── LAS DOS COSTURAS ────────────────────────────────────────────────────────────────────────
     *
     * `getPromptSections()` es la de siempre: vive en `ToolProviderInterface`, los stubs que este
     * framework genera ya traen su marcador `// {coa:tool-prompts}`, `PluginsManager` sabe juntarlas
     * — y NADIE las leía. Un plugin que contribuye herramientas también contribuye lo que hay que
     * saber para usarlas, y ese texto se estaba tirando. Es el quinto valor producido y descartado
     * que aparece esta semana, después de `merge`, `guidance`, el sabor del verify y el inventario.
     *
     * `agent.instructions` en `config/app.php` es la otra: lo que esta app en particular quiere que
     * su agente sepa y que no le toca a ningún plugin decir.
     *
     * Es `protected` por la misma razón que {@see ask()}: para poder mirarlo desde una prueba sin
     * salir a la red. Un prompt de sistema que nadie puede leer se convierte en el lugar donde se
     * acumulan afirmaciones que ya no son ciertas.
     */
    /**
     * @param list<string> $herramientas los nombres que de verdad viajan en esta corrida
     */
    /**
     * Load one skill's body for the agent to follow. Blocks skills the author barred from the model
     * (`disable-model-invocation: true`): the tool the agent calls must honour that flag, or the bar
     * is decorative.
     *
     * @return array{ok: bool, name?: string, body?: string, error?: string}
     */
    /**
     * Project every skill this app carries, for a surface to show. Reads only — the invocation flags
     * come from the backend, never computed by a client that must not decide them.
     *
     * @return array{ok: bool, skills: list<array{name: string, description: string, modelInvocable: bool, userInvocable: bool, bodyChars: int}>}
     */
    /**
     * Project the specialist roles this app declares (`.milpa/agents/*.md`), each with the skills it
     * preloads. Reads only. A role NAMES authority that already governs (deny/first/produces); the
     * skills it lists only suggest — the runtime injects them, it does not govern by them.
     *
     * @return array{ok: bool, roles: list<array<string, mixed>>}
     */
    /**
     * Compose a specialist role from the UI: write `.milpa/agents/<name>.md`. A role without a brief
     * is refused — restrictions with no prose are a muzzle wearing a name, not a specialist (the same
     * invariant {@see AgentRole} enforces at construction).
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, name?: string, path?: string, error?: string}
     */
    private function declareRole(array $input): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return ['ok' => false, 'error' => 'no kernel: roles are written under the app root'];
        }

        $name = strtolower(trim((string) ($input['name'] ?? '')));
        if ($name === '' || preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?\z/', $name) !== 1) {
            return ['ok' => false, 'error' => 'name must be lowercase letters, numbers and single hyphens'];
        }
        $prompt = trim((string) ($input['prompt'] ?? ''));
        if ($prompt === '') {
            return ['ok' => false, 'error' => 'a role needs a brief: restrictions without a prompt are a muzzle, not a specialist'];
        }

        $list = static function (mixed $v): array {
            $items = \is_array($v) ? $v : (\is_string($v) ? explode(',', $v) : []);

            return array_values(array_filter(array_map(static fn ($x): string => trim((string) $x), $items), static fn (string $x): bool => $x !== ''));
        };
        $skills = $list($input['skills'] ?? null);
        $deny = $list($input['deny'] ?? null);
        $produces = trim((string) ($input['produces'] ?? ''));

        $front = "---\nname: {$name}\n";
        if ($produces !== '') {
            $front .= "produces: {$produces}\n";
        }
        if ($skills !== []) {
            $front .= 'skills: ' . implode(', ', $skills) . "\n";
        }
        if ($deny !== []) {
            $front .= 'deny: ' . implode(', ', $deny) . "\n";
        }
        $front .= "---\n";

        $dir = $kernel->root() . '/.milpa/agents';
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => "could not create {$dir}"];
        }
        $path = "{$dir}/{$name}.md";
        if (@file_put_contents($path, $front . $prompt . "\n") === false) {
            return ['ok' => false, 'error' => "could not write {$path}"];
        }

        return ['ok' => true, 'name' => $name, 'path' => ".milpa/agents/{$name}.md"];
    }

    /** A RoleRegistry loaded with this app's roles (`.milpa/agents/*.md`) — the spawner delegates by these. */
    private function rolesRegistry(): RoleRegistry
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $registry = new RoleRegistry();
        if ($kernel instanceof Kernel) {
            $registry->loadFrom($kernel->root() . '/.milpa/agents');
        }

        return $registry;
    }

    /** A SkillRegistry rooted at this app, so a spawned role can be born with its skills' bodies. */
    private function skillsRegistryForSpawn(): SkillRegistry
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;

        return $this->skillsOf($kernel instanceof Kernel ? $kernel->root() : '');
    }

    /**
     * The skills of the house at this root: its own, and those of the packages allowed to carry one (greenhouse
     * decisions/0592), read again each time — a skill the house just landed is there on the next call.
     *
     * A host that registered how its skills are found — a registry, or `fn (string $root): SkillRegistry` — is
     * asked instead.
     */
    private function skillsOf(string $root): SkillRegistry
    {
        $own = $this->container->has(SkillRegistry::class) ? $this->container->get(SkillRegistry::class) : null;
        if ($own instanceof \Closure) {
            $own = $own($root);
        }

        return $own instanceof SkillRegistry ? $own : new SkillRegistry($root);
    }

    /** @return array{ok: bool, roles: list<array<string, mixed>>} */
    private function listRoles(): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return ['ok' => false, 'roles' => []];
        }

        $registry = new RoleRegistry();
        $registry->loadFrom($kernel->root() . '/.milpa/agents');

        return ['ok' => true, 'roles' => array_map(static fn (AgentRole $r): array => $r->toArray(), $registry->all())];
    }

    /** @return array{ok: bool, skills: list<array<string, mixed>>} */
    private function listSkills(): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return ['ok' => false, 'skills' => []];
        }

        $skills = array_map(static fn (Skill $s): array => [
            'name' => $s->name,
            'description' => $s->description,
            'modelInvocable' => $s->modelInvocable,
            'userInvocable' => $s->userInvocable,
            'bodyChars' => \strlen($s->body),
            // WHERE IT CAME FROM, and what it needs to be advertised (greenhouse decisions/0592).
            'origin' => $s->origin,
            'requires' => $s->requires,
        ], $this->skillsOf($kernel->root())->all());

        return ['ok' => true, 'skills' => $skills];
    }

    /**
     * Load one skill's body for the MODEL — the door on its table, and the bar it honours is
     * `disable-model-invocation`: a skill barred from the model is refused, or the bar is decorative.
     *
     * @return array{ok: bool, name?: string, body?: string, error?: string}
     */
    private function loadSkill(string $name): array
    {
        $skill = $this->skillNamed($name);
        if (!$skill instanceof Skill) {
            return $skill;
        }
        if (!$skill->modelInvocable) {
            return ['ok' => false, 'error' => "skill '{$name}' is user-invocable only; ask the human to run it"];
        }

        return $this->wrappedSkill($skill);
    }

    /**
     * Hand a HUMAN the body of a user-invocable skill (greenhouse decisions/0202, review).
     *
     * The bar it honours is the other flag, `user-invocable`: a human may run any skill the author
     * left open to them — including one marked `disable-model-invocation`, which {@see loadSkill()}
     * refuses — and is refused the background knowledge marked `user-invocable: false`. Who is
     * knocking is not an argument: this operation rides the human's surfaces and never the model's
     * table ({@see AgentTable}), so the invoker is the surface itself.
     *
     * @return array{ok: bool, name?: string, body?: string, error?: string}
     */
    private function invokeSkill(string $name): array
    {
        $skill = $this->skillNamed($name);
        if (!$skill instanceof Skill) {
            return $skill;
        }
        if (!$skill->userInvocable) {
            return ['ok' => false, 'error' => "skill '{$name}' is not user-invocable"];
        }

        return $this->wrappedSkill($skill);
    }

    /**
     * The skill of that name, or the refusal to hand back — shared by both doors so «unknown» reads
     * the same whoever knocks.
     *
     * @return Skill|array{ok: false, error: string}
     */
    private function skillNamed(string $name): Skill|array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return ['ok' => false, 'error' => 'no kernel: skills are read from the app root'];
        }

        $skill = $this->skillsOf($kernel->root())->get($name);
        if ($skill === null) {
            return ['ok' => false, 'error' => "unknown skill: {$name}"];
        }

        return $skill;
    }

    /**
     * The body wrapped the way the reference harnesses do: named, and carrying the skill's base
     * directory so the agent can reach any bundled scripts/ or references/ the skill ships.
     *
     * @return array{ok: true, name: string, body: string}
     */
    private function wrappedSkill(Skill $skill): array
    {
        $resources = $skill->directory !== ''
            ? "<skill_resources>Base directory for this skill: {$skill->directory}</skill_resources>\n"
            : '';
        $wrapped = "<skill_content name=\"{$skill->name}\">\n{$resources}{$skill->body}\n</skill_content>";

        return ['ok' => true, 'name' => $skill->name, 'body' => $wrapped];
    }

    /**
     * The system prompt of one leg, assembled from what this app is and what this session stands on.
     *
     * This also replaces the skill projection captured by the current invocation.
     *
     * @phpstan-impure
     *
     * @param list<string> $herramientas the tool names that really travel in this run
     * @param Session|null $session      the session as captured for this run — its goal and mode
     *                                   shape the prompt (greenhouse decisions/0202); null without one
     */
    protected function systemPrompt(array $herramientas = [], ?Session $session = null): string
    {
        $partes = [
            'You are the agent of this Milpa app. Use the tools to answer; do not invent results. If '
            . 'a tool answers with `guidance`, that guidance is the real next step: repeat it instead of '
            . 'improvising one.',
        ];

        // THE STANDING GOAL, and what it buys in the automatic mode (greenhouse decisions/0202).
        //
        // The goal is the human's standing intent — mutable mid-session through `agent:goal` — and
        // the gate already reads it as the standing ask (decisions/0009). Said here so the model
        // reads every turn against it. In `auto` it also bounds the questions the MODEL itself would
        // ask: nothing that reaching the goal necessarily entails gets asked. What it does NOT buy is
        // said in the same breath, because this is where a model could believe otherwise: a
        // signature and a third-party egress stop in every mode, and neither the goal nor the mode
        // pre-consents them — the gate asks for those on its own.
        if ($session !== null && $session->goal !== '') {
            $objetivo = "The standing goal of this session, declared by the human: {$session->goal}\n"
                . 'Read every turn against it: what the human asks now and this goal, together, are the standing ask.';
            if ($session->mode === AutonomyMode::Auto) {
                $objetivo .= "\n\nThe human declared that goal and chose the automatic mode. Do not ask about anything "
                    . 'that reaching the goal necessarily entails — act. Ask only about what lies outside the goal. '
                    . 'What still stops in every mode: a call that requires a signature, and anything that reaches a '
                    . "third party — the house's gate asks for those on its own, and nothing pre-consents them, "
                    . 'not this goal and not the mode.';
            }
            $partes[] = $objetivo;
        }

        // Re-read the leg's own durable facts after invocation declarations have landed. The
        // child branch already supplies its own Session, so no parent context is cached here.
        if ($session !== null && ($store = $this->sessions()) !== null) {
            $deliveryContext = DeliveryContext::section($store->stream($session->id), $session->id);
            if ($deliveryContext !== '') {
                $partes[] = $deliveryContext;
            }
            $diagnostic = DiagnosticContract::read($store->stream($session->id), $session->id);
            if ($diagnostic !== null) {
                $partes[] = 'Declared diagnostic criterion: ' . json_encode($diagnostic['criterion'], JSON_THROW_ON_ERROR)
                    . "\nReturn only the declared JSON projection, using the complete document actually read. This criterion grants no permissions.";
            }

        }

        $partes[] =
            // Lo que un agente necesita para no inventar un plugin donde había una línea de config.
            "How this app is built:\n"
            . "- Everything it can do is a declared operation; the tools you see ARE those operations.\n"
            . "- Plugins are declared in `config/plugins.php`. Scaffolding one does NOT enable it: you must add its class to that list.\n"
            . "- Persistence comes from `config/app.php`, the `storage` block: `driver` is `file`, `sqlite`, `mysql` or `memory`\n"
            . "  (with its `path` or its `dsn`). What `make entity` and `make crud` write already reads that block through\n"
            . "  `Milpa\\Data\\RepositoryFactory`, so switching backend is that one line and nothing more. You do NOT need a\n"
            . "  persistence plugin, and none exists.\n"
            . "- Doctrine belongs to the legacy convention, not this one. The entities `make` writes implement\n"
            . '  `Milpa\\Data\\EntityInterface`: no ORM attributes, no mapping.'
            // A ROUTE IS CONFIRMED BY ASKING IT (greenhouse decisions/0549). Measured on a copy of Rod's first live run
            // (t-0074, B-c): /blog answered 500 and the resident, reading `BlogController.php`, wrote «GET /blog → 200».
            // Said only when the tool travels: a name the model cannot call is a step it cannot take.
            . (\in_array('route_observe', $herramientas, true)
                ? "\n- To confirm a route serves, call `route_observe` with its path (e.g. /<path>): the house requests it the way a\n"
                    . '  browser does and says the status and, on a server error, its cause. Never conclude it from reading its code.'
                : '');

        // WHAT A TOKEN IS, before a model fills the word in (greenhouse decisions/0551). An agent that met
        // «Bearer token» on a new house called it a JWT and planned around claims that do not exist; the
        // house never says JWT for its own tokens, so the guess came from silence. Said only where the
        // house can mint one: without identity there is no token to describe.
        if (Capabilities::installed('identity')) {
            $partes[count($partes) - 1] .= "\n- A caller authenticates over HTTP with `Authorization: Bearer <token>` (or MILPA_TOKEN in the\n"
                . "  terminal). The token is OPAQUE: 64 hex characters minted by `token:new`, of which the house keeps only the\n"
                . '  hash. It is not a JWT — there are no claims to decode; its actor and scopes live in the house.';
        }

        // LA INSTRUCCIÓN DEL PLAN, QUE AHORA SE PUEDE APAGAR.
        //
        // Sin esto, las herramientas existen y no se usan. Un modelo que puede anotar su plan y no sabe
        // que le conviene, no lo anota — y el plan es lo único que sobrevive a una compactación para
        // decirle qué sigue.
        //
        // Va detrás de `agent.planInstruction` porque el brazo A de Q-P20-B mide el piso sin ella. Y
        // hay una ironía que vale la pena dejar escrita donde vive: el tercer renglón le pide seguir un
        // plan que **el bucle nunca le enseña** — `AgentOrchestrator` no conocía `Todo` hasta que
        // apareció {@see \Milpa\AiGateway\PlanBoard}. Ésa es la pregunta entera en una frase.
        if ($this->instruccionDePlan($herramientas)) {
            $partes[] = "When the work takes more than two or three steps:\n"
                . "- Write a plan with `plan` BEFORE you start, and add a todo with `todo` for each part.\n"
                . "- Mark a `todo` `done` AS SOON AS you finish each one, not at the end.\n"
                . '- If a session already carries a plan and todos, follow those instead of writing new ones: they are yours, from before.';
        }

        // LO QUE ESTA APP TRAE PUESTO, dicho por los paquetes mismos.
        //
        // Es la mitad del contrato de capacidades que no son operaciones: un paquete no sólo agrega
        // herramientas, agrega CONTEXTO. Sin esto, el agente tendría que deducir de la lista de
        // herramientas qué clase de app opera —si persiste, si sabe quién llama, si puede pausarse— y
        // deducir es una decisión más, que es lo que llevamos cuatro tandas midiendo que cuesta.
        //
        // Y va aquí y no en una constante porque una app tiny y una completa son apps distintas: un
        // prompt que hablara de tokens en una app sin identidad estaría describiendo otra.
        $puesto = Capabilities::briefing();
        if ($puesto !== []) {
            $partes[] = "What this app has installed:\n- " . implode("\n- ", $puesto);
        }

        // THE CONSTITUTION REACHES THE AGENT (greenhouse decisions/0485). Measured: a rule taught once was kept
        // as a foundation boundary 5 of 5 times, and a later session building the reader's page honoured it 0 of
        // 5 — the house wrote its constitution and nobody building in it read it. With it here, 4 of 5.
        $constitucion = $this->constitution();
        if ($constitucion !== null) {
            $partes[] = $constitucion;
        }

        // Skills — non-deterministic guidance the agent reaches for by judgment, not tools it runs.
        // Only the model-invocable ones are advertised: a skill barred from the model
        // (`disable-model-invocation`) is withheld here so the agent never reaches for it.
        // The executor's current offer governs the announcement TWICE (greenhouse decisions/0592): there is no
        // instruction to load a skill without the loader, and a skill is named only when the tools it says it
        // needs are on the offer — what a session cannot use, it does not read about.
        $kernelSkills = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $skillOffset = \strlen(implode("\n\n", $partes));
        $skillRegistry = $kernelSkills instanceof Kernel ? $this->skillsOf($kernelSkills->root()) : null;
        $initialSkillSection = '';
        if ($skillRegistry !== null && $skillRegistry->modelInvocable() !== []) {
            $announced = $skillRegistry->announcement(array_values(array_filter($herramientas, '\is_string')));
            if ($announced !== '') {
                $partes[] = $announced;
                $initialSkillSection = "\n\n" . $announced;
            }
        } else {
            $skillRegistry = null;
        }

        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;

        // El resumen de arquitectura, APAGADO por default (`agent.architectureSummary`).
        //
        // Apagado no por timidez: su efecto está SIN MEDIR — Q-P17-E pregunta cuánta arquitectura
        // derivada hay que entregar sin que la pidan, y encenderlo por default antes de contestar
        // sería el verde sin medición que este repositorio lleva semanas negándose a escribir. La
        // bandera existe para que el experimento tenga sus dos condiciones sobre el MISMO binario;
        // si la medición lo sostiene, el default cambia y la bandera deja de hacer falta.
        // `true` da el resumen entero; `'pointer'` da SÓLO la línea que nombra la herramienta, en la
        // MISMA ranura del prompt. Lo segundo existe para medir de dónde viene el efecto que Q-P17-G
        // observó: si el puntero solo basta, el resumen son 68 tokens que no compran nada. Misma
        // ranura y mismo texto a propósito — en otra posición, una diferencia podría deberse a dónde
        // está y no a qué dice.
        $modo = $config instanceof Config ? $config->get('agent.architectureSummary') : null;
        if ($modo === true || $modo === 'pointer' || $modo === 'state') {
            $proyector = new ArchitectureSummaryProjector();
            $resumen = match ($modo) {
                'pointer' => $proyector->pointerOnly(),
                'state' => $proyector->stateOnly($this->architectureReport(), $this->providedCapabilities()),
                default => $proyector->section($this->architectureReport(), $this->providedCapabilities()),
            };
            if ($resumen !== '') {
                $partes[] = $resumen;
            }
        }

        $propias = $config instanceof Config ? $config->get('agent.instructions') : null;
        if (\is_string($propias) && trim($propias) !== '') {
            $partes[] = trim($propias);
        }

        // El filtro vive AQUÍ y no sólo en quien recolecta: las partes se unen con una línea en
        // blanco, así que una sección vacía se vuelve un hueco donde el modelo espera contenido.
        // `PluginsManager` intercala cadenas vacías como separador entre plugins, y cualquier host que
        // arme su propia lista puede hacer lo mismo — el ensamblador tiene que aguantarlo.
        foreach ($this->promptSectionsOfPlugins() as $seccion) {
            if (trim($seccion) !== '') {
                $partes[] = trim($seccion);
            }
        }

        $basePrompt = implode("\n\n", $partes);
        $this->skillInstructionProjection = $skillRegistry === null ? null :
            static function (string $system, array $tools) use ($basePrompt, $skillOffset, $skillRegistry, $initialSkillSection): string {
                // Only the section emitted by this builder is ours to project. A custom
                // override that replaces the base prompt retains its own instructions.
                if (!str_starts_with($system, $basePrompt)) {
                    return $system;
                }
                $announced = $skillRegistry->announcement(array_values(array_filter(array_column($tools, 'name'), '\is_string')));

                return substr_replace($system, $announced === '' ? '' : "\n\n" . $announced, $skillOffset, \strlen($initialSkillSection));
            };
        return $basePrompt;
    }

    /**
     * The house's constitution as the agent must read it — domain, objective and the boundaries nothing built
     * here may cross — or null when there is none to state (greenhouse decisions/0485).
     *
     * Read through {@see Foundation::verdict()}, the one authority on it, from the kernel's root. Without a
     * kernel there is no house to speak for: the fallback root would be whatever package runs (a test's, a
     * tool's), so nothing is read. An invalid or indeterminate foundation is never recited — a damaged
     * constitution stated as law would be worse than none.
     */
    protected function constitution(): ?string
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (! $kernel instanceof Kernel) {
            return null;
        }
        $verdict = Foundation::verdict($kernel->root());
        $doc = $verdict['foundation'];
        if ($verdict['verdict'] !== 'founded' || ! \is_array($doc)) {
            return null;
        }
        $lines = ['This house is founded. Its constitution binds everything you build here:'];
        if (\is_string($doc['domain'] ?? null) && trim($doc['domain']) !== '') {
            $lines[] = 'Domain: ' . trim($doc['domain']);
        }
        if (\is_string($doc['objective'] ?? null) && trim($doc['objective']) !== '') {
            $lines[] = 'Objective: ' . trim($doc['objective']);
        }
        $boundaries = array_values(array_filter(
            array_map(static fn (mixed $b): string => \is_string($b) ? trim($b) : '', (array) ($doc['boundaries'] ?? [])),
            static fn (string $b): bool => $b !== '',
        ));
        if ($boundaries !== []) {
            $lines[] = "Boundaries — never cross them:\n- " . implode("\n- ", $boundaries);
        }

        return implode("\n", $lines);
    }

    /**
     * Las capacidades que los plugins arrancados DECLARAN proveer.
     *
     * Aparte del reporte porque el reporte no las tiene: la resolución la mueven los requisitos, así
     * que una capacidad que nadie pide no aparece ni en `resolved` ni en `missing`. Sin esta lista, el
     * punto ciego que Q-P17-C midió —provista por dos, consumida por nadie— seguiría invisible
     * también aquí.
     *
     * @return list<string>
     */
    protected function providedCapabilities(): array
    {
        $ids = [];
        foreach ($this->pluginMetadata() as $meta) {
            foreach ($meta->provides as $entrada) {
                $id = \is_string($entrada) ? $entrada : ($entrada['id'] ?? null);
                if (\is_string($id) && $id !== '' && !\in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * El `#[PluginMetadata]` de cada plugin ARRANCADO.
     *
     * @return list<PluginMetadata>
     */
    protected function pluginMetadata(): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return [];
        }

        $metas = [];
        foreach ($kernel->plugins() as $plugin) {
            $atributos = (new \ReflectionClass($plugin))->getAttributes(PluginMetadata::class);
            if ($atributos !== []) {
                $metas[] = $atributos[0]->newInstance();
            }
        }

        return $metas;
    }

    /**
     * El grafo de esta app como reporte, o `null` si no se puede saber.
     *
     * Se diagnostica desde los plugins ARRANCADOS —igual que {@see promptSectionsOfPlugins()}— y no
     * desde `config/plugins.php`: lo que importa es lo que botó, porque un plugin declarado y vetado
     * no aporta capacidades y su línea hablaría de un grafo que no existe.
     *
     * Nunca lanza. Un prompt es lo último que puede tumbar una sesión: si el grafo no se puede
     * diagnosticar, el agente trabaja sin resumen igual que antes de que esto existiera, y sigue
     * teniendo `plugins_architecture` a una llamada. Devolver `null` es decir «no sé», y el proyector
     * ya sabe que eso se calla en vez de rellenar.
     */
    protected function architectureReport(): ?ResolutionReport
    {
        try {
            $registros = [];
            foreach ($this->pluginMetadata() as $meta) {
                $registros[] = [
                    'name' => $meta->name,
                    'version' => $meta->version,
                    'type' => $meta->type,
                    'provides' => array_values($meta->provides),
                    'requires' => array_values($meta->requires),
                    'suggests' => array_values($meta->suggests),
                ];
            }

            return $registros === [] ? null : (new MetadataGraphResolver())->diagnose($registros);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Lo que cada plugin arrancado quiere que el agente sepa sobre sus herramientas.
     *
     * Se camina el kernel y no `PluginsManager` porque lo que importa es lo que BOOTEÓ: un plugin
     * declarado y vetado no tiene herramientas en el registro, así que su sección hablaría de algo que
     * el agente no puede llamar.
     *
     * @return list<string>
     */
    protected function promptSectionsOfPlugins(): array
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return [];
        }

        $secciones = [];
        foreach ($kernel->plugins() as $plugin) {
            if (!$plugin instanceof ToolProviderInterface) {
                continue;
            }

            foreach ($plugin->getPromptSections() as $seccion) {
                // Las vacías se tiran: `PluginsManager` intercala cadenas vacías como separador entre
                // plugins, y un separador que llegue al prompt como sección deja un hueco donde el
                // modelo espera contenido.
                if (trim($seccion) !== '') {
                    $secciones[] = trim($seccion);
                }
            }
        }

        return $secciones;
    }

    /**
     * A dónde va el agente: el proveedor público, o el endpoint que esta app declare.
     *
     * `MILPA_AGENT_BASE_URL` apunta a cualquier cosa compatible con la API de OpenAI — un Ollama en
     * la LAN, un vLLM, un proxy. Existe por dos razones que se parecen poco: probar el bucle sin
     * gastarle tokens a un proveedor público, y correrlo con datos que no pueden salir de la casa.
     */
    private function baseUrl(): ?string
    {
        // La precedencia vive en UN lugar (greenhouse evidence/0166): estaba escrita aquí y otra vez
        // en el banner del chat, y las dos copias no coincidían.
        return AgentEndpoint::baseUrl(
            $this->container->has(Config::class) && ($c = $this->container->get(Config::class)) instanceof Config ? $c : null,
        );
    }

    /**
     * Encabezados extra para el endpoint — auth básica, si la hay.
     *
     * `MILPA_AGENT_BASIC_AUTH` en la forma `usuario:contraseña`. Un endpoint local detrás de auth
     * básica no acepta el Bearer del proveedor, y sin esto la única salida era no usarlo.
     *
     * @return array<string,string>
     */
    private function extraHeaders(): array
    {
        $basica = ProviderCredentials::basicAuth();

        return $basica === null ? [] : ['Authorization' => 'Basic ' . base64_encode($basica)];
    }

    /**
     * What to do when a DECLARED endpoint refused the key it was sent — or null for any other failure.
     *
     * A declared endpoint is sent its OWN key, and only that — the one `provider:declare` wrote as
     * `agent.apiKey`, or `MILPA_AGENT_API_KEY` when none is declared (greenhouse decisions/0589):
     * `OPENAI_API_KEY` and `ANTHROPIC_API_KEY` belong to their providers, and handing one to whatever host
     * `MILPA_AGENT_BASE_URL` names would send a provider's secret to a third party (greenhouse
     * decisions/0551). Measured on a new house (evidence/1085): with only `OPENAI_API_KEY` exported, the
     * endpoint answered 401 to the placeholder and nothing named the variable it wanted. The hint says
     * which key went, names the one to set, and — when a provider key IS in the environment — that it
     * was deliberately not sent. It never prints a value.
     */
    private function endpointKeyHint(\Throwable $e): ?string
    {
        $base = $this->baseUrl();
        $cause = RunTermination::causeOf($e);
        if ($base === null || $cause === null || $cause['kind'] !== 'provider_refused'
            || !\in_array($cause['status'], [401, 403], true)) {
            return null;
        }

        $propia = ProviderCredentials::endpointKey($this->rootOrNull());
        if ($propia !== null) {
            $cual = $propia[1] === 'declared' ? 'the key this house declared (agent.apiKey)' : 'MILPA_AGENT_API_KEY';

            return "the endpoint {$base} refused {$cual} ({$cause['status']}): check it is the key this endpoint expects";
        }

        $ajenas = array_values(array_filter(
            ['OPENAI_API_KEY', 'ANTHROPIC_API_KEY'],
            static fn (string $v): bool => ProviderCredentials::providerKey(strtolower(substr($v, 0, -8))) !== null,
        ));
        $nota = $ajenas === []
            ? ''
            : '; ' . implode(' and ', $ajenas) . ' ' . (\count($ajenas) === 1 ? 'is' : 'are')
                . ' never sent to a declared endpoint — a provider key stays with its provider';

        return "the endpoint {$base} answered {$cause['status']}: it wants a key and this house sent none of its own "
            . "(none is declared and MILPA_AGENT_API_KEY is not set){$nota}. Declare the endpoint's key with "
            . '`' . Capabilities::cli() . 'provider:declare --key=agent.apiKey --file=<a file outside this app> --sign`, '
            . 'or export MILPA_AGENT_API_KEY, and run it again';
    }

    /**
     * La llave, el proveedor y el modelo — de las variables de entorno, o `null` si no hay ninguna.
     *
     * Anthropic primero porque es el default de la casa. El modelo se puede fijar en `config/app.php`
     * (`agent.model`) y si no se usa el de cada proveedor.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function credential(): ?array
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $modeloDeclarado = AgentEndpoint::model($config instanceof Config ? $config : null);

        // Un endpoint propio manda: quien apuntó su agente a un modelo local no quiere que una
        // ANTHROPIC_API_KEY olvidada en el entorno lo mande a otro lado —y a cobrar.
        if ($this->baseUrl() !== null) {
            // ITS OWN KEY, AND THE DECLARED ONE FIRST (greenhouse decisions/0589): `provider:declare` wrote
            // `agent.apiKey` and nothing here read it, so the only key that worked was the one no redaction knew.
            $llavePropia = ProviderCredentials::endpointKey($this->rootOrNull());

            return [
                'openai',
                $llavePropia[0] ?? 'local',
                // WHO OWNS THIS FALLBACK, AND WHY (greenhouse decisions/0542): the house's lab model on
                // 2026-08-04, when a request to its own endpoint needed some name. It is now the last resort only:
                // a declared model wins, then the ONE model the endpoint serves. It remains for an endpoint that
                // serves several or does not answer; a llama.cpp server ignores it, and the return records who
                // actually answered.
                AgentEndpoint::requestedModel($config instanceof Config ? $config : null) ?? 'qwen3-coder:30b',
            ];
        }

        $anthropic = ProviderCredentials::providerKey('anthropic');
        if ($anthropic !== null) {
            return ['anthropic', $anthropic, $modeloDeclarado ?? 'claude-sonnet-4-6'];
        }

        $openai = ProviderCredentials::providerKey('openai');
        if ($openai !== null) {
            return ['openai', $openai, $modeloDeclarado ?? 'gpt-4o'];
        }

        return null;
    }

    /**
     * Las operaciones de esta app, proyectadas como herramientas — las MISMAS que ve un cliente MCP.
     *
     * Se proyecta contra un registry nuevo y no contra el del kernel: el del kernel puede traer
     * herramientas que un plugin registró con `#[Tool]`, y las queremos también, pero armar el
     * catálogo aquí es lo que garantiza que el agente vea lo mismo que `bin/mcp-server.php` expone.
     */
    /**
     * The tool names of every live operation whose declared effects fall in one of the given classes.
     *
     * Resolved from the booted catalogue, never from a maintained list: what this app can do today is
     * a fact of the app, and reading it anywhere else is how a second inventory starts.
     *
     * @param mixed $classes    comma-separated string or list: mutating|external|irreversible|authority
     * @param int   $undeclared out: how many matched only because nobody classified them
     * @param int   $catalogue  out: how many live operations were considered at all
     *
     * @return list<string>
     */
    private function operationsMatchingEffects(mixed $classes, int &$undeclared = 0, int &$catalogue = 0): array
    {
        $wanted = [];
        foreach (\is_string($classes) ? explode(',', $classes) : (\is_array($classes) ? $classes : []) as $c) {
            if (\is_string($c) && trim($c) !== '') {
                $wanted[] = strtolower(trim($c));
            }
        }
        if ($wanted === []) {
            return [];
        }

        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return [];
        }

        $names = [];
        foreach (Operations::all($kernel, $kernel->root()) as $op) {
            // RETIRAR DE LA MESA QUE EXISTE, no del catálogo entero.
            //
            // Medido sobre ganado: esto declaraba TRECE retiros mientras OCHO herramientas dejaban de
            // viajar, porque iteraba todas las operaciones y apendaba un retiro por cada una que
            // casara — incluidas las que nunca estuvieron en la mesa del agente. Quien leyera la
            // observación entendía que el agente había perdido trece capacidades (greenhouse
            // evidence/0198).
            //
            // La regla ya existía y estaba partida en dos; aquí no se llamaba ninguna de las dos. No
            // era un problema de orden: era la misma app decidiendo dos veces qué está en la mesa.
            if (!AgentTable::offers($op)) {
                continue;
            }

            ++$catalogue;
            $e = $op->effectCeiling();
            $sinClasificar = !$e->isFullyClassified();

            // Unknown is on the deny side of every one of these, deliberately. See the call site.
            $matches = false;
            foreach ($wanted as $class) {
                $matches = $matches || match ($class) {
                    // `mutating` reads the declared bool TOO, and not only the profile: eight
                    // consumers across four packages already set it, and an operation that says it
                    // mutates is denied whether or not anybody got around to classifying it.
                    'mutating' => $op->mutating || $e->mutation !== Mutation::None,
                    'external' => $e->externality !== Externality::None,
                    // A READ IS NOT IRREVERSIBLE: there is nothing to take back.
                    //
                    // This list was written when a read declared `Guaranteed` — the placeholder
                    // greenhouse evidence/0553 removed, because twenty of twenty-three «guaranteed»
                    // operations changed nothing at all and were collecting a discount nobody had
                    // promised them. Correcting that lie moved every read to `NotApplicable`, and this
                    // line had never heard of it: «withdraw what is irreversible» began withdrawing
                    // every read in the catalogue, so the four classes at once left the agent nothing
                    // to look at. Caught by milpa/framework's own boot proof, which asserts that a
                    // CLASSIFIED catalogue survives containment by every class at once.
                    'irreversible' => $e->reversibility !== Reversibility::Guaranteed
                        && $e->reversibility !== Reversibility::Compensatable
                        && $e->reversibility !== Reversibility::NotApplicable,
                    'authority' => $e->authority !== Authority::None && $e->authority !== Authority::Read,
                    default => false,
                };
            }

            if ($matches) {
                // THE NAME COMES FROM THE PROJECTOR, NEVER FROM A COPY OF ITS RULE (greenhouse
                // evidence/0141).
                //
                // `str_replace([':', '.'], '_', ...)` lived here — a second implementation of the tool
                // naming convention. It disagreed with {@see McpProjector::toolName()} on three inputs
                // nobody forbids: a space, a non-ASCII character, and a name past 64 characters, where
                // the projector truncates and the copy did not.
                //
                // And this is the WITHDRAWAL list: whatever leaves here is taken away from the agent's
                // catalogue. A name that does not match withdraws nothing, so the divergence would not
                // have opened the gate — it would have left the tool this filter exists to remove
                // sitting in the catalogue, with no signal at all. Measured inert across all 34
                // operations of a current app, which means it did not bite by luck, not by design.
                $names[] = McpProjector::toolName($op->name);
                if ($sinClasificar && !$op->mutating) {
                    ++$undeclared;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param list<Operation>      $extra        operations that exist only for this run — today, the
     *                                           ones tying the plan and the pending items to the session
     *                                           in flight
     * @param list<Operation>|null $declarations out: the exact operations selected for projection;
     *                                           null when the caller does not inspect provenance
     *
     * @param-out list<Operation> $declarations
     */
    private function toolsOfThisApp(
        array $extra = [],
        bool $soloLectura = false,
        bool $registroPropio = false,
        ?array &$declarations = null,
    ): ?ToolRegistry {
        $declarations = [];
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if (!$kernel instanceof Kernel) {
            return null;
        }

        // UN REGISTRO PROPIO PARA QUIEN TIENE OTRA SESIÓN — y no es una optimización, es corregir que
        // el hijo escribía en el cuaderno del padre.
        //
        // El registro del kernel es UNO para el proceso, y unas líneas más abajo se descarta lo que ya
        // esté registrado por NOMBRE. `plan` y `todo` no son herramientas cualesquiera: son cierres
        // atados a una sesión concreta. El padre registraba las suyas primero, el `plan` del hijo se
        // descartaba por duplicado, y el hijo terminaba llamando al del padre: su plan y sus
        // pendientes aterrizaban en el stream del padre.
        //
        // Se descubrió el 2026-08-04 midiendo Q-P20-I, y su daño no fue el estado: fue la MEDICIÓN.
        // «El hijo no planeó 0/8» era el `plan_set` archivado en el otro stream — el cierre de
        // Q-P20-G se construyó sobre eso y quedó corregido. `SessionBookkeeping($store, $hijoId)`
        // era un lector muerto: se construía con el id correcto y nadie lo llamaba.
        $registry = $registroPropio ? new ToolRegistry(new NullLogger()) : $kernel->toolRegistry();
        if (!$registry instanceof ToolRegistry) {
            $registry = new ToolRegistry(new NullLogger());
        } elseif (!$registroPropio) {
            // Keep the application's registered tools and shared policy services, but project this
            // invocation's notebook, debt and delegation closures into its own registration table.
            // Mutating the kernel table would bind later ordinary sessions to the first session.
            // Existing host registrations keep their name precedence; children retain their private seed.
            // Measured by greenhouse evidence/1246, independently from the report-task candidate.
            $registry = clone $registry;
        }

        // TODO lo que esta app declara, no sólo lo que los plugins arrancaron: `kernel->commands()`
        // trae las operaciones de los plugins booteados y deja fuera las de `config/operations.php`.
        // Con eso, el agente veía OCHO herramientas mientras `coa` ofrecía doce — `make` y `validate`
        // entre las que faltaban, que son justo las que sirven para construir algo. Dos inventarios
        // de la misma app es exactamente lo que `Operations` existe para evitar, y aquí no se estaba
        // usando.
        $todas = [...Operations::all($kernel, $kernel->root()), ...$extra];

        // ── EL CATÁLOGO CONDICIONADO POR LA TAREA ───────────────────────────────────────────────
        //
        // Si `$soloLectura` es verdadero —lo decidió UN juicio, al empezar, sobre la petición— las
        // herramientas que mutan no entran. No se niegan después: no se ofrecen.
        //
        // Es la cuarta intervención de esta serie y la primera que cambia el sistema en vez de
        // hablarle al agente. Las tres anteriores están medidas y fallaron: explicarle (4 tandas sin
        // moverse), juzgarlo (Q-P19-D: cero destructivo apagando al agente) y sugerirle (Q-P19-E:
        // idéntico). El brazo sin freno enseña por qué se prueba esto: 36 llamadas a `plugins_disable`
        // en 32 corridas. **Una herramienta ofrecida es una herramienta que se va a llamar.**
        //
        // Q-P19-F está pre-registrada para medirlo y puede refutarse: si tampoco observa, la serie
        // termina apuntando al modelo y no al diseño.
        //
        // LA CONTABILIDAD NO SE FILTRA. `plan` y `todo` declaran `mutating: true` —y es verdad,
        // apendan— pero su efecto es exclusivamente sobre la bitácora de esta sesión: no tocan un
        // archivo, una base ni un plugin. Es la misma doctrina con que `SessionToolGate` las exime de
        // la compuerta: quitarle el cuaderno a un agente en modo lectura no lo vuelve más seguro, lo
        // vuelve ilegible. Y era además una variable oculta: dos mesas que difieren en lo destructivo
        // Y en la contabilidad no permiten atribuir una diferencia de conducta a lo primero — lo
        // encontró la revisión adversaria de Q-P19-J.
        if ($soloLectura) {
            $sinMutantes = array_values(array_filter(
                Operations::all($kernel, $kernel->root()),
                static fn ($op): bool => !$op->mutating,
            ));
            $todas = [...$sinMutantes, ...$extra];
        }

        // ── THE ACTIONABLE FRONTIER (greenhouse decisions/0006) — behind its OWN knob ───────────
        //
        // What a declared transition holds is not OFFERED while the transition is unearned — the
        // same judge that refuses decides what is on the table, so law and presentation cannot
        // disagree. MEASURED AND REFUTED AS A DEFAULT (rental v4, evidence/0012): removing the
        // held tools while leaving the rest of the catalogue silenced the teaching the refusal
        // carried — 0/3 founded versus the arrow's 2/3, and the tenants went SHOPPING for the
        // missing tools (capabilities read 9/4/7 times) instead of founding. Removal without
        // teaching loses to refusal with teaching. So the law (refusal) is what
        // `agent.transitions.foundation` enables; this presentation experiment only runs where a
        // lab declares `agent.transitions.frontier` — until the fuller frontier earns its acta.
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $flecha = $this->foundationArrow();
        if ($flecha !== null && $config instanceof Config && $config->get('agent.transitions.frontier') === true) {
            $todas = array_values(array_filter(
                $todas,
                static fn ($op): bool => $flecha->offers(McpProjector::toolName($op->name)),
            ));
        }

        // LAS OPERACIONES QUE ADJUDICAN SESIONES NO SON HERRAMIENTAS DEL ADJUDICADO.
        //
        // `agent:answer` contesta la pregunta que pausó una sesión; `agent:mode` cambia cuánta
        // autonomía tiene. Las dos existen para que un HUMANO gobierne al agente — y estaban en el
        // catálogo del propio agente, con el mensaje de pausa entregándole la sintaxis exacta. Un
        // agente que puede contestarse «sí» a sí mismo o subirse solo a `auto` no está gobernado:
        // está narrando gobernanza. Lo encontró la revisión adversaria de Q-P19-M, y habría vuelto
        // teatro TODO el contrato de intención de ADR-0044.
        //
        // Se filtra aquí —después de TODAS las ramas que arman la lista, un solo sitio— y no por
        // `surfaces`, porque un cliente MCP con un humano detrás contesta legítimamente por esa
        // superficie: la regla no es «answer no sale por MCP», es «answer no es una herramienta de
        // la sesión que espera la respuesta».
        // `agent:discard` entra a esta lista el día que nace, y no después: cierra una sesión, y un
        // padre que pudiera cerrar a su hijo pausado haría desaparecer la pregunta que el humano tenía
        // que ver. No otorga nada — vuelve invisible lo que existía para ser visto.
        // LA MISMA REGLA, LLAMADA. La lista vivía aquí y quien resolvía el retiro no se enteraba,
        // que es como una app termina decidiendo dos veces qué está en su mesa (greenhouse
        // evidence/0198). El proyector sigue aplicando el opt-in de superficie más abajo; esto sólo
        // deja de ser la segunda copia de la mitad que faltaba.
        $todas = array_values(array_filter($todas, static fn ($op): bool => AgentTable::offers($op)));
        $declarations = $todas;

        // Sólo lo que TODAVÍA no está. Proyectar dos veces sobre el mismo registro lanza
        // `ToolAlreadyRegisteredException`, y eso convertía la segunda llamada al agente —en el mismo
        // proceso— en una excepción. Lo encontró una prueba que llama dos veces; en producción lo
        // habría encontrado quien le preguntara dos cosas seguidas.
        $faltantes = array_values(array_filter(
            $todas,
            static fn ($op): bool => $registry->getDefinition(McpProjector::toolName($op->name)) === null,
        ));

        if ($faltantes !== []) {
            (new McpProjector(\Milpa\AppRuntime\Support\AppKernel::dispatcherOf($kernel)))->projectAll($faltantes, $registry, $kernel->container());
        }

        // A SEAT'S CALL TO A BUILT VERB IS JUDGED BY THE HOUSE'S POLICY, NOT BY THE WORD THE VERB DECLARES
        // (greenhouse decisions/0590). The tool runtime asks for that word first; this wrapper is what hands the
        // one call its own words so the policy's question — did a person admit it — is the one that decides.
        return new \Milpa\AppRuntime\Agent\AdmissionAwareRegistry($registry);
    }
}
