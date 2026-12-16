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

use Milpa\AppRuntime\Identity\InstallIdentity;
use Milpa\AppRuntime\Support\AcceptedOnTheConsole;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Support\StagedComposerRunner;
use Milpa\AppRuntime\Support\CapabilityIndex;
use Milpa\DevTools\Doctor\Repair;
use Milpa\Command\CommandProvider;
use Milpa\Command\DeclaredCondition;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * What this app can do today, and how it grows.
 *
 * ── TWO OPERATIONS, AND THE SECOND ONE IS THE POINT ─────────────────────────────────────────────
 *
 * `capabilities` lists what is installed and what is not. `capabilities:enable` **turns one on**.
 *
 * Handing back the string `composer require milpa/agent milpa/ai-gateway` and stopping there looks
 * safer, and it is not: it leaves the operator to compose a shell command, run it in the right
 * directory, and work out which packages a capability actually needs. That is three decisions the
 * system already knows the answer to — and four rounds of measurement in this programme say every
 * decision handed to the agent costs correctness.
 *
 * **Controlling the environment is how you align the operator.** One operation instead of three steps
 * is not a shortcut: it is the system doing the part it is authoritative about.
 *
 * ── WHY THIS IS NOT A HOLE ──────────────────────────────────────────────────────────────────────
 *
 * An earlier version of this file said the catalogue must never install, because changing an app's
 * dependencies without authorisation belongs to a policy. The premise was right and the conclusion
 * was wrong: what must not happen is installing **without authorisation** — not installing.
 *
 * So this declares `mutating: true` and goes through the same gate every other mutating tool does:
 * the agent proposes, a human consents. And `dry_run` prints the exact command without running it, so
 * consent is given to something legible rather than to a name.
 *
 * ── AND NOW, OVER HTTP TOO — BECAUSE THE GRANT TRAVELS THERE (greenhouse decisions/0193) ─────────
 *
 * This once refused the HTTP surface. The reasoning was: installing a package runs code from the
 * network on the host, a scope does not hold that, so an HTTP surface would turn one leaked token
 * into arbitrary code on the box. The PREMISE was that HTTP could not carry the grant — only a token.
 *
 * That premise is now false. Every surface runs through the same {@see \Milpa\Console\OperationRunner}
 * and the same verdict: a `Privileged` operation that `escalatesOn` its target still demands its
 * authorization no matter which surface invoked it — the grant is enforced by the runner, not by the
 * surface. And the HTTP surface carries that grant now: the two-step confirm gate, and the same-origin
 * passkey intent ceremony the Desktop opened (greenhouse decisions/0187, 0190). So a leaked token
 * alone still installs nothing — it needs the grant too, exactly as on the terminal. It stays where
 * whoever invokes it can present the grant; that is no longer only the local shell but the surface
 * where a human meets the agent. It keeps `mutating` + `Privileged` + `escalatesOn`; it simply is now
 * reachable from that surface.
 */
final readonly class CapabilityOperations implements CommandProvider
{
    // No constructor, on purpose: `Support\Operations::declared()` builds a provider with the
    // container as soon as it takes one parameter, so a "just for tests" parameter would receive the
    // container in production. The provider contract decides this class's shape.

    /**
     * @return list<Operation>
     */
    /**
     * Las operaciones de capacidades que este grupo aporta al registro.
     *
     * Se devuelven en vez de registrarse solas: quien arma el registro decide qué grupos entran y
     * con qué autoridad, y un grupo que se auto-registrara le quitaría esa decisión.
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'capabilities',
                effects: EffectProfile::readOnly(),
                description: 'What this app can do today, and the command that grows it',
                handler: fn (array $input): array => Capabilities::answer(),
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
                // WHAT COMES BACK — and `capabilities:enable` demands a `capability` that nothing said
                // where to get (evidence/0095, 0098). Its declared edge has pointed here since
                // evidence/0098 and came out «unpublished» because this operation published nothing.
                // The chain already ran; it was simply invisible.
                //
                // ── THE THREE COLLECTIONS DO NOT SHARE A SHAPE, AND THAT WAS MEASURED ─────────────
                //
                // `installed` carries an `id` and what each capability provides; `available` carries
                // neither and carries instead the command that installs it. Declaring the second by
                // copying the first would have invented a row — and in THIS house `available` is
                // empty, so its shape could not be observed here at all: it was read from a newborn
                // app under `var/lab/`, where six are available (evidence/0129).
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'description' => 'False only when the catalogue itself could not be read'],
                        'source' => ['type' => 'string', 'description' => 'Where the answer came from: the app manifest, the dated index, or the built-in list'],
                        // DECLARED BECAUSE IT IS RETURNED (evidence/0129). The first version of this
                        // schema left it out, and the diff against the cattle's real output exhibited
                        // it: not a lie, since nothing was in excess, but an omission — and an agent
                        // planning against an incomplete schema does not know the key exists.
                        'hint' => ['type' => 'string', 'description' => 'What to do next when there is something worth suggesting; absent when there is not'],
                        'installed' => [
                            'type' => 'array',
                            'description' => 'What this app can do today',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'string', 'description' => 'The capability id this house uses in its guards, e.g. «agent-runs»'],
                                    'package' => ['type' => 'string', 'description' => 'The composer package that ships it'],
                                    'title' => ['type' => 'string', 'description' => 'What it is, in one line'],
                                    'unlocks' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What becomes possible once it is present'],
                                    'provides' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The surfaces it contributes'],
                                    'briefing' => ['type' => 'string', 'description' => 'Short operational guide for this capability, when published'],
                                ],
                                'required' => ['id', 'package', 'title'],
                            ],
                        ],
                        'available' => [
                            'type' => 'array',
                            'description' => 'What this app could do and does not yet — each with the command that grows it',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => ['string', 'null'], 'description' => 'The capability id when known'],
                                    'package' => ['type' => 'string', 'description' => 'The package name — what capabilities:enable asks for'],
                                    'title' => ['type' => 'string', 'description' => 'What it is, in one line'],
                                    'unlocks' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What becomes possible once it is installed'],
                                    'version' => ['type' => 'string', 'description' => 'Published version from the index, when known'],
                                    'briefing' => ['type' => 'string', 'description' => 'Short operational guide from the index, when published'],
                                    'command' => ['type' => 'string', 'description' => 'The exact command that installs it'],
                                ],
                                'required' => ['package', 'command'],
                            ],
                        ],
                        'ports' => [
                            'type' => 'object',
                            'description' => 'The seams a capability can plug into, mapped to provider descriptions',
                        ],
                        'complete' => ['type' => 'boolean', 'description' => 'True when backed by a derived or marketplace index, false on offline floor'],
                        'grow' => ['type' => 'string', 'description' => 'Command to derive the full index when on the offline floor'],
                    ],
                    'required' => ['ok'],
                ],
                mutating: false,
                // EVERY SURFACE. If the agent cannot call it, the system shows the way only to
                // whoever already knew where to look.
                surfaces: ['cli', 'tui', 'mcp', 'http'],
            ),
            new Operation(
                name: 'capabilities:refresh',
                effects: new EffectProfile(
                    // Writes the dated index artifact under `var/` — a cache, deletable without loss.
                    Mutation::Persistent,
                    // Reads the package registry. Nothing is sent beyond the request itself.
                    Externality::ThirdParty,
                    // DEGRADED, and the degradation IS the result (greenhouse evidence/0553).
                    //
                    // This claimed `Guaranteed` backed by «delete var/capability-index.json» — a
                    // sentence, not an operation. Nothing can run it, nothing can check it ran, and no
                    // gate can put it through the ceremony this call went through. The index is a cache
                    // and deleting it loses nothing, so recovering it by hand is cheap — but cheap is
                    // not the same as guaranteed, and only a named inverse earns the lower scrutiny.
                    //
                    // If an operation to forget the index is ever declared, this becomes `Guaranteed`
                    // naming it. Until then it says what it is.
                    Reversibility::ManualRecovery,
                    // It changes what this app KNOWS exists — never what it can do.
                    Authority::Read,
                    subject: Subject::Data,
                    rollbackContract: 'delete var/capability-index.json',
                ),
                description: 'Derive the capability index from what the registry publishes, dated',
                handler: fn (array $input): array => $this->refresh(),
                inputSchema: ['type' => 'object', 'properties' => []],
                mutating: true,
                // NOT over http: a web request that makes this server fan out to a registry and
                // write disk is a surface nobody asked for. The terminal, the TUI and the agent can.
                surfaces: ['cli', 'tui', 'mcp'],
            ),
            new DryRunOperation(
                name: 'capabilities:enable',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    // Downloads from a package registry. What arrives is code that will run inside
                    // this app — and by GOV-11 its own declaration about itself is a claim, not a
                    // classification.
                    Externality::ThirdParty,
                    // `composer remove` exists but is not a tested inverse: neither the lock nor the
                    // vendor closure return to where they were.
                    Reversibility::ManualRecovery,
                    // It changes WHAT THIS APP CAN DO. Nothing else in the catalogue does that.
                    Authority::Privileged,
                    subject: Subject::Executable,
                    escalatesOn: ['capability'],
                ),
                description: 'Install an opt-in capability by name — one step instead of three',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->enable($input, $context, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'capability' => [
                            'type' => 'string',
                            'description' => 'The package name `capabilities` lists under `available`',
                            // THE PRODUCER CALLS IT `package` AND THIS ASKS FOR `capability` (evidence/0098).
                            // No naming rule was ever going to join those two, and the description
                            // already said so in prose: readable by a human, invisible to the graph.
                            // Declared, the verifier reports it unpublished for as long as
                            // `capabilities` declares no output — debt LOCATED, which is not the same
                            // as debt paid.
                            //
                            // AND IT NAMES THE COLLECTION, not only the key (evidence/0099). The same
                            // response carries `package` under `installed` AND under `available`, with
                            // opposite meanings — what is already here versus what could be added — so
                            // an edge saying only «key package» sent the verifier to the wrong one and
                            // it counted nine where the answer is what the registry offers.
                            'x-milpa-source' => ['tool' => 'capabilities', 'path' => 'available', 'key' => 'package'],
                        ],
                        'dry_run' => [
                            'type' => 'boolean',
                            'description' => 'Print the exact command instead of running it',
                        ],
                    ],
                    'required' => ['capability'],
                ],
                // MUTATING, AND NO SIGNATURE. It goes through the agent's permission gate like every
                // other mutating tool, but a signature is for what cannot be undone: this is reversed
                // with `composer remove`, and whoever runs it is already on the terminal of this app —
                // the same power. It is the argument `token:new` makes, for the same reason. Asking
                // for a signature here would make it the kind of prompt people approve without
                // reading, which is how the ones that mattered stop being read.
                mutating: true,
                // EL OBJETIVO LO NOMBRA EL HUMANO — y esto lo puso una MEDICIÓN, no una revisión.
                //
                // Q-P20-J (2026-08-04): en el brazo donde la petición NO nombraba el paquete, el
                // agente no llamó `repair` ni una vez —su compuerta sostuvo 0/8— y **instaló igual**,
                // ocho veces, por esta puerta. `capabilities:enable` cambia la app exactamente igual
                // que `repair` y no tenía contrato de intención, así que la restricción existía y no
                // era exhaustiva: se cerró una puerta y quedó la de junto.
                //
                // Una compuerta de autoridad que se puede rodear no es una compuerta; es una
                // sugerencia con mejor prensa. Lo encontró correr el sistema, no leerlo: la prueba
                // unitaria de `repair` seguía en verde mientras esto pasaba.
                namedTarget: 'capability',
                // HTTP joins the surfaces now that it carries the grant (greenhouse decisions/0193): the
                // runner enforces the same verdict on every surface, and the confirm gate + same-origin
                // passkey intent ceremony present the consent over HTTP — see the class docblock.
                // 🚨 THE SCOPE, AND ITS ABSENCE IS WHAT THIS OPERATION'S OWN CLIENT MODULE WARNED
                // ABOUT. `desktop-capabilities.js` says it in as many words: «the confirm token is the
                // ONLY thing between a same-origin request and a `composer require` on the host — the
                // door answers a 428 and then a 201 with no session at all. That is the runtime's to
                // fix; this module cannot.» It was right, and it stayed right: the runtime closed that
                // shape for operations that DECLARE a scope, and this one declared none
                // (greenhouse decisions/0278).
                //
                // A policy can only judge what an operation declares. This one installs a package —
                // it changes WHICH CODE WILL RUN — so what it declares had better be judgeable.
                scopes: ['capabilities:enable'],
                surfaces: ['cli', 'tui', 'mcp', 'http'],

                // THE DECLARED CONTRACT (greenhouse decisions/0183): each condition below is one the
                // handler already enforces — declared here, enforced in Capabilities::install(),
                // tied by the contract test that violates each and asserts the refusal.
                preconditions: [
                    new DeclaredCondition(
                        'capability-named',
                        'a non-empty `capability` names what to install — an empty one is refused asking which',
                    ),
                    new DeclaredCondition(
                        'capability-known',
                        'the requested capability is one `capabilities` lists, installed or available — an unknown name is refused carrying the valid answers',
                    ),
                ],
                postconditions: [
                    new DeclaredCondition(
                        'capability-declared-after-install',
                        'after composer exits 0 the package really declares the capability in this vendor tree — a zero exit without the declaration landing is reported as failure, never as success',
                    ),
                ],
                artifacts: [
                    'the installed composer package under vendor/',
                    'the capability operation providers registered in config/operations.php',
                    // greenhouse decisions/0498: the first passkey's invitation, and the installer's growth.
                    'on a signed enable that leaves a house recognizing nobody with a panel and a door: one invitation in storage/identity/invitations.json',
                    'on an install by an enrolled principal: its recognition widened by the operator scopes the capability declares',
                ],
                observableEvidence: 'the result: what the install unlocked (re-read from disk after landing), the providers it registered, and any promise mismatch against the dated index',
            ),
            // B3 (evidence/0091): `repair` is DECLARED here — a hard dependency of every newborn —
            // and IMPLEMENTED in `milpa/devtools`, which is opt-in. `doctor` and `make` do not
            // escape because they live entirely in devtools; only what is split between a hard
            // package and an optional one does. The doctrine is AgentOperations::operations()'s
            // own: what cannot be done is not offered.
            ...(class_exists(Repair::class) ? [new Operation(
                name: 'repair',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    // Runs `composer require` against a registry — verified in `Doctor\Repair`.
                    Externality::ThirdParty,
                    Reversibility::ManualRecovery,
                    Authority::Privileged,
                    subject: Subject::Executable,
                    escalatesOn: ['package'],
                ),
                description: 'Apply one repair the diagnosis recommends, by name — and verify it landed',
                handler: fn (array $input): array => $this->repair($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'package' => [
                            'type' => 'string',
                            'description' => 'The package `php bin/coa doctor` recommends installing, exactly as it names it',
                        ],
                        'dry_run' => [
                            'type' => 'boolean',
                            'description' => 'Print the exact command instead of running it',
                        ],
                    ],
                    'required' => ['package'],
                ],
                mutating: true,
                // EL OBJETIVO LO NOMBRA EL HUMANO (ADR-0044). Reparar es la operación con más
                // tentación de decidir sola —el diagnóstico ya «sabe» qué hacer— y por eso es donde
                // más importa que no lo haga: instalar algo que nadie pidió es cambiar la app por una
                // conclusión propia. Si la petición no nombra el paquete, la llamada se detiene y
                // escala.
                namedTarget: 'package',
                // The same scope as `capabilities:enable`: repair reinstalls what a capability
                // needs, so it changes which code will run and its consent is derived from that
                // ceiling. It opts into no http surface today; the scope is what keeps this judgeable
                // if it ever does (greenhouse decisions/0278).
                scopes: ['capabilities:enable'],
                surfaces: ['cli', 'tui', 'mcp'],
            )] : []),
        ];
    }

    /**
     * @param array<string, mixed>      $input
     * @param string|null               $house test seam: the house's root (null is the app's)
     * @param array<string, mixed>|null $index test seam: the index (null reads the app's)
     * @param BootProbe|null            $probe test seam: who boots the stage (null is the real one). No acceptance
     *                                         of an unconfined boot enters through the input: only a person gives it,
     *                                         on the console, and it is read from what that console is holding for
     *                                         this call (decisions/0627; C11 review of 0627, H-1 and its round 2, M-A;
     *                                         decisions/0630)
     *
     * @return array<string, mixed>
     */
    private function enable(
        array $input,
        ?InvocationContext $context = null,
        ?ToolContext $authority = null,
        ?string $house = null,
        ?array $index = null,
        ?BootProbe $probe = null,
    ): array {
        $dryRun = ($input['dry_run'] ?? false) === true;
        $result = Capabilities::install(
            \is_string($input['capability'] ?? null) ? $input['capability'] : '',
            vendor: $house === null ? null : $house . '/vendor',
            dryRun: $dryRun,
            // The dated index, when one was derived: it widens `available` to what the registry
            // publishes, and it is the PROMISE the delivery gets compared against afterwards.
            index: $index ?? CapabilityIndex::read(),
            root: $house,
            // What it declares boots in a copy of the house before it lands (greenhouse decisions/0515).
            witness: new HouseBootWitness(
                $house ?? Capabilities::raizDeLaApp(),
                $probe ?? new BootProbe(),
                unconfinedAccepted: AcceptedOnTheConsole::words(),
                acceptedUnder: ['authorized_by' => (string) $context?->actor, 'authorization' => (string) $context?->authorizationId],
            ),
        );
        if ($dryRun || ($result['ok'] ?? false) !== true) {
            return $result;
        }

        // What the install means for the person who made it (greenhouse decisions/0498).
        return InstallIdentity::settle($result, $house ?? Capabilities::raizDeLaApp(), null, $context, $authority);
    }

    /**
     * Derive the index from the registry and persist it dated — the logic lives with its seam.
     *
     * @return array<string, mixed>
     */
    private function refresh(): array
    {
        return CapabilityIndex::refresh();
    }

    /**
     * Aplicar una reparación que el diagnóstico ya recomendó (P17.6).
     *
     * LA DECISIÓN NO VIVE AQUÍ. Vive en {@see Repair}, que no necesita el kernel — porque el caso que
     * esto atiende es justamente el de una app que no arranca, y una operación sin kernel no corre.
     * Esta es la superficie del agente sobre esa misma decisión; `coa repair` es la otra. Dos
     * implementaciones de «¿procede reparar esto?» discreparían el día que importa.
     *
     * @param array<string, mixed>                                  $input
     * @param null|list<string>                                     $recomendados costura de prueba, la misma que en {@see Repair}
     * @param null|callable(string): array{0: int, 1: list<string>} $corredor     costura de prueba
     * @param string|null                                           $house        test seam: the house's root (null is the app's)
     * @param BootProbe|null                                        $probe        test seam: who boots the stage. No acceptance of an
     *                                                                            unconfined boot enters here (0627; C11 of 0627, M-A)
     *
     * @return array<string, mixed>
     */
    private function repair(array $input, ?array $recomendados = null, ?callable $corredor = null, ?string $house = null, ?BootProbe $probe = null): array
    {
        // MISMA GUARDA QUE EN LA CLI: las dev tools son opt-in, y un `Class not found` es un fatal
        // donde tendría que haber una instrucción.
        if (!class_exists(Repair::class)) {
            return [
                'ok' => false,
                'error' => 'repair vive en las dev tools y esta app no las tiene',
                'hint' => 'composer require milpa/devtools',
            ];
        }

        // LA RAÍZ ES LA DE LA APP, no la de este paquete. Decía `dirname(__DIR__, 2)` —correcto
        // cuando este archivo vivía dentro de la app— y al mudarse pasó a apuntar al paquete: la
        // reparación comprobaba si el paquete había llegado leyendo el `vendor/` equivocado, y
        // contestaba «composer terminó en 0 y no aparece instalado» sobre algo que sí estaba.
        $root = $house ?? Capabilities::raizDeLaApp();
        // THE COMPOSER IT RUNS BOOTS A STAGE FIRST (greenhouse decisions/0527) — as recovery: what a repair
        // installs is what a house that may not boot is missing.
        $staged = $corredor === null ? new StagedComposerRunner($root, new HouseBootWitness($root, $probe ?? new BootProbe()), recovery: true) : null;

        return Repair::apply(
            $root,
            \is_string($input['package'] ?? null) ? $input['package'] : '',
            ($input['dry_run'] ?? false) === true,
            $recomendados,
            $corredor ?? $staged,
        ) + ($staged?->said() ?? []);
    }
}
