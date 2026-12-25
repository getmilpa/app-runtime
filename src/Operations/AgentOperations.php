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

use Composer\InstalledVersions;
use Milpa\Agent\Compactor;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\OptionTable;
use Milpa\AiGateway\PlanBoard;
use Milpa\AiGateway\RunTermination;
use Milpa\AppRuntime\Agent\CallerReportTask;
use Milpa\AppRuntime\Agent\ConfinementResolver;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\IntakeObserver;
use Milpa\AppRuntime\Agent\SessionIdentity;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionStores;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\AppRuntime\Operations\Agent\AgentHost;
use Milpa\AppRuntime\Operations\Agent\AgentOperationDescriptor;
use Milpa\AppRuntime\Operations\Agent\AgentParts;
use Milpa\AppRuntime\Operations\Agent\GatewayFeature;
use Milpa\AppRuntime\Operations\Agent\HouseAccess;
use Milpa\AppRuntime\Operations\Agent\HouseKnowledge;
use Milpa\AppRuntime\Operations\Agent\HouseOperationDescriptors;
use Milpa\AppRuntime\Operations\Agent\HouseReport;
use Milpa\AppRuntime\Operations\Agent\HouseServer;
use Milpa\AppRuntime\Operations\Agent\HouseVoice;
use Milpa\AppRuntime\Operations\Agent\LegOpening;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\Agent\LiveSurface;
use Milpa\AppRuntime\Operations\Agent\ModelCredential;
use Milpa\AppRuntime\Operations\Agent\ModelPulse;
use Milpa\AppRuntime\Operations\Agent\ParkedQuestion;
use Milpa\AppRuntime\Operations\Agent\SeatDoor;
use Milpa\AppRuntime\Operations\Agent\SeatIdentity;
use Milpa\AppRuntime\Operations\Agent\SeatWiring;
use Milpa\AppRuntime\Operations\Agent\SkillOperationDescriptors;
use Milpa\AppRuntime\Operations\Agent\SystemPromptDraft;
use Milpa\AppRuntime\Operations\Agent\TurnMemo;
use Milpa\AppRuntime\Operations\Agent\TurnRequest;
use Milpa\AppRuntime\Operations\Agent\WorkOperationDescriptors;
use Milpa\AppRuntime\Policy\PolicyProvider;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\EventStore\EventStoreInterface;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Resolver\Report\ResolutionReport;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * This app's agent: ask it for something in your own words, and it does it with the SAME operations you already have.
 *
 * THE TOOLS ARE THE OPERATIONS, NOT SOMETHING ELSE. The agent sees exactly what an MCP client sees, because it is assembled the same way. There is no second catalogue of
 * «agent tools» to fall out of step with the first.
 *
 * WITHOUT A KEY IT DOES NOT PRETEND. With no API key configured it answers what is missing and how to put it there. There is no demo mode and no simulated
 * answer: an agent that says something plausible without having called anybody is worse than one that does not start.
 *
 * WHAT THIS CLASS IS. The front of a group of collaborators ({@see AgentParts}), and three things of its own: the operations it declares, the
 * `protected` seams an app overrides, and the state of the leg in progress. Each collaborator reaches those seams back
 * through {@see AgentHost} and {@see SeatWiring}, so an app that replaces `sessions()` or `ask()` replaces it everywhere.
 */
class AgentOperations implements CommandProvider
{
    /** The event a leg records with the context window it obeys (greenhouse decisions/0513 §5). */
    public const string WINDOW_COMPOSED = LegOpening::WINDOW_COMPOSED;

    /** How many requests `coa serve` answers at once when nobody says (greenhouse decisions/0504). */
    public const SERVE_WORKERS = HouseServer::WORKERS;

    /** The built-in server's own knob — the variable `php -S` reads to fork its workers. */
    public const SERVE_WORKERS_ENV = HouseServer::WORKERS_ENV;

    /** What the house tells the model when its answer was the house's own voice (greenhouse decisions/0475). */
    public const HOUSE_VOICE_NUDGE = HouseVoice::NUDGE;

    /** What this invocation remembers between its parts. */
    private ?TurnMemo $memo = null;

    /** The log THIS invocation's session store was composed over, or null when the store arrived already built and hides it. */
    private ?EventStoreInterface $sessionEvents = null;

    /** Trusted host entry state; never populated from model or command arguments. */
    private ?CallerReportTask $callerReportTask = null;

    /** How the last attempt ended, when its producer said so. */
    private ?RunTermination $runTermination = null;

    /** The invocation that called the current turn — who the tools it runs are executed by. */
    private ?InvocationContext $contextoDeLaVuelta = null;

    /** The authority passed with this turn; never reconstructed from attribution or ambient state. */
    private ?ToolContext $toolAuthority = null;

    /** The session whose consent governs the calls of this leg. */
    private ?string $sesionDeLosPermisos = null;

    /** @var list<array<string, mixed>> what THIS session already decided, with its fact inside */
    private array $decisionesDeLaSesion = [];

    /** @var list<Operation> the declared operations an intent claim is judged by; empty derives nothing (greenhouse decisions/0184) */
    private array $catalogueForIntentClaims = [];

    /** Whether the leg may only read. */
    private bool $soloLecturaEnVuelta = false;

    /** The session what the model is handed is written to. */
    private ?string $intakeSession = null;

    /** @var list<array{role: string, content: string, class: string}>|null the window the leg's session composed */
    private ?array $declaredWindow = null;

    /** The session whose goal and mode the system prompt speaks for: a sub-agent's while its turn runs (greenhouse decisions/0202). */
    private ?Session $promptSession = null;

    /** @var (\Closure(string, list<array<string, mixed>>): string)|null how the skills the last prompt announced follow the offer */
    private ?\Closure $skillInstructionProjection = null;

    /** THE ONE trial router of this invocation (greenhouse decisions/0069): `false` is not resolved yet, null is resolved to none. */
    private TrialRouter|null|false $trialRouterMemo = false;

    /** Hold the app's container; nothing is read from it until an operation runs. */
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    // ── WHAT IT DECLARES ────────────────────────────────────────────────────────────────────────

    /**
     * The operations this group brings to the registry. Whoever assembles it decides which groups enter, and with what authority.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        $parts = $this->parts();

        return [
            ...(new HouseOperationDescriptors(
                $this->catalogueFor(...),
                $this->modelReport(...),
                $this->contractFor(...),
                fn (): array => $this->houseStart(),
                $this->routesList(...),
                $this->eventsCatalogue(...),
                $this->serve(...),
                $this->houseContext(...),
            ))->operations(),
            ...(new WorkOperationDescriptors($this->container, $this->sessionStore(...), $parts->facts()))->operations(),
            ...(new SkillOperationDescriptors($this->loadSkill(...), $this->listSkills(...), $parts->skills(), $parts->roles()))->operations(),
            ...(new AgentOperationDescriptor(
                fn (array $input, ?InvocationContext $context, ?ToolContext $authority): array => $this->callerReportTask !== null
                    ? ['ok' => false, 'error' => 'report_task_nested_entry']
                    : $this->invoke($input, $context, $authority),
            ))->operations(),
        ];
    }

    /**
     * Run one caller-owned finite report task through the native lifecycle and factory.
     *
     * This PHP-only opt-in trusts application code, not prompt text or attributed identity. Only it needs native call provenance,
     * so only it asks for the packages that carry it — and it is refused before anything else of this app is loaded.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function runReportTask(array $input, CallerReportTask $task, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        if ($this->callerReportTask !== null) {
            return ['ok' => false, 'error' => 'report_task_reentrant'];
        }
        if (($input['session'] ?? $task->session) !== $task->session) {
            return ['ok' => false, 'error' => 'report_task_foreign_session'];
        }
        foreach (['milpa/agent' => '0.53.4.0', 'milpa/ai-gateway' => '0.42.0.0', 'milpa/event-store' => '0.4.0.0'] as $package => $minimum) {
            $version = InstalledVersions::isInstalled($package) ? InstalledVersions::getVersion($package) : null;
            if ($version === null || preg_match('/\A\d+\.\d+\.\d+\.\d+\z/', $version) !== 1
                || version_compare($version, $minimum, '<') || version_compare($version, '1.0.0.0', '>=')) {
                return ['ok' => false, 'error' => 'report_task_dependency', 'package' => $package, 'minimum' => $minimum];
            }
        }
        $input['session'] = $task->session;
        $this->callerReportTask = $task;
        try {
            return $this->invoke($input, $context, $authority);
        } finally {
            $this->callerReportTask = null;
        }
    }

    /**
     * The catalogue an agent receives — and of WHICH world, said aloud ({@see Agent\CatalogueView}).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function catalogueFor(array $input): array
    {
        return $this->parts()->catalogue()->read($input);
    }

    /**
     * One operation's declared contract, in the uniform shape — every key always present ({@see HouseReport::contract()}).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function contractFor(array $input): array
    {
        return $this->parts()->report()->contract($input);
    }

    /**
     * The state of the house, said by the house, and the next real steps ({@see HouseReport::start()}).
     *
     * @param null|string $vendor the vendor directory containing the installed packages; the running app's by default
     *
     * @return array<string, mixed>
     */
    public function houseStart(?string $vendor = null): array
    {
        // Resolved the way `Capabilities::declaredBy()` resolves it, NOT from the kernel's root: a guard that checks a
        // different file than the one that was read certifies nothing and refuses the innocent (greenhouse decisions/0307).
        $manifest = ($vendor ?? Capabilities::raizDeLaApp() . '/vendor') . '/composer/installed.json';

        return $this->parts()->report()->start($vendor, $manifest, self::foundationSentence(...));
    }

    /**
     * The route table, route by route, with who declared each one.
     *
     * @return array<string, mixed>
     */
    public function routesList(): array
    {
        return $this->parts()->report()->routes();
    }

    /**
     * The event table, name by name, with who declared each one and what was fired.
     *
     * @return array<string, mixed>
     */
    public function eventsCatalogue(): array
    {
        return $this->parts()->report()->events();
    }

    /**
     * PHP's built-in server over `public/`, in place of this process ({@see HouseServer}).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function serve(array $input): array
    {
        return (new HouseServer($this->house()))->serve($input);
    }

    /**
     * The house explained structurally, in ONE call ({@see HouseReport::context()}).
     *
     * @return array<string, mixed>
     */
    public function houseContext(): array
    {
        return $this->parts()->report()->context(fn (): array => $this->parts()->sessionTools()->notebookNames($this->sessions()));
    }

    /** Whether an answer is text only the house writes: a resumed window's envelope, or the consent question. */
    public static function isTheHouseVoice(string $answer): bool
    {
        return HouseVoice::speaksIn($answer);
    }

    /**
     * WHICH MODEL THIS APP CAN ACTUALLY TALK TO — declared, sourced, and asked ({@see HouseReport::model()}).
     *
     * THREE guards produce the same silence, and each is told apart. `InstalledVersions` answers «is this package here»;
     * `Capabilities::installed()` looks up capability ids, and says no for one that IS installed (greenhouse decisions/0286).
     *
     * @return array<string, mixed>
     */
    private function modelReport(bool $ask): array
    {
        return $this->parts()->report()->model($ask, static fn (?string $endpoint): string => match (true) {
            $endpoint === null => 'no endpoint is declared, so there was nothing to ask',
            !InstalledVersions::isInstalled('milpa/ai-gateway') => 'milpa/ai-gateway is not installed, so nothing can ask the provider — `php bin/coa capabilities:enable milpa/ai-gateway --sign`',
            default => 'milpa/ai-gateway is installed but ships no provider reader, so nothing was asked — it predates the one that does',
        });
    }

    /** @param array<string, mixed> $foundation the whole answer of the foundation's authority, not its verdict */
    private static function foundationSentence(array $foundation): ?string
    {
        return HouseReport::foundationSentence($foundation);
    }

    /** @return array<string, mixed> */
    private function listSkills(): array
    {
        return $this->parts()->skills()->list();
    }

    /** @return array<string, mixed> */
    private function loadSkill(string $name): array
    {
        return $this->parts()->skills()->load($name);
    }

    // ── THE SEAMS AN APP OVERRIDES ──────────────────────────────────────────────────────────────

    /**
     * Run the model with its governed tools and capture this run's producer observation.
     *
     * The ONLY part that goes to the network, and so the one a test or a host puts something else in place of. Nothing new may
     * travel in this signature: an app's override would become a fatal on every run. What a leg carries is state of this object.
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
        // Only the base ask/run/getter chain proves what this return actually observed: an override may return after another
        // base run, or never run the producer at all.
        $ours = (new \ReflectionMethod($this, 'ask'))->getDeclaringClass()->getName() === self::class;
        $credential = new ModelCredential($proveedor, $llave, $modelo);

        return $this->parts()->turn()->run(new TurnRequest($prompt, $pasos, $registry, $credential, $onStep(...), $history, $gate, $mesa, $recorder, $tablero), $ours);
    }

    /** The one construction of the leg's orchestrator ({@see Agent\OrchestratorFactory}). */
    protected function orchestrator(
        LlmService $modeloRemoto,
        GatedToolCalls $cliente,
        int $pasos,
        ?PlanBoard $tablero,
        bool $lazyTools,
        ?SessionProgressProbe $sonda,
    ): AgentOrchestrator {
        return $this->parts()->orchestrators()->build($modeloRemoto, $cliente, $pasos, $tablero, $lazyTools, $sonda);
    }

    /** Explicit generation profiles must be transmitted and observed, never silently ignored. */
    protected function miniMaxThinkingAvailable(): bool
    {
        return GatewayFeature::MiniMaxThinking->isInstalled();
    }

    /** Whether the installed gateway can transmit Ollama Cloud's explicit reasoning profile. */
    protected function ollamaReasoningEffortAvailable(): bool
    {
        return GatewayFeature::OllamaReasoningEffort->isInstalled();
    }

    /** Whether the installed gateway can transmit an explicit local chat-template thinking switch. */
    protected function openAiThinkingAvailable(): bool
    {
        return GatewayFeature::OpenAiThinking->isInstalled();
    }

    /** Whether the installed native loop can carry an explicitly declared output budget. */
    protected function orchestratorAdmitsOutputTokens(): bool
    {
        return GatewayFeature::OutputTokens->isInstalled();
    }

    /** Optional output must be both transmitted and durably observable before it can be requested. */
    protected function diagnosticOutputAvailable(): bool
    {
        return GatewayFeature::StructuredOutput->isInstalled();
    }

    /** Whether the installed loop can consume a typed answer judgment. */
    protected function orchestratorAdmitsAnswerJudge(): bool
    {
        return GatewayFeature::AnswerJudge->isInstalled();
    }

    /** Whether the installed loop can bound its requests by a declared context window. */
    protected function orchestratorAdmitsContextTokens(): bool
    {
        return GatewayFeature::ContextTokens->isInstalled();
    }

    /** When a session's window is compacted, and to what size (`agent.compaction`). */
    protected function compactor(): Compactor
    {
        return $this->parts()->settings()->compactor();
    }

    /** The log this app's session store writes to, or null when the store was composed without one (greenhouse decisions/0577). */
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
     * The standing obligation this invocation runs under — declared, LIFTED, read back, or renewed ({@see Agent\StandingObligation}).
     *
     * @param mixed             $requested the raw `first` input: null when absent — and PRESENT-BUT-EMPTY is the lift
     * @param SessionStore|null $store     where the obligation lives; null (or no session) leaves nothing standing
     *
     * @return list<string> the tools that must run before anything else this turn
     */
    public function standingObligation(mixed $requested, string $sessionId, ?SessionStore $store): array
    {
        return $this->parts()->obligation()->standing($requested, $sessionId, $store);
    }

    /** The session's plan, put back in front of the agent on every step (`agent.reprojectPlan`), or null. */
    protected function tableroDePlan(string $sessionId, ?SessionStore $store): ?PlanBoard
    {
        return $this->parts()->settings()->planBoard($sessionId, $store);
    }

    /** Whether a call that already failed twice identically is refused (`agent.sterileLoopGuard`) — on by default. */
    public function sterileLoopGuard(): ?SterileLoopGuard
    {
        return $this->parts()->settings()->sterileLoopGuard();
    }

    /** The same model that runs the agent, for whoever judges it. */
    protected function llm(): ?LlmService
    {
        return $this->parts()->provider()->client();
    }

    /** Who records what the model is handed, or null without a session to append it to: `agent:observe` tells that from «offered nothing». */
    protected function observadorDeEntrada(): ?IntakeObserver
    {
        $session = $this->intakeSession;
        $store = $session === null ? null : $this->sessions();

        return $session === null || $store === null ? null : new IntakeObserver($store, $session, $this->declaredWindow, $this->redactRoot());
    }

    /** Resolve the session store and its log together, with the surface for this invocation alone. */
    protected function sessions(): ?SessionStore
    {
        if (!class_exists(SessionStore::class)) {
            return null;
        }
        [$store, $this->sessionEvents] = SessionStores::forAgent($this->container, $this->broadcaster());

        return $store;
    }

    /** The house root whose secret values redaction matches, or null when no kernel is in the container. */
    protected function redactRoot(): ?string
    {
        return $this->house()->kernel()?->root();
    }

    /** The model's own answer with the house's secret values taken out (greenhouse decisions/0608). */
    protected function redactedAnswer(string $respuesta): string
    {
        return SecretRedaction::inText($respuesta, $this->redactRoot());
    }

    /** Who hears each REAL piece the model writes ({@see ModelPulse}), or null when no surface is watching. */
    protected function progresoDelModelo(): ?\Closure
    {
        $surface = $this->broadcaster();

        return $surface === null ? null : (new ModelPulse($surface, fn (): ?string => $this->intakeSession, $this->redactRoot()))->hear(...);
    }

    /** Whom live facts are pushed to, if anybody: the surface the app declares, or its hub. */
    protected function broadcaster(): ?SurfaceBroadcaster
    {
        return LiveSurface::of($this->container);
    }

    /**
     * The system prompt of one leg ({@see Agent\SystemPromptBuilder}). It also replaces the skill projection of this invocation.
     *
     * @phpstan-impure
     *
     * @param list<string> $herramientas the tool names that really travel in this run
     * @param Session|null $session      the session as captured for this run — its goal and mode shape the prompt
     */
    protected function systemPrompt(array $herramientas = [], ?Session $session = null): string
    {
        $draft = $this->parts()->prompt(
            $this->constitution(...),
            $this->architectureReport(...),
            $this->providedCapabilities(...),
            $this->promptSectionsOfPlugins(...),
        )->build($herramientas, $session);
        $this->skillInstructionProjection = $draft->skills;

        return $draft->text;
    }

    /** The house's constitution as the agent must read it, or null when there is none to state (greenhouse decisions/0485). */
    protected function constitution(): ?string
    {
        return $this->parts()->knowledge()->constitution();
    }

    /** @return list<string> the capabilities the booted plugins DECLARE they provide */
    protected function providedCapabilities(): array
    {
        return HouseKnowledge::provided($this->pluginMetadata());
    }

    /** @return list<PluginMetadata> the `#[PluginMetadata]` of each BOOTED plugin */
    protected function pluginMetadata(): array
    {
        return $this->parts()->knowledge()->metadata();
    }

    /** This app's graph as a report, or null when it cannot be known. Never throws. */
    protected function architectureReport(): ?ResolutionReport
    {
        return HouseKnowledge::architecture($this->pluginMetadata(...));
    }

    /** @return list<string> what each booted plugin wants the agent to know about its tools */
    protected function promptSectionsOfPlugins(): array
    {
        return $this->parts()->knowledge()->promptSections();
    }

    // ── ONE RUN ─────────────────────────────────────────────────────────────────────────────────

    /**
     * An invocation: the leg asked for, and those the house runs after it ({@see Agent\Invocation}).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function invoke(array $input, ?InvocationContext $context, ?ToolContext $authority): array
    {
        return $this->parts()->invocation($this->run(...))->run($input, $context, $authority);
    }

    /**
     * One leg ({@see Agent\LegRunner}).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function run(array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        return $this->parts()->leg()->run($input, $context, $authority);
    }

    /** @return array{0: string, 1: string, 2: string}|null the provider, the key and the model */
    private function credential(): ?array
    {
        return $this->parts()->provider()->credential();
    }

    /** Whether the installed client can say what the model writes, piece by piece. */
    private function llmServiceAdmiteStreaming(): bool
    {
        return GatewayFeature::Streaming->isInstalled();
    }

    /** The CLI's line for a parked question: how to answer where there is nowhere to type the answer. */
    private static function answerHint(string $sessionId, PendingQuestion $question): string
    {
        return ParkedQuestion::hint($sessionId, $question);
    }

    /** @return array{id: string, text: string, options: list<string>, why: string|null, reason: string|null, expires_at: string|null} */
    private static function preguntaPausada(PendingQuestion $pregunta): array
    {
        return ParkedQuestion::forASurface($pregunta);
    }

    // ── ITS SEAT ────────────────────────────────────────────────────────────────────────────────────────

    /** @param list<string> $runFirst what must run first in THIS turn, for the ONE gate of a session, its own or a sub-agent's */
    private function nuevaCompuerta(SessionStore $store, Kernel $kernel, Session $session, string $petition, array $runFirst): SessionToolGate
    {
        return $this->parts()->gates()->gate($store, $kernel, $session, $petition, $runFirst);
    }

    /** @return array{0: PolicyProvider|null, 1: SessionIdentity|null} the policy and the admission of the house at this root */
    private function policyAndIdentity(string $root): array
    {
        return SeatIdentity::at($root);
    }

    /**
     * The trial router for this invocation, or null when trials are off or no sandbox is available.
     *
     * ON BY DEFAULT (greenhouse decisions/0072) and it buys no authority: it changes WHERE the first attempt happens, never what
     * may run. Memoised so the gate that plans a call and the executor that runs it share ONE instance.
     */
    private function trialRouter(Kernel $kernel): ?TrialRouter
    {
        if ($this->trialRouterMemo === false) {
            $this->trialRouterMemo = ConfinementResolver::trialRouter($this->container, $kernel, $this->toolAuthority);
        }

        return $this->trialRouterMemo;
    }

    /**
     * @param list<Operation>      $extra        the operations that exist only for this run
     * @param list<Operation>|null $declarations out: the exact operations selected for projection
     */
    private function toolsOfThisApp(array $extra = [], bool $soloLectura = false, bool $registroPropio = false, ?array &$declarations = null): ?ToolRegistry
    {
        return $this->parts()->table()->assemble($extra, $soloLectura, $registroPropio, $declarations);
    }

    /** The one construction of the bridge that gates and records every tool call a run originates ({@see SeatDoor}). */
    private function governedExecutor(ToolRegistry $registry, ?ToolCallGate $gate, ?ToolCallRecorder $recorder, ?OptionTable $mesa): ConsentBridge
    {
        return $this->parts()->door()->open(
            $registry,
            $gate,
            $recorder,
            $mesa,
            grants: $this->grantsDeLaSesion(),
            grown: $this->grownDoor($registry, $gate),
            waits: $this->frontierOfTheSeat(),
            rehearses: $this->rehearsalOfItsOwnVerbs(),
        );
    }

    /** @return list<ConsentGrant> the consent this session already collected (greenhouse evidence/0561) */
    private function grantsDeLaSesion(): array
    {
        return $this->scope()->grants();
    }

    /** What the door does when the model names a tool the registry does not know (greenhouse decisions/0226). */
    private function grownDoor(ToolRegistry $registry, ?ToolCallGate $gate): ?\Closure
    {
        return $this->parts()->door()->grown($registry, $gate);
    }

    /** @return (\Closure(string, array<string, mixed>): ?string)|null what the frontier would offer a person for a refused call */
    private function frontierOfTheSeat(): ?\Closure
    {
        return $this->parts()->door()->frontier();
    }

    /** @return (\Closure(string, array<string, mixed>, ?string): ?string)|null what a refused verb of this session's own answered in a rehearsal */
    private function rehearsalOfItsOwnVerbs(): ?\Closure
    {
        return $this->parts()->door()->rehearsal();
    }

    /** The semantic-progress probe over THIS session's live stream, or null when it cannot exist. */
    private function progressProbe(): ?SessionProgressProbe
    {
        return $this->parts()->door()->probe($this->lastingCalls());
    }

    /** @return (\Closure(string, array<string, mixed>): ?bool)|null which recorded calls changed the house in a way that lasts */
    private function lastingCalls(): ?\Closure
    {
        return $this->parts()->table()->lastingCalls();
    }

    /** @param list<string> $denied withdrawals explicitly requested for the current turn */
    private function invocationOptionTable(?SessionStore $store, string $sessionId, array $denied): ?OptionTable
    {
        return $this->parts()->optionTables()->of($store, $sessionId, $denied);
    }

    /** @return \Closure(): void how to give the registry's own policy back */
    private function seatThePolicy(ToolRegistry $registry, ?SessionStore $store, string $session): \Closure
    {
        return SeatDoor::seatThePolicy($registry, $store, $session);
    }

    // ── HOW ITS PARTS REACH IT ──────────────────────────────────────────────────────────────────

    private function house(): HouseAccess
    {
        return new HouseAccess($this->container);
    }

    /** Built per use and kept by nobody, so this object never holds itself alive through its parts. */
    private function parts(): AgentParts
    {
        return new AgentParts($this->house(), $this->memo ??= new TurnMemo(), $this->host(), $this->seat(), $this->policyAndIdentity(...));
    }

    private function host(): AgentHost
    {
        return new AgentHost(
            sessions: $this->sessions(...),
            sessionStore: $this->sessionStore(...),
            events: fn (): ?EventStoreInterface => $this->sessionEvents,
            scope: $this->scope(...),
            enter: $this->enter(...),
            termination: fn (): ?RunTermination => $this->runTermination,
            terminate: fn (?RunTermination $termination): ?RunTermination => $this->runTermination = $termination,
            reportTask: fn (): ?CallerReportTask => $this->callerReportTask,
            trialRouter: $this->trialRouter(...),
            redactRoot: $this->redactRoot(...),
            redactedAnswer: $this->redactedAnswer(...),
            sterileLoopGuard: $this->sterileLoopGuard(...),
            standingObligation: $this->standingObligation(...),
            compactor: $this->compactor(...),
            planBoard: $this->tableroDePlan(...),
            judge: $this->llm(...),
            admits: $this->admits(...),
            credential: fn (): ?ModelCredential => ($credential = $this->credential()) === null ? null : new ModelCredential(...$credential),
            parked: static fn (string $session, PendingQuestion $question): array => [
                'paused' => true,
                'hint' => self::answerHint($session, $question),
                'question' => self::preguntaPausada($question),
            ],
            ask: fn (TurnRequest $turn): string => $this->ask(...$turn->arguments()),
            intake: $this->observadorDeEntrada(...),
            pulse: fn (): ?\Closure => $this->llmServiceAdmiteStreaming() ? $this->progresoDelModelo() : null,
            systemPrompt: function (array $tools, ?Session $session): SystemPromptDraft {
                // An override that does not build on the base prompt leaves no projection behind.
                $this->skillInstructionProjection = null;
                $text = $this->systemPrompt($tools, $session);

                return new SystemPromptDraft($text, $this->skillInstructionProjection);
            },
            orchestrator: $this->orchestrator(...),
        );
    }

    private function seat(): SeatWiring
    {
        return new SeatWiring(
            gate: $this->nuevaCompuerta(...),
            tools: fn (array $extra, bool $readOnly, bool $ownRegistry): ?ToolRegistry => $this->toolsOfThisApp($extra, $readOnly, $ownRegistry),
            door: $this->governedExecutor(...),
            probe: $this->progressProbe(...),
            optionTable: $this->invocationOptionTable(...),
            policy: $this->seatThePolicy(...),
        );
    }

    /** What this app's gateway can carry, as each overridable seam answers it. */
    private function admits(GatewayFeature $feature): bool
    {
        return match ($feature) {
            GatewayFeature::MiniMaxThinking => $this->miniMaxThinkingAvailable(),
            GatewayFeature::OllamaReasoningEffort => $this->ollamaReasoningEffortAvailable(),
            GatewayFeature::OpenAiThinking => $this->openAiThinkingAvailable(),
            GatewayFeature::OutputTokens => $this->orchestratorAdmitsOutputTokens(),
            GatewayFeature::AnswerJudge => $this->orchestratorAdmitsAnswerJudge(),
            GatewayFeature::ContextTokens => $this->orchestratorAdmitsContextTokens(),
            GatewayFeature::StructuredOutput => $this->diagnosticOutputAvailable(),
            GatewayFeature::Streaming => $this->llmServiceAdmiteStreaming(),
            GatewayFeature::OutputBudgetRecord => $feature->isInstalled(),
        };
    }

    /** What the leg in progress carries, read from this object. */
    private function scope(): LegScope
    {
        return new LegScope(
            $this->contextoDeLaVuelta,
            $this->toolAuthority,
            $this->sesionDeLosPermisos,
            $this->decisionesDeLaSesion,
            $this->catalogueForIntentClaims,
            $this->soloLecturaEnVuelta,
            $this->intakeSession,
            $this->declaredWindow,
            $this->promptSession,
        );
    }

    /** Carry something else from here on. */
    private function enter(LegScope $scope): void
    {
        $this->contextoDeLaVuelta = $scope->caller;
        $this->toolAuthority = $scope->authority;
        $this->sesionDeLosPermisos = $scope->session;
        $this->decisionesDeLaSesion = $scope->decisions;
        $this->catalogueForIntentClaims = $scope->catalogue;
        $this->soloLecturaEnVuelta = $scope->readOnly;
        $this->intakeSession = $scope->intakeSession;
        $this->declaredWindow = $scope->declaredWindow;
        $this->promptSession = $scope->promptSession;
    }
}
