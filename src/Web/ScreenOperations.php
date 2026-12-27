<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Web;

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;

/**
 * The primitive that lets the AGENT author a live screen MATERIALLY (greenhouse decisions/0158):
 * `screen:declare` persists a screen DECLARATION (a data-table — name + columns + rows) to the
 * {@see ScreenStore}. {@see LivePlugin} reads that store to register the screen as a live component
 * and {@see DeclaredScreensPageProvider} serves its data, so a declared screen answers at
 * `GET /live/page?component=<name>` with NO code deploy.
 *
 * The operation MUTATES and declares its effect profile, so it flows through the governed path the
 * runtime already owns. The default store lives under var/ and is not a publishable trial diff;
 * a host that needs promotion must explicitly choose a tracked path (Greenhouse 0325/0641).
 * The served screen is bound to the component-type scope. The agent declares a datum; the framework projects; the human
 * governs. Contributed by LivePlugin (a booted `CommandProvider`), so enabling the live door enables
 * the author-material loop — no per-app wiring.
 */
final class ScreenOperations implements CommandProvider
{
    /** A command that takes nothing says so: left undeclared, a flag it does not have was dropped in silence. */
    private const NO_INPUT = ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];

    /**
     * @param list<string> $types the component types a screen may be declared as (data-table, state-machine,
     *                            …); an unknown type is refused so a screen never registers against a class
     *                            that does not exist. Empty means «any» (validation deferred to registration).
     */
    public function __construct(
        private readonly ScreenStore $store,
        private readonly array $types = [],
        private readonly ?LayoutStateStore $layout = null,
        /** @var \Closure(): ?ScreenComponents|null live registry resolver; null preserves standalone callers */
        private readonly ?\Closure $registry = null,
        /**
         * WHY the registry is absent, when the host knows — so the refusal names the fix instead of the
         * symptom. «The registry is not mounted» is true and useless: the reader cannot mount a registry,
         * but can set a secret (greenhouse evidence/0995). An {@see Unmounted} says the reason and the remedy apart.
         *
         * @var \Closure(): (string|\Stringable|null)|null
         */
        private readonly ?\Closure $unmountedBecause = null,
        /**
         * Serves a declared screen through the REAL page path and answers its HTTP status — or null when
         * it cannot be asked. When the host wires it, the «served» receipt is EARNED rather than assumed.
         * Standalone callers leave it null and keep the previous behaviour.
         *
         * @var \Closure(string): ?int|null
         */
        private readonly ?\Closure $serve = null,
        /** The words this house added to its visual language (decisions/0465); null: no words. */
        private readonly ?ComponentWords $words = null,
        /**
         * The readings this house lends to its screens (greenhouse decisions/0484), resolved when asked —
         * the plugin that registers one may boot after this runtime. Null: the house lends none.
         *
         * @var \Closure(): ?HouseReadings|null
         */
        private readonly ?\Closure $readings = null,
        /**
         * The routes this house already serves, as `routes:list` folds them ({method, path, host?, name, plugin}), so a
         * screen is never mounted where something else answers (greenhouse decisions/0567 §3). Null: the caller
         * has no route table, and only the store's own rule holds — one route, one screen.
         *
         * @var \Closure(): list<array<string, mixed>>|null
         */
        private readonly ?\Closure $routes = null,
        /**
         * How many public rows an entity binding reads in this house right now (greenhouse decisions/0574 §8), or
         * null when it cannot be asked. Null: the caller cannot read entities, and nothing is said about rows.
         *
         * @var \Closure(array<string, mixed>): ?int|null
         */
        private readonly ?\Closure $publicRows = null,
        /**
         * What the HOUSE answers for a declared screen's page, asked in a process of its own — or null when the
         * house cannot be asked that way, and then `screen:observe` asks {@see self::$serve} as before. The
         * process that observes may have booted before the screen's plugin landed (greenhouse evidence/1109).
         *
         * @var \Closure(string): ?int|null
         */
        private readonly ?\Closure $observe = null,
    ) {
    }

    /**
     * The operations the live screen store contributes: screen:declare, screen:list and screen:forget.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            ...($this->registry === null ? [] : [new Operation(
                name: 'screen:types',
                description: 'List registered components that can render as HTML screens and round-trip actions. Names come from the live registry, including plugins registered after boot. When it is not mounted, operational is false and reason and remedy say why and what to do.',
                handler: fn (array $input): array => $this->types(),
                inputSchema: self::NO_INPUT,
                effects: EffectProfile::readOnly(),
                outputSchema: ['type' => 'object', 'properties' => [
                    'types' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]],
                    'operational' => ['type' => 'boolean', 'description' => 'Whether screens can be declared and served here now.'],
                    'reason' => ['type' => 'string', 'description' => 'Why not, when they cannot.'],
                    'remedy' => ['type' => ['string', 'null'], 'description' => 'What to do about it, when the house knows.'],
                ]],
            )]),
            ...($this->readings === null ? [] : [new Operation(
                name: 'screen:readings',
                description: 'List the readings this house lends to its screens: live data a screen binds to with source {reading, arguments} — what each shows, the arguments it takes, the props (or word inputs) it fills, and who may see it. The house wrote them; a screen only names one.',
                handler: fn (array $input): array => ['readings' => ($this->readings)()?->catalogue() ?? []],
                inputSchema: self::NO_INPUT,
                effects: EffectProfile::readOnly(),
                outputSchema: ['type' => 'object', 'properties' => ['readings' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]]]],
            )]),
            new Operation(
                name: 'screen:declare',
                description: 'Declare a live screen by name and component type (default data-table) with its props. It is served at /live/page?component=<name> with no code deploy, and also at the literal GET route it names (route: /<path>) — the way to serve a page a visitor reads without writing its HTML. A data-table may pass columns/rows at the top level. A type whose contract has rows (data-table, content) may bind to a public entity with source instead of rows. Any type passes its props under "props".',
                handler: fn (array $input): array => $this->declare($input),
                inputSchema: [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'a-z, 0-9, dash; starts with a letter'],
                        'route' => ['type' => 'string', 'description' => 'mount the screen at this literal GET path, e.g. /<path>: no parameters, no query; refused if the house already serves it. Omit it and the screen answers only at /live/page?component=<name>'],
                        'type' => $this->registry !== null
                            ? ['type' => 'string', 'description' => 'a currently registered HTML component; discover with screen:types', 'x-milpa-source' => ['tool' => 'screen:types', 'path' => 'types', 'key' => 'name']]
                            : ($this->types === []
                            ? ['type' => 'string', 'description' => 'the SDK component type; default data-table']
                            : ['type' => 'string', 'enum' => $this->types, 'description' => 'the SDK component type; default data-table']),
                        'props' => ['type' => 'object', 'description' => 'the component-type props (e.g. state-machine: { machine: { initial, transitions } })'],
                        'columns' => ['type' => 'array', 'description' => 'data-table convenience: list of { key, label }'],
                        'rows' => ['type' => 'array', 'description' => 'data-table convenience: list of row objects keyed by column key'],
                        'source' => [
                            'type' => 'object',
                            'description' => 'bind to live data, read per request. An entity that declares PUBLIC_WHEN: for a type whose contract has rows (data-table, content), {entity, columns} serves its public rows, projected to the named fields; for a type whose contract has a value (metric-card), {entity, count: true} shows how many public rows there are. A reading this house lends (discover with screen:readings): {reading, arguments} fills the props — or the word inputs — the reading declares, shown only to its audience',
                            'properties' => [
                                'reading' => ['type' => 'string', 'description' => 'a reading this house lends; discover with screen:readings'],
                                'arguments' => ['type' => 'object', 'description' => 'the reading\'s arguments, by name'],
                                'entity' => ['type' => 'string', 'description' => 'the entity by its short name, e.g. <Entity> — or <Plugin>/<Entity> when two plugins have one'],
                                'columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'the entity fields to show (rows)'],
                                'count' => ['type' => 'boolean', 'description' => 'true: show how many public rows there are (value)'],
                                'limit' => ['type' => 'integer', 'description' => 'rows served, 1 to 200; default 50'],
                            ],
                        ],
                    ],
                ],
                mutating: true,
                scopes: ['milpa:component:data-table:*'],
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Guaranteed,
                    subject: Subject::Data,
                    // The inverse was already IN the sentence, wrapped where no machine could use it.
                    rollbackContract: 'screen:forget',
                ),
            ),
            new Operation(
                name: 'screen:observe',
                description: 'Observe a declared screen IN THIS HOUSE: request its page the way a browser does and, only if it answers 200, record that it is served here. Use it after a trial was promoted — what a trial observed was observed in its copy, not in the house. Read-only.',
                handler: fn (array $input): array => $this->observe($input),
                inputSchema: [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string', 'description' => 'the declared screen to observe']],
                ],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'screen:list',
                description: 'List the live screens declared at runtime — name, where each is served, and its shape. Read-only.',
                handler: fn (array $input): array => ['screens' => $this->store->catalogue()],
                inputSchema: self::NO_INPUT,
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'screen:forget',
                description: 'Forget a runtime-declared screen by name — the rollback of screen:declare. It stops being served at /live/page?component=<name>.',
                handler: fn (array $input): array => $this->forget($input),
                inputSchema: [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'the declared screen to forget'],
                    ],
                ],
                mutating: true,
                scopes: ['milpa:component:data-table:*'],
                // The screen to forget must be NAMED by the request (ADR-0044): «remove the old screen» does
                // not execute against a guessed target — it asks, with the operation and the name in the ask.
                namedTarget: 'name',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    // COMPENSATABLE, not Guaranteed: re-declaring the screen restores it, but the delete is not
                    // free — the prior rows/columns are gone unless the caller re-supplies them.
                    Reversibility::Compensatable,
                    subject: Subject::Data,
                    rollbackContract: 'declare the screen again with screen:declare',
                ),
            ),
            new Operation(
                name: 'screen:set-state',
                description: 'Set one shared value of a layout (its layout state) for a session — what a child WRITES so another child READS it. Server-authoritative and isolated per session; the layout recomputes from it.',
                handler: fn (array $input): array => $this->setState($input),
                inputSchema: [
                    'type' => 'object',
                    'required' => ['session', 'screen', 'key', 'value'],
                    'properties' => [
                        'session' => ['type' => 'string', 'description' => 'the session whose layout state to set (its owner)'],
                        'screen' => ['type' => 'string', 'description' => 'the layout screen'],
                        'key' => ['type' => 'string', 'description' => 'the shared key (e.g. a filter name)'],
                        'value' => ['type' => 'string', 'description' => 'the shared value'],
                    ],
                ],
                mutating: true,
                // The contract decides the cost, not the syntax (greenhouse decisions/0169): setting a layout's
                // shared value is EPHEMERAL, touches only the caller's own session (WriteAsUser), reaches nothing
                // outside it, and is fully reversible. So the composition can conclude it is cheap — no human
                // ceremony — while a heavier write that happened to use the same shape would NOT, because its
                // profile would say so.
                effects: new EffectProfile(
                    Mutation::Ephemeral,
                    Externality::None,
                    // COMPENSATABLE, NOT GUARANTEED — greenhouse decisions/0221.
                    //
                    // Two reasons, and either one is enough. This handler REFUSES when no
                    // `LayoutStateStore` is wired, so the undo depends on the host having wired
                    // something; and «call me again with the previous value» is a claim about
                    // ARGUMENTS, which nothing can check — `RollbackContracts` now reports an
                    // operation that names itself, and it is right to.
                    //
                    // A compensating action exists and it is this one. What does not exist is a
                    // guarantee, and `Guaranteed` is the only value in that enum that BUYS lower
                    // scrutiny.
                    Reversibility::Compensatable,
                    Authority::WriteAsUser,
                    subject: Subject::Data,
                    rollbackContract: 'call screen:set-state again with the previous value',
                ),
            ),
        ];
    }

    /**
     * Set one shared value of a layout's state for a session (greenhouse decisions/0169). Needs a wired
     * {@see LayoutStateStore}; without one it is a no-op that says so, never a silent success.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function setState(array $input): array
    {
        if (! $this->layout instanceof LayoutStateStore) {
            return ['ok' => false, 'error' => 'no layout state store is wired'];
        }

        return $this->layout->set(
            (string) ($input['session'] ?? ''),
            (string) ($input['screen'] ?? ''),
            (string) ($input['key'] ?? ''),
            (string) ($input['value'] ?? ''),
        );
    }

    /**
     * A screen mounts globally. Name the host where the new path would shadow an existing GET.
     *
     * @param array<string, mixed> $served
     */
    private static function routeOwner(array $served, string $name, string $path, string $route): string
    {
        return ($name !== '' ? "«{$name}»" : 'another route')
            . (\is_string($served['plugin'] ?? null) && $served['plugin'] !== '' ? ' of plugin ' . $served['plugin'] : '')
            . (\is_string($served['host'] ?? null) ? ' on host ' . $served['host'] : '')
            . (ScreenRoute::key($path) === ScreenRoute::key($route) ? '' : " ({$path})");
    }

    /**
     * The types a screen can be declared as — or, with the live wire closed, that there are none and why. An empty list
     * alone read the same as a house with no components (greenhouse decisions/0674).
     *
     * @return array<string, mixed>
     */
    private function types(): array
    {
        $catalogue = $this->registry !== null ? ($this->registry)()?->catalogue() : null;
        if ($catalogue !== null) {
            return $catalogue + ['operational' => true];
        }
        $because = Unmounted::from($this->unmountedBecause !== null ? ($this->unmountedBecause)() : null);

        return ['types' => [], 'unavailable' => [], 'operational' => false, 'reason' => $because->reason, 'remedy' => $because->remedy];
    }

    /**
     * Refuse an unknown component type before it reaches the store, so a screen never registers against a
     * class that does not exist (the safety net at registration would just 404 it silently). An empty type
     * list means «any» — validation is deferred to registration.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function declare(array $input): array
    {
        $registry = $this->registry !== null ? ($this->registry)() : null;
        if ($this->registry !== null && $registry === null) {
            $because = $this->unmountedBecause !== null ? ($this->unmountedBecause)() : null;

            return ['ok' => false, 'error' => 'live screen registry is not mounted'
                . ($because !== null ? ': ' . $because : '')];
        }
        $types = $registry?->types() ?? $this->types;
        $type = trim((string) ($input['type'] ?? ScreenStore::DEFAULT_TYPE)) ?: ScreenStore::DEFAULT_TYPE;
        if (($registry !== null || $types !== []) && ! \in_array($type, $types, true)) {
            return ['ok' => false, 'error' => 'unknown component type', 'type' => $type, 'known' => $types];
        }

        if ($registry?->conflicts(trim((string) ($input['name'] ?? '')), $type)) {
            return ['ok' => false, 'error' => 'screen name conflicts with a registered component', 'path' => 'name'];
        }
        $props = $input['props'] ?? [];
        if (! \is_array($props) || ($props !== [] && array_is_list($props))) {
            return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'props', 'reason' => 'props must be an object'];
        }

        // A WORD OF THIS HOUSE (greenhouse decisions/0465) is compiled here to the tree it stands for,
        // and from this line on the screen is that tree — validated, stored and served by the path every
        // screen takes. The screen remembers which word and which version produced it.
        $word = $this->words?->word($type);
        if ($word !== null && ! \in_array($type, $registry?->primitives() ?? [], true)) {
            $useSource = \array_key_exists('source', $input) ? $input['source'] : null;
            try {
                // A word bound to a reading is compiled below, with stand-ins for what the reading fills.
                $compiled = ReadingSource::is($useSource) ? null : $this->words->compile($type, $props);
            } catch (InvalidScreenTree $error) {
                return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
            }
            // A WORD BINDS WHERE ITS ROOT CAN (greenhouse evidence/1002). A word that composes a
            // readable list without fixing its data is bound when it is USED, by the same rule as any
            // type: the contract it compiles to must declare `rows` — checked below. One that already
            // carries its own source is not bound twice.
            if ($compiled !== null && $useSource !== null && \array_key_exists('source', $compiled['props'])) {
                return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'source', 'reason' => "«{$type}» already binds its own source"];
            }
            // A READING FILLS A WORD'S INPUTS (greenhouse decisions/0484): the word is compiled NOW with a stand-in
            // of each filled input's type — so the tree it stands for is validated here like any other — and
            // again on every request with what the reading read. Nothing is read to declare it.
            if (ReadingSource::is($useSource)) {
                $wordName = $type;
                try {
                    $binding = ReadingSource::validate($useSource, $this->houseReadings());
                } catch (InvalidScreenTree $error) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
                }
                $inputs = $this->words->word($wordName)['inputs'] ?? [];
                $given = $props;
                foreach ($this->houseReadings()?->get($binding['reading'])?->fills() ?? [] as $fill) {
                    if (! \array_key_exists($fill, $inputs)) {
                        return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'source.reading', 'reason' => "«{$binding['reading']}» fills «{$fill}», which «{$wordName}» has no input for; its inputs are: " . implode(', ', array_keys($inputs))];
                    }
                    if (\array_key_exists($fill, $props)) {
                        return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'props.' . $fill, 'reason' => "«{$fill}» is read from «{$binding['reading']}»; declare either the value or its source"];
                    }
                    $given[$fill] = self::standIn((string) ($inputs[$fill]['type'] ?? 'string'));
                }
                try {
                    $compiled = $this->words->compile($wordName, $given);
                } catch (InvalidScreenTree $error) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
                }
                $binding['word'] = ['name' => $wordName, 'version' => $compiled['word']['version'], 'inputs' => $props];
                $boundByReading = $binding;
            }
            // A WORD SAYS WHAT A SCREEN LOOKS LIKE; THE REST IS THE SCREEN'S. Where it is mounted and the data it
            // is given stay what the caller declared: dropped here, `ok: true` answered for a route that was a 404.
            $said = array_filter(
                array_intersect_key($input, array_flip(['route', 'columns', 'rows', 'source'])),
                static fn (mixed $value): bool => $value !== null,
            );
            foreach (['columns', 'rows'] as $given) {
                if (\array_key_exists($given, $said) && \array_key_exists($given, $compiled['props'])) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $given, 'reason' => "«{$type}» already gives its own {$given}"];
                }
            }
            $type = $compiled['type'];
            $props = $compiled['props'];
            $input = ['name' => $input['name'] ?? '', 'type' => $type, 'props' => $props, 'word' => $compiled['word'],
                ...$said, ...(isset($boundByReading) ? ['source' => $boundByReading] : [])];
        }

        try {
            ScreenTree::validate($type, $props, $types, words: array_values(array_diff(
                array_keys($this->words?->all() ?? []),
                $registry?->primitives() ?? $this->types,
            )));
        } catch (InvalidScreenTree $error) {
            return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
        }

        // A BOUND screen (greenhouse decisions/0462) is refused here, by name, rather than stored and
        // answered 422 later: the rows come from the source and not from the caller, and the entity must
        // already declare what of it is public.
        //
        // 🚨 A BINDING IS AN OBJECT. `autocomplete` already names its data source with a string
        // `props.source`, and reading every `source` as a binding refused every autocomplete declaration
        // from 0.180.0 on (greenhouse decisions/0464). A string stays the component's own prop.
        $source = \array_key_exists('source', $input) ? $input['source'] : ($props['source'] ?? null);
        if (isset($boundByReading)) {
            // Bound above, through its word.
        } elseif (ReadingSource::is($source)) {
            // A READING THE HOUSE LENDS (greenhouse decisions/0484) fills what it declares, by the rule every
            // binding follows: the type's contract declares each prop it fills, and the caller writes none.
            try {
                $binding = ReadingSource::validate($source, $this->houseReadings());
            } catch (InvalidScreenTree $error) {
                return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
            }
            $schema = $this->propsSchemaOf($registry, $type);
            foreach ($this->houseReadings()?->get($binding['reading'])?->fills() ?? [] as $fill) {
                if (! \array_key_exists($fill, $schema)) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'source.reading', 'reason' => "«{$binding['reading']}» fills «{$fill}», which «{$type}» does not declare"];
                }
                if (\array_key_exists($fill, $input) || \array_key_exists($fill, $props)) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $fill, 'reason' => "«{$fill}» is read from «{$binding['reading']}»; declare either the value or its source"];
                }
            }
            $input['source'] = $binding;
            unset($input['props']['source']);
            $boundByReading = $binding;
        } elseif (\is_array($source) || (\array_key_exists('source', $input) && $source !== null)) {
            // WHO MAY BIND IS THE CONTRACT'S, NOT THE NAME'S (decisions/0464): a type binds when its contract
            // declares the `rows` prop a binding fills. Without a registry the contract cannot be read, and
            // only the default table is assumed.
            $schema = $this->propsSchemaOf($registry, $type);
            // A COUNT fills the contract's `value` (greenhouse decisions/0478), by the same rule: the type
            // declares the prop the binding fills, and the caller does not write it too.
            if (\is_array($source) && \array_key_exists('count', $source)) {
                if (! \array_key_exists('value', $schema)) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'source', 'reason' => "«{$type}» declares no value prop, so it cannot show a count"];
                }
                if (\array_key_exists('value', $input) || \array_key_exists('value', $props)) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'value', 'reason' => 'a counted screen reads its value from its source; declare either value or a count source'];
                }
                try {
                    $input['source'] = PublicSource::validate($source);
                } catch (InvalidScreenTree $error) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
                }
                unset($input['props']['source']);
            } else {
                if (! \array_key_exists('rows', $schema)) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'source', 'reason' => "«{$type}» declares no rows prop, so it cannot bind to an entity"];
                }
                if (\array_key_exists('rows', $input) || \array_key_exists('rows', $props)) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'rows', 'reason' => 'a bound screen reads its rows from its source; declare either rows or source'];
                }
                try {
                    $binding = PublicSource::validate($source);
                } catch (InvalidScreenTree $error) {
                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
                }
                // A contract that shows columns shows the ones the binding reads, unless the caller labelled them.
                if (isset($binding['columns']) && \array_key_exists('columns', $schema) && ! \array_key_exists('columns', $input) && ! \array_key_exists('columns', $props)) {
                    $input['columns'] = array_map(
                        static fn (string $key): array => ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key))],
                        $binding['columns'],
                    );
                }
                $input['source'] = $binding;
                unset($input['props']['source']);
            }
        }

        // THE CONTRACT HOLDS AT DECLARATION (greenhouse decisions/0479). Measured: 11 of 94 declarations were
        // accepted with a prop the component does not have (dropped in silence) or without one it requires
        // (a card that says «2» without saying of what). A missing required prop is refused. An undeclared one
        // is accepted and NAMED: contracts are not complete — autocomplete's renderer read `staticItems`, which
        // its contract does not declare — so refusing it would break what works. What the house fills — the
        // name, a binding's rows or value, the table's top-level columns/rows — is not asked of the caller,
        // and children/source are structure, not props.
        $ignored = [];
        if ($registry !== null) {
            $filled = array_values(array_filter(['columns', 'rows'], static fn (string $k): bool => \array_key_exists($k, $input)));
            if (isset($boundByReading)) {
                // A word's stand-ins already fill its tree; a primitive's filled props are the reading's.
                if (! isset($boundByReading['word'])) {
                    array_push($filled, ...($this->houseReadings()?->get($boundByReading['reading'])?->fills() ?? []));
                }
            } elseif (\is_array($input['source'] ?? null)) {
                $filled[] = ($input['source']['count'] ?? null) === true ? 'value' : 'rows';
            }
            $schemas = [];
            foreach ($registry->primitives() as $primitive) {
                $schemas[$primitive] = $this->propsSchemaOf($registry, $primitive);
            }
            try {
                $ignored = ContractJudge::judge(['type' => $type, 'props' => \is_array($input['props'] ?? null) ? $input['props'] : []], $schemas, $filled);
            } catch (InvalidScreenTree $error) {
                return ['ok' => false, 'error' => 'invalid screen tree', 'path' => $error->path, 'reason' => $error->getMessage()];
            }
        }

        // A SCREEN IS MOUNTED WHERE NOTHING ELSE ANSWERS (greenhouse decisions/0567 §3). The store keeps one route
        // for one screen; what the rest of the house serves is asked of its route table, and the refusal names
        // who answers there — a mount that silently lost to another route would be a page nobody can find.
        if (($input['route'] ?? null) !== null && $input['route'] !== '') {
            try {
                $route = ScreenRoute::parse($input['route']);
            } catch (InvalidScreenTree) {
                $route = null; // not a route: the store refuses it by name, below — one authority for what a route is
            }
            if ($route !== null && $this->routes !== null) {
                foreach (($this->routes)() as $served) {
                    $path = \is_string($served['path'] ?? null) ? $served['path'] : null;
                    $name = \is_string($served['name'] ?? null) ? $served['name'] : '';
                    if ($path === null || ! \in_array('GET', explode(' ', (string) ($served['method'] ?? '')), true)
                        || str_starts_with($name, ScreenRoute::NAME_PREFIX) || ! ScreenRoute::answers($path, $route)) {
                        continue;
                    }
                    $who = self::routeOwner($served, $name, $path, $route);

                    return ['ok' => false, 'error' => 'invalid screen tree', 'path' => 'route', 'reason' => "GET {$route} is already served by {$who}; mount the screen at a route nothing else answers"];
                }
            }
        }

        $result = $this->store->declare($input);
        if ($ignored !== [] && ($result['ok'] ?? false) === true) {
            $result['ignoredProps'] = array_map(static fn (string $at): string => (string) preg_replace('/^props\./', '', $at), $ignored);
            $result['note'] = 'not declared by their component, so ignored unless its renderer reads them: ' . implode(', ', $ignored)
                . '; «' . $type . '» declares: ' . implode(', ', array_keys($this->propsSchemaOf($registry, $type)));
        }

        // THE OPERATION DECLARES WHAT IT DEMONSTRATED (greenhouse decisions/0187). A served screen is
        // real, verifiable evidence — a reader opens it at `servedAt` — but it is none of the three
        // producer-shaped facts a work claim used to recognise. So the successful result carries a
        // served-evidence receipt: a predicate («served») and its subject (the screen), the shape the
        // judge reads by what it DEMONSTRATES rather than by who produced it. It rides the
        // `session.tool_called` fact this call already leaves; nothing here indexes it a second time.
        if (($result['ok'] ?? false) === true
            && \is_string($result['screen'] ?? null)
            && \is_string($result['servedAt'] ?? null)
        ) {
            // 🚨 THE RECEIPT IS EARNED, NOT ASSUMED (greenhouse evidence/0995). This emitted «served» for
            // having STORED the screen, and a judge closes a work claim on that predicate (decisions/0187).
            // Measured: it answered `predicate: served` for a screen whose page answered 500 — so an agent
            // could have closed «I delivered the screen» over a broken page. Where the host can serve it,
            // the page is requested through the same controller a browser reaches, and only a 200 earns
            // the receipt. Anything else leaves the screen declared, and says it was not served.
            $status = $this->serve !== null ? ($this->serve)($result['screen']) : null;
            if ($this->serve !== null && $status !== 200) {
                $result['served'] = false;
                $result['status'] = $status;
                $result['note'] = $status === null
                    ? 'declared, but the page could not be requested here — no served evidence was recorded'
                    : "declared, but its page answered HTTP {$status} — no served evidence was recorded; "
                        . 'open ' . $result['servedAt'] . ' to see why';
                // A LENT READING SAYS ITS AUDIENCE (greenhouse decisions/0484 §4). The check is anonymous on purpose,
                // so a screen bound to a members-only reading answers it 401 — which is the reading working, not
                // the page breaking. Say so, instead of sending the reader to find out why.
                $audience = isset($boundByReading) ? $this->houseReadings()?->get($boundByReading['reading'])?->audience()->describe() : null;
                if (\in_array($status, [401, 403], true) && $audience !== null && $audience !== 'public') {
                    $result['audience'] = $audience;
                    $result['note'] = "declared; its reading «{$boundByReading['reading']}» is shown only to {$audience}, so the anonymous check "
                        . "answered HTTP {$status} and no served evidence was recorded — open {$result['servedAt']} signed in";
                }

                return $result;
            }

            // AN EMPTY PAGE SAYS IT IS EMPTY, AND WHERE ROWS COME FROM (greenhouse decisions/0574 §8). Measured
            // (evidence/1107): a resident got `ok` and `served` for a page that read «Nothing to read yet», and
            // spent 21 model calls looking for a way to leave rows the house did not have.
            $bound = \is_array($input['source'] ?? null) && isset($input['source']['entity']) ? $input['source'] : null;
            $public = $bound !== null && $this->publicRows !== null ? ($this->publicRows)($bound) : null;
            if ($public !== null) {
                $result['rows'] = ['public' => $public];
                if ($public === 0) {
                    $entity = substr((string) strrchr('\\' . $bound['entity'], '\\'), 1);
                    $result['guidance'] = "The screen is declared and its page is served, but «{$entity}» has no public row yet: the page says there is "
                        . "nothing to read. Leave the rows this work is born with by calling entity:seed (entity: {$entity}, rows: [{…}]) — "
                        . 'not in a plugin\'s boot(), a seeder class or a sequence.';
                }
            }

            $result['evidence'] = [
                'predicate' => 'served',
                'subject' => $result['screen'],
                'servedAt' => $result['servedAt'],
            ];
        }

        return $result;
    }

    /** The readings this house lends, or null when it lends none (greenhouse decisions/0484). */
    private function houseReadings(): ?HouseReadings
    {
        return $this->readings === null ? null : ($this->readings)();
    }

    /**
     * A value of a word input's type that stands in for what a reading fills, so the word compiles at
     * declaration without reading anything (greenhouse decisions/0484).
     */
    private static function standIn(string $type): mixed
    {
        return match ($type) {
            'integer' => 0,
            'number' => 0,
            'boolean' => false,
            default => '',
        };
    }

    /**
     * The props a type's contract declares, read from the live registry — or, with no registry, the
     * default table's `rows`/`columns`, the one shape a standalone caller can rely on.
     *
     * @return array<string, mixed>
     */
    private function propsSchemaOf(?ScreenComponents $registry, string $type): array
    {
        if ($registry === null) {
            return $type === ScreenStore::DEFAULT_TYPE ? ['rows' => [], 'columns' => []] : [];
        }

        return $registry->has($type) ? $registry->get($type)::contract()->propsSchema : [];
    }

    /**
     * Observe a declared screen in the house and, only on a 200, declare it served HERE
     * (greenhouse decisions/0466).
     *
     * The verb the chain was missing: declared → rehearsed (served@trial) → promoted → observed in the
     * house (served@house). It is read-only, so it never runs in a trial — what it sees is the house. The
     * receipt says so (`environment: house`); nothing is inherited from the trial that produced the
     * screen, and a judge closes a screen claim on this and not on a copy.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function observe(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($this->store->screen($name) === null) {
            return ['ok' => false, 'error' => "this house has no declared screen «{$name}»", 'screens' => array_column($this->store->catalogue(), 'name')];
        }
        // THE HOUSE, NOT WHOEVER ASKS (greenhouse evidence/1109): a leg that scaffolded, registered and declared a
        // screen booted before any of it existed, and its own process answered 422 for a page a browser was served.
        $status = $this->observe !== null ? ($this->observe)($name) : null;
        $status ??= $this->serve !== null ? ($this->serve)($name) : null;
        $servedAt = '/live/page?component=' . $name;
        if ($status !== 200) {
            return [
                'ok' => false,
                'screen' => $name,
                'status' => $status,
                'error' => $status === null
                    ? 'the page cannot be requested here, so nothing was observed'
                    : "its page answered HTTP {$status} in this house; open {$servedAt} to see why",
            ];
        }

        return [
            'ok' => true,
            'screen' => $name,
            'status' => 200,
            'servedAt' => $servedAt,
            'evidence' => [
                'predicate' => 'served',
                'subject' => $name,
                'servedAt' => $servedAt,
                'environment' => ['kind' => 'house'],
            ],
        ];
    }

    /**
     * Forget a declared screen, and — the symmetric half of {@see declare()} — carry an INVALIDATION
     * receipt when it succeeds (greenhouse decisions/0187). Where declare declares the served
     * predicate for its subject, forget declares that same predicate no longer holds: the anti-receipt
     * that a later reader derives freshness from. It rides the `session.tool_called` fact this call
     * already leaves, so the standing served receipt of the screen goes stale with no field the
     * producer sets to say so. A failed forget revoked nothing and so declares nothing.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function forget(array $input): array
    {
        $result = $this->store->forget((string) ($input['name'] ?? ''));

        if (($result['ok'] ?? false) === true && \is_string($result['forgotten'] ?? null)) {
            $result['evidence'] = [
                'predicate' => 'served',
                'subject' => $result['forgotten'],
                'invalidates' => true,
            ];
        }

        return $result;
    }
}
