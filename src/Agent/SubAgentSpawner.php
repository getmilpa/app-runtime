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
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\Artifact\ArtifactCheck;
use Milpa\AppRuntime\Agent\Artifact\ArtifactContract;
use Milpa\AppRuntime\Agent\Artifact\ArtifactRegistry;
use Milpa\AppRuntime\Agent\Role\AgentRole;
use Milpa\AppRuntime\Agent\Role\RoleRegistry;
use Milpa\AppRuntime\Agent\Skill\SkillRegistry;
use Milpa\AppRuntime\Support\ContratoInstalado;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\RunInterrupted;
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
    ) {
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
        foreach ([$this->operation(), $this->resumeOperation(), $this->messageOperation(), $this->rolesOperation()] as $operacion) {
            if (McpProjector::toolName($operacion->name) === $tool) {
                return $operacion;
            }
        }

        return null;
    }

    /**
     * A delegation that names a role or an artifact this app does not declare cannot start: it is refused before the
     * person its contract asks for is asked (greenhouse decisions/0571). Any other delegation keeps that question.
     */
    public function foreknownRefusal(string $tool, array $arguments): ?string
    {
        $undeclared = $tool === 'agent_spawn'
            ? SubAgentBriefBuilder::undeclaredName($arguments, $this->roles, $this->artifacts)
            : null;

        return $undeclared === null ? null : $undeclared . ' Nothing ran and nobody was asked.';
    }

    /**
     * The roles this app declares, by name, or that there are none: a free phrase was never one of them.
     *
     * @return array{type: string, enum?: list<string>, description: string}
     */
    private function roleSchema(): array
    {
        $declared = $this->roles->names();
        if ($declared === []) {
            return ['type' => 'string', 'description' => 'Optional declared role name. This app declares no roles — omit this field.'];
        }

        return [
            'type' => 'string',
            'enum' => $declared,
            'description' => 'Optional: the declared role the sub-agent works as, by name. A role brings its own '
                . 'prompt and restrictions. Omit this field to delegate without one.',
        ];
    }

    /** La herramienta que el padre ve en su catálogo. El hijo no la recibe: profundidad 1 por construcción. */
    public function operation(): Operation
    {
        return new Operation(
            'agent_spawn',
            'Delegate a sub-task to a sub-agent with a fresh context. The sub-agent does not see this '
            . 'conversation: give it in `brief` everything it needs (the goal, concrete paths, '
            . 'constraints) and in `done_when` how it will know it has finished. It returns its final '
            . 'report, never its history. Useful when a sub-task is self-contained and this conversation '
            . 'cares about its result, not about how it got there.',
            fn (array $input): array => $this->spawn($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'brief' => [
                        'type' => 'string',
                        'description' => 'The whole assignment: the goal, the inputs (paths, not pasted content) and '
                            . 'the constraints. NUMBER IT: what is numbered arrives, and what hangs after the list is '
                            . 'lost — measured, 8/8 against 1/8.',
                    ],
                    'done_when' => [
                        'type' => 'string',
                        'description' => 'OPTIONAL, and only if you can name a fact the sub-agent can check WITH THE '
                            . 'TOOLS IT HAS. A criterion it cannot reach is worse than none: it leaves it looking for a '
                            . 'state that never comes. When in doubt, leave it out.',
                    ],
                    'must' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Obligations the sub-agent must ALWAYS meet, one per item '
                            . '(e.g. «write a plan before you start»). They go apart from the brief because they '
                            . 'arrive guaranteed: the system numbers them and puts them at the end of the assignment. '
                            . 'Measured, an obligation of order given this way is met 8/8. For a PROHIBITION prefer '
                            . '`deny`, which enforces it; for a hard guarantee of order, `first`.',
                    ],
                    'deny' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Tools the sub-agent must NOT have, by name (e.g. «plugins_lock»). It is '
                            . 'not a request: they leave its catalogue and it cannot call them. Prefer this to asking '
                            . 'in `must` — what is asked for is met less often than what does not exist.',
                    ],
                    'first' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Tools the sub-agent has to run BEFORE any other, by name (e.g. «plan»). '
                            . 'It is not a request: until they have run, the rest of its calls do not proceed. It is '
                            . 'the enforced form of «do X before you start» — asking in `must` delivers the sentence, '
                            . 'this changes what it can do.',
                    ],
                    'role' => $this->roleSchema(),
                    'produces' => [
                        'type' => 'string',
                        'enum' => $this->artifacts->kinds(),
                        'description' => 'Optional, and PREFER IT over describing a format in the brief: the '
                            . 'artifact the sub-agent must deliver. The system tells it the exact shape, CHECKS what '
                            . 'comes back and hands it back to fix if it does not comply — so what reaches you '
                            . 'already has that shape and you read it field by field instead of interpreting it. '
                            . 'A format asked for in prose is checked by nobody.',
                    ],
                ],
                'required' => ['brief'],
            ],
            // NO muta — y no es un tecnicismo: el spawn en sí sólo abre la bitácora del hijo. Cada
            // mutación que el hijo intente la juzga SU compuerta con el techo del linaje, que es
            // donde la pausa puede señalar la llamada concreta. Gatear el spawn juzgaría la
            // categoría («¿autorizas delegar?») en vez de la intención («¿autorizas ESTE make?»),
            // que es exactamente el orden que la política evita.
            mutating: false,
            // ── EL TECHO DE DELEGAR, declarado (greenhouse evidence/0190) ─────────────────────
            //
            // Corría SIN perfil, así que `unclassified` lo pinaba en el máximo de los cinco ejes y
            // la compuerta lo negaba — el agente no podía delegar y nadie sabía por qué. Un techo
            // no se puede DERIVAR de lo que nadie clasificó (decisions/0032), así que esto es lo
            // que hace derivable la mitad de delegación.
            //
            // Se declara lo que es y no lo que conviene: `WriteAsUser` porque delegar NO escala —
            // el hijo corre como el mismo principal y su techo está acotado por el del padre
            // (decisions/0143), así que llamarlo `Privileged` sería inflarlo para recuperar por el
            // eje equivocado un escrutinio que se decide abajo. `Executable` porque lo que arranca
            // es una corrida, no un dato. `Irreversible` porque el trabajo de un hijo no se
            // des-hace.
            //
            // Y COMO ESE TECHO HONESTO NO DISPARA S2 —`WriteAsUser` pesa menos que `Privileged`—
            // la confirmación se DECLARA aparte, en vez de heredarse de no haber declarado nada.
            // Delegar gasta presupuesto y corre trabajo arbitrario: que un humano lo autorice una
            // vez por sesión es una decisión de producto, y ahora está dicha en vez de ser un
            // efecto secundario del silencio.
            requiresConfirmation: true,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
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
        $brief = $composed['brief'];
        $prohibidas = $composed['deny'];
        $runFirst = $composed['first'];
        $contract = $composed['contract'];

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

        foreach ($prohibidas as $tool) {
            // Con CÓDIGO y no sólo con prosa: quien lea este stream mañana tiene que poder contar
            // por qué se fue una opción sin parsear una frase que para entonces puede no existir.
            $this->sessions->removeOption($childId, $tool, 'denied-by-delegation', 'quien delegó este trabajo la excluyó del encargo');
        }

        // Monotonic lineage inheritance: a child session never regains options withdrawn from its parent/ancestors.
        $inherited = $this->inheritedRemovals();
        foreach ($inherited as $tool) {
            if (!\in_array($tool, $prohibidas, true)) {
                $this->sessions->removeOption($childId, $tool, 'inherited-from-parent', 'withdrawn in an ancestor session; a sub-agent never regains removed options');
            }
        }

        $allDenied = array_values(array_unique([...$prohibidas, ...$inherited]));
        // ONE ACT, ONE WITHDRAWAL: what was already withdrawn as `capabilities:enable` is not withdrawn again as `capabilities_enable`.
        $parentActs = array_filter($this->parentActs, static fn (string $act): bool => self::spelledIn($allDenied, $act) === null, \ARRAY_FILTER_USE_KEY);
        foreach ($parentActs as $tool => $why) {
            $this->sessions->removeOption($childId, $tool, 'belongs-to-parent', $why);
        }

        $brief = SubAgentBriefBuilder::frameConstraints($brief, [...$allDenied, ...array_keys($parentActs)], $runFirst, $parentActs);

        // HISTORIAL VACÍO A PROPÓSITO (§5.1): el contexto fresco es la razón de ser del spawn.
        return $this->correr($childId, $brief, [], $runFirst, $contract, []);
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
     * La herramienta para retomar a un hijo contestado (Q-P19-Q). Tampoco la ve el hijo.
     */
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
        return new Operation(
            'agent:roles',
            'The specialists this app can delegate to, and where each one came from.',
            fn (): array => [
                'ok' => true,
                'roles' => array_map(
                    static fn (AgentRole $role): array => $role->toArray(),
                    $this->roles->all(),
                ),
                // COLLISIONS ARE SHOWN, never swallowed. When an app's own role displaces one that
                // arrived in a package, the displaced one is named — otherwise «the reviewer stopped
                // denying make» is a mystery whose cause lives in a file nobody thought to open.
                'collisions' => $this->roles->collisions(),
            ],
            mutating: false,
            effects: EffectProfile::readOnly(),
            surfaces: ['cli', 'tui', 'mcp'],
        );
    }

    /**
     * The channel: a message to another session in this tree — and nothing more than a message.
     *
     * ── WHAT IT ADDS THAT DID NOT EXIST ─────────────────────────────────────────────────────────
     *
     * Until now a parent could only WAIT for its child's report. It could not correct it halfway,
     * hand it something it learned after delegating, or tell it to stop looking where it was looking.
     * And a child could say nothing until it finished — a scout that found the answer in step two
     * still had to run to the end before anybody heard about it.
     *
     * ── WHAT A MESSAGE CANNOT DO, WHICH IS THE OTHER HALF OF THE CONTRACT ───────────────────────
     *
     * It carries INFORMATION, never authority. It does not grant a permission, does not raise the
     * autonomy ceiling, does not answer a pending question and does not close a session. Each of
     * those has its own operation, and the last three are kept out of the agent's catalogue on
     * purpose (Q-P19-M).
     *
     * Without that rule a parent could write «you may write files now» and the lineage ceiling would
     * become a suggestion — the cheapest authority laundering there is, precisely because it travels
     * through a channel that looks harmless.
     *
     * ── AND WHO MAY TALK TO WHOM IS CHECKED HERE, NOT IN THE STORE ──────────────────────────────
     *
     * Only up to a parent or down to one's own child, and filiation is read from the stream — not
     * from the id looking similar. A session that could message a stranger would be operating in a
     * tree nobody put it in.
     */
    public function messageOperation(): Operation
    {
        return new Operation(
            'agent_message',
            'Send a message to another session in this tree: a sub-agent of yours, or whoever '
            . 'delegated to you. Use it to correct mid-task, to pass on something you learned after '
            . 'delegating, or to say something without waiting to finish. IT CARRIES INFORMATION, '
            . 'NOT PERMISSIONS: it authorises nothing, raises no autonomy and answers no pending '
            . 'question.',
            fn (array $input): array => $this->message($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'to' => [
                        'type' => 'string',
                        'description' => 'The target session id: a sub-agent of yours, or whoever delegated to you.',
                    ],
                    'message' => [
                        'type' => 'string',
                        'description' => 'What you want to tell them. It reaches their conversation marked as coming from you.',
                    ],
                ],
                'required' => ['to', 'message'],
            ],
            // IT MUTATES NOTHING IN THE WORLD: it writes a line in the log of another session in the
            // same tree. Gating it would ask permission to speak, and what this house gates is effects.
            mutating: false,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // The stream is append-only by doctrine: a message once said is not withdrawn.
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                // EL SUJETO FALTABA, y sin él este techo salía `unknown` COMPLETO aunque los otros
                // cuatro ejes estuvieran declarados. Declarar un perfil y clasificarlo entero no son
                // lo mismo, y el conteo de «operaciones sin perfil» no ve la diferencia: ésta tenía
                // perfil y no estaba clasificada (greenhouse evidence/0190).
                //
                // Escribe en la bitácora de OTRA sesión — de ahí `WriteAsUser` arriba — pero lo que
                // escribe son datos, no código ni configuración.
                subject: Subject::Data,
            ),
            // NO `namedTarget`: `to` is the id of a session, drawn after the person wrote the prompt, so holding it to
            // ADR-0044 asked on every message and was answered by nobody (getmilpa/framework#270). Who may be written
            // to is not left open by that: message() reads it from the stream, and refuses anyone but parent or child.
        );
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

        // FILIATION IS READ FROM THE STREAM, not from ids that look alike. Downward: its parent is
        // this session. Upward: THIS one is a child of that one. Any other combination is a session
        // talking into a tree nobody put it in.
        $mine = $this->sessions->load($this->parentId);
        $downward = $target->parentId === $this->parentId;
        $upward = $mine?->parentId === $to;

        if (!$downward && !$upward) {
            return ['ok' => false, 'error' => sprintf(
                'session «%s» is neither a child nor the parent of this one: a message only travels '
                . 'along the tree, and filiation is read from the stream, not from the name',
                $to,
            )];
        }

        // A FINISHED SESSION DOES NOT RECEIVE. A message to a closed session would be written into a
        // log nobody will read again, and the sender would be left believing it arrived — worse than
        // an error, because it cannot be seen.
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
        return new Operation(
            'agent_resume',
            'Resume a sub-agent that was left paused and whose question has already been answered. It '
            . 'runs with its own history — resuming is not re-delegating — and returns its new report. Use '
            . 'the sub_session that agent_spawn gave you back.',
            fn (array $input): array => $this->resume($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'sub_session' => [
                        'type' => 'string',
                        'description' => 'The id of the child session that agent_spawn returned.',
                    ],
                ],
                'required' => ['sub_session'],
            ],
            // Misma razón que el spawn: retomar sólo corre la vuelta; cada mutación del hijo la
            // juzga SU compuerta con el techo del linaje, en cada llamada.
            mutating: false,
            // ── EL TECHO DE RETOMAR, y es el mismo que el de delegar ──────────────────────────
            //
            // Retomar corre al hijo con su propio historial: la misma clase de acto que arrancarlo,
            // con el mismo techo. Declararlo más bajo porque «ya se había autorizado antes» sería
            // confundir la autorización de UNA corrida con la de la siguiente.
            //
            // Corría SIN perfil, así que `unclassified` lo pinaba en el máximo de los cinco ejes y
            // la compuerta lo negaba — el agente no podía delegar y nadie sabía por qué. Un techo
            // no se puede DERIVAR de lo que nadie clasificó (decisions/0032), así que esto es lo
            // que hace derivable la mitad de delegación.
            //
            // Se declara lo que es y no lo que conviene: `WriteAsUser` porque delegar NO escala —
            // el hijo corre como el mismo principal y su techo está acotado por el del padre
            // (decisions/0143), así que llamarlo `Privileged` sería inflarlo para recuperar por el
            // eje equivocado un escrutinio que se decide abajo. `Executable` porque lo que arranca
            // es una corrida, no un dato. `Irreversible` porque el trabajo de un hijo no se
            // des-hace.
            //
            // Y COMO ESE TECHO HONESTO NO DISPARA S2 —`WriteAsUser` pesa menos que `Privileged`—
            // la confirmación se DECLARA aparte, en vez de heredarse de no haber declarado nada.
            // Delegar gasta presupuesto y corre trabajo arbitrario: que un humano lo autorice una
            // vez por sesión es una decisión de producto, y ahora está dicha en vez de ser un
            // efecto secundario del silencio.
            requiresConfirmation: true,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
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
        $childId = \is_string($input['sub_session'] ?? null) ? trim($input['sub_session']) : '';
        if ($childId === '') {
            return ['ok' => false, 'error' => 'falta `sub_session`: el id que agent_spawn devolvió'];
        }

        // EL LINAJE SE VALIDA CON LO CAPTURADO, no con lo dicho: `parentId` viene del stream del
        // hijo y el id del padre se capturó al construir. Sin esta línea, cualquier sesión del
        // almacén sería retomable por id — leer y correr el trabajo de otro árbol.
        $child = $this->sessions->load($childId);
        if ($child === null || $child->parentId !== $this->parentId) {
            return ['ok' => false, 'error' => "«{$childId}» no es un sub-agente de esta sesión"];
        }

        if ($child->question !== null) {
            return [
                'ok' => false,
                'error' => "el sub-agente sigue esperando una respuesta: {$child->question->question}",
                'sub_session' => $childId,
                'next' => self::WAITS_FOR_A_PERSON,
            ];
        }

        if ($child->endedBecause !== null) {
            return ['ok' => false, 'error' => "el sub-agente ya terminó: {$child->endedBecause}", 'sub_session' => $childId];
        }

        // SU VENTANA, no contexto fresco: la decisión contestada ya es un turno de su stream, y
        // retomar con historial vacío sería re-spawnear con otro nombre (falsificador 2 de Q-P19-Q).
        return $this->correr(
            $childId,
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
        return \in_array($run['termination'] ?? null, [null, self::FINAL_ANSWER, self::HOUSE_DEBT], true);
    }

    /** The `RunEnd` value of a model that answered. */
    private const FINAL_ANSWER = 'final_answer';

    /** The `RunEnd` value of a model that declared a house debt — its own words, kept as evidence. */
    private const HOUSE_DEBT = 'house_debt';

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
            return [
                'ok' => false,
                'error' => 'el sub-agente falló: ' . $e->getMessage(),
                'sub_session' => $childId,
            ];
        }

        $answer = $run['answer'];
        if (self::authoredByTheModel($run)) {
            $this->sessions->recordTurn($childId, 'assistant', $answer);
        }

        // SE DESCUENTA LO QUE GASTÓ, no lo que se le autorizó: un hijo que terminó en dos pasos deja
        // los otros diez para sus hermanos. Reservar por adelantado acotaría el árbol al número de
        // delegaciones y no a su costo, que es lo que importa.
        $this->budget?->anota($run['steps']);

        $report = [
            'ok' => true,
            'report' => $answer,
            'sub_session' => $childId,
            'steps' => $run['steps'],
        ];

        // ── IS THIS THE ARTIFACT THAT WAS ASKED FOR? ──────────────────────────────────────────
        //
        // If not, control goes back TO THE CHILD with the discrepancy, not up to the parent (§5.2).
        // The child is the only one that can fix its own output and it is still alive; handing the
        // parent something malformed turns its next move into a guess about what the child meant.
        //
        // ONE RETRY, and the number is chosen: two attempts tell «wrong envelope» apart from «cannot
        // produce this shape», and from the third on the tree would be spending its budget on
        // formatting instead of on work.
        //
        // AND NEVER WHILE IT WAITS FOR A PERSON: a child that stopped to ask has not finished, so there is no artifact to
        // correct yet. Sent back, it asked the same thing again and reached the parent as one that cannot produce the shape.
        $question = $this->sessions->load($childId)?->question?->question;
        if ($contract !== null && $question === null) {
            $verdict = $this->artifactCheck->check($contract, $answer);

            // ── THE HOLLOW-SCOUT GUARD (greenhouse decisions/0008) ─────────────────────────────
            //
            // A conforming artifact from a session that called NO tools is not a report — it is
            // silence with formatting. The worry was already written a few lines below («a
            // conforming, hollow artifact is worse than a malformed one: nobody looks at it
            // twice») and had no muscle: 50 of 75 children in one measured rental answered their
            // findings artifact without a single recorded call, and the parent re-delegated into
            // a storm (evidence/0014). Causality, not quality: the guard counts RECORDED calls
            // in the child's session — never the words in the answer, which can be fabricated.
            $looked = ($this->sessions->load($childId)->toolCalls ?? 0) > 0;
            $discrepancy = null;
            if (!$verdict['ok']) {
                $discrepancy = $verdict['discrepancy'];
            } elseif (!$looked) {
                $discrepancy = 'Your artifact conforms, but this session called no tools — a '
                    . 'report without looking is silence, not a finding. Use the tools to look, '
                    . 'then answer again in the same shape: findings anchored to places you '
                    . 'actually opened, and `searched` listing where you looked.';
            }

            if ($discrepancy !== null) {
                $this->sessions->recordTurn($childId, 'user', $discrepancy);

                // ── THE CHILD CORRECTS ITSELF WITH ITS OWN WINDOW, NOT FROM SCRATCH ────────────
                //
                // This used to pass `[]`, while the message it receives says — word for word — «keep
                // the work you already did: this is about the shape, not about what you found». It
                // asked the child to keep something that had just been taken out of its sight.
                //
                // With luck it reinvented something similar. Without luck it returned JSON with the
                // right shape and hollow content — WHICH PASSES VALIDATION. A conforming, hollow
                // artifact is worse than a malformed one: nobody looks at it twice.
                //
                // It is reloaded from the store rather than kept from before because the failed turn
                // has already been written: `window()` includes that attempt, which is precisely what
                // the child has to correct. Same as `resume`, for the same reason — correcting is not
                // re-delegating.
                $child = $this->sessions->load($childId);
                $childWindow = $child?->window() ?? [];
                $declaredChildWindow = $child?->classifiedWindow() ?? [];
                $secondTry = ($this->runChild)($discrepancy, $childId, $childWindow, [], $declaredChildWindow);
                $this->budget?->anota($secondTry['steps']);
                if (self::authoredByTheModel($secondTry)) {
                    $this->sessions->recordTurn($childId, 'assistant', $secondTry['answer']);
                }
                $report['steps'] += $secondTry['steps'];
                $report['report'] = $secondTry['answer'];
                $answer = $secondTry['answer'];
                $report['artifact_retried'] = true;
                $corrected = $this->sessions->load($childId);
                $question = $corrected?->question?->question;
                if ($question === null) {
                    $verdict = $this->artifactCheck->check($contract, $answer);
                    $looked = ($corrected->toolCalls ?? 0) > 0;
                }
            }

            if ($question !== null) {
                // It asked while correcting: what it owes is still pending, not failed.
            } elseif ($verdict['ok']) {
                $report['artifact'] = ['kind' => $contract->kind, 'payload' => $verdict['payload']];

                // A REPEAT HOLLOW TRAVELS MARKED, NEVER BLOCKED AND NEVER SILENTLY TRUSTED: the
                // parent decides with the fact in front of it. The mark goes in the TEXT the
                // parent reads, not only in a field a model never sees.
                if (!$looked) {
                    $report['hollow'] = true;
                    $report['report'] = '[hollow report: this sub-session called no tools — what '
                        . 'follows is claimed, not observed.]' . "\n\n" . (string) $report['report'];
                }
            } else {
                // NOT RETURNED AS IF IT HAD COMPLIED. An artifact that failed and arrives marked
                // `ok` teaches the parent to read fields that are not there; the child's work is NOT
                // thrown away — it travels as `report` — but the label tells the truth about its shape.
                $report['ok'] = false;
                $report['error'] = sprintf(
                    'the sub-agent did not deliver the «%s» artifact even after being told what was '
                    . 'missing; its answer travels in `report`, without the requested shape',
                    $contract->kind,
                );
                $report['artifact_failed'] = $contract->kind;
            }
        }

        // AGOTARSE SE DICE (§5.4, ADR-0029): un techo alcanzado que se entregara como reporte
        // completo fabricaría la evidencia de que terminó.
        if (class_exists(AgentOrchestrator::class) && $answer === AgentOrchestrator::STEPS_EXHAUSTED) {
            $report['exhausted'] = true;
            $report['report'] = 'El sub-agente se quedó sin pasos antes de terminar.';
        }

        // LA PAUSA DEL HIJO LLEGA AL PADRE CON NOMBRE, no desaparece (falsificador 5 de Q-P19-P).
        // El hijo quedó esperando en SU sesión; contestarle es de la superficie, no de este reporte.
        return $question === null ? $report : self::waiting($report, $question, $contract);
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
