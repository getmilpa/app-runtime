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

use Milpa\AppRuntime\Operations\HouseStart;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;

/**
 * The operations that say what this house is: its catalogue, its model, its routes, its events, its server.
 *
 * INSPECTING THE CATALOGUE IS NOT RUNNING THE AGENT, so none of these waits for a model. An app without one still has
 * a catalogue, and what an agent would receive is exactly what such an app most needs to be able to show.
 *
 * Declarations only: each handler is handed over, so a host that replaces what an operation answers replaces it here
 * too, and this file never decides anything.
 */
final readonly class HouseOperationDescriptors
{
    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $catalogue what an agent would receive
     * @param \Closure(bool): array<string, mixed>                 $model     the model this app can talk to
     * @param \Closure(array<string, mixed>): array<string, mixed> $contract  one operation's declared contract
     * @param \Closure(): array<string, mixed>                     $start     the state of the house and its next steps
     * @param \Closure(): array<string, mixed>                     $routes    the route table
     * @param \Closure(): array<string, mixed>                     $events    the event table
     * @param \Closure(array<string, mixed>): array<string, mixed> $serve     PHP's built-in server over `public/`
     * @param \Closure(): array<string, mixed>                     $context   the house explained in one call
     */
    public function __construct(
        private \Closure $catalogue,
        private \Closure $model,
        private \Closure $contract,
        private \Closure $start,
        private \Closure $routes,
        private \Closure $events,
        private \Closure $serve,
        private \Closure $context,
    ) {
    }

    /**
     * The declarations, in the order the catalogue lists them.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'agent:catalogue',
                description: 'The catalogue an agent would receive from this app, with each tool\'s inputSchema, declared effects and availability: one that is inoperante is listed with what it lacks, and is not offered in a turn',
                handler: fn (array $input): array => ($this->catalogue)($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'reads' => [
                            'type' => 'boolean',
                            'description' => 'Show the read-only catalogue — what the agent gets when the request was classified as reads',
                        ],
                        // WITHOUT THIS THE COMMAND LIED BY SIX (greenhouse evidence/0187): it showed 22 tools
                        // while an agent in a session receives 28 — the missing ones plan, take notes and
                        // delegate — and a `--session` somebody passed was ignored in silence.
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
                handler: fn (array $input): array => ($this->model)((bool) ($input['ask'] ?? true)),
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
                handler: fn (array $input): array => ($this->contract)($input),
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
                handler: fn (array $input): array => ($this->start)(),
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
                outputSchema: HouseStart::OUTPUT,
                effects: EffectProfile::readOnly(),
                // NOT over http: the answer carries the app's filesystem root, and a route the ops surface
                // publishes under `expose: ['*']` answers without a principal — the same reason house:context
                // stays off that surface (decisions/0194: http is a per-op opt-in with its own measurement).
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'every command under `next` is offered by `php bin/coa list` of this very app, and following the first one literally changes what `house:start` answers next',
            ),
            new Operation(
                name: 'routes:list',
                description: 'List each route with its method, path, optional host, name, handler, middleware and declaring plugin',
                handler: fn (array $input): array => ($this->routes)(),
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'count' => ['type' => 'integer'],
                        'routes' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Each {method, path, host?, name, handler, middleware, plugin}, sorted by path then method'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'the rows preserve each booted provider declaration, including distinct hosts for the same method and path',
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
                handler: fn (array $input): array => ($this->events)(),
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
                description: 'Start the development server on this app and print the URL — PHP\'s built-in server over public/ with several workers, so a long agent turn does not block the panel, and with the app\'s router when it ships one. It holds the terminal until it stops: with --json its one line, with the URL and the pid, comes first and then it serves; --dry-run --json answers and ends',
                handler: fn (array $input): array => ($this->serve)($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'host' => ['type' => 'string', 'description' => 'The address to bind (default 127.0.0.1)'],
                        'port' => ['type' => 'integer', 'description' => 'The port to bind (default 8000)'],
                        'workers' => ['type' => 'integer', 'description' => 'How many requests the server answers at once (default ' . HouseServer::WORKERS . ', or PHP_CLI_SERVER_WORKERS when set); 1 is the bare built-in server, one request at a time'],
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
                handler: fn (array $input): array => ($this->context)(),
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
                        'routes' => ['type' => 'object', 'description' => 'Router count and paths in registration order, plus targets with method, path and optional host for a scoped table'],
                        'surfaces' => ['type' => 'object', 'description' => 'The pages this house serves from a declaration — pages: each {route, screen, type, lists?} — and the convention for making one. A page written by hand is not listed: the house learns of it when it observes it'],
                        'events' => ['type' => 'object', 'description' => 'The event table\'s own summary, as events:catalogue folds it: the dispatcher, counts {declared, dispatched, undeclared}, the names and the same warnings for manifests that could not be resolved — or ok:false naming what the dispatcher lacks'],
                        'operations' => ['type' => 'object', 'description' => 'count and names of the assembled catalogue — Operations::all'],
                        'sessionTools' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The session notebook\'s names; empty when this app stores no sessions'],
                        'skills' => ['type' => 'object', 'description' => 'count and names of the skills discovered by SkillRegistry'],
                        'components' => ['type' => 'object', 'description' => 'count and names of declared live components from ComponentDeclarations'],
                        'readings' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names of registered HouseReadings, empty when none'],
                        'http' => [
                            'type' => 'object',
                            'description' => 'Whether config/http.php exists, counts and security/observability flags for global middleware, exposed operation counts, wildcard exposure, OpenAPI mount status, and concrete middleware wiring warnings',
                            'properties' => [
                                'configPresent' => ['type' => 'boolean'],
                                'middlewareCount' => ['type' => 'integer'],
                                'middleware' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'hasCsrf' => ['type' => 'boolean'],
                                        'hasRequestScope' => ['type' => 'boolean'],
                                        'hasTelemetry' => ['type' => 'boolean'],
                                        'hasRateLimit' => ['type' => 'boolean'],
                                    ],
                                ],
                                'exposedCount' => ['type' => 'integer'],
                                'exposedAll' => ['type' => 'boolean'],
                                'openapi' => ['type' => 'boolean'],
                                'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                        'tooling' => ['type' => 'object', 'description' => 'Presence of phpstan.neon and phpunit.xml configuration files'],
                        'proposals' => ['type' => 'object', 'description' => 'Counts and recent open/resolved architectural proposals raised via proposal:raise'],
                        'conventions' => ['type' => 'object', 'description' => 'The layout the generators write to: plugins, entities, controllers, config'],
                        'capabilities' => ['type' => 'object', 'description' => 'The capability registry\'s own answer: available, ports, metadata, and installed (unwired first)'],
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
        ];
    }
}
