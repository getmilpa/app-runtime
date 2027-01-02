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

namespace Milpa\AppRuntime\Support;

use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * Lo que esta app puede hacer, lo que le falta, y quién lo aporta.
 *
 * ── EL CONTRATO, Y POR QUÉ ES TAN CHICO ─────────────────────────────────────────────────────────
 *
 * Cada paquete que puede entrar a una app Milpa **se anuncia solo**, en su propio `composer.json`:
 *
 * ```json
 * "extra": { "milpa": { "capability": {
 *     "id":       "agent",
 *     "title":    "Sesiones que sobreviven al proceso",
 *     "unlocks":  ["coa chat", "agent:sessions"],
 *     "provides": ["agent.sessions"],
 *     "briefing": "Esta app guarda sesiones de agente: puedes pausarte y pedir permiso."
 * } } }
 * ```
 *
 * Cinco campos y ninguno de más. La primera versión de esto era una **lista escrita a mano dentro del
 * framework**, y ése era exactamente el defecto: un paquete nuevo no podía anunciarse sin que alguien
 * editara el framework, y nadie podía decir «yo también sé guardar sesiones». Un sistema acoplable por
 * naturaleza no puede tener el registro de lo acoplable dentro del acoplador.
 *
 * ── `provides` ES EL CAMPO QUE CONTESTA «¿Y SI QUIERO POSTGRES?» ────────────────────────────────
 *
 * El `id` dice **quién es**; `provides` dice **qué puerto llena**. `milpa/agent` llena
 * `agent.sessions` guardando en archivo; un `milpa/agent-postgres` que declarara el mismo puerto
 * sería una alternativa **nombrable**: `coa capabilities` mostraría los dos y cuál está puesto.
 *
 * Lo que este contrato **no** hace es elegir entre ellos. Elegir es cardinalidad, y ADR-0037 dejó
 * escrito que en este sistema **nadie está decidiendo la cardinalidad de una capacidad** — inventar
 * aquí una regla de desempate sería legislar sobre una pregunta abierta, en el archivo equivocado.
 * Hoy la elección la hace la app registrando el servicio en su contenedor, que es el mecanismo que ya
 * existe y ya funciona. Este contrato la vuelve **visible**; no la resuelve.
 *
 * ── POR QUÉ `installed.json` Y NO UNA SONDA DE CLASE ────────────────────────────────────────────
 *
 * La versión anterior preguntaba `class_exists()` contra una clase elegida como representante de cada
 * capacidad, y tenía dos defectos: la clase la elegía una persona —tres de cinco tenían el namespace
 * equivocado al escribirlas— y `class_exists` contesta `false` para una interfaz, así que una guarda
 * escrita con la función equivocada escondía una capacidad **instalada**.
 *
 * `vendor/composer/installed.json` no tiene ninguno de los dos problemas: es lo que Composer
 * efectivamente puso, lo escribe Composer y no una persona, y responde por paquete y no por un
 * símbolo que alguien nombró de memoria.
 *
 * ── LO QUE NO HACE ──────────────────────────────────────────────────────────────────────────────
 *
 * Listing capabilities never changes dependencies. The explicit enable operation applies
 * the house's policy and hands the request to {@see CapabilityInstaller} for execution.
 * A dry run reports the command or the pending declarations without applying them.
 */
final class Capabilities
{
    /** @var array<string, array{string, string}> Package to its id and offline title. */
    private const array KNOWN_CAPABILITIES = [
        'milpa/admin' => ['admin', 'The admin panel: the house gets a web interface a human can use'],
        'milpa/agent' => ['agent', 'Sessions that outlive the process: plan, todos and permissions'],
        'milpa/agent-workspace' => ['agent-workspace', 'The room where a human meets the agent, inside the panel'],
        'milpa/ai-gateway' => ['agent-runs', 'Let the agent RUN: a model on the other side'],
        'milpa/auth' => ['identity', 'Identity: turns a Bearer into an actor with scopes'],
        'milpa/cache-config' => ['cache-config', 'PSR-16 and PSR-6 cache adapters over swappable backends plus fail-closed typed config schema validation'],
        'milpa/data' => ['persistence', 'Persistence with four backends'],
        'milpa/devtools' => ['devtools', 'Scaffolding and diagnosis: make, validate, doctor'],
        'milpa/filtered-queries' => ['filtered-queries', 'Zero-ORM filtered queries, sorting, pagination, and natural-key uniqueness over milpa/data'],
        'milpa/form-sessions' => ['form-sessions', 'Server-side multi-step forms with one-use confirmation'],
        'milpa/forms' => ['forms', 'Opt-in web form binding, XSS-escaped HTML rendering, CSRF integration, and localized validation over Operation schemas'],
        'milpa/http-egress' => ['http-egress', 'Validate HTTP destinations and bound each response'],
        'milpa/idempotency-receipts' => ['idempotency-receipts', 'Reserve a scoped HTTP request and replay a matching response'],
        'milpa/jobs' => ['jobs', 'Durable versioned JobEnvelope, idempotency ledger, retry/backoff policy, dead-letter queue, and supervisor-driven worker steps'],
        'milpa/mcp-server' => ['mcp', 'The operations, exposed to an MCP client'],
        'milpa/openapi' => ['openapi', 'OpenAPI 3.1 and JSON Schema synthesis with drift detection over explicitly exposed Operations and Routes'],
        'milpa/phpstan-rules' => ['phpstan-rules', 'Static PHPStan rules for Operations, effect profiles, authority, plugins, and routes without app boot'],
        'milpa/psr14-bridge' => ['psr14-bridge', 'Explicit PSR-14 EventDispatcherInterface and ListenerProviderInterface bridge with zero double-dispatch'],
        'milpa/request-scope' => ['request-scope', 'Per-request and per-job multi-tenant context isolation, PSR-11 scoped services, immutable identity, and guaranteed finally reset for persistent workers'],
        'milpa/roadrunner' => ['roadrunner', 'Opt-in RoadRunner PSR-7 and PSR-15 persistent worker loop over milpa/request-scope with fail-closed staleness recycling'],
        'milpa/sql' => ['sql', 'Opt-in transactional SQL connection and versioned schema migrations over PDO with zero ORM magic'],
        'milpa/state-machine' => ['state-machine', 'Zero-ORM declarative state machine and filtered state queries over milpa/data'],
        'milpa/telemetry' => ['telemetry', 'Opt-in HTTP-to-Operation correlation, PSR-3 structured spans, credential redaction, and OTLP export'],
        'milpa/testing' => ['testing', 'Isolated PHPUnit contract fixtures and fluent HTTP, Operation, and Event assertions over real Kernel'],
        'milpa/web-search' => ['web-search', 'Search the web through a LAN SearXNG, governed as a tool'],
        'milpa/web-security' => ['web-security', 'Composable PSR-15 CSRF, session cookie hardening, and injected-store rate limiting with zero state on unopted routes'],
        'milpa/webhooks' => ['webhooks', 'Verify signed webhook deliveries before the handler runs'],
    ];

    /**
     * The governed door, written ONCE so every surface says the same thing.
     *
     * A house that offers `composer require` beside `capabilities:enable` has taught two ways to do
     * one thing and only governed one of them (greenhouse decisions/0241). Callers append the package
     * and the authorisation the surface needs.
     */
    public const ENABLE_COMMAND = self::CLI . 'capabilities:enable ';

    /**
     * HOW THIS APP'S CLI IS INVOKED — `php bin/coa `, and never a bare `coa`.
     *
     * 🚨 IT IS A CONSTANT BECAUSE IT WAS WRONG IN SIXTEEN PLACES AT ONCE.
     *
     * `coa` is not on PATH after `composer create-project`: Composer does not link the ROOT package's
     * `bin`, so `vendor/bin/` holds php-cs-fixer, phpstan and phpunit and no `coa`. Measured in a
     * clean shell at an app root — `coa capabilities:refresh` answers
     * «bash: coa: command not found», exit 127, while `php bin/coa list` exits 0.
     *
     * Every command this package handed a human to type began with that bare `coa`: fifteen of them
     * on the first screen of a newborn app, which is the screen the framework's welcome page now
     * points at with a heading that reads «Start here». The door opened onto a wall.
     *
     * The house already knew the right form and used it in two HTML renderers ({@see
     * \Milpa\AppRuntime\Board\BoardHtmlRenderer}, {@see \Milpa\AppRuntime\Web\BoardPage}) — so it
     * had two vocabularies for one act and shipped the one that does not run
     * (greenhouse decisions/0305).
     *
     * NOT the program's NAME. `coa doctor · 3 plugin(s) declared` and the TUI's `coa · agent` title
     * are labels, and they stay: a banner is not something anybody types.
     */
    public const string CLI = 'php bin/coa ';

    /**
     * Where the process that serves this house declares how a person reaches its terminal (greenhouse evidence/1091, E5).
     *
     * The Desktop runs the house in a container, so every line the house printed — the seat's `identity:accept`, the
     * hints to continue or to answer — ran only after the person prepended `docker exec milpa-desktop-backend`. The
     * house cannot know it is in a container; the process that serves it does, as it is the one that knows the origin
     * a passkey sees (greenhouse decisions/0534). It says `docker exec -it milpa-desktop-backend` here, and every
     * command to type is built from {@see self::cli()}.
     */
    public const string CLI_PREFIX_ENV = 'MILPA_CLI_PREFIX';

    /**
     * The CLI as a person types it to reach THIS house: {@see self::CLI}, after the way in the serving process declared.
     *
     * Undeclared, it is `php bin/coa ` as it always was. A declared value that would make the printed line do something
     * else — a line break, a control character, `;`, `&`, `|`, a backtick, `$`, a redirection — or one longer than 200
     * characters is not a way in, and the plain command is printed: the line a person copies never runs more than the
     * command it names.
     */
    public static function cli(): string
    {
        $prefix = trim((string) getenv(self::CLI_PREFIX_ENV));

        return $prefix === '' || \strlen($prefix) > 200 || preg_match('/[\x00-\x1f\x7f;&|`$<>]/', $prefix) === 1
            ? self::CLI
            : $prefix . ' ' . self::CLI;
    }

    /**
     * What a package unlocks, as a person types it here — only when all of it is commands of this house.
     *
     * One that also unlocks an operation the runtime already carries (`agent:sessions`, `token:list`) registers none and
     * still has something new to list. And the package writes this text: a word, or a word and its open quote, is
     * repeated as advice; a second command, a flag that signs or a placeholder is not.
     *
     * @internal
     *
     * @param array<mixed> $unlocked
     *
     * @return list<string>
     */
    public static function commandsAmong(array $unlocked): array
    {
        $commands = [];
        foreach ($unlocked as $what) {
            if (!\is_string($what) || preg_match('/^' . preg_quote(self::CLI, '/') . '([a-z][a-z0-9:-]*(?: "…")?)$/D', $what, $typed) !== 1) {
                return [];
            }
            $commands[] = self::cli() . $typed[1];
        }

        return $commands;
    }

    /** The governed door as a person types it here: {@see self::ENABLE_COMMAND} after the declared way in ({@see self::cli()}). */
    public static function enableCommand(): string
    {
        return self::cli() . 'capabilities:enable ';
    }

    /**
     * The capability id each known opt-in declares once installed — so `capabilities:enable identity`
     * resolves to `milpa/auth` BEFORE the package is there to say so itself. Read from each package's own
     * manifest (`extra.milpa.capability.id`) and pinned here; a mismatch on arrival is reported as a
     * promise mismatch, never hidden.
     *
     * This shares its floor with {@see knownOptIns()}. The separate lists drifted apart the day
     * the floor grew: three capabilities were invited by name and had no id, so the house offered the
     * panel and could not resolve `capabilities:enable admin` for it. A floor entry without an id is
     * an invitation nobody can accept by the name the catalogue prints, which is why the gate in the
     * greenhouse now checks both halves and the id against what the package declares
     * (greenhouse decisions/0247).
     *
     * @return array<string, string> package => id
     */
    public static function knownIds(): array
    {
        return array_map(static fn (array $row): string => $row[0], self::KNOWN_CAPABILITIES);
    }

    /**
     * The plugins THIS package owns that a capability switches on — declared in `config/plugins.php` by
     * `capabilities:enable` so the door opens without hand edits (greenhouse decisions/0216, point 7).
     *
     * `identity` brings the passkey door: {@see PasskeyPlugin} is app-runtime's own last mile over
     * milpa/auth, so the knowledge that it belongs to that capability lives here, with its owner.
     *
     * @return list<class-string>
     */
    public static function pluginsUnlockedBy(string $id): array
    {
        // THE HOST'S OWN PLUGINS, and this is the whole list on purpose.
        //
        // `identity` is delivered by `milpa/auth`, and the plugin that mounts its ceremony lives HERE,
        // in app-runtime — so no manifest of the delivering package could ever announce it. That is
        // what this arm is for and all it is for. Everything a package brings ITSELF is declared by
        // that package and read from its manifest ({@see pluginsDeclaredBy()}); this used to be the
        // only path, a hand-written list with one arm, which is exactly the acoplador defect ADR-0041
        // names and that this very class exists to end (greenhouse decisions/0241).
        return match ($id) {
            'identity' => [PasskeyPlugin::class],
            default => [],
        };
    }

    /**
     * The plugin classes a capability DECLARES in its own manifest — `extra.milpa.capability.plugins`.
     *
     * The sibling of `operations`, which this class already reads generically: a package that brings a
     * plugin announces it the same way it announces the operations it contributes, and no list here
     * has to grow for a third party to be able to mount a door.
     *
     * Only what the package declared, and only if it is real: a name that does not resolve, or resolves
     * to something that is not a plugin, is REFUSED and named. Installing a capability is not
     * authorising whatever it happens to ship (greenhouse decisions/0240, invariant 1: building grants
     * no authority), so this reads a declaration and verifies it — it never scans for candidates.
     *
     * @param array<string, mixed> $contract the delivered capability contract, from installed.json
     *
     * @return array{plugins: list<string>, refused: array<string, string>}
     */
    public static function pluginsDeclaredBy(array $contract): array
    {
        $plugins = $refused = [];
        foreach ((array) ($contract['plugins'] ?? []) as $candidate) {
            $class = \is_string($candidate) ? trim($candidate, " \\") : '';
            if ($class === '') {
                continue;
            }
            if (!class_exists($class)) {
                $refused[$class] = 'the class the manifest declares does not exist in what was installed';
            } elseif (!is_a($class, PluginInterface::class, true)) {
                $refused[$class] = 'the class the manifest declares is not a plugin';
            } else {
                $plugins[] = $class;
            }
        }

        return ['plugins' => $plugins, 'refused' => $refused];
    }

    /**
     * Lo que este piso conoce como posible, aunque no esté instalado.
     *
     * ── POR QUÉ SIGUE HABIENDO UNA LISTA, SI EL CONTRATO ES POR PAQUETE ─────────────────────────
     *
     * Porque un paquete **ausente** no puede anunciarse: su `composer.json` no está en el disco. El
     * contrato resuelve «qué aporta lo que SÍ está»; esta lista resuelve la otra mitad —«qué existe y
     * no está»— que es justo la que hace falta para saber que se puede crecer.
     *
     * Es deliberadamente sólo eso: **nombre y para qué**. Todo lo demás —qué desbloquea, qué puerto
     * llena, qué le dice al agente— lo declara el paquete cuando llega. Una app que instale un
     * paquete Milpa que este piso no conozca lo verá igual en `installed`, con lo que ese paquete diga
     * de sí mismo: esta lista no es una autorización, es una invitación.
     *
     * ── Y POR QUÉ ESTA LISTA TIENE FECHA DE CADUCIDAD ───────────────────────────────────────────
     *
     * Porque «un paquete ausente no puede anunciarse» es cierto **en el disco** y falso **en la red**:
     * Packagist publica el `composer.json` completo de cada versión, `extra.milpa.capability`
     * incluido. Verificado el 2026-08-03 contra `repo.packagist.org/p2/milpa/agent.json`: el
     * `unlocks` que aquí falta, ahí está.
     *
     * Desde ese día los paquetes que se anuncian declaran `"type": "milpa-capability"`, que es lo que
     * los vuelve descubribles **por lo que son y no por cómo se llaman** — antes había que adivinar
     * por el prefijo `milpa/`, lo que dejaba fuera a cualquier tercero, que es justo a quien un
     * sistema acoplable tiene que dejar entrar.
     *
     * ── LO QUE NO ENTRA, Y POR QUÉ ES PARTE DE LA REGLA ────────────────────────────────────────
     *
     * Un paquete que declara `abandoned` en su `composer.json` se queda fuera aunque se declare
     * capacidad. `milpa/desktop-app` es el caso: dice `abandoned: milpa/agent-workspace`, y ponerlo
     * aquí sería mandar a alguien a un callejón con la autoridad de una invitación de la casa.
     * Contando paquetes que se declaran capacidad, entra; leyendo lo que dicen de sí mismos, no.
     *
     * Esta lista sobrevive como el piso OFFLINE —un agente que no puede alcanzar la red igual tiene
     * que poder decir qué existe— y ese papel sí es legítimo. Lo que ya no debe hacer es ser la única
     * respuesta: cuando exista el índice derivado, ésta pasa a ser su caché con fecha declarada.
     *
     * @return array<string, string>
     */
    public static function knownOptIns(): array
    {
        return array_map(static fn (array $row): string => $row[1], self::KNOWN_CAPABILITIES);
    }

    /**
     * Known dev-only opt-in capabilities installed with `composer require --dev` so production
     * (`--no-dev`) deployments add zero kilobytes (greenhouse decisions/0649, evidence/1297).
     *
     * @return list<string>
     */
    public static function knownDevOnly(): array
    {
        return [
            'milpa/phpstan-rules',
            'milpa/testing',
        ];
    }

    /**
     * Whether `$package` belongs in `require-dev` rather than production `require`.
     *
     * @param array<string, mixed>|null $index
     */
    public static function isDevOnly(string $package, ?array $index = null): bool
    {
        return ($index['capabilities'][$package]['dev'] ?? false) === true || \in_array($package, self::knownDevOnly(), true);
    }

    /**
     * PHPStan extension NEON paths a capability contributes (relative to app root, under `vendor/`).
     *
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    public static function phpstanExtensionsFor(string $package, array $manifest): array
    {
        return CapabilityComposerManifest::phpstanExtensionsFor($package, $manifest);
    }

    /**
     * Idempotently includes static-analysis NEON extensions in the app's `phpstan.neon` when that file exists.
     *
     * Never invents `phpstan.neon` when the house does not carry one, and never duplicates an entry already included.
     *
     * @param list<string> $extensions relative `vendor/.../*.neon` paths
     *
     * @return list<string> the extensions newly written
     */
    public static function registerPhpstanExtensions(string $root, array $extensions): array
    {
        return CapabilityComposerManifest::registerPhpstanExtensions($root, $extensions);
    }

    /**
     * La raíz de la APP en la que este paquete está instalado — pública porque todo el paquete la necesita.
     *
     * ── POR QUÉ NO SE DEDUCE DE `__DIR__` A SECAS ───────────────────────────────────────────────
     *
     * Porque esta clase vivía DENTRO de la app —era `src/Support/Capabilities.php`— y `dirname(__DIR__,
     * 2)` daba la raíz. Al mudarse a un paquete, esa misma cuenta da la raíz del PAQUETE, y desde ahí
     * `vendor/composer/installed.json` no existe: `capabilities` contestaba que la app no tenía nada
     * instalado, y `coa doctor` respondía «las dev tools no están» con las dev tools puestas.
     *
     * Lo cazó la suite del framework al mudar el archivo. Es la clase de defecto que una mudanza
     * fabrica sin tocar una línea de lógica: **el código no cambió, cambió dónde vive.**
     *
     * Se sube hasta encontrar `vendor/composer/installed.json`, que es el marcador de «aquí vive una
     * app instalada» — funciona igual con el paquete en `vendor/milpa/app-runtime/src/` que con el
     * monorepo por rutas. Si no aparece, se cae al comportamiento de antes en vez de inventar una
     * raíz: una respuesta vacía es honesta, una raíz adivinada no.
     */
    public static function raizDeLaApp(): string
    {
        // SE LE PREGUNTA A COMPOSER, que es quien lo sabe. Subir directorios buscando un `vendor/`
        // parece equivalente y no lo es: en un monorepo por rutas, este paquete tiene su PROPIO
        // `vendor/`, así que la búsqueda se detiene en él y contesta la raíz equivocada — probado.
        //
        // `InstalledVersions` describe el autoloader que está corriendo, o sea la app de verdad.
        if (class_exists(\Composer\InstalledVersions::class)) {
            $raiz = \Composer\InstalledVersions::getRootPackage()['install_path'];
            if (is_dir($raiz)) {
                return rtrim($raiz, '/');
            }
        }

        return \dirname(__DIR__, 2);
    }

    /**
     * Lo que cada paquete instalado declara de sí mismo.
     *
     * @param null|string $vendor la raíz del vendor; se deduce si no se dice
     *
     * @return array<string, array<string, mixed>> por nombre de paquete
     */
    public static function declaredBy(?string $vendor = null): array
    {
        $declared = array_filter(array_map(self::contract(...), self::installedPackages($vendor ?? self::raizDeLaApp() . '/vendor')));
        ksort($declared);

        return $declared;
    }

    /**
     * Read the capability contract of a single Composer record, installed or locked.
     *
     * @param array<string, mixed> $package
     *
     * @return array<string, mixed>|null
     */
    public static function contract(array $package): ?array
    {
        $cap = $package['extra']['milpa']['capability'] ?? null;

        return \is_array($cap) && \is_string($cap['id'] ?? null) ? $cap : null;
    }

    /**
     * Read installed records keyed by package, including dependencies without a capability.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function installedPackages(string $vendor): array
    {
        $packages = CapabilityComposerManifest::read($vendor . '/composer/installed.json')['packages'] ?? [];

        return array_column(array_filter(\is_array($packages) ? $packages : [], static fn ($p): bool => \is_string($p['name'] ?? null)), null, 'name');
    }

    /**
     * The providers and plugins a capability's manifest names that this app does NOT declare yet.
     *
     * INSTALLED IS NOT WIRED. `composer require` lands the code; it does not write the provider into
     * `config/operations.php` nor the plugin into `config/plugins.php` — only this class does, on
     * enable. So a package that arrived by composer, or whose declaration somebody removed, is present
     * and unusable at once: its operations are simply absent from the catalogue. Measured on cattle
     * (greenhouse evidence/0993): `make` did not exist as an operation, and a recipe that required
     * `milpa/devtools` skipped enabling it because the package was installed.
     *
     * Pure: it reads, never writes. The same declaration lists as the writers ({@see CapabilityList}),
     * so «is it declared» cannot be answered two ways.
     *
     * @param array<string, mixed> $manifest the package's `extra.milpa.capability`
     *
     * @return list<string> the classes still to declare, operations first — and `passkey.rpId` when the
     *                      manifest is identity's and config/app.php does not declare it yet, or
     *                      `passkey.origins` when it declares the id without them (a house from before 0.201)
     */
    public static function unwired(string $root, array $manifest, ?string $package = null): array
    {
        $root = rtrim($root, '/');
        $missing = [];
        foreach (array_filter([
            '/config/operations.php' => CapabilityRequirementPlanner::providersFor($manifest),
            '/config/plugins.php' => CapabilityRequirementPlanner::pluginsFor($manifest),
            '/phpstan.neon' => $package === null ? [] : self::phpstanExtensionsFor($package, $manifest),
        ]) as $file => $names) {
            // A batch needs a real provider list. PHPStan stays optional in a house without it.
            $exists = is_file($root . $file);
            if ($exists || ($package !== null && $file !== '/phpstan.neon')) {
                $source = $exists ? (string) file_get_contents($root . $file) : '';
                array_push($missing, ...($file === '/phpstan.neon'
                    ? CapabilityComposerManifest::missingExtensions($source, $names)
                    : (CapabilityList::read($source)?->missing($names) ?? $names)));
            }
        }
        $party = CapabilityRelyingParty::missing($root, $manifest);

        return $party === null ? $missing : [...$missing, $party];
    }

    /**
     * Declare a third-party capability's operation providers in `config/operations.php`, so its
     * operations project after install. Idempotent — a provider already declared is left alone.
     *
     * @param list<string> $classes the CommandProvider class-strings the capability names
     *
     * @return list<string> the providers newly written (already-present ones are skipped)
     */
    public static function registerOperations(string $root, array $classes): array
    {
        return self::registerInConfigList($root, 'config/operations.php', $classes);
    }

    /**
     * Declares plugin classes in `config/plugins.php` — the same insertion `registerOperations()` makes,
     * on the other list. A class already named there is left alone; a file that is not there is not invented.
     *
     * @param list<string> $classes
     *
     * @return list<string> the classes actually written
     */
    public static function registerPlugins(string $root, array $classes): array
    {
        return self::registerInConfigList($root, 'config/plugins.php', $classes);
    }

    /**
     * Idempotently appends `::class` entries into a `config/*.php` array file.
     *
     * @param list<string> $classes
     *
     * @return list<string>
     */
    private static function registerInConfigList(string $root, string $relativeFile, array $classes): array
    {
        $file = rtrim($root, '/') . '/' . $relativeFile;
        $list = is_file($file) ? CapabilityList::read((string) file_get_contents($file)) : null;
        $names = array_map(static fn (string $class): string => trim($class, " \\"), $classes);
        $written = $list?->missing(array_values(array_diff(array_unique($names), ['']))) ?? [];
        if ($list !== null && $written !== []) {
            file_put_contents($file, $list->append($written));
        }

        return $written;
    }

    /**
     * The capabilities `$package` requires that are installed — its `require` graph in `installed.json`, followed
     * through every installed package, keeping those that declare a capability. `$package` itself is not one.
     *
     * @return array<string, array<string, mixed>> package => its `extra.milpa.capability`
     */
    public static function requiredCapabilities(string $package, ?string $vendor = null): array
    {
        return CapabilityRequirementPlanner::requiredCapabilities($package, $vendor ?? self::raizDeLaApp() . '/vendor');
    }

    /**
     * The origins a relying party gets when the house declares them (`http://localhost:8000` for localhost,
     * `https://<id>` otherwise).
     *
     * @return list<string>
     */
    public static function originsFor(string $rpId): array
    {
        return CapabilityRelyingParty::originsFor($rpId);
    }

    /**
     * Declares `passkey.rpId` and `passkey.origins` in `config/app.php` when absent and verifies the
     * declaration loads back cleanly (greenhouse decisions/0533).
     *
     * @return array{rpId: string, written: bool, file: string, origins?: list<string>, error?: string}|null `null` when the app has no config/app.php
     */
    public static function declareRelyingParty(string $root, string $rpId = 'localhost'): ?array
    {
        return CapabilityRelyingParty::declare($root, $rpId);
    }

    /**
     * The scopes a capability declares its OPERATOR needs — `extra.milpa.capability.operator_scopes`
     * (greenhouse decisions/0498). What a human who uses it must hold, declared by the package that knows,
     * never typed by whoever asks.
     *
     * @param array<string, mixed> $manifest the package's `extra.milpa.capability`
     *
     * @return list<string>
     */
    public static function operatorScopesOf(array $manifest): array
    {
        $scopes = $manifest['operator_scopes'] ?? [];

        $names = \is_array($scopes) ? array_filter($scopes, static fn (mixed $scope): bool => \is_string($scope) && trim($scope) !== '') : [];

        return array_values(array_unique(array_map('trim', $names)));
    }

    /**
     * Every operator scope the installed capabilities declare, in one list.
     *
     * @return list<string>
     */
    public static function operatorScopes(?string $vendor = null): array
    {
        $lists = array_map(self::operatorScopesOf(...), self::declaredBy($vendor));

        return array_values(array_unique(array_merge(...array_values($lists))));
    }

    /** ¿Está puesta esta capacidad, por su `id`? */
    public static function installed(string $id, ?string $vendor = null): bool
    {
        return \in_array($id, array_column(self::declaredBy($vendor), 'id'), true);
    }

    /**
     * Lo que el agente sabe de esta app **por lo que la app trae puesto**.
     *
     * Es la otra mitad del contrato y la razón por la que `briefing` existe: un paquete no sólo agrega
     * operaciones, agrega **contexto**. Sin esto el agente tendría que deducir de la lista de
     * herramientas qué clase de app opera, y deducir es una decisión más — lo que este programa lleva
     * cuatro tandas midiendo que cuesta.
     *
     * @return list<string>
     */
    public static function briefing(?string $vendor = null): array
    {
        $lines = array_map('trim', array_filter(array_column(self::declaredBy($vendor), 'briefing'), 'is_string'));
        sort($lines);

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * Partition installed capability briefings into wired (whose operations are live) vs unwired
     * (installed in Composer, pending declarations via `capabilities:enable`).
     *
     * @return array{wired: list<string>, unwired: list<array{package: string, title: string, unlocks: list<string>, missing: list<string>}>}
     */
    public static function briefingsByWiring(?string $vendor = null): array
    {
        return CapabilityCatalogue::briefingsByWiring($vendor);
    }

    /**
     * Qué puertos están llenos y por quién.
     *
     * Dos paquetes en el mismo puerto **no es un error aquí**: es exactamente lo que hay que poder
     * ver. Quién gana lo decide la app al registrar el servicio, y ADR-0037 dice por qué este archivo
     * no es el lugar para decidirlo.
     *
     * @return array<string, list<string>> puerto → paquetes que lo llenan
     */
    public static function ports(?string $vendor = null): array
    {
        $ports = [];
        foreach (self::declaredBy($vendor) as $package => $cap) {
            foreach (\is_array($cap['provides'] ?? null) ? array_filter($cap['provides'], 'is_string') : [] as $port) {
                $ports[$port][] = $package;
            }
        }
        ksort($ports);

        return $ports;
    }

    /**
     * El estado completo: lo puesto, lo que falta, y los puertos.
     *
     * ── THE RANK OF AUTHORITIES, EXECUTED ───────────────────────────────────────────────────────
     *
     * Three places answer «what exists», and unranked they diverge on the case nobody tested:
     * `installed.json` (what IS) outranks the derived index (what EXISTS in the registry, DATED)
     * which outranks the offline floor. The answer SAYS which authority it used — a list whose
     * origin cannot be known is a list that cannot be corrected.
     *
     * With an index, `unlocks` and `version` arrive FILLED from what was published — the promise
     * that used to ship empty «until installed». The floor still adds whatever the index does not
     * carry: a smaller answer is honest, a silent one is not.
     *
     * @param null|array<string, mixed> $index the derived artifact; `null` means «there is none»
     *                                         and the floor answers — whoever holds one passes it
     *                                         (the operation passes {@see CapabilityIndex::read()})
     *
     * @return array{installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, verified: bool, derived_at?: string, age_seconds?: int, index_source?: string, registry?: string, signature?: array<string, string>, key_id?: string, fallback_reason?: string, hint?: string, grow?: string}
     */
    public static function state(?string $vendor = null, ?array $index = null): array
    {
        return CapabilityCatalogue::state($vendor, $index);
    }

    /**
     * La respuesta completa, armada.
     *
     * Vive aquí y no en la operación por una razón concreta: la operación no puede recibir el vendor
     * —`Support\Operations::declared()` construye un proveedor con el contenedor en cuanto tiene UN
     * parámetro, así que un parámetro «sólo para pruebas» recibiría el contenedor en producción—, y
     * una rama que sólo corre cuando falta algo no se ejercitaría nunca en una app completa. Aquí sí,
     * y el proveedor queda como debe: una declaración de una línea.
     *
     * 🚨 IT DECLARED FIVE KEYS AND RETURNED SEVEN. `source` — where the offer list was read from,
     * with its date and whether an offline floor is showing through — and `complete` were both
     * absent from this annotation, so a consumer that trusted it would never read the provenance
     * this method goes to the trouble of computing, and one that read it anyway had to guard
     * against a key static analysis swore did not exist. Measured by execution against a booted
     * app (greenhouse decisions/0266).
     *
     * @return array{ok: bool, installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, verified: bool, derived_at?: string, age_seconds?: int, index_source?: string, registry?: string, signature?: array<string, string>, key_id?: string, fallback_reason?: string, hint?: string, grow?: string}
     */
    public static function answer(?string $vendor = null): array
    {
        return CapabilityCatalogue::answer($vendor);
    }

    /**
     * Turn one capability on: resolve it, run its command, and say what it unlocked.
     *
     * ── WHY THE RUNNER IS INJECTABLE ────────────────────────────────────────────────────────────
     *
     * Because the only honest way to test the failing half is to make it fail, and making `composer`
     * fail for real means either no network or a broken tree — neither of which a test should arrange.
     * The seam takes the command and returns `[exit code, output lines]`; production passes nothing
     * and gets `exec`.
     *
     * It is the same seam as `$vendor` in {@see self::declaredBy()}, for the same reason: what a test
     * cannot arrange, it injects — and what it injects is named, not mocked behind a framework.
     *
     * @param null|callable(string, string=): array{0: int, 1: list<string>} $runner      a stand-in composer; with the
     *                                                                                    house's witness it is also told the directory it runs in (the stage, decisions/0527)
     * @param null|array<string, mixed>                                      $index       the derived
     *                                                                                    artifact — the promise the delivery is compared against
     * @param null|string                                                    $vendorAfter the vendor after
     *                                                                                    the install; in production the same tree re-read
     * @param null|BootWitnessInterface                                      $witness     whether the house boots with
     *                                                                                    what is declared, asked before it is written (decisions/0515)
     *
     * @return array<string, mixed>
     */
    public static function install(
        string $pedido,
        ?string $vendor = null,
        ?callable $runner = null,
        bool $dryRun = false,
        ?array $index = null,
        ?string $vendorAfter = null,
        ?string $root = null,
        ?BootWitnessInterface $witness = null,
    ): array {
        $installer = new CapabilityInstaller($root ?? self::raizDeLaApp(), $vendor, $vendorAfter ?? $vendor, $index, $witness);

        $result = $installer->install(trim($pedido), $runner, $dryRun);

        return $result + CapabilityCatalogue::consulted($index)
            + CapabilityCatalogue::published($index['capabilities'][$result['capability'] ?? ''] ?? null);
    }

    /**
     * Enable an ordered set of package names under a single boot witness.
     *
     * @param list<string>                                            $packages
     * @param null|callable(string, string): array{int, list<string>} $runner
     *
     * @return array{ok: bool, composer_runs: int, capabilities_enabled: list<string>, locked_dev: list<string>, error?: string}
     */
    public static function installBatch(array $packages, string $root, ?callable $runner = null, ?HouseBootWitness $witness = null): array
    {
        $vendor = $root . '/vendor';

        return (new CapabilityInstaller($root, $vendor, $vendor, CapabilityIndex::read($root), $witness ?? new HouseBootWitness($root)))
            ->installBatch($packages, $runner);
    }

    /**
     * Suggest repairs independently of packages still available to install.
     *
     * @param list<array<string, mixed>> $faltantes
     * @param list<array<string, mixed>> $installed
     */
    public static function hintFor(array $faltantes, array $installed = []): ?string
    {
        $hints = array_filter([
            \in_array(false, array_column($installed, 'wired'), true)
                ? 'For installed packages with `wired: false`, check `unwired` and run the listed `enable_command` to register only the missing declarations without running Composer.'
                : null,
            $faltantes === [] ? null : 'Every `available` entry carries its `command`, ready to run.',
        ]);

        return $hints === [] ? null : implode(' ', $hints);
    }
}
