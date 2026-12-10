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

use Milpa\AppRuntime\Support\ContratoInstalado;
use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\AppRuntime\Agent\RunLease;
use Milpa\AppRuntime\Agent\SessionArgumentPage;
use Milpa\AppRuntime\Agent\SessionResultPage;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Principal;
use Milpa\Agent\Session;
use Milpa\Agent\SessionProjector;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\Auth\AuthContext;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Command\CommandProvider;
use Milpa\Command\InvocationContext;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityEnrolled;
use Milpa\AppRuntime\Identity\FirstHuman;
use Milpa\AppRuntime\Identity\IdentityConfig;
use Milpa\AppRuntime\Identity\IdentityInvitations;
use Milpa\AppRuntime\Identity\IdentityEnrollment;
use Milpa\AppRuntime\Identity\IdentityNotRooted;
use Milpa\AppRuntime\Identity\ResidentSeat;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;

/**
 * El otro lado de la pausa: ver las sesiones, leer una, y CONTESTARLE (P16.4/P16.5).
 *
 * ── POR QUÉ SON ÁTOMOS Y NO UN PROMPT INTERACTIVO ───────────────────────────────────────────────
 *
 * Porque una sesión se pausa en un proceso y se contesta en otro — al día siguiente, desde otra
 * máquina, o desde el TUI en vez de la terminal. Un `readline()` dentro del bucle habría atado la
 * respuesta al proceso que hizo la pregunta, que es justo lo que P16.1 acaba de desatar. Como átomos,
 * las cuatro superficies pueden contestar y ninguna tiene que saber cómo funcionan las otras.
 *
 * ── `answer` MUTA, Y NO PIDE FIRMA ──────────────────────────────────────────────────────────────
 *
 * Apenda eventos —incluido un permiso, cuando la respuesta es «sí»— así que decir que no muta sería
 * mentir. No pide firma porque ES la compuerta: exigir un consentimiento para dar un consentimiento
 * es una escalera sin piso. Lo que la mantiene honesta es que sólo puede otorgar lo que la sesión ya
 * había preguntado — no acepta un permiso para algo que nadie pidió.
 */
final class SessionOperations implements CommandProvider
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /**
     * @return list<Operation>
     */
    /**
     * Las operaciones de sesión que este grupo aporta al registro.
     *
     * Se devuelven en vez de registrarse solas: quien arma el registro decide qué grupos entran y
     * con qué autoridad, y un grupo que se auto-registrara le quitaría esa decisión.
     */
    public function operations(): array
    {
        // LO QUE NO SE PUEDE HACER NO SE OFRECE.
        //
        // Este framework es tiny por default y crece por opt-in, así que `milpa/agent` puede no estar
        // instalado. Anunciar una operación que sólo sabe contestar «esta app no tiene…» es peor que
        // no anunciarla: quien lee `coa list` —persona o agente— la cuenta como disponible, la llama,
        // y aprende que el listado miente. `coa capabilities` es donde se ve lo que FALTA, con el
        // `composer require` que lo enciende.
        //
        // EXCEPT IDENTITY (greenhouse decisions/0498): recognizing, revoking and inviting read and write the
        // identity ledger and nothing of the agent's. Gating them on `milpa/agent` made a fresh house install
        // the agent from the terminal before anybody could be enrolled (evidence/1024, B3).
        $operations = $this->declared();

        // AND STANDING GRANTS, FOR THE SAME REASON AS IDENTITY (greenhouse decisions/0615): giving one, restoring it,
        // withdrawing it and stopping it read and write a ledger of identity and nothing of the agent's.
        return [
            ...(Capabilities::installed('agent') ? $operations : self::withoutTheAgent($operations)),
            ...(new \Milpa\AppRuntime\Standing\StandingOperations($this->container))->operations(),
        ];
    }

    /** The operations of this provider that need nothing of `milpa/agent` (greenhouse decisions/0498). */
    private const array WITHOUT_THE_AGENT = ['identity:enroll', 'identity:revoke', 'identity:bootstrap', 'identity:invite'];

    /**
     * What this provider offers a house without `milpa/agent`: the identity operations, and nothing that
     * needs a session (greenhouse decisions/0498).
     *
     * @param list<Operation> $operations
     *
     * @return list<Operation>
     */
    public static function withoutTheAgent(array $operations): array
    {
        return array_values(array_filter(
            $operations,
            static fn (Operation $op): bool => \in_array($op->name, self::WITHOUT_THE_AGENT, true),
        ));
    }

    /** @return list<Operation> */
    private function declared(): array
    {
        return [
            new Operation(
                name: 'agent:sessions',
                // EXPONER UNA LECTURA NO CONCEDE EL DERECHO A LEERLA (greenhouse decisions/0082): los hechos
                // de una sesión son del actor que la corre. Sin scopes la política HTTP no se consulta y
                // `config/http.php` era una lista de cosas públicas (evidence/0318). `hasAnyScope`: el token
                // de respuesta que el README reparte sigue leyendo; un token de sólo lectura existe por fin.
                scopes: ['agent:read', 'agent:answer'],
                effects: EffectProfile::readOnly(),
                description: 'The agent sessions of this app, and where each one stands',
                handler: fn (array $input): array => $this->listar(),
                inputSchema: ['type' => 'object', 'properties' => []],
                // WHAT COMES BACK — because three other operations demand a `session` and nothing in
                // the catalogue said where one comes from (evidence/0095). The chain already ran:
                // this returns rows keyed `session` and `agent:show`, `agent:board` and
                // `agent:timeline` ask for exactly that key. It was true and unpublished, so an
                // agent could plan one call and never two.
                //
                // Declared against the command's real output, never against what the shape looks
                // like it should be: an outputSchema that lies is worse than none, since a reader
                // plans against it. `enum` values are the AutonomyMode cases and the three arms of
                // the state match below — read, not guessed.
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when this app has nowhere to store sessions'],
                        'total' => ['type' => 'integer', 'description' => 'How many sessions were read'],
                        'error' => ['type' => 'string', 'description' => 'Why the listing could not be produced; absent when ok'],
                        'sessions' => [
                            'type' => 'array',
                            'description' => 'One row per session, newest first as the store yields them',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'session' => ['type' => 'string', 'description' => 'The session identifier — what agent:show, agent:board and agent:timeline ask for'],
                                    'goal' => ['type' => 'string', 'description' => 'What the session was opened to achieve'],
                                    'mode' => ['type' => 'string', 'enum' => ['ask', 'acknowledge', 'auto'], 'description' => 'How much autonomy it was granted'],
                                    'turns' => ['type' => 'integer', 'description' => 'How many turns it has taken'],
                                    'state' => ['type' => 'string', 'enum' => ['viva', 'esperando respuesta', 'terminada'], 'description' => 'Where it stands right now'],
                                    'pending' => ['type' => 'integer', 'description' => 'Todos still open'],
                                    'unexplained' => ['type' => 'integer', 'description' => 'Work done that no card explains'],
                                ],
                                'required' => ['session', 'goal', 'mode', 'turns', 'state', 'pending', 'unexplained'],
                            ],
                        ],
                    ],
                    // Only `ok` survives both arms: the failure arm returns `error` and no listing.
                    'required' => ['ok'],
                ],
                mutating: false,
            ),
            new Operation(
                name: 'agent:show',
                // EXPONER UNA LECTURA NO CONCEDE EL DERECHO A LEERLA (greenhouse decisions/0082): los hechos
                // de una sesión son del actor que la corre. Sin scopes la política HTTP no se consulta y
                // `config/http.php` era una lista de cosas públicas (evidence/0318). `hasAnyScope`: el token
                // de respuesta que el README reparte sigue leyendo; un token de sólo lectura existe por fin.
                scopes: ['agent:read', 'agent:answer'],
                effects: EffectProfile::readOnly(),
                description: 'Everything known about one session: goal, plan, todos, permissions and how it ended',
                handler: fn (array $input): array => $this->mostrar($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            // WHERE THIS VALUE COMES FROM, said rather than guessed (evidence/0098). Matching by name
                            // fails exactly where it decides work — four of five chains in evidence/0097 — so the
                            // edge is declared ON the parameter that needs it, and a verifier checks it against
                            // the catalogue. An annotation nobody verifies is prose with better syntax.
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                mutating: false,
            ),
            new Operation(
                name: 'agent:mode',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // Append-only stream: a decision is a fact, and facts are not withdrawn.
                    Reversibility::Irreversible,
                    // It raises how far the agent may act WITHOUT ASKING — it spends the human's
                    // authority over decisions that have not happened yet.
                    Authority::WriteAsUser,
                    // `Data`, not `Configuration`: the mode is a fact on the session's ledger, not a setting of the app.
                    subject: Subject::Data,
                ),
                description: 'Change how far a session may go without asking',
                handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->cambiarModo($input, $ctx),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            // WHERE THIS VALUE COMES FROM, said rather than guessed (evidence/0098). Matching by name
                            // fails exactly where it decides work — four of five chains in evidence/0097 — so the
                            // edge is declared ON the parameter that needs it, and a verifier checks it against
                            // the catalogue. An annotation nobody verifies is prose with better syntax.
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                        'mode' => [
                            'type' => 'string',
                            'enum' => ['ask', 'acknowledge', 'auto'],
                            'description' => 'ask asks before mutating · acknowledge says so and goes on · auto goes on alone',
                        ],
                    ],
                    'required' => ['session', 'mode'],
                ],
                // Muta la sesión, y sube o baja cuánta autonomía tiene un proceso automático. No pide
                // firma porque lo que hay del otro lado tampoco la evita: subir a `auto` no
                // pre-aprueba nada que exija firma, así que esto no puede usarse para rodear esa
                // compuerta — sólo para dejar de preguntar por lo reversible.
                mutating: true,
                // HTTP joins the surfaces (greenhouse decisions/0202): the Desktop's mode chip now
                // reaches the session it names, instead of relabelling a chip while the run stays `ask`.
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                // AND SAYS WHO MAY (greenhouse decisions/0208): raising a session's autonomy drives the
                // agent, so it takes the same `agent:run` that `agent` takes — a token minted with it,
                // or the passkey session on the request. Anonymous over HTTP is 401, not a mode change.
                scopes: ['agent:run'],
            ),
            new Operation(
                name: 'agent:goal',
                // THE SAME PROFILE AS `agent:mode`, for the same reason. The goal is session state on
                // an append-only stream — setting it again supersedes it, but the fact that it was
                // declared is not withdrawn — and it spends the human's authority over decisions that
                // have not happened yet: the gate reads it as the STANDING ASK (decisions/0009), and in
                // the automatic mode it bounds what may run without a question (decisions/0202).
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Irreversible,
                    Authority::WriteAsUser,
                    // `Data`, not `Configuration`: the goal is a fact on the session's ledger, not a setting of the app.
                    subject: Subject::Data,
                ),
                description: 'The human\'s standing intent for a session — set it, clear it, or read it. The gate judges targets against it; in auto mode it bounds what runs without asking. It never pre-consents a signature or a third-party egress.',
                handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->changeGoal($input, $ctx),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                        'goal' => [
                            'type' => 'string',
                            'description' => 'The new standing goal; omit it (and `clear`) to read the current one',
                        ],
                        'clear' => [
                            'type' => 'boolean',
                            'description' => 'true clears the goal: the session keeps no standing ask beyond each turn\'s prompt',
                        ],
                    ],
                    'required' => ['session'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'session' => ['type' => 'string'],
                        'goal' => ['type' => 'string', 'description' => 'The standing goal after this call; empty when there is none'],
                        'changed' => ['type' => 'boolean', 'description' => 'Whether this call wrote a new goal to the session'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing was written; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // Mutates the session — and what it widens is the standing ask, not the gate: a call
                // that requires a signature, or reaches a third party, stops in every mode whatever
                // the goal names. Nothing pre-consents those (decisions/0202).
                mutating: true,
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                // The same scope as `agent:mode`, for the same reason (greenhouse decisions/0208): the
                // standing goal steers what runs, so setting it is driving the agent.
                scopes: ['agent:run'],
            ),
            new Operation(
                name: 'agent:timeline',
                // EXPONER UNA LECTURA NO CONCEDE EL DERECHO A LEERLA (greenhouse decisions/0082): los hechos
                // de una sesión son del actor que la corre. Sin scopes la política HTTP no se consulta y
                // `config/http.php` era una lista de cosas públicas (evidence/0318). `hasAnyScope`: el token
                // de respuesta que el README reparte sigue leyendo; un token de sólo lectura existe por fin.
                scopes: ['agent:read', 'agent:answer'],
                effects: EffectProfile::readOnly(),
                description: 'What happened in a session, translated for a surface to paint: cards, plan and closing',
                handler: fn (array $input): array => $this->linea($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            // WHERE THIS VALUE COMES FROM, said rather than guessed (evidence/0098). Matching by name
                            // fails exactly where it decides work — four of five chains in evidence/0097 — so the
                            // edge is declared ON the parameter that needs it, and a verifier checks it against
                            // the catalogue. An annotation nobody verifies is prose with better syntax.
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                        'since' => ['type' => 'integer', 'description' => 'The last sequence you already saw; 0 brings everything'],
                    ],
                    'required' => ['session'],
                ],
                mutating: false,
                // POR HTTP TAMBIÉN, a diferencia de las otras. Leer lo que ya pasó no autoriza nada y
                // es justo lo que un navegador necesita para pintar el trabajo en vivo. Answering stays
                // off the web; the mode and the goal reach it since decisions/0202.
                surfaces: ['cli', 'tui', 'mcp', 'http'],
            ),
            // ── LA SUPERFICIE DEL PUESTO DE DESARROLLADOR ───────────────────────────────────────
            //
            // No hay tres usuarios: hay dos —el humano y el agente— y un PUESTO TRANSVERSAL que a
            // veces ocupa uno y a veces el otro. Lo que lo define no es quién lo llena sino que
            // necesita LAS DOS VISTAS A LA VEZ: lo que el sistema mostró y lo que de verdad ocurrió.
            //
            // Por eso esto no es una tercera verdad. Es UNA fuente y dos proyecciones: la de máquina
            // sale de aquí como hecho, la humana la pinta la consola con el mismo hecho. Dos
            // implementaciones podrían discrepar; una fuente no.
            //
            // Y por eso DICE lo que no puede decir. Ocho veces en una jornada un instrumento enseñó
            // un subconjunto callándoselo —un catálogo de 22 de 28, un cursor que no dice cuántos
            // eventos deja fuera—, y cada vez costó una vuelta entera de diagnóstico. Una vista
            // parcial que no declara ser parcial es más peligrosa que una vista pequeña.
            new Operation(
                name: 'agent:observe',
                effects: EffectProfile::readOnly(),
                description: 'What the agent was given and what it did with it, from the same source — including what this view cannot say',
                handler: fn (array $input): array => $this->observar($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                mutating: false,
                // Reading a session is authority, not a public read (greenhouse decisions/0082, security debt D-1).
                scopes: ['agent:read'],
                // EN TODAS LAS SUPERFICIES, incluida la web: leer lo que ya pasó no autoriza nada, y
                // el puesto lo ocupa un agente tan seguido como un humano. Dejarla fuera de `mcp`
                // sería documentar que el puesto existe y no atenderlo — el siguiente agente
                // tendría que volver a fabricarse un proxy.
                surfaces: ['cli', 'tui', 'mcp', 'http'],
            ),
            new SessionArgumentOperation(
                name: 'agent:argument',
                scopes: ['agent:read', 'agent:answer'],
                effects: EffectProfile::readOnly(),
                description: 'Read complete JSON pages of one recorded tool argument, including a rejected proposal. The cursor binds the call and content, not the growing journal. A recorded argument is not evidence that its code was accepted or applied.',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->argumentPage($input, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => ['type' => 'string', 'description' => 'The session that recorded the call',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session']],
                        'seq' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Exact sequence of a session.tool_called event in that session'],
                        'argument' => ['type' => 'string', 'description' => 'Exact top-level string argument name, such as content; not a JSON path'],
                        'cursor' => ['type' => 'string', 'description' => 'The preceding next_cursor, unchanged; omit to start. Grants no permission.'],
                        'max_chars' => ['type' => 'integer', 'minimum' => 256, 'description' => 'Explicit JSON character budget outside a model transport; may only tighten its budget'],
                    ],
                    'required' => ['session', 'seq', 'argument'],
                ],
                mutating: false,
                surfaces: ['cli', 'tui', 'mcp'],
            ),
            new SessionResultOperation(
                name: 'agent:result',
                scopes: ['agent:read', 'agent:answer'],
                effects: EffectProfile::readOnly(),
                description: 'Read complete JSON pages of one recorded tool result by session and sequence, including a failed call. This reads stored bytes without invoking the producer. call_ok and storage_complete describe the record; reading it does not prove execution, acceptance or approval.',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->resultPage($input, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => ['type' => 'string', 'description' => 'The session that recorded the result',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session']],
                        'seq' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Exact sequence of a session.tool_called event in that session'],
                        'cursor' => ['type' => 'string', 'description' => 'The preceding next_cursor, unchanged; omit to start. Grants no permission.'],
                        'max_chars' => ['type' => 'integer', 'minimum' => 256, 'description' => 'Explicit JSON character budget outside a model transport; may only tighten its budget'],
                    ],
                    'required' => ['session', 'seq'],
                ],
                mutating: false,
                surfaces: ['cli', 'tui', 'mcp'],
            ),
            new Operation(
                name: 'agent:answer',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Irreversible,
                    Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
                // NO DICE «and resume it», y antes sí. Contestar apenda la respuesta y devuelve el hint
                // para retomar; el bucle NO se vuelve a correr. La descripción prometía lo que la
                // operación no hace, y en el TUI eso se sentía como un agente que se quedó callado.
                description: 'Answer the question that paused a session; it does not resume the loop',
                // EL CONTEXTO VIAJA POR EL MISMO CAMINO QUE LA INVOCACIÓN, no por el contenedor.
                // Un handler que lo lee del ambiente puede olvidarse de leerlo y seguir funcionando,
                // y el contenedor puede conservar el actor de la petición anterior.
                handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->contestar($input, $ctx),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            // WHERE THIS VALUE COMES FROM, said rather than guessed (evidence/0098). Matching by name
                            // fails exactly where it decides work — four of five chains in evidence/0097 — so the
                            // edge is declared ON the parameter that needs it, and a verifier checks it against
                            // the catalogue. An annotation nobody verifies is prose with better syntax.
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                        'answer' => ['type' => 'string', 'description' => 'Your answer — `yes` authorises the operation for this session, `no` denies it'],
                        // WHAT THE ANSWER SAW (greenhouse decisions/0633). A promotion's question names the bytes its
                        // answer covers; an answer to it names the same digest, so an answer given to what one screen
                        // showed never lands on a question that changed after.
                        'digest' => ['type' => 'string', 'description' => 'The digest of the changes you were shown (`diff:…`, read with agent:show). Required to answer a question that names one — a promotion — and it must be that question\'s'],
                        'question' => ['type' => 'string', 'description' => 'The id of the question you were shown; if given, the answer is refused when a question with another id is waiting (two asks of one operation share an id; a promotion is told apart by its digest)'],
                        'counter' => ['type' => 'string', 'description' => 'A COUNTER instead of answer: your constraint (e.g. «use 200, not 250»). It grants nothing — it re-queues the session so the agent re-proposes the call with your constraint, and that call re-faces the gate. Mutually exclusive with `answer`.'],
                        // THE STRUCTURAL COUNTER (greenhouse decisions/0067): tighten the EFFECT ENVELOPE
                        // the proposed call may run under — the five axes, nothing else. A key that is
                        // not an axis is a change of target, and that is `counter`. `guaranteed` is not
                        // offered: it needs a producer-backed rollback contract, never a click.
                        'envelope' => [
                            'type' => 'object',
                            'description' => 'Tighten instead of answer: the effect envelope the proposed call is allowed to run under, as the axes you want LOWERED (e.g. {"reversibility":"compensatable"}). Granted at the gate as meet(declared ceiling, yours) — it can only lower, never widen — and the SAME call runs if it fits. Mutually exclusive with `answer` and `counter`.',
                            'properties' => [
                                'mutation' => ['type' => 'string', 'enum' => ['none', 'ephemeral', 'persistent']],
                                'externality' => ['type' => 'string', 'enum' => ['none', 'same_principal', 'third_party', 'public']],
                                'reversibility' => ['type' => 'string', 'enum' => ['compensatable', 'manual_recovery', 'irreversible']],
                                'authority' => ['type' => 'string', 'enum' => ['none', 'read', 'write_as_user', 'privileged']],
                                'subject' => ['type' => 'string', 'enum' => ['none', 'data', 'configuration', 'executable']],
                            ],
                            'additionalProperties' => false,
                            'minProperties' => 1,
                        ],
                    ],
                    'required' => ['session'],
                ],
                mutating: true,
                // POR HTTP TAMBIÉN, ahora que la identidad llega entera. El comentario anterior decía
                // que contestar desde la web era «autorizar con las credenciales del servidor», y eso
                // describía un sistema sin `milpa/auth` cableado — que dejó de existir hace rato.
                //
                // Lo que hace que esto sea seguro no es el canal: es que el scope exija un actor
                // autenticado, que el `InvocationContext` lo traiga hasta aquí, y que la operación se
                // NIEGUE si no llega. Sin las tres, exponerla escribiría un permiso a nombre del
                // proceso del servidor.
                scopes: ['agent:answer'],
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                // AN ANSWER CONTINUES THE SESSION THAT ASKED (greenhouse decisions/0526 §2, 0546). The session is the
                // sequence, and the `agent` receipt that opened it covers answering it: a signed chat in ask mode
                // answers its own questions without signing each answer. Only that session — the door binds the
                // receipt to it — only an `agent` receipt, and always as the signer judged today (its scopes).
                continues: static fn (array $arguments): ?string => \is_string($arguments['session'] ?? null) ? $arguments['session'] : null,
                citesReceiptsOf: ['agent'],
            ),
            new Operation(
                name: 'agent:board',
                // EXPONER UNA LECTURA NO CONCEDE EL DERECHO A LEERLA (greenhouse decisions/0082): los hechos
                // de una sesión son del actor que la corre. Sin scopes la política HTTP no se consulta y
                // `config/http.php` era una lista de cosas públicas (evidence/0318). `hasAnyScope`: el token
                // de respuesta que el README reparte sigue leyendo; un token de sólo lectura existe por fin.
                scopes: ['agent:read', 'agent:answer'],
                effects: EffectProfile::readOnly(),
                description: 'The work of one session as four columns, derived from its stream',
                handler: fn (array $input): array => $this->tablero($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            // WHERE THIS VALUE COMES FROM, said rather than guessed (evidence/0098). Matching by name
                            // fails exactly where it decides work — four of five chains in evidence/0097 — so the
                            // edge is declared ON the parameter that needs it, and a verifier checks it against
                            // the catalogue. An annotation nobody verifies is prose with better syntax.
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                mutating: false,
                // POR HTTP TAMBIÉN, como `agent:timeline` y por lo mismo: leer lo que ya pasó no
                // autoriza nada, y es justo lo que un navegador necesita para pintar el trabajo en
                // vivo. Lo que decide —contestar, aprobar, cambiar el modo— sigue fuera de la web.
                surfaces: ['cli', 'tui', 'mcp', 'http'],
            ),
            new Operation(
                name: 'agent:discard',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Irreversible,
                    Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
                description: 'Discard a session: it stops waiting and nothing can resume it',
                handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->descartar($input, $ctx),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier',
                            // WHERE THIS VALUE COMES FROM, said rather than guessed (evidence/0098). Matching by name
                            // fails exactly where it decides work — four of five chains in evidence/0097 — so the
                            // edge is declared ON the parameter that needs it, and a verifier checks it against
                            // the catalogue. An annotation nobody verifies is prose with better syntax.
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                        'because' => ['type' => 'string', 'description' => 'Why it is discarded — it stays in the stream'],
                    ],
                    'required' => ['session', 'because'],
                ],
                mutating: true,
                // MISMO PISO QUE CONTESTAR: descartar decide sobre una sesión, así que exige actor
                // verificado en todo canal que prometa identidad.
                scopes: ['agent:answer'],
                surfaces: ['cli', 'tui', 'mcp', 'http'],
            ),
            new Operation(
                name: 'session:own',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // Append-only stream: ownership is a fact once asserted, and facts are not
                    // withdrawn — revocation is its own governed act, undecided on purpose
                    // (greenhouse decisions/0056).
                    Reversibility::Irreversible,
                    // It binds the HUMAN'S identity to the session: everything the authority judge
                    // later grants those facts is spent on this signature's account.
                    Authority::WriteAsUser,
                    subject: Subject::Configuration,
                ),
                description: 'Own this session: store the signed assertion that names its owner — verifiably',
                handler: fn (array $input): array => $this->adueniar($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session identifier this signature will be bound to',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was stored — the error says why'],
                        'session' => ['type' => 'string', 'description' => 'The session that now carries the assertion'],
                        'owner' => ['type' => 'string', 'description' => 'The verified signer, as key:<fingerprint> — never the terminal user'],
                        'note' => ['type' => 'string', 'description' => 'What was stored, and what every consumer must still do'],
                        'error' => ['type' => 'string', 'description' => 'Why owning did not happen; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                mutating: true,
                // THE SIGNATURE IS THE ACT, not a formality around it: the signed payload IS the
                // assertion this operation stores. Without --sign there is nothing to store.
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:enroll',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // A recognition is a fact once made; withdrawing it is revocation, its own
                    // governed act (identity:revoke, greenhouse decisions/0117) — and a later
                    // re-recognition keeps the revocation as history (decisions/0207).
                    Reversibility::Irreversible,
                    // Enrolling an identity decides who the house will believe as a principal — an
                    // institutional act, above acting AS a user.
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Recognize a rooted key as an institutional identity with scopes — it consumes the out-of-band root, never mints it',
                handler: fn (array $input): array => $this->enrolar($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'fingerprint' => [
                            'type' => 'string',
                            'description' => 'The key to recognize — MUST already be in the out-of-band root, or enrollment refuses it',
                        ],
                        'scopes' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'What policy grants this identity at the moment of recognition',
                        ],
                    ],
                    'required' => ['fingerprint', 'scopes'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was recognized — the error says why'],
                        'fingerprint' => ['type' => 'string', 'description' => 'The key now recognized'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it may do'],
                        'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that authorized the recognition, as key:<fingerprint>'],
                        'history_entries' => ['type' => 'integer', 'description' => 'How many prior states the ledger keeps for this key after this recognition — 0 on a first enrollment; a re-recognition pushes the state it replaces onto the entry\'s history and erases nothing (greenhouse decisions/0207)'],
                        'admissions_dropped' => ['type' => 'integer', 'description' => 'Present when this recognition was laid over a seat persons had admitted built capabilities to: how many of those admissions it dropped — a typed list saw no contract (greenhouse decisions/0590)'],
                        'previously_revoked_by' => ['type' => 'string', 'description' => 'Present only when this recognition re-recognizes a key whose standing entry was revoked: the principal that revoked it, as key:<fingerprint>'],
                        'error' => ['type' => 'string', 'description' => 'Why enrollment did not happen; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // The gate enforces this on a permission-aware surface: only a principal that carries
                // identity:enroll may enroll another. Without it the door would be open on HTTP.
                scopes: ['identity:enroll'],
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                mutating: true,
                // The signature names WHO is recognizing: only a verified principal with the
                // identity:enroll scope may enroll another, and the signed payload binds this call.
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:grant',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // A grant re-recognizes the seat with one more scope; the ledger keeps the state it
                    // replaces (decisions/0207), and withdrawing it is revocation or a new recognition.
                    Reversibility::Irreversible,
                    // Deciding what a seat may do is an institutional act, the same as recognizing it.
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Grant a seat the one scope a recorded refusal of its session names — only by a principal that answers for the seat (greenhouse decisions/0493)',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->conceder($input, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => ['type' => 'string', 'description' => 'The seat\'s session that recorded the refusal'],
                        'seq' => ['type' => 'integer', 'description' => 'The refused call\'s position in that session — the house re-derives the missing scope from it; no scope is ever typed'],
                        'existing' => ['type' => 'string', 'description' => 'Required when the refused call targets a plugin the house already has: that plugin\'s name, repeated knowingly — the grant opens write over its whole work (greenhouse decisions/0510). Signed with the rest of the call'],
                        'admits' => ['type' => 'string', 'description' => 'Required when the refused call is a verb of a capability built in this house: the digest of the contract the frontier shows for it (`contract`), repeated knowingly — the admission is refused without it, and when the contract moved since (greenhouse decisions/0590)'],
                        'assertion' => [
                            'type' => 'object',
                            'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:grant {session, seq}',
                        ],
                    ],
                    'required' => ['session', 'seq'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was granted — the error says why'],
                        'fingerprint' => ['type' => 'string', 'description' => 'The seat that received the scope'],
                        'granted' => ['type' => 'string', 'description' => 'The one scope granted, as the refusal named it'],
                        'capability' => ['type' => 'string', 'description' => 'For the admission of a built verb: the capability whose scope was admitted'],
                        'admitted' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For an admission: the verbs it opens to the seat, each pinned by the contract it has now'],
                        'contract' => ['type' => 'string', 'description' => 'For an admission: the digest that was approved'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the seat may do now'],
                        'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that decided, as passkey:<id> or key:<fingerprint>'],
                        'session_told' => ['type' => 'boolean', 'description' => 'The seat\'s session recorded the grant as a turn it reads (decisions/0495)'],
                        'closed' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For an admission: the seats whose building permit of that capability it closed — in works or admitted, never both (decisions/0590, rule 10)'],
                        'suspended' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'For the building permit of a capability persons admitted: who was admitted what — suspended while that permit stands, until a person admits it again'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing was granted; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // The same scope as recognizing an identity: a grant IS a narrower recognition.
                scopes: ['identity:enroll'],
                // Never MCP: a seat does not decide its own frontier.
                surfaces: ['cli', 'http'],
                mutating: true,
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:revoke',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // A revocation is itself a fact laid over the recognition; withdrawing THAT would
                    // be its own act. The enrollment is never erased (greenhouse decisions/0117).
                    Reversibility::Irreversible,
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Revoke a key the house recognized — the enrollment fact stays for the audit trail; the key is no longer admitted',
                handler: fn (array $input): array => $this->revocar($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'fingerprint' => [
                            'type' => 'string',
                            'description' => 'The recognized key to revoke — revocation refuses one that was never enrolled',
                        ],
                    ],
                    'required' => ['fingerprint'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when there was no live recognition to revoke — the error says so'],
                        'fingerprint' => ['type' => 'string', 'description' => 'The key no longer admitted'],
                        'revoked_by' => ['type' => 'string', 'description' => 'The verified principal that authorized the revocation, as key:<fingerprint>'],
                        'error' => ['type' => 'string', 'description' => 'Why revocation did not happen; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                scopes: ['identity:revoke'],
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                mutating: true,
                // The signature names WHO revokes: only a verified principal with identity:revoke may,
                // and the signed payload binds this fingerprint.
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:bootstrap',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Irreversible,
                    // The ONLY act that mints a root — deliberately its own scary door, so
                    // identity:enroll never has to (greenhouse decisions/0119). Bounded hard: opt-in,
                    // greenfield only, self only, sealed after the first.
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'First-run only: the first signer self-enrolls as root of an EMPTY house that opted in — the one act that mints a root, sealed forever after',
                handler: fn (array $input): array => $this->bootstrapear($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'scopes' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'What the first identity may do — it recognizes its OWN signing key, no other',
                        ],
                    ],
                    'required' => ['scopes'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when the house is not a greenfield that opted in — the error says why'],
                        'fingerprint' => ['type' => 'string', 'description' => 'The signing key, now the root of this house'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it may do'],
                        'error' => ['type' => 'string', 'description' => 'Why bootstrap did not happen; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                scopes: ['identity:bootstrap'],
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                mutating: true,
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:invite',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // Once spent, the credential it admitted stays rooted; an unspent one expires on its own.
                    Reversibility::Irreversible,
                    // It answers, in advance, for a passkey that does not exist yet — the root of trust a
                    // recognition consumes (greenhouse decisions/0498).
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Mint a one-time invitation: the passkey that redeems it is enrolled in the same ceremony, vouched by the key that signed this',
                handler: fn (array $input, ?InvocationContext $context = null): array => $this->invitar($input, $context),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'scopes' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'What the invited passkey may do — omitted, what the installed capabilities declare their operator needs, plus identity:enroll',
                        ],
                    ],
                    // NOTHING IT DOES NOT DECLARE (greenhouse decisions/0616). Its scopes are optional and their default
                    // is the widest thing this operation can mint — in a house with a panel, its administrator's. A
                    // flag the terminal dropped in silence (`--scope=agent:read`, mistyped) left them unset, so whoever
                    // meant to narrow the invitation delegated the most. A flag it does not know is now an error.
                    'additionalProperties' => false,
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was minted — the error says why'],
                        'path' => ['type' => 'string', 'description' => 'Where to open it: the enroll page, carrying the one-time secret'],
                        'url' => ['type' => 'string', 'description' => 'The same path on the host `php bin/coa serve` answers by default'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the passkey that redeems it will hold'],
                        'vouched_by' => ['type' => 'string', 'description' => 'The key that answers for it, as key:<fingerprint>'],
                        'expires_at' => ['type' => 'string', 'description' => 'When it stops admitting anybody'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing was minted; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // The same scope as recognizing an identity: an invitation IS a recognition, deferred.
                scopes: ['identity:enroll'],
                // The terminal only: its secret is shown once, to whoever signed — never to an agent, never
                // to a web request (greenhouse decisions/0498).
                surfaces: ['cli', 'tui'],
                mutating: true,
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:seat',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // Once accepted, the key it seated stays rooted; an unaccepted one expires within the hour.
                    Reversibility::Irreversible,
                    // It answers, in advance, for a resident's key — the root a recognition consumes
                    // (greenhouse decisions/0499).
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Give the resident a seat: mint a one-time invitation its own key accepts by signing — the seat answers to whoever minted it (greenhouse decisions/0499)',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->sentar($input, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string', 'description' => 'What the seat is called — «resident» — for whoever reads the ledger and the panel later'],
                        'fingerprint' => ['type' => 'string', 'description' => 'Optional: the resident key\'s fingerprint, when you know it — then only that key can accept'],
                        'assertion' => [
                            'type' => 'object',
                            'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:seat {label[, fingerprint]}, session identity:seat',
                        ],
                    ],
                    'required' => ['label'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was minted — the error says why'],
                        'label' => ['type' => 'string', 'description' => 'The seat\'s name'],
                        'command' => ['type' => 'string', 'description' => 'What the resident\'s key runs to take the seat, carrying the one-time secret'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the seat will hold — declared by the house, never by the caller'],
                        'vouched_by' => ['type' => 'string', 'description' => 'Who the seat will answer to, as passkey:<id> or key:<fingerprint>'],
                        'for_key' => ['type' => ['string', 'null'], 'description' => 'The only key that may accept it, or null for any key that signs'],
                        'expires_at' => ['type' => 'string', 'description' => 'When it stops admitting anybody'],
                        'note' => ['type' => 'string', 'description' => 'Where to run the command, and what proves the key'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing was minted; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // The same scope as recognizing an identity: a seat invitation IS a recognition, deferred.
                scopes: ['identity:enroll'],
                // Never MCP: a model does not give itself a seat. The web answer goes to the passkey that just
                // proved THIS act, as the terminal's goes to whoever signed it.
                surfaces: ['cli', 'http'],
                mutating: true,
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:admit',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // The ledger keeps the state it replaces (decisions/0207); taking an admission back is its own act.
                    Reversibility::Irreversible,
                    // Deciding what a seat may do is an institutional act, the same as recognizing it.
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Admit to a seat one scope of a capability built in this house, without waiting for the seat to be refused — named by the digest of the contract `identity:seats` shows for it, and by nothing else (greenhouse decisions/0597)',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->admitirSinNegativa($input, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'seat' => ['type' => 'string', 'description' => 'The fingerprint of a seat you answer for'],
                        'admits' => ['type' => 'string', 'description' => 'The digest `identity:seats` shows as `contract` for the scope to admit. It names the capability, the scope and every verb as they are declared now — no capability and no scope is ever typed, and a contract that moved since it was read admits nothing'],
                        'assertion' => [
                            'type' => 'object',
                            'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:admit {seat, admits}',
                        ],
                    ],
                    'required' => ['seat', 'admits'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was admitted — the error says why'],
                        'fingerprint' => ['type' => 'string', 'description' => 'The seat it was admitted to'],
                        'capability' => ['type' => 'string', 'description' => 'The capability the digest named'],
                        'granted' => ['type' => 'string', 'description' => 'The scope of that capability the digest named'],
                        'admitted' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The verbs it opens to the seat, each pinned by the contract it has now'],
                        'closed' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The seats whose building permit of that capability this admission closed (decisions/0590, rule 10)'],
                        'contract' => ['type' => 'string', 'description' => 'The digest that was approved'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The seat\'s own scopes, which an admission never changes'],
                        'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that decided, as passkey:<id> or key:<fingerprint>'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing was admitted; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // The same scope as recognizing an identity, and as admitting from a refusal.
                scopes: ['identity:enroll'],
                // Never MCP: a seat does not admit itself.
                surfaces: ['cli', 'http'],
                mutating: true,
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:withdraw',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // It takes authority away, and admitting again gives it back: the ledger keeps both.
                    Reversibility::Compensatable,
                    // Deciding what a seat may do is an institutional act, in either direction.
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Take back ONE admission from a seat — one scope of one capability built in this house. It only removes authority; the seat\'s scopes and its other admissions stay, and the ledger keeps who withdrew, when, and what (greenhouse decisions/0590, rule 12)',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->retirar($input, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'seat' => ['type' => 'string', 'description' => 'The fingerprint of a seat you answer for'],
                        'capability' => ['type' => 'string', 'description' => 'The capability the admission is of, as `identity:seats` lists it under `admitted`'],
                        'scope' => ['type' => 'string', 'description' => 'The scope of that capability to take back, as `identity:seats` lists it — it names something the seat holds, never something to give'],
                        'assertion' => [
                            'type' => 'object',
                            'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:withdraw {seat, capability, scope}',
                        ],
                    ],
                    'required' => ['seat', 'capability', 'scope'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was withdrawn — the error says why'],
                        'fingerprint' => ['type' => 'string', 'description' => 'The seat it was taken from'],
                        'capability' => ['type' => 'string'],
                        'withdrawn' => ['type' => 'string', 'description' => 'The scope of that capability that was taken back'],
                        'verbs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The verbs it had opened: the seat\'s next call to any of them is refused'],
                        'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that withdrew, as passkey:<id> or key:<fingerprint>'],
                        'at' => ['type' => 'string', 'description' => 'When, as the ledger keeps it'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing was withdrawn; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // The same scope as admitting: whoever decides what a seat may do decides it both ways.
                scopes: ['identity:enroll'],
                // Never MCP: a seat does not decide what it holds.
                surfaces: ['cli', 'http'],
                mutating: true,
                requiresConfirmation: true,
            ),
            new Operation(
                name: 'identity:seats',
                // It reads the ledger and what the house declares; it changes nothing and reaches nobody.
                effects: EffectProfile::readOnly(),
                description: 'The seats you answer for and what each holds: its scopes, what persons admitted to it of the capabilities built in this house — and whether that still stands — and the built verbs no admission covers, marked when the seat\'s own words used to open them (greenhouse decisions/0590)',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->asientos($authority),
                inputSchema: ['type' => 'object', 'properties' => new \stdClass()],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'seats' => [
                            'type' => 'array',
                            'description' => 'One per seat: fingerprint, label, scopes, authorized_by; `admitted` — capability, scope, who and when, and each verb as admitted, changed or gone; `unadmitted` — capability, scope, the verbs no admission covers, and ran_before: true when the seat ran them while only the declared word was asked',
                            'items' => ['type' => 'object'],
                        ],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Whoever may decide a seat's frontier may read what it holds.
                scopes: ['identity:enroll'],
                // Never MCP, like every act about a seat: a seat does not read the line it answers to.
                surfaces: ['cli', 'http'],
            ),
            new Operation(
                name: 'identity:accept',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // Withdrawing a seat is identity:revoke, its own governed act (decisions/0117).
                    Reversibility::Irreversible,
                    Authority::Privileged,
                    subject: Subject::Configuration,
                ),
                description: 'Take the seat an invitation promised: the key that signs this is the key the house seats (greenhouse decisions/0499)',
                handler: fn (array $input): array => $this->aceptar($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'invite' => ['type' => 'string', 'description' => 'The one-time secret from identity:seat — the command it printed carries it'],
                    ],
                    'required' => ['invite'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False when nothing was seated — the error says why'],
                        'fingerprint' => ['type' => 'string', 'description' => 'The key now seated: the one that signed'],
                        'label' => ['type' => ['string', 'null'], 'description' => 'The seat\'s name, as whoever minted it called it'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it may do'],
                        'authorized_by' => ['type' => 'string', 'description' => 'Who the seat answers to'],
                        'reason' => ['type' => 'string', 'description' => 'Why nothing was seated, as a code; absent when ok'],
                        'error' => ['type' => 'string', 'description' => 'Why nothing was seated; absent when ok'],
                    ],
                    'required' => ['ok'],
                ],
                // The terminal only: the key lives on the resident's machine, and the signature is the act.
                surfaces: ['cli'],
                mutating: true,
                requiresConfirmation: true,
            ),
        ];
    }

    /**
     * Mint an invitation vouched by the signer — or refuse (greenhouse decisions/0498).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function invitar(array $input, ?InvocationContext $context): array
    {
        $granted = $this->container->has(GrantedAuthorization::class)
            ? $this->container->get(GrantedAuthorization::class)
            : null;
        if (! $granted instanceof GrantedAuthorization || $granted->authorization->operation !== 'identity:invite') {
            return ['ok' => false, 'error' => 'an invitation is answered for by whoever signs it; re-run with --sign'];
        }
        // The signed arguments ARE the invitation: a signature over other scopes does not cover these.
        if (($granted->authorization->arguments['scopes'] ?? null) !== ($input['scopes'] ?? null)) {
            return ['ok' => false, 'error' => 'the granted signature does not cover inviting with THESE scopes — nothing was minted'];
        }
        if ($context !== null && $context->channel !== 'cli' && $context->channel !== 'tui') {
            return ['ok' => false, 'error' => 'an invitation\'s secret is shown only at the terminal that signed it'];
        }

        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (! $kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no root to keep an invitation in'];
        }

        $scopes = null;
        if (\is_array($input['scopes'] ?? null)) {
            $scopes = [];
            foreach ($input['scopes'] as $scope) {
                if (\is_string($scope) && trim($scope) !== '') {
                    $scopes[] = trim($scope);
                }
            }
            if ($scopes === []) {
                return ['ok' => false, 'error' => '`scopes` was given empty — an invitation that grants nothing admits nobody'];
            }
        }

        try {
            return ['ok' => true, ...FirstHuman::invite($kernel->root(), 'key:' . $granted->signer->fingerprint, $scopes)];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was minted: ' . $e->getMessage()];
        }
    }

    /**
     * Mint a resident's seat invitation, vouched by the principal proven for THIS call — or refuse
     * (greenhouse decisions/0499).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function sentar(array $input, ?ToolContext $authority): array
    {
        $label = \is_string($input['label'] ?? null) ? trim($input['label']) : '';
        if ($label === '') {
            return ['ok' => false, 'error' => '`label` is required — the seat needs a name the person reading the panel recognizes'];
        }
        $call = ['label' => $label];
        $fingerprint = \is_string($input['fingerprint'] ?? null) ? trim($input['fingerprint']) : '';
        if ($fingerprint !== '') {
            $call['fingerprint'] = $fingerprint;
        }

        $voucher = $this->decider('identity:seat', $call, ResidentSeat::INTENT_SESSION, $input['assertion'] ?? null, $authority, 'minting');
        if (\is_array($voucher)) {
            return $voucher;
        }

        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (! $kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no root to keep an invitation in'];
        }
        // One seat per name (greenhouse decisions/0536) — judged after WHO asks, so a caller the house does not
        // admit learns nothing about which names are taken.
        $held = ResidentSeat::holder($kernel->root(), $label);
        if ($held !== null) {
            return ResidentSeat::nameTaken($label, $held);
        }

        try {
            return ['ok' => true, ...ResidentSeat::invite($kernel->root(), $voucher, $label, $fingerprint === '' ? null : $fingerprint)];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was minted: ' . $e->getMessage()];
        }
    }

    /**
     * Seat the key that signed this acceptance, with what its invitation promised — or refuse, having written
     * nothing (greenhouse decisions/0499).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function aceptar(array $input): array
    {
        $invite = \is_string($input['invite'] ?? null) ? trim($input['invite']) : '';
        if ($invite === '') {
            return ['ok' => false, 'error' => '`invite` is required — it is in the command identity:seat printed'];
        }
        $granted = $this->container->has(GrantedAuthorization::class)
            ? $this->container->get(GrantedAuthorization::class)
            : null;
        if (! $granted instanceof GrantedAuthorization) {
            return ['ok' => false, 'error' => 'the key that takes the seat is the key that signs; re-run with --sign'];
        }
        if ($granted->authorization->operation !== 'identity:accept' || ($granted->authorization->arguments['invite'] ?? null) !== $invite) {
            return ['ok' => false, 'error' => 'the granted signature does not cover accepting THIS invitation — nothing was seated'];
        }

        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (! $kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no root to seat a key in'];
        }

        return ResidentSeat::accept($kernel->root(), $invite, $granted->signer->fingerprint);
    }

    /**
     * One session's board: four columns, ALL of them derived from the stream (P19.5).
     *
     * ── LA PROPIEDAD QUE NO SE PUEDE PERDER ─────────────────────────────────────────────────────
     *
     * **The board holds no state.** What you see is the fold of the stream, re-read on every call. In
     * el momento en que esto guardara su propia copia de en qué columna va una tarjeta habría dos
     * sitios que contestan «¿en qué va esto?», y divergirían — la única pregunta sería cuándo. Es la
     * misma regla que el tablero de `milpa/devtools` ya tenía escrita: *nadie mueve nada, las columnas
     * salen de los resultados, así que el tablero no puede mentir.*
     *
     * Por eso esto es una PROYECCIÓN y no un almacén, y por eso se pudo escribir antes que la página:
     * una página bonita sobre un fold equivocado enseña una mentira convincente.
     *
     * ── LAS COLUMNAS SON EL ENUM, NO UNA LISTA DE AQUÍ ──────────────────────────────────────────
     *
     * Salen de {@see TodoStatus}, así que un estado nuevo aparece como columna sin tocar este archivo
     * — y, más importante, no puede existir un estado que el tablero no sepa pintar. Una lista escrita
     * a mano aquí sería el segundo lugar que decide cuántas columnas hay.
     *
     * ── LO QUE NO HACE ──────────────────────────────────────────────────────────────────────────
     *
     * No aprueba nada. Aprobar es consentir un efecto y tiene su propia forma —`PolicyDecision`, con
     * el `Principal` de quien consiente— y [Q-P19-B](settlement-q-p19b.md) midió que mover una tarjeta
     * y consentir un efecto **no son el mismo sistema**. Un tablero que hiciera las dos con el mismo
     * gesto perdería la distinción que vuelve auditable esto: mover una tarjeta no puede consentir un
     * `plugins.disable`.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, session?: string, columns?: array<string, list<array<string, mixed>>>, pending_question?: string, pending_question_id?: string, pending_promotion?: true, error?: string}
     */
    private function tablero(array $input): array
    {
        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $session = $almacen->load($id);
        if ($session === null) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}»"];
        }

        $columnas = [];
        foreach (TodoStatus::cases() as $estado) {
            $columnas[$estado->value] = [];
        }

        // ONLY THE PLAN GENERATION IN FORCE.
        //
        // Re-planning is what completes long work —Q-P17-L: 6/9 against 0/9— and it is also what
        // stacked generations: measured on a real session, TWENTY pending cards for SIX tasks, six
        // copies of the same one. Showing all of them as today's state is the lie that refreshes
        // itself, and it beats an empty board only in looking alive.
        //
        // Filtered HERE, with nothing retired from the stream: the copies happened and they stay.
        // The board holds no state — what you see is the fold, and the fold picks its generation.
        //
        // A session whose plan carries no version filters nothing: there are no generations to tell
        // apart, and hiding cards there would invent a criterion nobody declared.
        $generation = $session->planVersion;

        // THE MOST RECENT CARD FOR EACH TEXT, in arrival order — and no generations involved.
        //
        // The generation approach could not work here and the measurement said why: nine `plan_set`
        // events in one real session, ALL of them version 1. The agent does not write a NEW plan when
        // it re-plans — it writes the SAME plan again, so there are no generations to compare and the
        // duplicates come from re-adding cards under an unchanged plan.
        //
        // Three refinements were built on a discriminator that never varied. What actually separates
        // a restatement from a distinct task is the text, and the risk of merging on it was measured
        // rather than assumed: of sixteen groups sharing a text, ZERO had more than one card ever
        // worked. The agent never treated them as two.
        $newest = [];
        foreach ($session->todos as $t) {
            $newest[self::normalised($t->text)] = $t->id;
        }

        // Which ones were superseded, read from the fold itself: each card names the one it replaced.
        $replaced = [];
        foreach ($session->todos as $t) {
            if ($t->replaces !== null) {
                $replaced[$t->replaces] = true;
            }
        }
        foreach ($session->todos as $todo) {
            if ($generation > 0 && $todo->planVersion > 0 && $todo->planVersion !== $generation) {
                continue;
            }
            // AND WHAT SOMEBODY DECLARED REPLACED STOPS BEING SHOWN.
            //
            // Comparing plan generations could not do this: the stamp records when a card was last
            // touched, so one moved after a re-plan migrates to the new generation and survives the
            // filter. Verified rather than assumed — seven generations removed seven cards in one
            // run and none in the other.
            //
            // Whether two cards speak about the same task is not something the system can derive
            // without guessing what the agent meant. So it gets declared, and the declaration is
            // EXECUTED here rather than trusted as prose: `must` governs 0/8 in this house.
            if (isset($replaced[$todo->id])) {
                continue;
            }
            // AND A CARD RESTATED BY A LATER PLAN GENERATION STEPS ASIDE FOR IT.
            //
            // Re-planning REFORMULATES: of 68 card births measured on real sessions, 51 repeated a
            // text already there — and not approximately, the SAME text once normalised. That is why
            // this is not the system guessing what the agent meant: it is reading what the agent
            // wrote twice.
            //
            // Compared on the BIRTH generation, never on the last touch: a card moved after a
            // re-plan migrates forward under the touch stamp and stops being comparable with the one
            // it duplicates. That is exactly why this rule shipped inert the first time.
            //
            // Only ACROSS generations, never within one. A plan that legitimately lists «verify»
            // twice in the same generation is naming two moments, and collapsing those would be the
            // guess this rule refuses to make.
            //
            // And it hides rather than closes: the older card stays open and untouched in the
            // stream. Closing it would need to know it is done, which nobody here knows — measured,
            // 17% to 33% of a generation's tasks never reappear in the next one, and treating that
            // silence as completion would throw away up to a third of the work.
            if (($newest[self::normalised($todo->text)] ?? $todo->id) !== $todo->id) {
                continue;
            }

            $fila = [
                'id' => $todo->id,
                'text' => $todo->text,
                // LA VERSIÓN VIAJA. Es lo que deja a quien pinta saber si una tarjeta se movió o si
                // sólo se volvió a leer, sin comparar textos.
                'version' => $todo->version,
                'origin' => $todo->origin?->value,
                // CUÁNTAS MUTACIONES PASARON DESPUÉS de tocar esta tarjeta. `0` es una tarjeta al día;
                // un número alto es el sistema diciendo «cambiaron siete cosas y esto no se movió ni
                // se cerró». No afirma que esté mal: afirma que no se explicó.
                'unexplained' => max(0, $session->mutations - $todo->mutationsAt),
            ];

            // AN OPEN QUESTION HOLDS THE WORK IN FLIGHT (Rod, 2026-08-06): while the session waits
            // for an answer, its in-progress cards are not advancing — presenting them under
            // `in_progress` would be the board claiming movement that is not happening.
            //
            // DERIVED here, never written to the stream: emitting `todo_changed` from this gate
            // would be the system fabricating the agent's bookkeeping, with a return trip owed at
            // answer time. The stream already holds both facts — a card in progress, a question
            // open — and the fold composes them. `held_by` says WHY the card sits here, so a
            // surface can tell the derived hold from a block the agent declared.
            $destino = $todo->status->value;
            if ($session->question !== null && $todo->status === TodoStatus::InProgress) {
                $destino = TodoStatus::Blocked->value;
                $fila['held_by'] = 'question';
            }

            $columnas[$destino][] = $fila;
        }

        // THE WORK ITSELF, not only what the agent narrated (greenhouse evidence/0284–0286). The board
        // folds the stream into ONE card per assistant turn — the unit of work, read from stream order,
        // with zero todo calls — so it shows what the agent actually did, not only what it remembered
        // to write down. A turn is `in progress` only while it is the current one of a live session
        // (blocked if that turn waits on a question); a session that ended, and every earlier turn, is
        // `done`. Reads and mutations are told apart by the fact `mutated`, never by asking the agent.
        $turnos = array_values(array_filter(
            (new SessionProjector())->boardCards($almacen->stream($id)),
            static fn (array $c): bool => ($c['card']['origin'] ?? '') === 'turn',
        ));
        $viva = $session->endedBecause === null;
        foreach ($turnos as $c) {
            $card = $c['card'];
            // The card's own status, derived by boardCards from stream order (greenhouse evidence/0287):
            // `doing` is the open cycle the agent is still in, `done` is a cycle the response closed.
            // A session that ended holds nothing open, so even a `doing` card lands in done.
            $enCurso = ($card['to'] ?? 'done') === 'doing' && $viva;
            if ($enCurso) {
                $destino = $session->question !== null ? TodoStatus::Blocked->value : TodoStatus::InProgress->value;
            } else {
                $destino = TodoStatus::Done->value;
            }
            $columnas[$destino][] = [
                'id' => \is_string($card['id'] ?? null) ? $card['id'] : '',
                'text' => \is_string($card['text'] ?? null) ? $card['text'] : '',
                'version' => 1,
                'origin' => 'turn',
                'mutated' => ($card['mutated'] ?? false) === true,
                'unexplained' => 0,
            ];
        }

        $salida = ['ok' => true, 'session' => $id, 'columns' => $columnas];

        // LA PREGUNTA ABIERTA VA EN EL TABLERO, porque es trabajo detenido esperando a un humano — y
        // un tablero que no la muestra deja al agente parado sin que nadie lo vea.
        if ($session->question !== null) {
            $salida['pending_question'] = $session->question->question;
            // Which question the board shows, so an answer from it names it (greenhouse decisions/0633).
            $salida['pending_question_id'] = $session->question->id;
            // A PROMOTION IS ANSWERED WHERE ITS CODE IS READ (greenhouse decisions/0628): the board shows no code,
            // so it says so instead of offering the answer — the terminal and the Desktop's request show it.
            $fact = json_decode((string) $session->question->why, true);
            if (\is_array($fact) && (\is_array($fact['lands'] ?? null) || ($fact['operation'] ?? null) === 'sandbox:promote')) {
                $salida['pending_promotion'] = true;
            }
        }

        return $salida;
    }

    /**
     * DESCARTAR ES DEL HUMANO, y por eso esta operación no entra al catálogo del agente.
     *
     * Cierra el contrato «control» de P19.3: *«detener, retomar, descartar — y quién puede hacerlo. Un
     * hijo que no se puede detener no es un sub-agente, es una fuga»*. Retomar ya existía
     * (`agent_resume`) y detener el árbol entero también (la interrupción del humano viaja hacia
     * arriba). Lo que faltaba era **descartar**: un hijo que pausó preguntando y a quien nadie contesta
     * se quedaba abierto para siempre, esperando a alguien que ya no va a llegar.
     *
     * ── POR QUÉ NO SE LO DAMOS AL PADRE ─────────────────────────────────────────────────────────
     *
     * Es tentador y está mal. Un hijo pausa pidiendo permiso para algo; si el padre pudiera
     * descartarlo, la pregunta que el humano tenía que ver **desaparecería sin que nadie la viera**, y
     * el registro diría que la sesión se cerró en vez de que un permiso quedó sin pedir. No otorga
     * nada, pero hace invisible lo que existía para ser visto — que es la misma clase de lavado que
     * `agent:answer` y `agent:mode` evitan quedándose fuera del catálogo (Q-P19-M).
     *
     * El control del padre sobre su hijo ya existe y es suficiente: **no retomarlo**.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, session?: string, error?: string, hint?: string}
     */
    private function descartar(array $input, ?InvocationContext $ctx = null): array
    {
        if ($ctx !== null && $ctx->channel !== 'cli' && !$ctx->isAttributable()) {
            return [
                'ok' => false,
                'error' => sprintf(
                    'descartar por «%s» exige un actor verificado, y esta invocación no lo trae',
                    $ctx->channel,
                ),
                'hint' => 'autentica la petición: cerrar una sesión sin principal no es auditable',
            ];
        }

        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        // EL MOTIVO ES OBLIGATORIO. Una sesión que se cierra sin decir por qué deja a quien lea el
        // stream mañana con un final y ninguna causa — y el caso que esto atiende es justamente una
        // pregunta que nadie contestó: sin el motivo, se ve idéntico a un trabajo terminado.
        $porque = \is_string($input['because'] ?? null) ? trim($input['because']) : '';
        if ($porque === '') {
            return ['ok' => false, 'error' => 'falta `because`: por qué se descarta, y queda en el stream'];
        }

        $session = $almacen->load($id);
        if ($session === null) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}»"];
        }
        $outsider = $this->outsiderRefusal($almacen, $id, $ctx, 'discarded');
        if ($outsider !== null) {
            return $outsider;
        }

        $almacen->end($id, $porque);

        return ['ok' => true, 'session' => $id];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function argumentPage(array $input, ?ToolContext $authority): array
    {
        $sessions = $this->sessions();
        if ($sessions === null) {
            return ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        return (new SessionArgumentPage($sessions))->read($input, $authority?->resultBudget);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function resultPage(array $input, ?ToolContext $authority): array
    {
        $sessions = $this->sessions();
        if ($sessions === null) {
            return ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        return (new SessionResultPage($sessions, $this->runningLeg($input, $authority)))->read($input, $authority?->resultBudget);
    }

    /**
     * The window of the leg paging its OWN session right now, or `null` (greenhouse decisions/0538 §3).
     *
     * Only a call the loop sent carries a result budget, and only a session whose run lease is held has a leg whose
     * last call the stream's newest count describes. A person at a terminal, or a leg reading another session, gets
     * the page as before.
     *
     * @param array<string, mixed> $input
     */
    private function runningLeg(array $input, ?ToolContext $authority): ?LegWindow
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        if ($authority?->resultBudget === null || $session === '' || !$kernel instanceof Kernel
            || !RunLease::held($kernel->root(), $session)) {
            return null;
        }
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;

        return LegWindow::of($config instanceof Config ? $config : null);
    }

    /**
     * La proyección de máquina de la observación: los mismos hechos, sin una palabra más.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function observar(array $input): array
    {
        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $observacion = $almacen->observation($id);

        // UNA SESIÓN QUE NO EXISTE NO SE ENSEÑA VACÍA. Ceros por todos lados y «no existe» mandan a
        // lugares opuestos —a revisar la app, o a revisar el identificador— y son indistinguibles si
        // los dos se pintan igual.
        if (!$observacion->exists) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}»"];
        }

        return ['ok' => true, 'result' => $observacion->toArray()];
    }

    /**
     * Lo que pasó en una sesión, traducido — la misma respuesta para las tres superficies.
     *
     * No arma nada: le pide al almacén el `timeline()`, que a su vez usa el proyector. Que la terminal,
     * el navegador y el agente reciban veredictos distintos del mismo hecho es un falsificador que
     * este repositorio ya vio dispararse hoy —`ci-check` y la CI publicada difirieron tres veces— y la
     * defensa es que haya un solo camino, no tres cuidadosos.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, session?: string, since?: int, events?: list<array<string, mixed>>, error?: string, hint?: string}
     */
    private function linea(array $input): array
    {
        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        if ($almacen->load($id) === null) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}»"];
        }

        $desde = \is_int($input['since'] ?? null) && $input['since'] > 0 ? $input['since'] : 0;
        $hechos = $almacen->timeline($id, $desde);

        // LA ÚLTIMA SECUENCIA VA EN LA RESPUESTA para que quien pregunte de nuevo sepa desde dónde,
        // sin tener que mirar dentro de la lista ni llevar la cuenta por su lado. Un cliente que
        // calcula su propio cursor es un cliente que puede calcularlo mal y perderse hechos en
        // silencio.
        $ultima = $desde;
        foreach ($hechos as $hecho) {
            $ultima = max($ultima, \is_int($hecho['at'] ?? null) ? $hecho['at'] : $ultima);
        }

        return ['ok' => true, 'session' => $id, 'since' => $ultima, 'events' => $hechos];
    }

    /**
     * Cuántas mutaciones ocurrieron sin que nadie tocara una tarjeta que seguía abierta.
     *
     * Es el invariante de [Q-P19-C] reducido a un número por sesión: no dice que algo esté mal, dice
     * cuánto **no se explicó**. Cero es una sesión limpia — o porque cerró todo, o porque no pasó nada
     * mientras algo quedaba abierto, que también está bien.
     */
    private function trabajoSinExplicar(Session $session): int
    {
        $peor = 0;
        foreach ($session->todos as $todo) {
            if ($todo->status === TodoStatus::Done) {
                continue;
            }
            $peor = max($peor, $session->mutations - $todo->mutationsAt);
        }

        return max(0, $peor);
    }

    /**
     * How THIS session continues — the agent's loop, or the sequence that opened it.
     *
     * 🚨 IT USED TO SAY «agent "continue"» ALWAYS, AND THAT IS A MODEL TURN. Rod answered a pause
     * that `recipe:apply` had opened and was told to spend provider requests continuing a sequence
     * that resumes with one signed call. A hint that names the wrong next step costs more than no
     * hint at all, because it is followed (greenhouse decisions/0457).
     *
     * The recipe's own convention answers it — {@see RecipeOperations::recipeInSession()} — so the
     * shape of a recipe's session has ONE owner instead of two readers who both guess.
     */
    private function comoSeRetoma(string $id, SessionStore $almacen): string
    {
        $sesion = $almacen->load($id);
        // A SEQUENCE PAUSED IN THIS SESSION IS WHAT CONTINUES, whatever the session is called (greenhouse
        // decisions/0550): the agent's `continue` is refused while it holds the session.
        $pausada = $sesion?->pausedSequence;
        if ($pausada !== null) {
            $kernel = $this->container->has(\Milpa\Runtime\Kernel::class) ? $this->container->get(\Milpa\Runtime\Kernel::class) : null;
            $root = $kernel instanceof \Milpa\Runtime\Kernel ? $kernel->root() : (getcwd() ?: '.');

            return 'the sequence resumes where it paused: `' . RecipeOperations::resumeLine($root, $id, $pausada->sequenceId) . '`';
        }
        $recipe = RecipeOperations::recipeInSession($id);
        // A LEG WITH NO RECEIPT STANDING SIGNS (greenhouse decisions/0522): an unsigned call runs only what reads, so
        // «continue» without `--sign` is runnable only while the session's receipt stands — the hint says which.
        $firma = $sesion?->sequenceAuthorization() !== null ? '' : ' --sign';

        return $recipe === null
            ? 'pick it up with `' . Capabilities::cli() . 'agent "continue" --session=' . $id . $firma . '`'
            : 'the recipe resumes where it paused: `' . Capabilities::cli() . 'recipe:apply --recipe=' . $recipe . ' --sign`';
    }

    /**
     * Quién está contestando, con su origen y su nivel de confianza.
     *
     * ── LAS DOS FUENTES NO VALEN LO MISMO, Y POR ESO NO SE MEZCLAN ──────────────────────────────
     *
     * Si hay un {@see AuthContext} autenticado, hay una credencial detrás y el principal va marcado
     * **verificado**. Si no —el caso normal por terminal— se toma el usuario del sistema operativo y
     * va marcado **sin verificar**, porque cualquiera con esa terminal puede ser ese usuario.
     *
     * Guardar el segundo como si fuera el primero fabricaría una cadena de custodia inexistente:
     * «lo autorizó rod» cuando lo que se sabe es «lo autorizó quien tenía la máquina de rod».
     *
     * Ver [Q-P19-B](../../../docs/library/settlement-q-p19b.md): comparando con `milpa/workflow`
     * salió que este lado no guardaba principal ninguno, y que aquél además prohíbe que el que pide
     * sea el que aprueba.
     */
    /**
     * The refusal owed to a caller who does not answer for this session — or null when they may decide it
     * (greenhouse decisions/0495, 0497; the judgment lives in {@see \Milpa\AppRuntime\Agent\SessionLine}).
     *
     * @return array{ok: false, error: string, hint: string}|null
     */
    private function outsiderRefusal(SessionStore $sessions, string $id, ?InvocationContext $ctx, string $act): ?array
    {
        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;

        return \Milpa\AppRuntime\Agent\SessionLine::refusal(
            $sessions,
            $id,
            $ctx,
            $act,
            $kernel instanceof \Milpa\Runtime\Kernel ? $kernel->root() : null,
        );
    }

    private function quienContesta(?InvocationContext $ctx = null): Principal
    {
        // EL CONTEXTO MANDA cuando trae un actor verificable: viene de la política que ya autorizó,
        // así que es la identidad que la auditoría tiene que conservar. Volver a derivarla aquí sería
        // que política y auditoría registren principals distintos.
        if ($ctx !== null && $ctx->isAttributable()) {
            return new Principal((string) $ctx->actor, verified: true);
        }

        $contexto = $this->container->has(AuthContext::class) ? $this->container->get(AuthContext::class) : null;
        if ($contexto instanceof AuthContext && $contexto->actor !== null) {
            return new Principal('actor:' . $contexto->actor->id, verified: true);
        }

        return Principal::fromTerminal($this->usuarioDelSistema(), gethostname() ?: null);
    }

    /** El proceso que está corriendo esto, para acompañar al actor y nunca para reemplazarlo. */
    private function procesoLocal(): string
    {
        return ($this->usuarioDelSistema() ?? 'desconocido') . '@' . (gethostname() ?: 'desconocido');
    }

    /** El usuario del sistema operativo, si el entorno lo dice. */
    private function usuarioDelSistema(): ?string
    {
        $usuario = getenv('USER');
        if (!\is_string($usuario) || $usuario === '') {
            $usuario = getenv('USERNAME');
        }

        return \is_string($usuario) && $usuario !== '' ? $usuario : null;
    }

    /**
     * @return array{ok: bool, total?: int, sessions?: list<array<string, mixed>>, error?: string}
     */
    private function listar(): array
    {
        $almacen = $this->sessions();
        if ($almacen === null) {
            return ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $filas = [];

        // UNA sola lectura del log, no una por sesión. `load()` en un bucle sobre `ids()` reproducía
        // el log entero por cada sesión —O(sesiones × eventos)—, y con ~2000 sesiones eso colgaba
        // `/sessions` por minutos. `loadAll()` lee el log una vez y reduce cada stream (greenhouse:
        // «el /sessions colgado»).
        foreach ($almacen->loadAll() as $id => $session) {
            $filas[] = [
                'session' => $id,
                'goal' => $session->goal,
                'mode' => $session->mode->value,
                'turns' => \count($session->turns),
                // Qué le pasa AHORA, que es lo que alguien busca al listar: una sesión esperando una
                // respuesta se ve igual que una viva si sólo se muestra su objetivo.
                'state' => $session->endedBecause !== null
                    ? 'terminada'
                    : ($session->question !== null ? 'esperando respuesta' : 'viva'),
                'pending' => \count($session->pendingTodos()),
                // TRABAJO SIN EXPLICAR. El invariante existía en el stream y no lo leía nadie — que es
                // el patrón que este repositorio lleva un mes cazando. Aquí es donde alguien mira para
                // saber qué sesión necesita atención, así que aquí tiene que estar.
                'unexplained' => $this->trabajoSinExplicar($session),
            ];
        }

        return ['ok' => true, 'total' => \count($filas), 'sessions' => $filas];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function mostrar(array $input): array
    {
        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $session = $almacen->load($id);
        if ($session === null) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}»"];
        }

        return [
            'ok' => true,
            'session' => $session->id,
            'goal' => $session->goal,
            'mode' => $session->mode->value,
            'plan' => $session->plan,
            'todos' => array_map(static fn ($t): array => $t->toArray(), $session->todos),
            'permissions' => $session->permissions,
            'turns' => \count($session->turns),
            'compactedThrough' => $session->compactedThrough,
            'question' => $session->question?->toArray(),
            // LO QUE SE DECIDIÓ, y quién. Sin esta línea el principal se guardaba y no lo veía nadie
            // —el patrón que este repositorio lleva un mes cazando: una capacidad a la que le falta
            // la línea que la enchufa—. `agent:show` es donde alguien va a preguntar «¿quién
            // autorizó esto?», así que es donde tiene que estar la respuesta.
            // QUÉ QUEDÓ ABIERTO Y CUÁNTO CAMBIÓ MIENTRAS TANTO. No se lee del evento de cierre sino
            // que se deriva del estado, que es la misma cuenta: `mutations` de la sesión menos las que
            // llevaba la tarjeta cuando alguien la tocó por última vez. Dos lugares que guarden lo
            // mismo divergen; uno que lo derive, no.
            'openWork' => array_values(array_map(
                static fn (Todo $t): array => [
                    'id' => $t->id,
                    'text' => $t->text,
                    'status' => $t->status->value,
                    // A través del contrato: `Todo::$origin` nació el 2026-08-01 y el `?->` protege
                    // el desreferenciado, NO la lectura — con un vendor anterior emite el aviso que
                    // destruye la pantalla del TUI antes de devolver null.
                    'origin' => ContratoInstalado::valorDeEnum($t, 'origin'),
                    'mutationsSince' => max(0, $session->mutations - $t->mutationsAt),
                ],
                array_filter($session->todos, static fn (Todo $t): bool => $t->status !== TodoStatus::Done),
            )),
            'decisions' => array_map(
                static fn (array $d): array => [
                    'question' => $d['question'],
                    'answer' => $d['answer'],
                    // `by` va con su `verified` pegado y NO se aplana a una cadena: un id sin su
                    // nivel de confianza se lee como una identidad probada, y la mitad de las veces
                    // no lo es.
                    'by' => ($d['by'] ?? null) instanceof Principal ? $d['by']->toArray() : null,
                    // Presente sólo cuando nadie decidió: la ventana se cerró sola.
                    'expired' => $d['expired'] ?? null,
                ],
                // `decisions` puede no existir en un vendor anterior, y `array_map` sobre null es
                // TypeError, no aviso: la operación entera se cae en vez de mostrar lo que sí sabe.
                ContratoInstalado::arreglo($session, 'decisions'),
            ),
            'endedBecause' => $session->endedBecause,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function contestar(array $input, ?InvocationContext $ctx = null): array
    {
        // ATRIBUCIÓN EXIGIDA, Y SIN DEGRADAR. En un canal que promete identidad —web, MCP— contestar
        // sin actor verificable escribiría un permiso a nombre del proceso técnico, y ese registro se
        // lee como auditoría sin serlo. La respuesta correcta es negarse.
        //
        // La terminal es el caso honesto y sigue permitida: ahí no hay actor y el registro lo dice —
        // `cli:usuario@máquina`, sin verificar. Lo que no puede pasar es que un canal CON identidad
        // la pierda al escribirla.
        if ($ctx !== null && $ctx->channel !== 'cli' && !$ctx->isAttributable()) {
            return [
                'ok' => false,
                'error' => sprintf(
                    'contestar por «%s» exige un actor verificado, y esta invocación no lo trae',
                    $ctx->channel,
                ),
                'hint' => 'autentica la petición: un permiso sin principal no es auditable',
            ];
        }

        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $respuesta = \is_string($input['answer'] ?? null) ? trim($input['answer']) : '';
        $contra = \is_string($input['counter'] ?? null) ? trim($input['counter']) : '';
        $sobre = \is_array($input['envelope'] ?? null) ? $input['envelope'] : null;
        $dados = ($respuesta !== '' ? 1 : 0) + ($contra !== '' ? 1 : 0) + ($sobre !== null ? 1 : 0);
        if ($dados === 0) {
            return ['ok' => false, 'error' => 'falta `answer`, `counter` o `envelope`: qué contestas, qué contraofertas, o qué aprietas'];
        }
        if ($dados > 1) {
            return ['ok' => false, 'error' => '`answer`, `counter` y `envelope` son excluyentes: o autorizas/niegas, o contraofertas el valor, o aprietas el sobre'];
        }

        $session = $almacen->load($id);
        if ($session === null) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}»"];
        }
        $outsider = $this->outsiderRefusal($almacen, $id, $ctx, 'answered');
        if ($outsider !== null) {
            return $outsider;
        }

        if ($session->question === null) {
            // Contestar algo que nadie preguntó no es inocuo: si sólo se apendara, quedaría un turno
            // suelto que el modelo leería como contexto en la siguiente vuelta.
            return [
                'ok' => false,
                'error' => "la sesión «{$id}» no está esperando ninguna respuesta",
                'hint' => 'run it with `php bin/coa agent "…" --session=' . $id . ' --sign`',
            ];
        }

        $pregunta = $session->question;

        // THE ANSWER NAMES WHAT IT SAW (greenhouse decisions/0633). `agent:answer` answers the question waiting NOW, and a
        // screen can be showing an older one: a board left open, a request whose «answered» never arrived. So an answer
        // may name the question it was given, and an answer to a question that names its bytes — a promotion, whose yes
        // lands agent-written code and whose no discards the trial — must name those bytes. Nothing is written otherwise.
        $seen = \is_string($input['question'] ?? null) ? trim($input['question']) : '';
        if ($seen !== '' && $seen !== $pregunta->id) {
            return [
                'ok' => false,
                'error' => "the question you were shown («{$seen}») is not the one waiting now («{$pregunta->id}»); nothing was answered — read it again",
            ];
        }
        $bytes = $this->digestOfTheQuestion($pregunta);
        if ($bytes !== null) {
            $named = \is_string($input['digest'] ?? null) ? trim($input['digest']) : '';
            if ($named !== $bytes) {
                return [
                    'ok' => false,
                    'error' => $named === ''
                        ? "this question names the changes its answer covers, and the answer names none; nothing was answered — read them with agent:show --session={$id} and answer with --digest={$bytes}"
                        : "the changes you were shown ({$named}) are not the ones this question names ({$bytes}); nothing was answered — read them again with agent:show --session={$id}",
                ];
            }
        }

        // APRETAR EL SOBRE: la contraoferta ESTRUCTURAL (greenhouse decisions/0067). No cambia la
        // llamada —eso sería un `counter`—; cambia cuánto se le permite ser, y se adjudica AQUÍ, sin
        // volver al agente, porque el sistema puede demostrar que el sobre es un meet seguro del techo.
        if ($sobre !== null) {
            return $this->apretar($almacen, $id, $pregunta, $sobre, $ctx);
        }

        // CONTRAOFERTAR ES RE-PROPONER, NO OTORGAR (decisions/0064). Esta rama no puede alcanzar
        // `grant()`: resuelve la pregunta —la sesión vuelve corrible—, siembra la restricción del
        // humano como un turno que el agente leerá para RE-PROPONER, y devuelve `granted: null`. El
        // valor nunca es un permiso; la llamada re-propuesta re-pasa la compuerta desde cero, así que
        // un `200` y un `2_000_000` reciben el MISMO escrutinio fresco. Es lo que hace que una
        // contraoferta no pueda subir autoridad: no tiene poder de otorgar.
        if ($contra !== '') {
            $almacen->answer(
                $id,
                $pregunta->id,
                '⟲ contraoferta: ' . $contra,
                $this->quienContesta($ctx),
                $ctx instanceof InvocationContext && $ctx->executor !== null ? $ctx->executor : $this->procesoLocal(),
            );
            $almacen->recordTurn(
                $id,
                'user',
                'Contraoferta a «' . $pregunta->question . '»: ' . $contra
                    . '. Vuelve a proponer la operación con eso; seguirá requiriendo mi permiso.',
            );

            return [
                'ok' => true,
                'session' => $id,
                'answered' => $pregunta->id,
                'countered' => $contra,
                'granted' => null,
                'hint' => $this->comoSeRetoma($id, $almacen),
            ];
        }

        $almacen->answer(
            $id,
            $pregunta->id,
            $respuesta,
            $this->quienContesta($ctx),
            $ctx instanceof InvocationContext && $ctx->executor !== null ? $ctx->executor : $this->procesoLocal(),
        );

        // Un «sí» a una pregunta de PERMISO otorga esa operación para el resto de la sesión. El
        // permiso se deriva del id de la pregunta y no de lo que alguien teclee: así no se puede
        // autorizar algo que la sesión nunca pidió.
        $otorgado = null;
        if (str_starts_with($pregunta->id, 'perm:') && $this->esAfirmativa($respuesta)) {
            $otorgado = substr($pregunta->id, 5);
            // A PROMOTION'S YES IS NOT A GRANT FOR THE SESSION (the third independent review of greenhouse
            // decisions/0628, L-D): the gate admits it by the digest in this answer alone, so no row says otherwise.
            if (! $this->namesItsBytes($pregunta)) {
                $almacen->grant($id, $otorgado);
            }
        } elseif ($pregunta->id === 'perm:sandbox:promote') {
            // DISCARD-ON-REJECT (greenhouse decisions/0071, Precondition B; decisions/0641, D): a «no»
            // to a promotion is terminal — the trial is dead — so it is discarded and recorded as
            // `session.trial_discarded` in the answered session.
            $this->descartarEnsayoDe($pregunta, $almacen, $id);
        }

        return [
            'ok' => true,
            'session' => $id,
            'answered' => $pregunta->id,
            'granted' => $otorgado === null ? null : $this->whatTheYesCovers($pregunta, $otorgado),
            'hint' => $this->comoSeRetoma($id, $almacen),
        ];
    }

    /**
     * Adjudica una contraoferta ESTRUCTURAL en la compuerta: otorga la operación bajo `meet(B, P_h)`.
     *
     * ── LO QUE ESTO DEMUESTRA, MECÁNICAMENTE (greenhouse decisions/0067) ────────────────────────
     *
     * `B` es el techo DECLARADO de la operación, escrito en el `why` de la pausa por la compuerta
     * —un hecho del sistema en el stream—, nunca el payload del humano. `P_h` son las hachas que el
     * humano nombró (`fromPartial`: las demás quedan en `Unknown`, el tope, así el meet las deja en B).
     * `E = meet(B, P_h)` sólo puede bajar; y ANTES de apendar se re-verifica `E ≤ B` sobre el valor
     * concreto —el tripwire—: si alguna vez no se cumple, nada se otorga. Por transitividad, toda
     * llamada que luego quepa en `E` cabía en `B`: un sobre jamás ensancha un «sí» pelón.
     *
     * La llamada que corre sigue siendo la que el agente propuso; el sobre sólo la filtra. Un sobre
     * que no baja ninguna hacha es un «sí», y se dice así en vez de fingir un apriete.
     *
     * @param array<string, mixed> $sobre las hachas que el humano aprieta, p.ej. ['reversibility' => 'compensatable']
     *
     * @return array<string, mixed>
     */
    private function apretar(SessionStore $almacen, string $id, \Milpa\Agent\PendingQuestion $pregunta, array $sobre, ?InvocationContext $ctx): array
    {
        if (!str_starts_with($pregunta->id, 'perm:')) {
            return ['ok' => false, 'error' => 'un `envelope` sólo aprieta una pregunta de PERMISO; ésta es «' . $pregunta->id . '»'];
        }

        /** @var array<string, mixed> $hecho */
        $hecho = json_decode((string) $pregunta->why, true) ?: [];
        $operacion = \is_string($hecho['operation'] ?? null) ? $hecho['operation'] : '';
        $argumentos = \is_array($hecho['arguments'] ?? null) ? $hecho['arguments'] : [];
        if ($operacion === '' || !\is_array($hecho['base'] ?? null)) {
            return [
                'ok' => false,
                'error' => 'esta pausa no registró el techo declarado de la operación (`base`), así que no hay contra qué hacer el meet',
                'hint' => 'es una pausa de una compuerta anterior a los sobres: contesta `answer` o `counter`',
            ];
        }

        try {
            $base = EffectProfile::fromArray($hecho['base']);
            $pedido = EffectProfile::fromPartial($sobre);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $sobreEfectivo = $base->meet($pedido);

        // EL TRIPWIRE. `meet` está probado como invariante, y aun así se re-verifica sobre el valor
        // concreto antes de apendar: la demostración no descansa en la suite, sino en esta línea.
        // Si alguien cambia `meet` por `join`, esto lanza y nada se otorga.
        if (!$sobreEfectivo->isNoWiderThan($base)) {
            throw new \LogicException('el sobre resultó más ancho que el techo declarado; nada se otorga');
        }

        $apretadas = [];
        foreach (['mutation', 'externality', 'reversibility', 'authority', 'subject'] as $hacha) {
            if ($sobreEfectivo->{$hacha}->weight() < $base->{$hacha}->weight()) {
                $apretadas[] = $hacha;
            }
        }
        if ($apretadas === []) {
            return [
                'ok' => false,
                'error' => 'this is a plain yes: the envelope lowers no axis below the declared ceiling — answer `answer: yes`',
            ];
        }

        // A PROMOTION'S QUESTION NAMES ITS BYTES (greenhouse decisions/0628): the yes covers exactly the content the
        // person was shown, and the gate admits it by that digest alone. So a «yes, but…» is judged here, against what
        // those bytes compose to: within the envelope it is the yes; wider, it is refused, and nothing is granted.
        if (\is_string($hecho['digest'] ?? null)) {
            try {
                $compuesto = \is_array($hecho['composed'] ?? null) ? EffectProfile::fromArray($hecho['composed']) : null;
            } catch (\InvalidArgumentException) {
                $compuesto = null;
            }
            if ($compuesto === null || !$compuesto->isNoWiderThan($sobreEfectivo)) {
                return [
                    'ok' => false,
                    'error' => 'what this promotion lands is wider than that envelope, so it is not granted: answer yes to these exact changes, or no',
                    'composed' => $hecho['composed'] ?? null,
                ];
            }
        }

        $quien = $this->quienContesta($ctx);
        $almacen->answer(
            $id,
            $pregunta->id,
            \Milpa\AppRuntime\Agent\AffirmativeAnswer::YES,
            $quien,
            $ctx instanceof InvocationContext && $ctx->executor !== null ? $ctx->executor : $this->procesoLocal(),
        );
        // A promotion's yes is admitted by its digest alone (L-D, as in answer()); no row grants the operation.
        if (! $this->namesItsBytes($pregunta)) {
            $almacen->grant($id, $operacion, $sobreEfectivo->toArray(), [
                'base' => $base->toArray(),
                'requested' => $sobre,
                'question' => $pregunta->id,
                'arguments_digest' => \Milpa\AppRuntime\Agent\ConsentBridge::digest($argumentos),
                'by' => $quien->toArray(),
            ]);
        }

        return [
            'ok' => true,
            'session' => $id,
            'answered' => $pregunta->id,
            'granted' => $this->whatTheYesCovers($pregunta, $operacion),
            'envelope' => $sobreEfectivo->toArray(),
            'base' => $base->toArray(),
            'tightened' => $apretadas,
            'hint' => $this->comoSeRetoma($id, $almacen),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function cambiarModo(array $input, ?InvocationContext $ctx = null): array
    {
        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $modo = AutonomyMode::tryFrom(\is_string($input['mode'] ?? null) ? $input['mode'] : '');
        if ($modo === null) {
            return [
                'ok' => false,
                'error' => 'unknown mode — valid: '
                    . implode(', ', array_map(static fn (AutonomyMode $m): string => $m->value, AutonomyMode::cases())),
            ];
        }

        $session = $almacen->load($id);
        if ($session === null) {
            return ['ok' => false, 'error' => "unknown session '{$id}'"];
        }
        // Raising a session's autonomy is deciding on it (greenhouse decisions/0497): the seat's line, or nobody.
        $outsider = $this->outsiderRefusal($almacen, $id, $ctx, 'changed');
        if ($outsider !== null) {
            return $outsider;
        }

        $antes = $session->mode;
        $almacen->setMode($id, $modo);

        return [
            'ok' => true,
            'session' => $id,
            'from' => $antes->value,
            'mode' => $modo->value,
            // Lo que NINGÚN modo cambia se dice al cambiar de modo, que es cuando alguien podría creer
            // lo contrario. Subir a `auto` es dejar de preguntar por lo reversible, no firmar en blanco.
            'note' => 'lo que exige firma se sigue deteniendo en cualquier modo',
        ];
    }

    /**
     * Set, clear or read the standing goal of a session (greenhouse decisions/0202).
     *
     * Three arms, said rather than guessed: `goal` writes a new one, `clear: true` writes an empty
     * one, and neither reads what stands. A blank `goal` is refused instead of clearing in silence —
     * clearing is a decision, and it has its own word. Writing the goal that already stands appends
     * nothing: `changed` is false and the ledger keeps one fact per change, not one per click.
     *
     * The goal is what the gate reads as the standing ask, folded from the stream; the gate itself
     * does not change here.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, session?: string, goal?: string, changed?: bool, error?: string}
     */
    private function changeGoal(array $input, ?InvocationContext $ctx = null): array
    {
        [$almacen, $id, $error] = $this->target($input);
        if ($error !== null || $almacen === null) {
            return $error ?? ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $clear = ($input['clear'] ?? false) === true;
        $goal = \is_string($input['goal'] ?? null) ? trim($input['goal']) : null;
        if ($clear && $goal !== null) {
            return ['ok' => false, 'error' => 'pass `goal` or `clear`, not both'];
        }
        if ($goal === '') {
            return ['ok' => false, 'error' => 'an empty `goal` clears nothing: pass `clear: true` to clear it'];
        }

        $session = $almacen->load($id);
        if ($session === null) {
            return ['ok' => false, 'error' => "unknown session '{$id}'"];
        }
        // The standing goal steers what runs in auto (decisions/0202): reading or writing it is the seat's line's
        // to do (greenhouse decisions/0497), never any holder of `agent:run`.
        $outsider = $this->outsiderRefusal($almacen, $id, $ctx, 'changed');
        if ($outsider !== null) {
            return $outsider;
        }

        $next = $clear ? '' : $goal;
        if ($next === null || $next === $session->goal) {
            return ['ok' => true, 'session' => $id, 'goal' => $session->goal, 'changed' => false];
        }

        $almacen->setGoal($id, $next);

        return ['ok' => true, 'session' => $id, 'goal' => $next, 'changed' => true];
    }

    /**
     * Si una respuesta autoriza.
     *
     * Lista corta y explícita: cualquier cosa que no esté aquí NO autoriza. Un «tal vez» o un
     * «adelante pero con cuidado» tienen que caer del lado de la negativa, porque interpretar de más
     * en la pieza que otorga permisos es exactamente donde no se quiere ser listo.
     */
    /**
     * What a yes covers, as the answer says it (the first independent review of greenhouse decisions/0628, L7). A yes
     * to a promotion's question admits exactly the changes it showed, of that trial: the gate admits it by their digest
     * alone, and a changed trial is asked again. Saying only the operation's name read as a yes for the rest of the
     * session.
     */
    /** Whether a question names the bytes its yes covers: a promotion's, since greenhouse decisions/0628. */
    private function namesItsBytes(\Milpa\Agent\PendingQuestion $question): bool
    {
        return $this->digestOfTheQuestion($question) !== null;
    }

    /** The digest a question names as the bytes its answer covers, or null when it names none. */
    private function digestOfTheQuestion(\Milpa\Agent\PendingQuestion $question): ?string
    {
        $fact = json_decode((string) $question->why, true);

        return \is_array($fact) && \is_string($fact['digest'] ?? null) ? $fact['digest'] : null;
    }

    private function whatTheYesCovers(\Milpa\Agent\PendingQuestion $question, string $operation): string
    {
        $fact = json_decode((string) $question->why, true);
        $digest = \is_array($fact) ? ($fact['digest'] ?? null) : null;
        $ws = \is_array($fact) && \is_array($fact['arguments'] ?? null) ? ($fact['arguments']['workspace'] ?? null) : null;
        if (! \is_string($digest) || ! \is_string($ws)) {
            return $operation;
        }

        return "{$operation} of trial «{$ws}», exactly {$digest} (only these changes; a changed trial is asked again)";
    }

    /**
     * Discard the trial named in a rejected promotion's question, or nothing if there is none.
     *
     * The workspace id rides in the question's `why` (`{operation, arguments: {workspace}, ...}`),
     * and the root comes from the kernel. Both absent leaves it a no-op — a reject that can find no
     * trial simply grants and cleans up nothing, never throws.
     */
    private function descartarEnsayoDe(\Milpa\Agent\PendingQuestion $pregunta, SessionStore $almacen, string $sessionId): void
    {
        $hecho = json_decode((string) $pregunta->why, true);
        $ws = \is_array($hecho) && \is_array($hecho['arguments'] ?? null)
            ? ($hecho['arguments']['workspace'] ?? null)
            : null;
        if (! \is_string($ws) || $ws === '') {
            return;
        }
        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (! $kernel instanceof \Milpa\Runtime\Kernel) {
            return;
        }
        $trial = \Milpa\AppRuntime\Agent\TrialWorkspace::open($kernel->root(), $ws);
        if ($trial === null) {
            return;
        }
        $trial->discard();
        $almacen->recordTrialDiscard($sessionId, ['workspace' => $ws]);
    }

    private function esAfirmativa(string $respuesta): bool
    {
        return \Milpa\AppRuntime\Agent\AffirmativeAnswer::is($respuesta);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: SessionStore|null, 1: string, 2: array<string, mixed>|null} el almacén es
     *                                                                              `null` sólo cuando
     *                                                                              hay error
     */
    private function target(array $input): array
    {
        $almacen = $this->sessions();
        if ($almacen === null) {
            return [null, '', ['ok' => false, 'error' => 'this app has nowhere to store sessions']];
        }

        $id = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        if ($id === '') {
            return [null, '', ['ok' => false, 'error' => 'falta `session`: cuál']];
        }

        return [$almacen, $id, null];
    }

    /**
     * The comparable form of a card's text: same words, no accidents of punctuation or case.
     *
     * Deliberately blunt. A cleverer normaliser would start matching cards that merely resemble each
     * other, and the evidence only covers literal repeats.
     */
    private static function normalised(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9 ]/u', '', mb_strtolower($text)) ?? '');
    }

    /**
     * El mismo almacén que usa {@see AgentOperations}, por la misma vía.
     *
     * Se resuelve del contenedor y no se construye aquí: dos lugares que decidan dónde viven las
     * sesiones son dos lugares donde pueden dejar de coincidir, y el día que dejaran de hacerlo
     * `agent:answer` contestaría en una sesión que `agent` no está leyendo.
     */
    /**
     * Own a session: persist the signed authorization as its ownership assertion.
     *
     * The GrantedAuthorization arrives through the container because the verdict used to die at the
     * banner — CliRunner printed «authorized by …» and dropped the verified signer (greenhouse
     * decisions/0056). What is stored is the EXACT signed bytes, because every consumer re-verifies
     * them live (evidence/0254: a stored grade was forged; a re-checked signature was not).
     *
     * The binding check looks redundant — the runner just signed THIS call — and stays on purpose:
     * this handler also runs from surfaces that are not the CLI runner, and a defence that depends
     * on who called it is not a defence.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function adueniar(array $input): array
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        if ($session === '') {
            return ['ok' => false, 'error' => 'which session? `session` is required — agent:sessions lists them'];
        }

        $concedida = $this->container->has(GrantedAuthorization::class)
            ? $this->container->get(GrantedAuthorization::class)
            : null;
        if (! $concedida instanceof GrantedAuthorization) {
            return [
                'ok' => false,
                'error' => 'owning a session requires the signature that names its owner; re-run with --sign — '
                    . 'the signed payload IS the assertion this operation stores',
            ];
        }

        if (
            $concedida->authorization->operation !== 'session:own'
            || ($concedida->authorization->arguments['session'] ?? null) !== $session
        ) {
            return [
                'ok' => false,
                'error' => 'the granted signature does not cover owning THIS session — nothing was stored',
            ];
        }

        $sesiones = $this->sessions();
        if ($sesiones === null) {
            return ['ok' => false, 'error' => 'this app has nowhere to store sessions'];
        }

        $sesiones->assertOwnership($session, [
            'payload' => $concedida->payload,
            'signature' => $concedida->signature,
            'fingerprint' => $concedida->signer->fingerprint,
            'uid' => $concedida->signer->uid,
        ]);

        return [
            'ok' => true,
            'session' => $session,
            'owner' => 'key:' . $concedida->signer->fingerprint,
            'note' => 'the signed assertion is stored; every consumer re-verifies it live before trusting it',
        ];
    }

    /**
     * Recognize a rooted key as an institutional identity — or refuse.
     *
     * The three rights stay separate (greenhouse decisions/0117): the ROOT (config/identity.php,
     * out of band) says whom the house will believe; THIS says which identity it recognizes under
     * that root; the scopes are what policy grants. The first gate is the root, fail-closed: a
     * fingerprint the operator never declared is refused, because enrollment consumes a root of
     * trust and cannot mint the one that would authorize it.
     *
     * A key the house already has an entry for — live or revoked — may be recognized again under the
     * same signed, rooted authority; the ledger keeps the state it replaces (greenhouse decisions/0207),
     * and the act says so: `history_entries` counts the prior states kept, and `previously_revoked_by`
     * names the revoker when the standing entry was a revocation.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, fingerprint?: string, scopes?: list<string>, authorized_by?: string, history_entries?: int, previously_revoked_by?: string, error?: string}
     */
    private function enrolar(array $input): array
    {
        $fingerprint = \is_string($input['fingerprint'] ?? null) ? trim($input['fingerprint']) : '';
        if ($fingerprint === '') {
            return ['ok' => false, 'error' => 'which key? `fingerprint` is required — it must be one the out-of-band root already declared'];
        }

        $scopes = [];
        foreach (\is_array($input['scopes'] ?? null) ? $input['scopes'] : [] as $scope) {
            if (\is_string($scope) && trim($scope) !== '') {
                $scopes[] = trim($scope);
            }
        }
        if ($scopes === []) {
            return ['ok' => false, 'error' => '`scopes` is required — a recognition with no scopes grants nothing and hides that it grants nothing'];
        }

        $granted = $this->container->has(GrantedAuthorization::class)
            ? $this->container->get(GrantedAuthorization::class)
            : null;
        if (! $granted instanceof GrantedAuthorization) {
            return [
                'ok' => false,
                'error' => 'enrolling an identity requires the signature that names WHO is recognizing it; re-run with --sign',
            ];
        }
        if (
            $granted->authorization->operation !== 'identity:enroll'
            || ($granted->authorization->arguments['fingerprint'] ?? null) !== $fingerprint
        ) {
            return [
                'ok' => false,
                'error' => 'the granted signature does not cover enrolling THIS fingerprint — nothing was recognized',
            ];
        }

        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (! $kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no root to read its out-of-band signer declaration from'];
        }
        $root = $kernel->root();

        // The root is the operator's config AND every credential an invitation rooted (decisions/0498).
        $enrollment = new IdentityEnrollment(IdentityInvitations::rootFor($root));
        try {
            $enrolled = $enrollment->enroll($fingerprint, $scopes, 'key:' . $granted->signer->fingerprint);
        } catch (IdentityNotRooted $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        try {
            $report = (new FileEnrollmentStore($root . '/storage/identity/enrollments.json'))->recordAndReport($enrolled);
        } catch (\RuntimeException $e) {
            // The act says what it did — and a write that did not happen is not something it did.
            return ['ok' => false, 'error' => 'nothing was recognized: ' . $e->getMessage()];
        }

        $out = [
            'ok' => true,
            'fingerprint' => $enrolled->fingerprint,
            'scopes' => $enrolled->scopes,
            'authorized_by' => $enrolled->authorizedBy,
            'history_entries' => $report['history_entries'],
        ];
        if ($report['previously_revoked_by'] !== null) {
            $out['previously_revoked_by'] = $report['previously_revoked_by'];
        }
        // A list somebody typed saw no capability's contract: what persons had admitted to this key is dropped with
        // the state it belonged to, and the act says how much (greenhouse decisions/0590, rule 13).
        if (($report['admissions_dropped'] ?? 0) > 0) {
            $out['admissions_dropped'] = $report['admissions_dropped'];
        }

        return $out;
    }

    /**
     * Grant a seat the scope one of its recorded refusals names — or refuse (greenhouse decisions/0493).
     *
     * A missing scope stays a refusal (decisions/0317); this is the human deciding it. Three things must
     * hold. WHO: a principal proven for THIS call — a gpg signature over identity:grant {session, seq} on
     * the CLI, or on the web the passkey session plus a live WebAuthn assertion bound to the same call by
     * the intent ceremony, from the same credential. WHICH SEAT: the verified key that opened the session,
     * live in the ledger, and one that principal answers for ({@see \Milpa\AppRuntime\Identity\EnrollmentLine}).
     * WHAT: the scope the authoring policy still refuses for the recorded call, judged again now — never a
     * scope the caller names. The seat is re-recognized with that one scope added; the ledger keeps the
     * state it replaces.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, fingerprint?: string, granted?: string, scopes?: list<string>, authorized_by?: string, session_told?: bool, error?: string}
     */
    private function conceder(array $input, ?ToolContext $authority): array
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $seq = $input['seq'] ?? null;
        if ($session === '' || !\is_int($seq)) {
            return ['ok' => false, 'error' => 'which refusal? `session` and an integer `seq` are required'];
        }

        $existing = $input['existing'] ?? null;
        if ($existing !== null && (!\is_string($existing) || $existing === '')) {
            return ['ok' => false, 'error' => '`existing` names one plugin the house has, or is absent; nothing was granted'];
        }
        $admits = $input['admits'] ?? null;
        if ($admits !== null && (!\is_string($admits) || $admits === '')) {
            return ['ok' => false, 'error' => '`admits` is the digest of one contract the frontier shows, or is absent; nothing was admitted'];
        }
        // What the proof must cover, exactly: an informed grant's `existing` is part of the approved call, so a
        // touch for the plain grant never approves write over existing work (decisions/0510) — and so is the
        // digest of the contract an admission approves (decisions/0590).
        $call = ['session' => $session, 'seq' => $seq] + ($existing === null ? [] : ['existing' => $existing]) + ($admits === null ? [] : ['admits' => $admits]);
        $decider = $this->decider('identity:grant', $call, $session, $input['assertion'] ?? null, $authority, 'granted');
        if (\is_array($decider)) {
            return $decider;
        }

        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        $store = $this->sessions();
        if (!$kernel instanceof \Milpa\Runtime\Kernel || !$store instanceof SessionStore) {
            return ['ok' => false, 'error' => 'this app has no ledger or session store to judge a grant against'];
        }
        $root = $kernel->root();
        $frontier = \Milpa\AppRuntime\Agent\SeatFrontier::forRoot($root, $store, \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel));
        // «THIS SESSION HAS NO SEAT» AND «YOU ARE NOT OF ITS LINE» ARE TWO FACTS (greenhouse decisions/0609, I3). The key
        // that founded a house was told the second of a session a person had opened (evidence/1175): the sentence for a
        // stranger, about a seat that does not exist. Neither grants anything; each says what is true.
        if ($frontier->seatOf($session) === null) {
            return ['ok' => false, 'error' => \sprintf(
                $frontier->openedByAPerson($session)
                    ? 'session «%s» has no seat — a person opened it, with a passkey, and a grant is given to a seat: there is nothing here to grant, for anyone.'
                        . ' What works today: seat a resident, and grant it the scope when it asks; nothing was granted'
                    : 'session «%s» has no seat — no verified key of an enrolled seat opened it, and a grant is given to a seat: there is nothing here to grant; nothing was granted',
                $session,
            )];
        }
        if (!$frontier->answersFor($decider, $session)) {
            return ['ok' => false, 'error' => 'you do not answer for this session\'s seat — only the line that enrolled it may decide its frontier; nothing was granted'];
        }
        $refusal = $frontier->refusal($session, $seq);
        if ($refusal === null) {
            return ['ok' => false, 'error' => 'that call is not an open refusal — nothing it lacks remains to grant; nothing was granted'];
        }
        if (($refusal['kind'] ?? null) === 'capability') {
            return $this->admitir($refusal, $decider, $existing, $admits, $root, $store, $session);
        }
        if ($admits !== null) {
            return ['ok' => false, 'error' => \sprintf('call #%d (%s) was refused a scope of authoring, and `admits` admits nothing about that; nothing was granted', $refusal['seq'], $refusal['tool'])];
        }
        // Write over work the house already has is an informed act, never one touch (decisions/0510): the decider
        // repeats the plugin's name, and that name travelled inside what the passkey or the signature approved.
        // And what else it does (decisions/0590, rule 10): over a capability persons admitted, it reopens the works.
        $suspends = $refusal['suspends'] ?? [];
        if ($refusal['consent'] === 'informed' && $existing !== $refusal['plugin']) {
            return ['ok' => false, 'error' => \sprintf(
                'granting «%s» opens write over the existing plugin «%s» — all of its work, not only call #%d (%s)%s%s. In this session the house will then write inside «%s» without asking you again about each piece; approve it knowingly with existing=%s; nothing was granted',
                $refusal['permission'],
                (string) $refusal['plugin'],
                $refusal['seq'],
                $refusal['tool'],
                $refusal['named'] ? '' : ', and the task does not name it',
                $suspends === [] ? '' : \sprintf(
                    '. «%s» is admitted to %d %s: what was admitted is suspended while that permit stands, and the next admission closes it',
                    (string) $refusal['plugin'],
                    \count($suspends),
                    \count($suspends) === 1 ? 'seat' : 'seats',
                ),
                // WHAT WILL NO LONGER BE ASKED IS SAID BEFORE THE ACT (greenhouse decisions/0602):
                // a consent that covers more than the person read is not a consent.
                (string) $refusal['plugin'],
                (string) $refusal['plugin'],
            )];
        }
        if ($refusal['consent'] === 'touch' && $existing !== null) {
            return ['ok' => false, 'error' => \sprintf('«%s» is not a plugin this refusal would open existing work in; nothing was granted', $existing)];
        }

        $ledger = new FileEnrollmentStore($root . '/storage/identity/enrollments.json');
        $scopes = $ledger->scopesFor($refusal['seat']) ?? [];
        $scopes[] = $refusal['permission'];
        try {
            $enrolled = (new IdentityEnrollment(IdentityInvitations::rootFor($root)))
                ->enroll($refusal['seat'], array_values(array_unique($scopes)), $decider);
            // One more scope for a standing seat is not a list somebody typed: what persons admitted to it stays.
            $ledger->recordAndReport($enrolled, keepAdmissions: true);
        } catch (IdentityNotRooted $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was granted: ' . $e->getMessage()];
        }

        // THE SESSION IS TOLD WHAT CHANGED (greenhouse decisions/0495). A grant changes what the seat may do,
        // not what it knows: measured in evidence/1026, a plain «continue» kept retrying what it had invented,
        // and only went back to the granted call once a person told it. So the house records the fact it just
        // made, as a turn the model reads — the same way a counter-offer reaches it. It asks nothing and grants
        // nothing more: the refusal stayed a refusal (decisions/0317), a human decided it, and this says so.
        // AND WHICH CALL THE GRANT WAS GIVEN FOR, as a fact (greenhouse decisions/0577): the seat's next leg opens
        // with that recorded call instead of asking the model to retype it. The sentence below tells the model; this
        // tells the house, which never reads a grant out of words.
        $log = (new AgentOperations($this->container))->sessionLog();
        foreach ($log === null ? [] : $store->stream($session) as $recorded) {
            if ($recorded->seq === $refusal['seq']) {
                // AND, OVER EXISTING WORK, WHAT IT OPENED (greenhouse decisions/0602): the plugin, the
                // seat, and how many times that seat's permit had been closed — all the intent contract reads later.
                \Milpa\AppRuntime\Agent\GrantedCall::granted($log, $session, $recorded, $refusal['permission'], $enrolled->authorizedBy, $refusal['consent'] === 'informed' && \is_string($refusal['plugin'])
                    ? \Milpa\AppRuntime\Agent\OpenedWorks::fact($ledger, $refusal['seat'], $refusal['plugin'])
                    : []);
            }
        }
        $store->recordTurn($session, 'user', self::grantNotice($refusal, $enrolled->authorizedBy));

        return [
            'ok' => true,
            'fingerprint' => $enrolled->fingerprint,
            'granted' => $refusal['permission'],
            'scopes' => $enrolled->scopes,
            'authorized_by' => $enrolled->authorizedBy,
            'session_told' => true,
            'suspended' => $suspends,
        ];
    }

    /**
     * Admit to a seat one scope of a built capability with no refusal in front — or refuse (greenhouse
     * decisions/0597).
     *
     * Three things must hold, as for a grant. WHO: a principal proven for THIS call — a gpg signature over
     * identity:admit {seat, admits}, or the passkey session plus a live assertion bound to it. WHICH SEAT: a live
     * key of the ledger that principal answers for — and never the principal's own key. WHAT: the one scope of one
     * capability whose contract, as the house has it NOW, gives the digest `admits`. Nothing else is read from the
     * caller: no capability, no scope. What it writes is what an admission from a refusal writes.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, fingerprint?: string, capability?: string, granted?: string, admitted?: list<string>, contract?: string, scopes?: list<string>, authorized_by?: string, error?: string}
     */
    private function admitirSinNegativa(array $input, ?ToolContext $authority): array
    {
        $seat = \is_string($input['seat'] ?? null) ? trim($input['seat']) : '';
        $admits = \is_string($input['admits'] ?? null) ? trim($input['admits']) : '';
        if ($seat === '' || $admits === '') {
            return ['ok' => false, 'error' => 'which seat, and the digest of which contract? `seat` and `admits` are required — `identity:seats` shows both; nothing was admitted'];
        }
        $decider = $this->decider('identity:admit', ['seat' => $seat, 'admits' => $admits], \Milpa\AppRuntime\Agent\CapabilityAdmissions::INTENT_SESSION, $input['assertion'] ?? null, $authority, 'admitted');
        if (\is_array($decider)) {
            return $decider;
        }
        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (!$kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no ledger to admit anything in; nothing was admitted'];
        }
        $ledger = new FileEnrollmentStore($kernel->root() . '/storage/identity/enrollments.json');
        try {
            $scopes = \Milpa\AppRuntime\Identity\IdentityKey::isFingerprint($seat) ? $ledger->scopesFor($seat) : null;
            if ($scopes === null) {
                return ['ok' => false, 'error' => \sprintf('«%s» is no seat of this house — a live key its ledger enrolled; nothing was admitted', $seat)];
            }
            $own = \Milpa\AppRuntime\Identity\EnrollmentLine::keyOf($decider);
            $itself = $own !== null && \Milpa\AppRuntime\Identity\IdentityKey::normalize($own) === \Milpa\AppRuntime\Identity\IdentityKey::normalize($seat);
            if ($itself || !(new \Milpa\AppRuntime\Identity\EnrollmentLine($ledger))->answersFor($decider, $seat)) {
                return ['ok' => false, 'error' => 'you do not answer for that seat — only the line that enrolled it admits to it, and a seat does not admit itself; nothing was admitted'];
            }
            $admissions = new \Milpa\AppRuntime\Agent\CapabilityAdmissions($ledger, \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel));
            $group = $admissions->groupByDigest($admits);
            if ($group === null) {
                return ['ok' => false, 'error' => \sprintf(
                    '«%s» is the digest of no scope of a capability this house has now — its contract moved since it was read, or it was never one; read it again with identity:seats; nothing was admitted',
                    $admits,
                )];
            }
            $permission = \Milpa\AppRuntime\Agent\MissingAdmission::spelled($group['scope']);
            $card = $admissions->card($seat, $group['capability'], $group['scope']);
            $notAdmissible = $card === null ? null : $card['not_admissible'];
            if ($notAdmissible !== null) {
                return ['ok' => false, 'error' => \sprintf(
                    '%s, and a scope of a capability is admitted whole: «%s» of «%s» cannot be admitted until it does; nothing was admitted',
                    $notAdmissible,
                    $permission,
                    $group['capability'],
                )];
            }
            // In works or admitted, never both (rule 10): who holds the building permit now loses it in that write.
            $closed = $ledger->permitHolders($group['capability']);
            if (!$ledger->admit($seat, $group['capability'], $group['scope'], $group['verbs'], $decider)) {
                return ['ok' => false, 'error' => 'the seat has no live recognition to admit anything to; nothing was admitted'];
            }
            // Read again, after the write: the ledger is another fact now, whatever was read of it above.
            /** @var list<string>|null $after */
            $after = $ledger->scopesFor($seat);
            $scopes = $after ?? [];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was admitted: ' . $e->getMessage()];
        }

        return [
            'ok' => true,
            'fingerprint' => $seat,
            'capability' => $group['capability'],
            'granted' => $permission,
            'admitted' => array_keys($group['verbs']),
            'contract' => $group['contract'],
            // Read after the write: an admission gives the seat no word, and takes one — its building permit.
            'scopes' => $scopes,
            'authorized_by' => $decider,
            'closed' => $closed,
        ];
    }

    /**
     * Take ONE admission back from a seat — or refuse (greenhouse decisions/0590, rule 12).
     *
     * It only removes authority, so it asks no reading and no digest: it names what the seat HOLDS — a capability
     * and one of its scopes, as `identity:seats` lists them. WHO is asked as for admitting: a principal proven for
     * THIS call that answers for the seat, and never the seat itself. The seat's own scopes and its other
     * admissions are not touched, and the ledger keeps who withdrew, when, and which verbs it had opened.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, fingerprint?: string, capability?: string, withdrawn?: string, verbs?: list<string>, authorized_by?: string, at?: string, error?: string}
     */
    private function retirar(array $input, ?ToolContext $authority): array
    {
        $seat = \is_string($input['seat'] ?? null) ? trim($input['seat']) : '';
        $capability = \is_string($input['capability'] ?? null) ? trim($input['capability']) : '';
        $scope = \is_string($input['scope'] ?? null) ? trim($input['scope']) : '';
        if ($seat === '' || $capability === '' || $scope === '') {
            return ['ok' => false, 'error' => 'which admission? `seat`, `capability` and `scope` are required — `identity:seats` lists what each seat holds; nothing was withdrawn'];
        }
        $decider = $this->decider('identity:withdraw', ['seat' => $seat, 'capability' => $capability, 'scope' => $scope], \Milpa\AppRuntime\Agent\CapabilityAdmissions::WITHDRAW_INTENT_SESSION, $input['assertion'] ?? null, $authority, 'withdrawn');
        if (\is_array($decider)) {
            return $decider;
        }
        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (!$kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no ledger to withdraw anything from; nothing was withdrawn'];
        }
        $ledger = new FileEnrollmentStore($kernel->root() . '/storage/identity/enrollments.json');
        // A verb admitted by itself is listed as «(no scope) <verb>» and kept under another spelling: both name it.
        $spelled = '(no scope) ';
        $key = str_starts_with($scope, $spelled) ? \Milpa\AppRuntime\Agent\BuiltVerb::ITSELF . substr($scope, \strlen($spelled)) : $scope;
        try {
            if (!\Milpa\AppRuntime\Identity\IdentityKey::isFingerprint($seat) || $ledger->scopesFor($seat) === null) {
                return ['ok' => false, 'error' => \sprintf('«%s» is no seat of this house — a live key its ledger enrolled; nothing was withdrawn', $seat)];
            }
            $own = \Milpa\AppRuntime\Identity\EnrollmentLine::keyOf($decider);
            $itself = $own !== null && \Milpa\AppRuntime\Identity\IdentityKey::normalize($own) === \Milpa\AppRuntime\Identity\IdentityKey::normalize($seat);
            if ($itself || !(new \Milpa\AppRuntime\Identity\EnrollmentLine($ledger))->answersFor($decider, $seat)) {
                return ['ok' => false, 'error' => 'you do not answer for that seat — only the line that enrolled it decides what it holds, and a seat does not decide it for itself; nothing was withdrawn'];
            }
            $taken = $ledger->withdraw($seat, $capability, $key, $decider);
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was withdrawn: ' . $e->getMessage()];
        }
        if ($taken === null) {
            return ['ok' => false, 'error' => \sprintf('«%s» of «%s» is not admitted to that seat — `identity:seats` lists what it holds; nothing was withdrawn', $scope, $capability)];
        }

        return [
            'ok' => true,
            'fingerprint' => $seat,
            'capability' => $capability,
            'withdrawn' => \Milpa\AppRuntime\Agent\MissingAdmission::spelled($key),
            'verbs' => $taken['verbs'],
            'authorized_by' => $decider,
            'at' => $taken['at'],
        ];
    }

    /**
     * The seats the caller answers for, with what each holds (greenhouse decisions/0590). The terminal's operator —
     * whoever holds every scope — reads them all; a person reads the line they enrolled.
     *
     * @return array{ok: bool, seats?: list<array<string, mixed>>, error?: string}
     */
    private function asientos(?ToolContext $authority): array
    {
        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (!$kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no kernel, so it has no ledger of seats to read'];
        }
        $operator = $authority === null || $authority->hasScope('*');
        $principal = $operator ? null : (string) $authority->principal;
        try {
            return ['ok' => true, 'seats' => \Milpa\AppRuntime\Identity\ResidentSeat::holdings($kernel->root(), $principal, \Milpa\AppRuntime\Agent\BuiltCapabilities::of($kernel))];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'the seats could not be read: ' . $e->getMessage()];
        }
    }

    /**
     * Admit to a seat one scope of a capability built in this house — the verbs it opens, each pinned by the
     * contract it has now — or refuse (greenhouse decisions/0590).
     *
     * The caller already proved who decides and that they answer for the seat. What is left is WHAT they approved:
     * `admits` must be the digest of the contract the frontier shows for this refusal, judged again now. A touch
     * for the plain grant admits nothing; a digest of what the card showed admits nothing once the contract moved;
     * a scope with a verb that does not say what it does is not admitted at all. The seat's scopes do not move.
     *
     * @param array<string, mixed> $refusal the open refusal, `kind: capability`, with its seat
     *
     * @return array{ok: bool, fingerprint?: string, granted?: string, capability?: string, admitted?: list<string>, contract?: string, scopes?: list<string>, authorized_by?: string, session_told?: bool, error?: string}
     */
    private function admitir(array $refusal, string $decider, ?string $existing, ?string $admits, string $root, SessionStore $store, string $session): array
    {
        $capability = (string) $refusal['capability'];
        $permission = (string) $refusal['permission'];
        $contract = (string) $refusal['contract'];
        /** @var list<array{verb: string, digest: string}> $opens */
        $opens = $refusal['opens'];
        $verbs = array_column($opens, 'digest', 'verb');
        $names = implode(', ', array_keys($verbs));
        if ($existing !== null) {
            return ['ok' => false, 'error' => \sprintf('call #%d (%s) was refused a verb of the capability «%s», and `existing` approves write over a plugin — not that; nothing was admitted', $refusal['seq'], $refusal['tool'], $capability)];
        }
        if ($admits === null) {
            return ['ok' => false, 'error' => \sprintf(
                'this admits «%s» of the capability «%s» for the seat — its verbs %s, with the contract each has now, not only call #%d (%s); read what the frontier shows for it and approve it knowingly with admits=%s; nothing was admitted',
                $permission,
                $capability,
                $names,
                $refusal['seq'],
                $refusal['tool'],
                $contract,
            )];
        }
        if ($admits !== $contract) {
            return ['ok' => false, 'error' => \sprintf(
                '«%s» is not the contract «%s» of «%s» has now (%s: %s) — it moved since it was shown, or it was never this one; read it again; nothing was admitted',
                $admits,
                $permission,
                $capability,
                $contract,
                $names,
            )];
        }
        if (\is_string($refusal['not_admissible'] ?? null)) {
            return ['ok' => false, 'error' => \sprintf(
                '%s, and a scope of a capability is admitted whole: «%s» of «%s» cannot be admitted until it does; nothing was admitted',
                $refusal['not_admissible'],
                $permission,
                $capability,
            )];
        }

        $seat = (string) $refusal['seat'];
        $ledger = new FileEnrollmentStore($root . '/storage/identity/enrollments.json');
        try {
            // In works or admitted, never both (rule 10): who holds the building permit now loses it in that write.
            $closed = $ledger->permitHolders($capability);
            if (!$ledger->admit($seat, $capability, (string) $refusal['scope'], $verbs, $decider)) {
                return ['ok' => false, 'error' => 'the seat has no live recognition to admit anything to; nothing was admitted'];
            }
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was admitted: ' . $e->getMessage()];
        }

        // The session is told, as after a grant (decisions/0495), and the house keeps which call it was given for
        // (decisions/0577) — with what was admitted. That fact resumes the call (decisions/0600): the verb of a
        // built capability does not land by itself, it runs confined to the state it declares, so the seat's next
        // leg opens with it and the model is not asked to make it again.
        $log = (new AgentOperations($this->container))->sessionLog();
        foreach ($log === null ? [] : $store->stream($session) as $recorded) {
            if ($recorded->seq === $refusal['seq']) {
                \Milpa\AppRuntime\Agent\GrantedCall::granted($log, $session, $recorded, $permission, $decider, ['capability' => $capability, 'contract' => $contract]);
            }
        }
        $store->recordTurn($session, 'user', \sprintf(
            \Milpa\AppRuntime\Agent\SeatFrontier::NOTICE_PREFIX . '%s admitted «%s» of the capability «%s» for this seat: its verbs %s, with the contract each has now. Your call #%d (%s) was refused for lacking that; that same call can run now.%s A verb of «%s» that is added or whose contract changes is not admitted until a person admits it.',
            \Milpa\AppRuntime\Agent\WhoDecided::said($decider),
            $permission,
            $capability,
            $names,
            $refusal['seq'],
            (string) $refusal['tool'],
            // The seat is told what the admission took from it (decisions/0590, rule 10): unsaid, it would find
            // out at its next authoring call and read a refusal where it had a permit.
            \in_array($seat, $closed, true)
                ? \sprintf(' It also closed this seat\'s building permit of «%s»: the capability is admitted now, and changing it takes a person\'s grant over the existing plugin.', $capability)
                : '',
            $capability,
        ));

        return [
            'ok' => true,
            'fingerprint' => $seat,
            'granted' => $permission,
            'capability' => $capability,
            'admitted' => array_keys($verbs),
            'contract' => $contract,
            'scopes' => $ledger->scopesFor($seat) ?? [],
            'authorized_by' => $decider,
            'session_told' => true,
            'closed' => $closed,
        ];
    }

    /**
     * What the seat's session reads after a grant: who decided, the scope, and the call it was refused — a fact,
     * never an instruction beyond what the session was already asked to do.
     *
     * @param array{seq: int, tool: string, plugin: ?string, permission: string, seat: string} $refusal
     */
    private static function grantNotice(array $refusal, string $authorizedBy): string
    {
        $call = $refusal['tool'] . ($refusal['plugin'] !== null ? ' plugin=' . $refusal['plugin'] : '');

        return sprintf(
            \Milpa\AppRuntime\Agent\SeatFrontier::NOTICE_PREFIX . '%s granted this seat the scope «%s». Your call #%d (%s) was refused for lacking it; that same call can run now. Nothing else changed.',
            \Milpa\AppRuntime\Agent\WhoDecided::said($authorizedBy),
            $refusal['permission'],
            $refusal['seq'],
            $call,
        );
    }

    /**
     * The principal proven for exactly this call — a gpg signature over it, or a passkey session plus a live
     * assertion bound to it — or the refusal that says why there is none. Shared by identity:grant
     * (decisions/0493) and identity:seat (decisions/0499): one judge for the acts a human decides in the panel.
     *
     * @param array<string, mixed> $call          the arguments the proof must cover, exactly
     * @param string               $intentSession the session the passkey challenge was bound to
     * @param string               $done          what did not happen, for the refusal — «granted», «admitted», «withdrawn», «minting»
     *
     * @return string|array{ok: false, error: string}
     */
    private function decider(string $operation, array $call, string $intentSession, mixed $assertion, ?ToolContext $authority, string $done): string|array
    {
        $nothing = match ($done) {
            'granted' => 'nothing was granted',
            'admitted' => 'nothing was admitted',
            'withdrawn' => 'nothing was withdrawn',
            default => 'nothing was minted',
        };
        $granted = $this->container->has(GrantedAuthorization::class)
            ? $this->container->get(GrantedAuthorization::class)
            : null;
        if ($granted instanceof GrantedAuthorization) {
            $signed = $granted->authorization->arguments;
            unset($signed['assertion']);
            if ($granted->authorization->operation !== $operation || $signed != $call) {
                return ['ok' => false, 'error' => \sprintf('the granted signature does not cover %s — %s', $operation === 'identity:grant' ? 'granting THIS refusal' : 'THIS ' . $operation, $nothing)];
            }

            return 'key:' . $granted->signer->fingerprint;
        }

        $principal = $authority === null ? '' : $authority->principal;
        if ($authority?->channel !== 'web' || !str_starts_with($principal, 'passkey:')) {
            return ['ok' => false, 'error' => $operation === 'identity:grant'
                ? 'granting a scope requires the signature that names WHO decides; re-run with --sign, or approve it with your passkey in the panel'
                : \sprintf('%s requires the signature that names WHO decides; re-run with --sign, or approve it with your passkey in the panel — %s', $operation, $nothing)];
        }
        // Registered by PasskeyPlugin, or absent. `has()` also answers true for anything the container
        // THINKS it could auto-wire, and the proof's collaborators are not auto-wirable — a door that was
        // never mounted is no proof, not a 500.
        try {
            $proof = $this->container->has(\Milpa\AppRuntime\Agent\PasskeyIntentProof::class)
                ? $this->container->get(\Milpa\AppRuntime\Agent\PasskeyIntentProof::class)
                : null;
        } catch (\Psr\Container\ContainerExceptionInterface) {
            $proof = null;
        }
        $grant = $proof instanceof \Milpa\AppRuntime\Agent\PasskeyIntentProof && \is_array($assertion)
            ? $proof->admit($assertion)
            : null;
        if ($grant === null || $grant->principal !== $principal || !$grant->admits($operation, $call, $intentSession)) {
            return ['ok' => false, 'error' => \sprintf('the passkey did not approve THIS %s — touch your key for it in the panel; %s', $operation === 'identity:grant' ? 'grant' : $operation, $nothing)];
        }

        return $principal;
    }

    /**
     * Revoke a key the house recognized — or refuse when there is nothing live to revoke.
     *
     * A revocation is a fact laid over the recognition (greenhouse decisions/0117): the enrollment is
     * not erased, so the audit trail survives, but admission stops honoring the key. It needs no root
     * gate — revoking removes recognition, it does not consume the root.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, fingerprint?: string, revoked_by?: string, error?: string}
     */
    private function revocar(array $input): array
    {
        $fingerprint = \is_string($input['fingerprint'] ?? null) ? trim($input['fingerprint']) : '';
        if ($fingerprint === '') {
            return ['ok' => false, 'error' => 'which key? `fingerprint` is required — it must be one the house currently recognizes'];
        }

        $granted = $this->container->has(GrantedAuthorization::class)
            ? $this->container->get(GrantedAuthorization::class)
            : null;
        if (! $granted instanceof GrantedAuthorization) {
            return ['ok' => false, 'error' => 'revoking a key requires the signature that names WHO revokes it; re-run with --sign'];
        }
        if (
            $granted->authorization->operation !== 'identity:revoke'
            || ($granted->authorization->arguments['fingerprint'] ?? null) !== $fingerprint
        ) {
            return ['ok' => false, 'error' => 'the granted signature does not cover revoking THIS fingerprint — nothing was revoked'];
        }

        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (! $kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has nowhere to record the revocation'];
        }

        $revokedBy = 'key:' . $granted->signer->fingerprint;
        try {
            $revoked = (new FileEnrollmentStore($kernel->root() . '/storage/identity/enrollments.json'))
                ->revoke($fingerprint, $revokedBy);
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was revoked: ' . $e->getMessage()];
        }
        if (!$revoked) {
            return ['ok' => false, 'error' => 'the house did not recognize ' . $fingerprint . ' (never enrolled, or already revoked) — nothing changed'];
        }

        return ['ok' => true, 'fingerprint' => $fingerprint, 'revoked_by' => $revokedBy];
    }

    /**
     * First-run self-enrollment: the first signer becomes the root of a house that has none — or refuse.
     *
     * This is the ONLY operation that mints a root, and it is fenced so identity:enroll never has to be
     * (greenhouse decisions/0119). It fires only when ALL hold: the app opted in (config/identity.php
     * `bootstrap => true`), no root was declared out of band, and nothing was ever recognized. It
     * recognizes the CALLER'S OWN key and no other. The recognition it writes seals it: the next call
     * finds a non-empty registry and refuses. Whoever signs first is root — which is why it is opt-in.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, fingerprint?: string, scopes?: list<string>, error?: string}
     */
    private function bootstrapear(array $input): array
    {
        $scopes = [];
        foreach (\is_array($input['scopes'] ?? null) ? $input['scopes'] : [] as $scope) {
            if (\is_string($scope) && trim($scope) !== '') {
                $scopes[] = trim($scope);
            }
        }
        if ($scopes === []) {
            return ['ok' => false, 'error' => '`scopes` is required — a root that may do nothing is not a root'];
        }

        $granted = $this->container->has(GrantedAuthorization::class)
            ? $this->container->get(GrantedAuthorization::class)
            : null;
        if (! $granted instanceof GrantedAuthorization) {
            return ['ok' => false, 'error' => 'bootstrapping a root requires the signature that becomes it; re-run with --sign'];
        }
        if ($granted->authorization->operation !== 'identity:bootstrap') {
            return ['ok' => false, 'error' => 'the granted signature does not cover bootstrapping — nothing was minted'];
        }

        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class)
            ? $this->container->get(\Milpa\Runtime\Kernel::class)
            : null;
        if (! $kernel instanceof \Milpa\Runtime\Kernel) {
            return ['ok' => false, 'error' => 'this app has no root to write its first recognition to'];
        }
        $root = $kernel->root();

        if (!IdentityConfig::bootstrapAllowed($root)) {
            return ['ok' => false, 'error' => 'this house did not opt into a first-run bootstrap (config/identity.php must declare bootstrap => true)'];
        }
        if (!IdentityConfig::load($root)->isEmpty()) {
            return ['ok' => false, 'error' => 'this house already declared a root out of band — use identity:enroll, not bootstrap'];
        }
        $store = new FileEnrollmentStore($root . '/storage/identity/enrollments.json');
        if (!$store->isEmpty()) {
            return ['ok' => false, 'error' => 'this house is no longer a greenfield — its identity ledger is not empty (a recognition stands, or content the store cannot read), and bootstrap is a one-time act'];
        }

        $fingerprint = $granted->signer->fingerprint;
        try {
            $store->record(new IdentityEnrolled($fingerprint, $scopes, 'bootstrap'));
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was minted: ' . $e->getMessage()];
        }

        return ['ok' => true, 'fingerprint' => $fingerprint, 'scopes' => $scopes];
    }

    private function sessions(): ?SessionStore
    {
        if (!class_exists(SessionStore::class)) {
            return null;
        }

        return (new AgentOperations($this->container))->sessionStore();
    }
}
