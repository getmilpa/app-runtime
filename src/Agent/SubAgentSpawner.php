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

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\RunInterrupted;
use Milpa\AppRuntime\Agent\Artifact\ArtifactCheck;
use Milpa\AppRuntime\Agent\Artifact\ArtifactContract;
use Milpa\AppRuntime\Agent\Artifact\ArtifactRegistry;
use Milpa\AppRuntime\Agent\Role\RoleRegistry;
use Milpa\AppRuntime\Agent\Skill\SkillRegistry;
use Milpa\AppRuntime\Support\ContratoInstalado;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;

/**
 * Delegar una sub-tarea a un sub-agente con contexto fresco (Q-P19-P, spec §5.1/§5.2).
 *
 * ── COMPOSICIÓN, NO CAPACIDAD NUEVA ─────────────────────────────────────────────────────────────
 *
 * El hijo es una sesión con `parentId` — nada más. Su autoridad la ejerce el MISMO juez de siempre:
 * `SessionToolGate` pide el techo del linaje en cada llamada, así que un hijo declarado `auto` bajo
 * un padre en `ask` pausa ante su primera mutación. Este archivo no juzga permisos, no conoce modos
 * y no toca la política: abre la bitácora del hijo, corre su vuelta y trae el reporte. Un segundo
 * sistema de permisos aquí sería el comparador duplicado que esta casa ya pagó cuatro veces (Q-P17).
 *
 * ── EL PADRE RECIBE UN REPORTE, NUNCA EL TRANSCRIPT ─────────────────────────────────────────────
 *
 * Lo que cruza de vuelta es la respuesta final del hijo y su estado — pausado, agotado, fallido —
 * jamás su historial (§5.2). El transcript del hijo vive en el stream del hijo, consultable por id;
 * copiarlo al padre gastaría la ventana del padre en el trabajo que se delegó precisamente para no
 * gastarla.
 *
 * ── EL ID DEL PADRE SE CAPTURA, NO SE LE PIDE AL MODELO ─────────────────────────────────────────
 *
 * Igual que en `SessionBookkeeping`: un id que el modelo pudiera nombrar es uno que puede errar, y
 * colgarle un hijo a otra sesión no es una equivocación recuperable.
 */
final class SubAgentSpawner implements ContractProducer, ForeknowsRefusals
{
    /**
     * WHAT CHANGES THE HOUSE FOR EVERY SESSION IS ASKED FOR ONCE, BY THE PARENT: each tool with the reason a child reads
     * instead of finding it. A child that called it stopped to ask a person who was looking at another session.
     */
    public const array PARENT_ACTS = [
        'capabilities_enable' => 'capability installation belongs to the parent session, so a person confirms it once '
            . 'and its tools load on the parent\'s next turn; if this work needs one, name the package in your report '
            . 'back to the parent',
    ];

    /** What a parent can do about a child that waits for a person. Repeating the call is not on the list. */
    private const WAITS_FOR_A_PERSON = 'A person has to answer that question in the sub-agent\'s own session. You cannot '
        . 'answer it: agent_resume is refused while it is open, and agent_message carries information, not permission. Do '
        . 'not repeat either, and do not delegate the same step again. If it asks for something you can call, call it '
        . 'yourself in this session, where the person can confirm it: acts of the whole house, such as '
        . 'capabilities_enable, always go here. Otherwise go on without that step. Use agent_resume only once the '
        . 'question has been answered.';

    private readonly SubAgentDescriptors $descriptors;

    /**
     * @param \Closure(string, string, array<int, array{role: string, content: string}>, list<string>, list<array{role: string, content: string, class: string}>): array{answer: string, steps: int, termination?: string|null} $runChild Runs one child turn with its brief, id, provider history, prerequisites, and the composer-owned declaration of that history. Fresh children receive two empty windows; resumed children receive both projections of their own Session.
     */
    public function __construct(
        private readonly SessionStore $sessions,
        private readonly string $parentId,
        private readonly \Closure $runChild,
        // EL FONDO DEL ÁRBOL (§5.4), o `null` para correr sin techo como antes. Vive aquí y no en el
        // cierre porque es de la DELEGACIÓN: quien decide si se puede delegar es quien delega, y la
        // negativa tiene que llegar antes de gastar la vuelta del modelo.
        private readonly ?TreeBudget $budget = null,
        // THIS APP'S ARTIFACT VOCABULARY. It lives here because the contract belongs to the
        // DELEGATION: whoever delegates picks the shape that must come back, and that pick has to be
        // refusable by name at the door when the shape does not exist.
        private readonly ArtifactRegistry $artifacts = new ArtifactRegistry(),
        private readonly ArtifactCheck $artifactCheck = new ArtifactCheck(),
        // THE SPECIALISTS THIS APP CAN DELEGATE TO. It lives here for the same reason the artifact
        // vocabulary does: picking a role is a decision of the DELEGATION, and an unknown name has to
        // be refusable at the door rather than discovered on the way back.
        private readonly RoleRegistry $roles = new RoleRegistry(),
        // THE SKILLS A ROLE PRELOADS. A specialist's role names the skills it works by; at spawn the
        // child is born with their FULL bodies in its brief (agentskills.io: a subagent gets the skill
        // content injected at startup, not just its description). Empty by default, like the roles.
        private readonly SkillRegistry $skills = new SkillRegistry(''),
        // THE PROLOGUE (greenhouse decisions/0007): what every child must be born knowing —
        // the unearned transition's teaching, derived at SPAWN TIME by whoever delegates. It
        // lives here because the goal is composed here: prepending it anywhere later misses the
        // recorded goal, and everything the child ever sees derives from the stream. `null`
        // changes nothing, which is every delegation before this existed.
        private readonly ?\Closure $prologue = null,
        // WHAT ONLY THE PARENT MAY CALL, each with its reason ({@see self::PARENT_ACTS}). Whoever composes a real child
        // passes it; empty, a child loses exactly what its delegation and its lineage withdraw.
        /** @var array<string, string> */
        private readonly array $parentActs = [],
        // THE HOUSE ROOT, when known: read-only inspection of open trials left behind by this child.
        private readonly ?string $root = null,
    ) {
        $this->descriptors = new SubAgentDescriptors(
            $this->roles,
            $this->artifacts,
            $this->spawn(...),
            $this->resume(...),
            $this->message(...),
        );
    }

    /**
     * SUMMARY: The contract this spawner declares for `$tool` — the delegation `Operation`
     * (`agent_spawn`/`agent_resume`/`agent_message`/`agent:roles`) with its `EffectProfile` and
     * `requiresConfirmation` — or `null` for anything it does not own.
     *
     * This is how {@see SessionToolGate} reaches the confirmation these tools declare without them
     * being in `Operations::all()`: the gate resolves the contract from HERE and judges it. Under the
     * old gate they resolved to «no Operation» and ran unauthorised — the confirmation `agent_spawn`
     * and `agent_resume` declare (`requiresConfirmation: true`) was a dead policy. Resolving them here
     * is what finally enforces it; the read-only channels (`agent_message`, `agent:roles`) resolve to
     * reads and pass. Building the four Operations only reads their shape — the runner is never called.
     */
    public function contractFor(string $tool): ?Operation
    {
        foreach ($this->descriptors->all() as $operacion) {
            if (McpProjector::toolName($operacion->name) === $tool) {
                return $operacion;
            }
        }

        return null;
    }

    /**
     * A delegation that names an undeclared role/artifact or a resume targeting a missing, invalid,
     * waiting, or ended sub-session cannot run: refuse it before anyone is asked or a confirmation token is issued.
     */
    public function foreknownRefusal(string $tool, array $arguments): ?string
    {
        if ($tool === 'agent_resume') {
            return self::resumeRefusal($this->sessions, $this->parentId, $arguments, $this->root);
        }
        $undeclared = $tool === 'agent_spawn'
            ? SubAgentBriefBuilder::undeclaredName($arguments, $this->roles, $this->artifacts)
            : null;

        return $undeclared === null ? null : $undeclared . ' Nothing ran and nobody was asked.';
    }

    /**
     * Foreknown refusal reason for an invalid, waiting, or ended `agent_resume` call, or null when resumable.
     *
     * @param array<string, mixed> $arguments
     */
    public static function resumeRefusal(SessionStore $sessions, string $parentId, array $arguments, ?string $root = null): ?string
    {
        $rejection = self::validateResume($sessions, $parentId, $arguments, $root)['error'];
        if ($rejection === null) {
            return null;
        }
        $error = (string) $rejection['error'];
        $parts = [preg_match('/[.?!]\z/', $error) === 1 ? $error : $error . '.'];
        if (\is_string($rejection['next'] ?? null) && $rejection['next'] !== '') {
            $parts[] = $rejection['next'];
        }
        $trials = \is_array($rejection['trials'] ?? null) ? $rejection['trials'] : [];
        if ($trials !== []) {
            $summary = OpenTrials::describe($trials);
            if ($summary !== '') {
                $parts[] = 'Open child trials with unpromoted changes: ' . $summary . '.';
            }
        }
        $parts[] = 'Nothing ran and nobody was asked.';

        return implode(' ', $parts);
    }

    /**
     * Validate an `agent_resume` call in one load and return either a structured rejection or the validated child session.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{error: array<string, mixed>|null, child: ?Session}
     */
    private static function validateResume(SessionStore $sessions, string $parentId, array $arguments, ?string $root = null): array
    {
        $childId = \is_string($arguments['sub_session'] ?? null) ? trim($arguments['sub_session']) : '';
        if ($childId === '') {
            return ['error' => ['ok' => false, 'error' => 'falta `sub_session`: el id que agent_spawn devolvió'], 'child' => null];
        }
        if (preg_match(TrialRouter::WORKSPACE_PATTERN, $childId) === 1) {
            return [
                'error' => [
                    'ok' => false,
                    'error' => "«{$childId}» is a trial workspace ID, not a `sub_session` returned by agent_spawn. "
                        . 'Use `sandbox:promote` or `sandbox:discard` on that workspace, or pass the `sub_session` id from agent_spawn.',
                ],
                'child' => null,
            ];
        }

        $child = $sessions->load($childId);
        if ($child === null || $child->parentId !== $parentId) {
            return ['error' => ['ok' => false, 'error' => "«{$childId}» no es un sub-agente de esta sesión"], 'child' => null];
        }
        if ($child->question !== null) {
            return [
                'error' => ChildOpenTrials::attach($sessions, $childId, $root, [
                    'ok' => false,
                    'error' => "el sub-agente sigue esperando una respuesta: {$child->question->question}",
                    'sub_session' => $childId,
                    'next' => self::WAITS_FOR_A_PERSON,
                ]),
                'child' => null,
            ];
        }
        if ($child->endedBecause !== null) {
            return [
                'error' => ChildOpenTrials::attach($sessions, $childId, $root, [
                    'ok' => false,
                    'error' => "el sub-agente ya terminó: {$child->endedBecause}",
                    'sub_session' => $childId,
                ]),
                'child' => null,
            ];
        }

        return ['error' => null, 'child' => $child];
    }

    /** La herramienta que el padre ve en su catálogo. El hijo no la recibe: profundidad 1 por construcción. */
    public function operation(): Operation
    {
        return $this->descriptors->spawn();
    }

    /**
     * Abre la sesión hija, corre su vuelta y devuelve el reporte.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function spawn(array $input): array
    {
        $brief = \is_string($input['brief'] ?? null) ? trim($input['brief']) : '';
        if ($brief === '') {
            return ['ok' => false, 'error' => 'falta `brief`: el sub-agente no ve esta conversación, así que sin encargo no tiene nada'];
        }

        // THE CHILD IS BORN KNOWING (decisions/0007). First, not appended: position is a
        // mechanism (Q-P20-E — first arrives 8/8, trailing arrives 1/8), and the brief was a
        // measured context firewall (evidence/0014) until this line existed.
        $prologo = $this->prologue !== null ? ($this->prologue)() : null;
        if (\is_string($prologo) && trim($prologo) !== '') {
            $brief = trim($prologo) . "\n\n" . $brief;
        }

        // Compose role, preloaded skills, numbered duties, artifact contract, stop rule, and union
        // of role + delegator deny/first rules before opening the child session (Q-P19-S, Q-P20-E/G/I).
        $composed = SubAgentBriefBuilder::compose($brief, $input, $this->roles, $this->skills, $this->artifacts);
        if (!$composed['ok']) {
            return $composed;
        }
        ['brief' => $brief, 'deny' => $prohibidas, 'first' => $runFirst, 'contract' => $contract] = $composed;

        // `first` HOLDS EVERY OTHER CALL until its tools have run: one that is about to be withdrawn would hold them for good.
        foreach ($this->parentActs as $act => $why) {
            $tool = self::spelledIn($runFirst, $act);
            if ($tool !== null) {
                return ['ok' => false, 'error' => "a sub-agent cannot run «{$tool}» first: {$why}"];
            }
        }

        // ANTES DE ABRIR LA SESIÓN, no después: un hijo creado y negado deja un stream huérfano que
        // luego alguien tiene que explicar, y no explica nada.
        $sinFondo = $this->budget?->motivoParaNoDelegar();
        if ($sinFondo !== null) {
            return ['ok' => false, 'error' => $sinFondo];
        }

        $childId = $this->parentId . '.sub-' . substr(bin2hex(random_bytes(4)), 0, 6);
        $this->sessions->start($childId, $brief, AutonomyMode::Auto, parentId: $this->parentId);

        [$denied, $parentActs] = $this->withdrawChildOptions($childId, $prohibidas);
        $brief = SubAgentBriefBuilder::frameConstraints($brief, $denied, $runFirst, $parentActs);

        // HISTORIAL VACÍO A PROPÓSITO (§5.1): el contexto fresco es la razón de ser del spawn.
        return $this->correr($childId, $brief, [], $runFirst, $contract, []);
    }

    /**
     * Records delegated, inherited, and parent-only option withdrawals on the child stream.
     *
     * @param list<string> $prohibidas
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function withdrawChildOptions(string $childId, array $prohibidas): array
    {
        $inherited = $this->inheritedRemovals();
        $allDenied = array_values(array_unique([...$prohibidas, ...$inherited]));
        // ONE ACT, ONE WITHDRAWAL: what was already withdrawn as `capabilities:enable` is not withdrawn again as `capabilities_enable`.
        $parentActs = array_filter($this->parentActs, static fn (string $act): bool => self::spelledIn($allDenied, $act) === null, \ARRAY_FILTER_USE_KEY);
        $withdrawals = [
            ...array_map(static fn (string $t): array => [$t, 'denied-by-delegation', 'quien delegó este trabajo la excluyó del encargo'], $prohibidas),
            ...array_map(static fn (string $t): array => [$t, 'inherited-from-parent', 'withdrawn in an ancestor session; a sub-agent never regains removed options'], array_diff($inherited, $prohibidas)),
            ...array_map(static fn (string $t, string $why): array => [$t, 'belongs-to-parent', $why], array_keys($parentActs), $parentActs),
        ];
        foreach ($withdrawals as [$tool, $code, $why]) {
            $this->sessions->removeOption($childId, $tool, $code, $why);
        }

        return [[...$allDenied, ...array_keys($parentActs)], $parentActs];
    }

    /**
     * How `$tools` spells this act, or null when it is not among them: an act has one identity and a spelling per surface.
     *
     * @param list<string> $tools
     */
    private static function spelledIn(array $tools, string $act): ?string
    {
        $identity = new OperationId($act);
        foreach ($tools as $tool) {
            if ($identity->is($tool)) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * Collects all options withdrawn across the ancestor session chain so delegation stays monotonic.
     *
     * @return list<string>
     */
    private function inheritedRemovals(): array
    {
        $removed = [];
        $visited = [];
        $cursor = $this->parentId;
        while ($cursor !== null && !isset($visited[$cursor])) {
            $visited[$cursor] = true;
            $session = $this->sessions->load($cursor);
            if ($session === null) {
                break;
            }
            foreach (ContratoInstalado::listaDeCadenas($session, 'removedOptions') as $option) {
                $removed[$option] = true;
            }
            $cursor = $session->parentId;
        }

        return array_keys($removed);
    }

    /**
     * The catalogue of specialists — and where each one came from.
     *
     * The origin is not decoration: «why does the reviewer behave like that» has a different answer
     * depending on whether it arrived by version in a package or lives in this repository, and the
     * person asking cannot tell by looking at the behaviour.
     *
     * It is also what makes an unknown name a correction instead of a dead end — whoever asks for
     * `revisor` can look this up and find `reviewer`.
     */
    public function rolesOperation(): Operation
    {
        return $this->descriptors->roles();
    }

    /**
     * The channel: a message to another session in this tree — and nothing more than a message.
     *
     * It carries INFORMATION, never authority. Only up to a parent or down to one's own child, and
     * filiation is read from the stream — not from the id looking similar.
     */
    public function messageOperation(): Operation
    {
        return $this->descriptors->message();
    }

    /**
     * Leaves the message in the recipient's log, if it really belongs to this tree.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function message(array $input): array
    {
        $to = \is_string($input['to'] ?? null) ? trim($input['to']) : '';
        $text = \is_string($input['message'] ?? null) ? trim($input['message']) : '';
        if ($to === '' || $text === '') {
            return ['ok' => false, 'error' => 'a message needs `to` and `message`: without a recipient it is not delivered, and without text it says nothing'];
        }
        $target = $this->sessions->load($to);
        if ($target === null) {
            return ['ok' => false, 'error' => "session «{$to}» does not exist"];
        }
        // FILIATION IS READ FROM THE STREAM, not from ids that look alike.
        if ($target->parentId !== $this->parentId && $this->sessions->load($this->parentId)?->parentId !== $to) {
            return ['ok' => false, 'error' => sprintf(
                'session «%s» is neither a child nor the parent of this one: a message only travels '
                . 'along the tree, and filiation is read from the stream, not from the name',
                $to,
            )];
        }
        if ($target->endedBecause !== null) {
            return ['ok' => false, 'error' => "session «{$to}» has already ended: nobody will read that message"];
        }
        $this->sessions->message($to, $this->parentId, $text);

        return ['ok' => true, 'to' => $to, 'delivered' => true];
    }

    /**
     * Resuming a child that was answered — with ITS window, not from scratch.
     *
     * Resuming is not re-delegating: arriving with an empty window would make it a new child wearing
     * the same id, and what it already did would be lost without anybody saying so.
     */
    public function resumeOperation(): Operation
    {
        return $this->descriptors->resume();
    }

    /**
     * Retoma la vuelta de un hijo directo, con su propia ventana.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function resume(array $input): array
    {
        ['error' => $refused, 'child' => $child] = self::validateResume($this->sessions, $this->parentId, $input, $this->root);
        if ($refused !== null || $child === null) {
            return $refused ?? ['ok' => false, 'error' => 'falta `sub_session`: el id que agent_spawn devolvió'];
        }

        // SU VENTANA, no contexto fresco: la decisión contestada ya es un turno de su stream, y
        // retomar con historial vacío sería re-spawnear con otro nombre (falsificador 2 de Q-P19-Q).
        return $this->correr(
            $child->id,
            'La pregunta que te pausó ya fue contestada — la decisión está en tu historial. Continúa '
            . 'con tu encargo hasta terminar y entrega tu reporte.',
            $child->window(),
            declaredWindow: $child->classifiedWindow(),
        );
    }

    /**
     * Whether a child's answer is prose the MODEL wrote, and so belongs in its assistant channel.
     *
     * The same rule the parent loop applies: a final answer and a HOUSE_DEBT declaration are the
     * model's; step exhaustion, a progress stall, a gate refusal, a context pause or a child that
     * could not even be opened are runtime outcomes, recorded by their typed fact. Written as
     * assistant turns, those strings were read back by a resumed child as its own previous answer and
     * repeated instead of continuing the work. An answer with no termination observed keeps the
     * previous behaviour — an older gateway that does not report one is not silently muted.
     *
     * Compared by VALUE, never through `Milpa\AiGateway\RunEnd`: milpa/ai-gateway is not a hard
     * dependency of this package, and a constant fetch on an absent class throws — the defect of
     * `LivePrincipal` (greenhouse evidence/0993). These strings are the wire contract every
     * `session.run_terminated` payload already carries, so naming them is not a copy of a decision.
     *
     * @param array{answer: string, steps: int, termination?: string|null} $run
     */
    private static function authoredByTheModel(array $run): bool
    {
        return \in_array(self::effectiveTermination($run), [null, self::FINAL_ANSWER, self::HOUSE_DEBT], true);
    }

    /**
     * Whether a run may deliver a declared artifact: only a final answer (or an older runner reporting
     * neither a termination nor the exhaustion sentinel). `house_debt` is model evidence, not an artifact.
     *
     * @param array{answer: string, steps: int, termination?: string|null} $run
     */
    private static function mayDeliverArtifact(array $run): bool
    {
        return \in_array(self::effectiveTermination($run), [null, self::FINAL_ANSWER], true);
    }

    /** @param array{answer: string, steps: int, termination?: string|null} $run */
    private static function effectiveTermination(array $run): ?string
    {
        return $run['termination'] ?? (self::isExhaustionSentinel($run['answer']) ? self::STEPS_EXHAUSTED : null);
    }

    private static function isExhaustionSentinel(string $answer): bool
    {
        return class_exists(AgentOrchestrator::class) && $answer === AgentOrchestrator::STEPS_EXHAUSTED;
    }

    /** The `RunEnd` value of a model that answered. */
    private const FINAL_ANSWER = 'final_answer';

    /** The `RunEnd` value of a model that declared a house debt — its own words, kept as evidence. */
    private const HOUSE_DEBT = 'house_debt';

    /** The `RunEnd` value of a run that reached its step ceiling. */
    private const STEPS_EXHAUSTED = 'steps_exhausted';

    /** Teaching discrepancy for a conforming artifact from a child session that invoked no tools. */
    private const HOLLOW_DISCREPANCY = 'Your artifact conforms, but this session called no tools — a '
        . 'report without looking is silence, not a finding. Use the tools to look, '
        . 'then answer again in the same shape: findings anchored to places you '
        . 'actually opened, and `searched` listing where you looked.';

    /**
     * La vuelta del hijo y su reporte: una sola verdad para spawn y resume.
     *
     * @param array<int, array{role: string, content: string}>          $history
     * @param list<string>                                              $runFirst       lo que el hijo tiene que
     *                                                                                  correr antes que cualquier
     *                                                                                  otra cosa
     * @param list<array{role: string, content: string, class: string}> $declaredWindow
     *
     * @return array<string, mixed>
     */
    private function correr(
        string $childId,
        string $brief,
        array $history,
        array $runFirst = [],
        ?ArtifactContract $contract = null,
        array $declaredWindow = [],
    ): array {
        $this->sessions->recordTurn($childId, 'user', $brief);

        try {
            $run = ($this->runChild)($brief, $childId, $history, $runFirst, $declaredWindow);

            if (self::authoredByTheModel($run)) {
                $this->sessions->recordTurn($childId, 'assistant', $run['answer']);
            }

            // SE DESCUENTA LO QUE GASTÓ, no lo que se le autorizó: un hijo que terminó en dos pasos deja
            // los otros diez para sus hermanos. Reservar por adelantado acotaría el árbol al número de
            // delegaciones y no a su costo, que es lo que importa.
            $this->budget?->anota($run['steps']);

            $report = [
                'ok' => true,
                'report' => $run['answer'],
                'sub_session' => $childId,
                'steps' => $run['steps'],
            ];

            $question = $this->sessions->load($childId)?->question?->question;
            if ($contract !== null && $question === null) {
                [$report, $run, $question] = $this->settleArtifact($childId, $contract, $run, $report);
            }
        } catch (RunInterrupted $e) {
            // La interrupción del humano NO se traga: para el árbol completo. Convertirla en un
            // reporte de fallo dejaría al padre seguir trabajando después de que el humano dijo alto.
            throw $e;
        } catch (\Throwable $e) {
            // Un hijo que truena produce un reporte explícito, nunca una desaparición (ADR-0029/0033).
            // The report is the result below, which the parent's model reads and the parent's session
            // records. It is NOT written into the child's assistant channel any more: «La vuelta
            // falló: …» there was read back by a resumed child as its own previous answer — the same
            // defect the parent loop stopped committing (greenhouse evidence/0996). A child whose run
            // reached ask() also carries its typed session.run_terminated fact.
            return ChildOpenTrials::attach($this->sessions, $childId, $this->root, [
                'ok' => false,
                'error' => 'el sub-agente falló: ' . $e->getMessage(),
                'sub_session' => $childId,
            ]);
        }

        return ChildOpenTrials::attach(
            $this->sessions,
            $childId,
            $this->root,
            self::finalizeReport($report, $run, $question, $contract),
        );
    }

    /**
     * Shapes runtime termination flags and pending-question pauses onto the child's report.
     *
     * @param array<string, mixed>                                         $report
     * @param array{answer: string, steps: int, termination?: string|null} $run
     *
     * @return array<string, mixed>
     */
    private static function finalizeReport(array $report, array $run, ?string $question, ?ArtifactContract $contract): array
    {
        $termination = self::effectiveTermination($run);
        if ($termination === self::STEPS_EXHAUSTED) {
            $report['exhausted'] = true;
            if (self::isExhaustionSentinel($run['answer'])) {
                $report['report'] = 'El sub-agente se quedó sin pasos antes de terminar.';
            }
        } elseif ($question === null && $contract === null && $termination !== null && !self::authoredByTheModel($run)) {
            $report['ok'] = false;
            $report['termination'] = $termination;
            $report['error'] = sprintf('the sub-agent ended (%s) before finishing', $termination);
        }

        // LA PAUSA DEL HIJO LLEGA AL PADRE CON NOMBRE, no desaparece (falsificador 5 de Q-P19-P).
        // El hijo quedó esperando en SU sesión; contestarle es de la superficie, no de este reporte.
        return $question === null ? $report : self::waiting($report, $question, $contract);
    }

    /**
     * Checks the declared artifact contract against an eligible final answer, granting at most one
     * correction turn when the tree still has step budget left. Runtime outcomes and `house_debt`
     * declarations never enter artifact validation or retry.
     *
     * @param array{answer: string, steps: int, termination?: string|null} $run
     * @param array<string, mixed>                                         $report
     *
     * @return array{0: array<string, mixed>, 1: array{answer: string, steps: int, termination?: string|null}, 2: ?string}
     */
    private function settleArtifact(string $childId, ArtifactContract $contract, array $run, array $report): array
    {
        if (!self::mayDeliverArtifact($run)) {
            return [self::endedBeforeArtifact($report, $contract, $run), $run, null];
        }

        $verdict = $this->artifactCheck->check($contract, $run['answer']);
        $looked = ($this->sessions->load($childId)->toolCalls ?? 0) > 0;
        $discrepancy = !$verdict['ok'] ? $verdict['discrepancy'] : ($looked ? null : self::HOLLOW_DISCREPANCY);

        if ($discrepancy !== null && ($this->budget === null || $this->budget->restante() > 0)) {
            [$report, $run, $question, $looked] = $this->retryArtifact($childId, $discrepancy, $report);
            if ($question !== null) {
                return [$report, $run, $question];
            }
            if (!self::mayDeliverArtifact($run)) {
                return [self::endedBeforeArtifact($report, $contract, $run, retried: true), $run, null];
            }
            $verdict = $this->artifactCheck->check($contract, $run['answer']);
        }

        if ($verdict['ok']) {
            $report['artifact'] = ['kind' => $contract->kind, 'payload' => $verdict['payload']];
            if (!$looked) {
                $report['hollow'] = true;
                $report['report'] = '[hollow report: this sub-session called no tools — what '
                    . 'follows is claimed, not observed.]' . "\n\n" . (string) $report['report'];
            }

            return [$report, $run, null];
        }

        return [self::failArtifact($report, $contract, sprintf(
            !empty($report['artifact_retried'])
                ? 'the sub-agent did not deliver the «%s» artifact even after being told what was missing; its answer travels in `report`, without the requested shape'
                : 'the sub-agent did not deliver the «%s» artifact and no tree budget remained for a retry; its answer travels in `report`, without the requested shape',
            $contract->kind,
        )), $run, null];
    }

    /**
     * @param array<string, mixed>                                         $report
     * @param array{answer: string, steps: int, termination?: string|null} $run
     *
     * @return array<string, mixed>
     */
    private static function endedBeforeArtifact(array $report, ArtifactContract $contract, array $run, bool $retried = false): array
    {
        return self::failArtifact($report, $contract, sprintf(
            'the sub-agent ended (%s)%s before delivering the «%s» artifact; its last output travels in `report`',
            self::effectiveTermination($run) ?? 'unknown',
            $retried ? ' during the artifact retry' : '',
            $contract->kind,
        ));
    }

    /**
     * Runs the single correction turn with the child's own window so its prior work remains in sight.
     *
     * @param array<string, mixed> $report
     *
     * @return array{0: array<string, mixed>, 1: array{answer: string, steps: int, termination?: string|null}, 2: ?string, 3: bool}
     */
    private function retryArtifact(string $childId, string $discrepancy, array $report): array
    {
        $this->sessions->recordTurn($childId, 'user', $discrepancy);
        $child = $this->sessions->load($childId);
        $secondTry = ($this->runChild)($discrepancy, $childId, $child?->window() ?? [], [], $child?->classifiedWindow() ?? []);
        $this->budget?->anota($secondTry['steps']);
        if (self::authoredByTheModel($secondTry)) {
            $this->sessions->recordTurn($childId, 'assistant', $secondTry['answer']);
        }
        $report = ['steps' => $report['steps'] + $secondTry['steps'], 'report' => $secondTry['answer'], 'artifact_retried' => true] + $report;
        $corrected = $this->sessions->load($childId);

        return [$report, $secondTry, $corrected?->question?->question, ($corrected->toolCalls ?? 0) > 0];
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    private static function failArtifact(array $report, ArtifactContract $contract, string $error): array
    {
        return [...$report, 'ok' => false, 'error' => $error, 'artifact_failed' => $contract->kind];
    }

    /**
     * The report of a child that waits for a person: the question and what the parent can do come before the child's own
     * text, which can be long enough to be cut. `ok` keeps its meaning — false only when an artifact was asked for and
     * has not arrived.
     *
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    private static function waiting(array $report, string $question, ?ArtifactContract $contract): array
    {
        $outcome = $contract === null ? ['ok' => true] : ['ok' => false, 'error' => sprintf(
            'the sub-agent stopped to ask a person before it could deliver the «%s» artifact: %s',
            $contract->kind,
            $question,
        )];

        return [...$outcome, 'paused' => true, 'question' => $question, 'next' => self::WAITS_FOR_A_PERSON] + $report;
    }
}
