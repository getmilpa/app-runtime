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

use Milpa\Plugin\Contracts\BootWitnessInterface;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Attributes\PluginMetadata;
use Milpa\Interfaces\Plugin\PluginInterface;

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
 * **No instala.** Devuelve el `composer require` exacto y ahí se detiene. Que un agente pueda
 * describir cómo crecer una app es útil; que pueda cambiarle las dependencias sin que nadie lo
 * autorice pertenece a una política, no a una lista.
 */
final class Capabilities
{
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
        $prefix = getenv(self::CLI_PREFIX_ENV);
        if (!\is_string($prefix)) {
            return self::CLI;
        }
        $prefix = trim($prefix);
        if ($prefix === '' || \strlen($prefix) > 200 || preg_match('/[\x00-\x1f\x7f;&|`$<>]/', $prefix) === 1) {
            return self::CLI;
        }

        return $prefix . ' ' . self::CLI;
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
     * THIS LIST AND {@see knownOptIns()} ARE ONE FACT IN TWO PLACES, and they drifted apart the day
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
        return [
            'milpa/admin' => 'admin',
            'milpa/agent' => 'agent',
            'milpa/agent-workspace' => 'agent-workspace',
            'milpa/ai-gateway' => 'agent-runs',
            'milpa/auth' => 'identity',
            'milpa/cache-config' => 'cache-config',
            'milpa/data' => 'persistence',
            'milpa/devtools' => 'devtools',
            'milpa/filtered-queries' => 'filtered-queries',
            'milpa/forms' => 'forms',
            'milpa/jobs' => 'jobs',
            'milpa/mcp-server' => 'mcp',
            'milpa/openapi' => 'openapi',
            'milpa/phpstan-rules' => 'phpstan-rules',
            'milpa/psr14-bridge' => 'psr14-bridge',
            'milpa/request-scope' => 'request-scope',
            'milpa/roadrunner' => 'roadrunner',
            'milpa/sql' => 'sql',
            'milpa/state-machine' => 'state-machine',
            'milpa/telemetry' => 'telemetry',
            'milpa/testing' => 'testing',
            'milpa/web-search' => 'web-search',
            'milpa/web-security' => 'web-security',
        ];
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
        $plugins = [];
        $refused = [];
        foreach ((array) ($contract['plugins'] ?? []) as $class) {
            if (!\is_string($class) || trim($class, " \\") === '') {
                continue;
            }
            $class = trim($class, " \\");
            if (!class_exists($class)) {
                $refused[$class] = 'the class the manifest declares does not exist in what was installed';

                continue;
            }
            if (!is_a($class, PluginInterface::class, true)) {
                $refused[$class] = 'the class the manifest declares is not a plugin';

                continue;
            }
            $plugins[] = $class;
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
        return [
            // EL PANEL VA PRIMERO porque es la estación 2 del camino de un humano: instala el
            // framework, le pone el panel, y desde el navegador ya tiene interfaz. Faltaba, y la
            // ausencia no rompía nada — quien leía esta lista no tenía forma de saber que la casa
            // tenía un panel (greenhouse decisions/0247).
            'milpa/admin' => 'The admin panel: the house gets a web interface a human can use',
            'milpa/agent' => 'Sessions that outlive the process: plan, todos and permissions',
            'milpa/agent-workspace' => 'The room where a human meets the agent, inside the panel',
            'milpa/ai-gateway' => 'Let the agent RUN: a model on the other side',
            'milpa/auth' => 'Identity: turns a Bearer into an actor with scopes',
            'milpa/cache-config' => 'PSR-16 and PSR-6 cache adapters over swappable backends plus fail-closed typed config schema validation',
            'milpa/data' => 'Persistence with four backends',
            'milpa/devtools' => 'Scaffolding and diagnosis: make, validate, doctor',
            'milpa/filtered-queries' => 'Zero-ORM filtered queries, sorting, pagination, and natural-key uniqueness over milpa/data',
            'milpa/forms' => 'Opt-in web form binding, XSS-escaped HTML rendering, CSRF integration, and localized validation over Operation schemas',
            'milpa/jobs' => 'Durable versioned JobEnvelope, idempotency ledger, retry/backoff policy, dead-letter queue, and supervisor-driven worker steps',
            'milpa/mcp-server' => 'The operations, exposed to an MCP client',
            'milpa/openapi' => 'OpenAPI 3.1 and JSON Schema synthesis with drift detection over explicitly exposed Operations and Routes',
            'milpa/phpstan-rules' => 'Static PHPStan rules for Operations, effect profiles, authority, plugins, and routes without app boot',
            'milpa/psr14-bridge' => 'Explicit PSR-14 EventDispatcherInterface and ListenerProviderInterface bridge with zero double-dispatch',
            'milpa/request-scope' => 'Per-request and per-job state isolation, PSR-11 scoped services, immutable identity, and guaranteed finally reset for persistent workers',
            'milpa/roadrunner' => 'Opt-in RoadRunner PSR-7 and PSR-15 persistent worker loop over milpa/request-scope with fail-closed staleness recycling',
            'milpa/sql' => 'Opt-in transactional SQL connection and versioned schema migrations over PDO with zero ORM magic',
            'milpa/state-machine' => 'Zero-ORM declarative state machine and filtered state queries over milpa/data',
            'milpa/telemetry' => 'Opt-in HTTP-to-Operation correlation, PSR-3 structured spans, credential redaction, and OTLP export',
            'milpa/testing' => 'Isolated PHPUnit contract fixtures and fluent HTTP, Operation, and Event assertions over real Kernel',
            'milpa/web-search' => 'Search the web through a LAN SearXNG, governed as a tool',
            'milpa/web-security' => 'Composable PSR-15 CSRF, session cookie hardening, and injected-store rate limiting with zero state on unopted routes',
        ];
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
        if (($index['capabilities'][$package]['dev'] ?? false) === true) {
            return true;
        }

        return \in_array($package, self::knownDevOnly(), true);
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
        $declared = \is_array($manifest['phpstan_extensions'] ?? null)
            ? $manifest['phpstan_extensions']
            : ($package === 'milpa/phpstan-rules' ? ['vendor/milpa/phpstan-rules/extension.neon'] : []);

        $valid = [];
        foreach ($declared as $path) {
            if (!\is_string($path)) {
                continue;
            }
            $path = ltrim(trim($path), './');
            if ($path === '' || str_contains($path, '..') || !str_starts_with($path, 'vendor/') || !str_ends_with($path, '.neon')) {
                continue;
            }
            $valid[] = $path;
        }

        return array_values(array_unique($valid));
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
        if ($extensions === []) {
            return [];
        }

        $file = rtrim($root, '/') . '/phpstan.neon';
        if (!is_file($file)) {
            return [];
        }

        $src = (string) file_get_contents($file);
        $toAdd = [];
        foreach ($extensions as $ext) {
            if (!str_contains($src, $ext)) {
                $toAdd[] = $ext;
            }
        }
        if ($toAdd === []) {
            return [];
        }

        $lines = implode('', array_map(static fn (string $ext): string => "    - {$ext}\n", $toAdd));
        if (preg_match('/^includes:[ \t]*\r?\n/m', $src, $match, \PREG_OFFSET_CAPTURE) === 1) {
            $pos = $match[0][1] + \strlen($match[0][0]);
            $updated = substr($src, 0, $pos) . $lines . substr($src, $pos);
        } else {
            $updated = "includes:\n{$lines}\n" . $src;
        }

        file_put_contents($file, $updated);

        return $toAdd;
    }

    /**
     * Widens the caret Composer just wrote for a FIRST-PARTY package into the family's own form.
     *
     * `^0.3.1` becomes `>=0.3.1 <1.0` — the same shape `milpa/framework` uses for every dependency it
     * declares, and the shape `audit-stale-pins` audits between siblings. The floor of the range is
     * the version that just installed, so the record says what was actually verified.
     *
     * ── ONLY FIRST PARTY, AND THAT IS THE POINT ─────────────────────────────────────────────────
     *
     * Widening a range is an assertion — «I still work with every minor above this one» — and this
     * house can make it about its own family because it publishes it and audits it. Making it about
     * somebody else's package would be asserting a compatibility nobody verified, which is exactly
     * what the pin gate refuses to automate.
     *
     * Syncs `composer.lock`'s `content-hash` when a lockfile is present so `composer validate --strict`
     * stays green immediately after widening a first-party pin without re-resolving or touching any
     * locked package entry.
     *
     * @param string|null $root the app whose manifest to correct; this app's own when not given
     *
     * @return string|null the constraint now recorded, or null when nothing was changed
     */
    private static function widenFirstPartyPin(string $package, ?string $root = null): ?string
    {
        if (!str_starts_with($package, 'milpa/')) {
            return null;
        }

        $dir = $root ?? self::raizDeLaApp();
        $path = $dir . '/composer.json';
        $raw = is_file($path) ? (string) file_get_contents($path) : '';
        $manifest = json_decode($raw, true);

        if (!\is_array($manifest)) {
            return null;
        }

        $section = null;
        foreach (['require', 'require-dev'] as $candidate) {
            if (\is_array($manifest[$candidate] ?? null) && \array_key_exists($package, $manifest[$candidate])) {
                $section = $candidate;
                break;
            }
        }
        if ($section === null) {
            return null;
        }

        $current = $manifest[$section][$package] ?? null;

        // ONLY A CARET ON A 0.x, which is the one Composer writes and the only one that is a minor
        // ceiling. A range somebody chose on purpose is left exactly as they chose it.
        if (!\is_string($current) || preg_match('/\A\^0\.(\d+(?:\.\d+)*)\z/', $current, $m) !== 1) {
            return null;
        }

        $widened = '>=' . substr($current, 1) . ' <1.0';
        $manifest[$section][$package] = $widened;
        $encoded = json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        if ($encoded === false || file_put_contents($path, $encoded . "\n") === false) {
            return null;
        }

        self::syncComposerLockContentHash($dir, $manifest);

        return $widened;
    }

    /**
     * Updates only `"content-hash"` in `composer.lock` to match Composer's `Locker::getContentHash()`
     * over the updated `composer.json` manifest, leaving every package entry byte-identical.
     *
     * @param array<array-key, mixed> $manifest
     */
    private static function syncComposerLockContentHash(string $dir, array $manifest): void
    {
        $lockPath = $dir . '/composer.lock';
        if (!is_file($lockPath)) {
            return;
        }

        $lockRaw = file_get_contents($lockPath);
        if (!\is_string($lockRaw) || $lockRaw === '') {
            return;
        }

        $hash = self::composerContentHash($manifest);
        $updated = preg_replace(
            '/("content-hash"\s*:\s*")([a-f0-9]{32})(")/',
            '${1}' . $hash . '${3}',
            $lockRaw,
            1,
            $replaced,
        );

        if (\is_string($updated) && $replaced === 1 && $updated !== $lockRaw) {
            file_put_contents($lockPath, $updated);
        }
    }

    /**
     * Computes Composer's canonical `Locker::getContentHash()` digest from a decoded `composer.json`.
     *
     * @param array<array-key, mixed> $manifest
     */
    private static function composerContentHash(array $manifest): string
    {
        $relevantKeys = [
            'name' => true,
            'version' => true,
            'require' => true,
            'require-dev' => true,
            'conflict' => true,
            'replace' => true,
            'provide' => true,
            'minimum-stability' => true,
            'prefer-stable' => true,
            'repositories' => true,
            'extra' => true,
        ];

        $relevantContent = array_intersect_key($manifest, $relevantKeys);
        if (\is_array($manifest['config'] ?? null)) {
            if (\array_key_exists('platform', $manifest['config'])) {
                $relevantContent['config']['platform'] = $manifest['config']['platform'];
            }
            if (\array_key_exists('policy', $manifest['config'])) {
                $relevantContent['config']['policy'] = $manifest['config']['policy'];
            }
        }
        ksort($relevantContent);

        return hash('md5', json_encode($relevantContent, \JSON_THROW_ON_ERROR));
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
        $vendor ??= self::raizDeLaApp() . '/vendor';
        $archivo = $vendor . '/composer/installed.json';

        if (!is_file($archivo)) {
            // Sin `installed.json` no se adivina: un catálogo inventado enseñaría un camino que nadie
            // recorrió. Vacío significa «no lo pude saber».
            return [];
        }

        $json = json_decode((string) file_get_contents($archivo), true);
        $paquetes = \is_array($json) && \is_array($json['packages'] ?? null) ? $json['packages'] : [];

        $declarado = [];
        foreach ($paquetes as $paquete) {
            if (!\is_array($paquete) || !\is_string($paquete['name'] ?? null)) {
                continue;
            }
            $cap = $paquete['extra']['milpa']['capability'] ?? null;
            if (\is_array($cap) && \is_string($cap['id'] ?? null)) {
                $declarado[$paquete['name']] = $cap;
            }
        }

        ksort($declarado);

        return $declarado;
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
     * Pure: it reads, never writes. The same presence rule as the two writers ({@see self::names()}),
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
        foreach ([
            [$root . '/config/operations.php', self::providersFor($manifest)],
            [$root . '/config/plugins.php', self::pluginsFor($manifest)],
        ] as [$file, $classes]) {
            // A list file that is not there is not invented — and not reported as missing either,
            // which is the writers' rule too: nothing can be declared into a file that does not exist.
            if (!is_file($file)) {
                continue;
            }
            $src = (string) file_get_contents($file);
            foreach ($classes as $class) {
                if (!self::names($src, $class)) {
                    $missing[] = $class;
                }
            }
        }

        $phpstanFile = $root . '/phpstan.neon';
        if ($package !== null && is_file($phpstanFile)) {
            $neon = (string) file_get_contents($phpstanFile);
            foreach (self::phpstanExtensionsFor($package, $manifest) as $ext) {
                if (!str_contains($neon, $ext)) {
                    $missing[] = $ext;
                }
            }
        }

        // THE DOOR'S RELYING PARTY is declared by the same enable (greenhouse evidence/1041): identity with
        // its plugin named and no `passkey.rpId` is a door that does not open, not a wired capability. An id
        // without its origins is a declaration half made (greenhouse decisions/0533): the door boots on origins
        // derived in memory, and the enable writes them where the person reads config.
        $relyingParty = self::relyingPartyMissing($root, $manifest);
        if ($relyingParty !== null) {
            $missing[] = $relyingParty;
        }

        return $missing;
    }

    /**
     * What of identity's relying party is still to declare, or null: the manifest is identity's, the app has
     * a config/app.php to declare it in, and nothing there declares `passkey.rpId` — or it declares the id
     * and no `passkey.origins`. The same presence rule {@see self::declareRelyingParty()} writes by, so «is
     * it declared» has one answer.
     *
     * @param array<string, mixed> $manifest the package's `extra.milpa.capability`
     *
     * @return 'passkey.rpId'|'passkey.origins'|null
     */
    private static function relyingPartyMissing(string $root, array $manifest): ?string
    {
        if (($manifest['id'] ?? null) !== 'identity') {
            return null;
        }
        $file = rtrim($root, '/') . '/config/app.php';
        if (!is_file($file)) {
            return null;
        }
        $passkey = self::loadConfig($file)['passkey'] ?? null;
        $declared = \is_array($passkey) ? ($passkey['rpId'] ?? null) : null;
        if (!\is_string($declared) || $declared === '') {
            return 'passkey.rpId';
        }

        return ($passkey['origins'] ?? null) === null ? 'passkey.origins' : null;
    }

    /**
     * Whether requirements wired by this act include the door: a relying party or the passkey plugin written.
     *
     * @param list<array<string, mixed>> $wired
     */
    private static function wiresTheDoor(array $wired): bool
    {
        foreach ($wired as $entry) {
            if (($entry['relying_party']['written'] ?? false) === true
                || \in_array(PasskeyPlugin::class, (array) ($entry['plugins_declared'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a config list already names a class. The ONE rule — both writers and {@see self::unwired()}
     * ask it, so the answer to «is it declared» has a single author.
     */
    private static function names(string $source, string $class): bool
    {
        return str_contains($source, trim($class, " \\"));
    }

    /**
     * The operation providers a capability's manifest declares.
     *
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    private static function providersFor(array $manifest): array
    {
        return array_values(array_filter(
            (array) ($manifest['operations'] ?? []),
            static fn ($c): bool => \is_string($c) && trim($c, " \\") !== '',
        ));
    }

    /**
     * The plugins enabling a capability declares — the SAME list the fresh-install path writes, so
     * enabling something already installed and enabling it the first time end in the same app.
     *
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    private static function pluginsFor(array $manifest): array
    {
        $id = \is_string($manifest['id'] ?? null) ? $manifest['id'] : '';

        return array_values(array_unique([
            ...self::pluginsUnlockedBy($id),
            ...self::pluginsDeclaredBy($manifest)['plugins'],
        ]));
    }

    /**
     * Declare a third-party capability's operation providers in `config/operations.php`, so its
     * operations project after install. The app DECLARES what it runs (a versioned decision written
     * into config), it does NOT scan the vendor directory — the same law `config/plugins.php` lives
     * under (ADR-0044): what runs in an app is a decision that shows in a diff, not the result of a
     * scan. Idempotent — a provider already declared is left alone.
     *
     * @param list<string> $classes the CommandProvider class-strings the capability names
     *
     * @return list<string> the providers newly written (already-present ones are skipped)
     */
    public static function registerOperations(string $root, array $classes): array
    {
        $file = rtrim($root, '/') . '/config/operations.php';
        if (!is_file($file)) {
            return [];
        }

        $src = (string) file_get_contents($file);
        $escritas = [];
        foreach ($classes as $clase) {
            $clase = trim((string) $clase, " \\");
            if ($clase === '' || self::names($src, $clase)) {
                continue;
            }
            $pos = strrpos($src, '];');
            if ($pos === false) {
                continue;
            }
            $src = substr($src, 0, $pos) . '    \\' . $clase . "::class,\n" . substr($src, $pos);
            $escritas[] = $clase;
        }

        if ($escritas !== []) {
            file_put_contents($file, $src);
        }

        return $escritas;
    }

    /**
     * Run the writers of `config/*.php` only if the house boots with what they would write (greenhouse decisions/0515).
     *
     * The writers are rehearsed on a scratch copy of the three lists they touch — `config/operations.php`,
     * `config/plugins.php`, `config/app.php` — and the bytes they leave are what the witness boots a copy of the
     * house with. Nothing changing asks nothing. Without a witness the writers run as they always did.
     *
     * @template T of array<mixed>
     *
     * @param callable(string): T $declare the writers, given the root they write under
     *
     * @return array{0: T|array{}, 1: array{refused: ?string, said: array<string, mixed>}}
     */
    private static function declareIfItBoots(string $root, callable $declare, ?BootWitnessInterface $witness): array
    {
        // What lands on the LIVE house is recorded in the declaration ledger (decisions/0520); the rehearsal's copy
        // is not the house, and records nothing.
        $live = static fn (): array => DeclarationLedger::around($root, static fn (): array => $declare($root));
        if ($witness === null) {
            return [$live(), ['refused' => null, 'said' => []]];
        }
        $lists = DeclarationLedger::LISTS;
        $scratch = sys_get_temp_dir() . '/milpa-declare-' . bin2hex(random_bytes(6));
        mkdir($scratch . '/config', 0o777, true);
        $writes = [];
        try {
            foreach ($lists as $list) {
                if (is_file($root . '/' . $list)) {
                    copy($root . '/' . $list, $scratch . '/' . $list);
                }
            }
            $declare($scratch);
            foreach ($lists as $list) {
                $after = is_file($scratch . '/' . $list) ? (string) file_get_contents($scratch . '/' . $list) : null;
                if ($after !== null && $after !== (is_file($root . '/' . $list) ? file_get_contents($root . '/' . $list) : null)) {
                    $writes[$list] = $after;
                }
            }
        } finally {
            foreach ($lists as $list) {
                @unlink($scratch . '/' . $list);
            }
            @rmdir($scratch . '/config');
            @rmdir($scratch);
        }
        if ($writes === []) {
            return [$live(), ['refused' => null, 'said' => []]];
        }
        $report = [];
        $boot = $witness->writeIfItBoots($writes, static function () use (&$report, $live): void {
            $report = $live();
        });

        return [$report, $boot];
    }

    /**
     * Teaches the running autoloader the classes composer just installed under `$vendor`.
     *
     * The loader that booted this process keeps the maps it was born with; a fresh `ClassLoader` over the
     * rewritten `autoload_psr4.php` and `autoload_classmap.php` is prepended so what arrived resolves NOW,
     * not in the next process. Nothing to teach when the maps are absent.
     */
    private static function teachTheRunningLoader(string $vendor): void
    {
        if (! class_exists(\Composer\Autoload\ClassLoader::class)) {
            return;
        }
        $psr4 = is_file($vendor . '/composer/autoload_psr4.php') ? require $vendor . '/composer/autoload_psr4.php' : [];
        $classMap = is_file($vendor . '/composer/autoload_classmap.php') ? require $vendor . '/composer/autoload_classmap.php' : [];
        if (! \is_array($psr4) || ! \is_array($classMap) || ($psr4 === [] && $classMap === [])) {
            return;
        }
        $loader = new \Composer\Autoload\ClassLoader($vendor);
        foreach ($psr4 as $prefix => $paths) {
            $loader->setPsr4((string) $prefix, $paths);
        }
        $loader->addClassMap($classMap);
        $loader->register(true);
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
        $file = rtrim($root, '/') . '/config/plugins.php';
        if (!is_file($file)) {
            return [];
        }
        $src = (string) file_get_contents($file);
        $written = [];
        foreach ($classes as $class) {
            $class = trim($class, " \\");
            if ($class === '' || self::names($src, $class)) {
                continue;
            }
            $pos = strrpos($src, '];');
            if ($pos === false) {
                continue;
            }
            $src = substr($src, 0, $pos) . '    \\' . $class . "::class,\n" . substr($src, $pos);
            $written[] = $class;
        }
        if ($written !== []) {
            file_put_contents($file, $src);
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
        $vendor ??= self::raizDeLaApp() . '/vendor';
        $archivo = $vendor . '/composer/installed.json';
        $json = is_file($archivo) ? json_decode((string) file_get_contents($archivo), true) : null;
        $requires = [];
        foreach (\is_array($json) && \is_array($json['packages'] ?? null) ? $json['packages'] : [] as $paquete) {
            if (\is_array($paquete) && \is_string($paquete['name'] ?? null)) {
                $requires[$paquete['name']] = array_keys(\is_array($paquete['require'] ?? null) ? $paquete['require'] : []);
            }
        }
        $manifests = self::declaredBy($vendor);
        $seen = [$package => true];
        $queue = $requires[$package] ?? [];
        $found = [];
        while ($queue !== []) {
            $next = (string) array_shift($queue);
            if (isset($seen[$next]) || !isset($requires[$next])) {
                continue;
            }
            $seen[$next] = true;
            if (isset($manifests[$next])) {
                $found[$next] = $manifests[$next];
            }
            array_push($queue, ...$requires[$next]);
        }
        ksort($found);

        return $found;
    }

    /**
     * Which of what `$package` requires — installed and never declared — this act wires, and which it must not
     * (greenhouse decisions/0520, Rod 2026-09-29). `enable admin` on a house where `milpa/auth` landed by composer
     * used to wire the panel and leave the door it requires unwired: the invitation the act printed answered 404.
     *
     * A requirement is wired whole or not at all — half a door is worse than none — and only when the house can
     * tell: none of its plugins is switched off in `storage/plugins.json` (an explicit disable), and every config
     * file it would write is accounted for by {@see DeclarationLedger} (so an absent class was never declared, not
     * removed). When it cannot tell, it does not wire, and says why. Judged on the LIVE root, never on a rehearsal.
     *
     * @param list<string> $skip packages this act wires on its own
     *
     * @return array{wire: list<array{package: string, manifest: array<string, mixed>, pending: list<string>}>, not_wired: list<array{package: string, pending: list<string>, why: string}>}
     */
    private static function planRequirements(string $root, ?string $vendor, string $package, array $skip): array
    {
        $wire = [];
        $notWired = [];
        foreach (self::requiredCapabilities($package, $vendor) as $required => $manifest) {
            if (\in_array($required, $skip, true)) {
                continue;
            }
            $pending = self::unwired($root, $manifest);
            if ($pending === []) {
                continue;
            }
            $why = self::whyNotWire($root, $manifest, $pending);
            if ($why !== null) {
                $notWired[] = ['package' => $required, 'pending' => $pending, 'why' => $why];

                continue;
            }
            $wire[] = ['package' => $required, 'manifest' => $manifest, 'pending' => $pending];
        }

        return ['wire' => $wire, 'not_wired' => $notWired];
    }

    /**
     * Writes the requirements {@see self::planRequirements()} decided to wire, under `$at` — the rehearsal's copy or
     * the house itself — with the same writers a fresh enable uses.
     *
     * @param list<array{package: string, manifest: array<string, mixed>, pending: list<string>}> $wire
     *
     * @return list<array<string, mixed>>
     */
    private static function applyRequirements(string $at, array $wire): array
    {
        $wired = [];
        foreach ($wire as $requirement) {
            $entry = [
                'package' => $requirement['package'],
                'registered' => self::registerOperations($at, self::providersFor($requirement['manifest'])),
                'plugins_declared' => self::registerPlugins($at, self::pluginsFor($requirement['manifest'])),
            ];
            if (array_intersect(['passkey.rpId', 'passkey.origins'], $requirement['pending']) !== []) {
                $entry['relying_party'] = self::declareRelyingParty($at);
            }
            $wired[] = $entry;
        }

        return $wired;
    }

    /**
     * Why a requirement must NOT be wired, or null when the house can tell it was never declared.
     *
     * @param array<string, mixed> $manifest
     * @param list<string>         $pending  what {@see self::unwired()} found missing
     */
    private static function whyNotWire(string $root, array $manifest, array $pending): ?string
    {
        foreach (self::pluginsFor($manifest) as $class) {
            $name = self::pluginName($class);
            $record = $name === null ? null : self::registryRecord($root, $name);
            if ($record === false) {
                return 'storage/plugins.json could not be read, so an explicit disable cannot be ruled out';
            }
            if ($record !== null && ($record['enabled'] ?? true) === false) {
                return "explicitly disabled: plugin «{$name}» is off in storage/plugins.json";
            }
        }
        $providers = self::providersFor($manifest);
        foreach ($pending as $item) {
            $file = str_starts_with($item, 'passkey.') ? 'config/app.php'
                : (\in_array($item, $providers, true) ? 'config/operations.php' : 'config/plugins.php');
            if (!DeclarationLedger::accounted($root, $file)) {
                return "cannot tell never-declared from removed: {$file} was edited outside the house's declaration writers";
            }
        }

        return null;
    }

    /** A plugin's registry name — its `#[PluginMetadata(name:)]` — or null when the class cannot be read. */
    private static function pluginName(string $class): ?string
    {
        if (!class_exists($class)) {
            return null;
        }
        foreach ((new \ReflectionClass($class))->getAttributes(PluginMetadata::class) as $attribute) {
            $name = $attribute->newInstance()->name;

            return $name !== '' ? $name : null;
        }

        return null;
    }

    /**
     * The plugin registry's record for `$name`: null when it has none, false when the registry cannot be read.
     *
     * @return array<string, mixed>|false|null
     */
    private static function registryRecord(string $root, string $name): array|false|null
    {
        $file = rtrim($root, '/') . '/storage/plugins.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!\is_array($data)) {
            return false;
        }
        foreach (\is_array($data['plugins'] ?? null) ? $data['plugins'] : [] as $row) {
            if (\is_array($row) && ($row['name'] ?? null) === $name) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The origins a relying party gets when the house declares them: `localhost` gets the origin `php bin/coa
     * serve` answers on, `http://localhost:8000`; any other id gets `https://<id>`.
     *
     * ONE RULE (greenhouse decisions/0533): {@see self::declareRelyingParty()} writes by it, and the passkey
     * door holds a house that declared its id without origins — every house `capabilities:enable identity`
     * made before 0.201 — to exactly these, in memory, until they are written. Derived from the DECLARED id,
     * never from a request.
     *
     * @return list<string>
     */
    public static function originsFor(string $rpId): array
    {
        return [$rpId === 'localhost' ? 'http://localhost:8000' : 'https://' . $rpId];
    }

    /**
     * Declares `passkey.rpId` — and the `passkey.origins` it is held to — in `config/app.php` when nothing
     * declares it yet, and VERIFIES the
     * declaration by loading the file back: a write that did not land is reverted and reported, not
     * assumed. The value is written where the human edits config, with the lines that say who wrote it
     * and why — a declaration on disk, not a default in code.
     *
     * The origins go with the id because milpa/auth 0.11 checks every ceremony's origin
     * ({@see self::originsFor()}). A house that declares the id WITHOUT origins — what this writer wrote
     * before 0.201 — gets them completed in place, right after its `'rpId' => '…'`, and nothing else in the
     * file changes; an id the writer cannot find as a literal is left alone and the answer says what to write.
     *
     * @return array{rpId: string, written: bool, file: string, origins?: list<string>, error?: string}|null `null` when the app has no config/app.php
     */
    public static function declareRelyingParty(string $root, string $rpId = 'localhost'): ?array
    {
        $file = rtrim($root, '/') . '/config/app.php';
        if (!is_file($file)) {
            return null;
        }
        $current = self::loadConfig($file);
        $declared = $current['passkey']['rpId'] ?? null;
        if (\is_string($declared) && $declared !== '') {
            return ($current['passkey']['origins'] ?? null) === null
                ? self::completeOrigins($file, $current, $declared)
                : ['rpId' => $declared, 'written' => false, 'file' => 'config/app.php'];
        }
        $src = (string) file_get_contents($file);
        $pos = strrpos($src, '];');
        if ($pos === false) {
            return ['rpId' => '', 'written' => false, 'file' => 'config/app.php', 'error' => 'config/app.php does not end with the returned array; declare passkey.rpId by hand'];
        }
        $origins = self::originsFor($rpId);
        $block = "\n    // Declared by `capabilities:enable identity`: the relying-party id passkey assertions bind to, and\n"
            . "    // the exact origins a ceremony may come from. They must equal what the browser's address bar shows\n"
            . "    // (`php bin/coa serve` answers at http://localhost:8000). Change both to your domain before enrolling\n"
            . "    // anyone there.\n"
            . "    'passkey' => ['rpId' => " . var_export($rpId, true) . ", 'origins' => [" . var_export($origins[0], true) . "]],\n";
        file_put_contents($file, substr($src, 0, $pos) . $block . substr($src, $pos));

        $after = self::loadConfig($file);
        if (($after['passkey']['rpId'] ?? null) !== $rpId || ($after['passkey']['origins'] ?? null) !== $origins) {
            file_put_contents($file, $src);

            return ['rpId' => '', 'written' => false, 'file' => 'config/app.php', 'error' => 'the declaration did not load back from config/app.php, so it was reverted; declare passkey.rpId by hand'];
        }

        return ['rpId' => $rpId, 'written' => true, 'file' => 'config/app.php'];
    }

    /**
     * Writes `'origins' => [...]` right after the one `'rpId' => '<id>'` literal of config/app.php, and keeps
     * it only if the file loads back as exactly what it was plus those origins.
     *
     * @param array<string, mixed> $before config/app.php as it loads now
     *
     * @return array{rpId: string, written: bool, file: string, origins?: list<string>, error?: string}
     */
    private static function completeOrigins(string $file, array $before, string $rpId): array
    {
        $origins = self::originsFor($rpId);
        $line = "'origins' => [" . implode(', ', array_map(static fn (string $o): string => var_export($o, true), $origins)) . ']';
        $cannot = ['rpId' => $rpId, 'written' => false, 'file' => 'config/app.php',
            'error' => "passkey.origins could not be written beside passkey.rpId in config/app.php; add it by hand: {$line}"];

        $src = (string) file_get_contents($file);
        $literal = '/([\'"])rpId\1\s*=>\s*' . preg_quote(var_export($rpId, true), '/') . '/';
        if (preg_match_all($literal, $src, $found, \PREG_OFFSET_CAPTURE) !== 1) {
            return $cannot;
        }
        $at = $found[0][0][1] + \strlen($found[0][0][0]);
        file_put_contents($file, substr($src, 0, $at) . ', ' . $line . substr($src, $at));

        $expected = $before;
        $expected['passkey'] = [];
        foreach ((array) $before['passkey'] as $key => $value) {
            $expected['passkey'][$key] = $value;
            if ($key === 'rpId') {
                $expected['passkey']['origins'] = $origins;
            }
        }
        if (self::loadConfig($file) !== $expected) {
            file_put_contents($file, $src);

            return $cannot;
        }

        return ['rpId' => $rpId, 'written' => true, 'file' => 'config/app.php', 'origins' => $origins];
    }

    /** @return array<string, mixed> */
    private static function loadConfig(string $file): array
    {
        try {
            $loaded = (static fn (): mixed => include $file)();
        } catch (\Throwable) {
            return [];
        }

        return \is_array($loaded) ? $loaded : [];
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
        $scopes = [];
        foreach (\is_array($manifest['operator_scopes'] ?? null) ? $manifest['operator_scopes'] : [] as $scope) {
            if (\is_string($scope) && trim($scope) !== '') {
                $scopes[] = trim($scope);
            }
        }

        return array_values(array_unique($scopes));
    }

    /**
     * Every operator scope the installed capabilities declare, in one list.
     *
     * @return list<string>
     */
    public static function operatorScopes(?string $vendor = null): array
    {
        $scopes = [];
        foreach (self::declaredBy($vendor) as $manifest) {
            array_push($scopes, ...self::operatorScopesOf($manifest));
        }

        return array_values(array_unique($scopes));
    }

    /** ¿Está puesta esta capacidad, por su `id`? */
    public static function installed(string $id, ?string $vendor = null): bool
    {
        foreach (self::declaredBy($vendor) as $cap) {
            if (($cap['id'] ?? null) === $id) {
                return true;
            }
        }

        return false;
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
        $lineas = [];
        foreach (self::declaredBy($vendor) as $cap) {
            $linea = \is_string($cap['briefing'] ?? null) ? trim($cap['briefing']) : '';
            if ($linea !== '') {
                $lineas[] = $linea;
            }
        }
        sort($lineas);

        return $lineas;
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
        $puertos = [];
        foreach (self::declaredBy($vendor) as $paquete => $cap) {
            $provee = \is_array($cap['provides'] ?? null) ? $cap['provides'] : [];
            foreach ($provee as $puerto) {
                if (\is_string($puerto)) {
                    $puertos[$puerto][] = $paquete;
                }
            }
        }
        ksort($puertos);

        return $puertos;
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
     * @return array{installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, grow?: string}
     */
    public static function state(?string $vendor = null, ?array $index = null): array
    {
        $declarado = self::declaredBy($vendor);

        $puestas = [];
        foreach ($declarado as $package => $cap) {
            $row = [
                'id' => $cap['id'],
                'package' => $package,
                'title' => \is_string($cap['title'] ?? null) ? $cap['title'] : '',
                'unlocks' => \is_array($cap['unlocks'] ?? null) ? array_values($cap['unlocks']) : [],
                'provides' => \is_array($cap['provides'] ?? null) ? array_values($cap['provides']) : [],
            ];
            if (\is_string($cap['briefing'] ?? null) && $cap['briefing'] !== '') {
                $row['briefing'] = $cap['briefing'];
            }
            $puestas[] = $row;
        }

        $fromIndex = \is_array($index['capabilities'] ?? null) ? $index['capabilities'] : [];

        $faltantes = [];
        foreach ($fromIndex as $package => $cap) {
            if (isset($declarado[$package]) || !\is_array($cap)) {
                continue;
            }
            $row = [
                'id' => \is_string($cap['id'] ?? null) ? $cap['id'] : (self::knownIds()[$package] ?? null),
                'package' => $package,
                'title' => \is_string($cap['title'] ?? null) ? $cap['title'] : '',
                // FILLED from what was published: the registry already declared what this version unlocks.
                'unlocks' => \is_array($cap['unlocks'] ?? null) ? array_values($cap['unlocks']) : [],
                'version' => \is_string($cap['version'] ?? null) ? $cap['version'] : '',
                // THE GOVERNED DOOR, and the same one everywhere (greenhouse decisions/0241).
                //
                // This used to read `composer require <package>` — the door that walks past the gate,
                // the consent and the effect profile, offered by the house's own catalogue as if it
                // were the way. `capabilities:enable` is the way; `composer require` still works for
                // whoever types it, but the house stops TEACHING it. And `--sign` is part of the
                // command because without it the call is refused, so a command printed without it is
                // a command that does not run.
                'command' => self::enableCommand() . $package . ' --sign',
            ];
            if (\is_string($cap['briefing'] ?? null) && $cap['briefing'] !== '') {
                $row['briefing'] = $cap['briefing'];
            }
            $faltantes[] = $row;
        }

        foreach (self::knownOptIns() as $paquete => $para) {
            if (isset($declarado[$paquete]) || isset($fromIndex[$paquete])) {
                continue;
            }
            $faltantes[] = [
                'id' => self::knownIds()[$paquete] ?? null,
                'package' => $paquete,
                'title' => $para,
                // What it unlocks CANNOT be known with no network and no package: it ships empty
                // and fills on arrival. Promising a list here would be the hand-written catalogue again.
                'unlocks' => [],
                // EL COMANDO ARMADO, no descrito. Un agente que tiene que componerlo tiene una
                // decisión más que tomar, y ya sabemos lo que cuesta cada una que se le agrega.
                'command' => self::enableCommand() . $paquete . ' --sign',
            ];
        }

        $date = \is_string($index['derived_at'] ?? null) ? $index['derived_at'] : null;

        return [
            'installed' => $puestas,
            'available' => $faltantes,
            'ports' => self::ports($vendor),
            'source' => $date !== null
                ? "registry index derived {$date}, offline floor beneath"
                : 'offline floor — no derived index; run `capabilities:refresh` to build one',
            // AND SAID AS A FACT, not only inside a sentence a surface may or may not print. A house
            // that has never derived its index is showing a FLOOR — a handful of packages this
            // runtime happens to know by name — and presenting it as the world is how a human
            // concludes the panel does not exist (greenhouse decisions/0241).
            'complete' => $date !== null,
            ...($date === null ? ['grow' => self::cli() . 'capabilities:refresh'] : []),
        ];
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
     * @return array{ok: bool, installed: list<array<string, mixed>>, available: list<array<string, mixed>>, ports: array<string, list<string>>, source: string, complete: bool, hint?: string}
     */
    public static function answer(?string $vendor = null): array
    {
        $estado = self::state($vendor, CapabilityIndex::read());
        $salida = ['ok' => true, ...$estado];

        $pista = self::hintFor($estado['available']);
        if ($pista !== null) {
            $salida['hint'] = $pista;
        }

        return $salida;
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
        $pedido = trim($pedido);
        if ($pedido === '') {
            return ['ok' => false, 'error' => 'missing `capability`: which one'];
        }

        // The «after» is the same tree except in tests, where the before and the after of an
        // install must be allowed to differ — because in real life they do.
        $vendorAfter ??= $vendor;

        $estado = self::state($vendor, $index);

        // ALREADY THERE IS NOT AN ERROR. Someone who asks twice is told it is done, not that it
        // failed — a failure reads as "this cannot be had" and sends them looking for another way.
        foreach ($estado['installed'] as $puesta) {
            if ($puesta['package'] !== $pedido && $puesta['id'] !== $pedido) {
                continue;
            }

            // INSTALLED IS NOT WIRED (greenhouse evidence/0993, 0995). This used to answer «already
            // installed — nothing to do» for a package composer had landed and nobody had declared,
            // so its operations stayed absent from the catalogue while the one command whose job is
            // to make a capability usable reported it was done. A `composer require` followed by
            // `capabilities:enable` ended with no `make`.
            //
            // So enabling what is already on disk DECLARES what is missing, through the same two
            // idempotent writers and the same lists the fresh install uses — and says what it wrote.
            // It never runs composer: that is the part that was already true.
            $manifest = self::declaredBy($vendor)[$puesta['package']] ?? [];
            if ($dryRun) {
                $pending = self::unwired($root ?? self::raizDeLaApp(), $manifest, (string) $puesta['package']);

                return $pending === []
                    ? ['ok' => true, 'capability' => $puesta['package'], 'hint' => 'already installed and declared — nothing to do']
                    : ['ok' => true, 'capability' => $puesta['package'], 'would_declare' => $pending,
                        'hint' => 'installed but not declared: enabling it declares what is listed, and runs no composer'];
            }

            $root ??= self::raizDeLaApp();
            // THE RELYING PARTY ON THIS BRANCH TOO (greenhouse evidence/1041). It was written only when
            // identity ARRIVED, so a house whose milpa/auth landed by composer beforehand — an image baked
            // from a lock — got its plugin named and its door left unconfigured: the invitation answered
            // 404. Same writer as a fresh enable: it declares when nothing does and never overwrites.
            // WHAT IT REQUIRES, installed and never declared, is wired with it (decisions/0520): `enable admin` on a
            // house whose `milpa/auth` landed by composer opens the door the panel's invitation points at. Judged
            // ONCE, on the live house, before the rehearsal: the scratch copy has no history to judge by.
            $requirements = self::planRequirements($root, $vendor, (string) $puesta['package'], []);
            [$wrote, $boot] = self::declareIfItBoots($root, static fn (string $at): array => [
                self::registerOperations($at, self::providersFor($manifest)),
                self::registerPlugins($at, self::pluginsFor($manifest)),
                self::relyingPartyMissing($at, $manifest) !== null ? self::declareRelyingParty($at) : null,
                self::applyRequirements($at, $requirements['wire']),
            ], $witness);
            if ($boot['refused'] !== null) {
                return ['ok' => false, 'capability' => $puesta['package'], 'error' => $boot['refused']] + $boot['said']
                    + ['hint' => 'it is installed; declaring it would leave this house unable to boot, so nothing was declared'];
            }
            [$registered, $pluginsDeclared, $relyingParty, $requiredWired] = $wrote + [[], [], null, []];
            $phpstanWired = self::registerPhpstanExtensions($root, self::phpstanExtensionsFor((string) $puesta['package'], $manifest));
            $doorWired = $relyingParty !== null || self::wiresTheDoor($requiredWired);
            if ($registered === [] && $pluginsDeclared === [] && $relyingParty === null && $requiredWired === [] && $phpstanWired === []) {
                $done = ['ok' => true, 'capability' => $puesta['package'], 'hint' => 'already installed and declared — nothing to do'];

                return $requirements['not_wired'] === [] ? $done : $done + ['not_wired' => $requirements['not_wired']];
            }

            $wired = [
                'ok' => true,
                'capability' => $puesta['package'],
                'command' => '',
                'registered' => $registered,
                'plugins_declared' => $pluginsDeclared,
                'hint' => isset($relyingParty['origins']) && $registered === [] && $pluginsDeclared === [] && $requiredWired === []
                    // A HOUSE FROM BEFORE 0.201 (greenhouse decisions/0533): its door was open already, on derived origins.
                    ? 'passkey.origins is declared now beside the rpId this house already had, with the origins its door was held to: nothing changes for anyone enrolled. List where else the house is served from there, if anywhere'
                    : ($doorWired
                    ? 'it was installed but not declared — the passkey door is declared now: run `' . self::cli() . 'serve` and open the first_passkey invitation a signed enable prints (`' . self::cli() . 'identity:invite --sign` mints another)'
                    : 'it was installed but not declared — declared now; run `' . self::cli() . 'list` to see its operations'),
            ] + $boot['said'];
            if ($phpstanWired !== []) {
                $wired['phpstan_extensions_wired'] = $phpstanWired;
            }
            if ($relyingParty !== null) {
                $wired['relying_party'] = $relyingParty;
            }
            if ($requiredWired !== []) {
                $wired['wired_with_it'] = $requiredWired;
            }
            if ($requirements['not_wired'] !== []) {
                $wired['not_wired'] = $requirements['not_wired'];
            }

            return $wired;
        }

        $objetivo = null;
        foreach ($estado['available'] as $falta) {
            // BY PACKAGE OR BY ID: `identity` is how the capability is named everywhere else the app
            // speaks of it; making the human translate it to `milpa/auth` was one decision too many.
            if ($falta['package'] === $pedido || ($falta['id'] ?? null) === $pedido) {
                $objetivo = $falta;
            }
        }

        if ($objetivo === null) {
            return [
                'ok' => false,
                'error' => "unknown capability «{$pedido}»",
                // THE VALID ANSWERS COME WITH THE REFUSAL. Saying only "unknown" makes the caller run
                // a second operation to learn what it should have said.
                'available' => array_map(static fn (array $f): mixed => $f['package'], $estado['available']),
            ];
        }

        // DOS COMANDOS, PORQUE SON DOS COSAS (greenhouse decisions/0241).
        //
        // El catálogo ofrece lo que un HUMANO O UN AGENTE debe teclear: la puerta gobernada. Lo que
        // esta operación EJECUTA es el `composer require` que trae el paquete. Eran la misma cadena, y
        // al volver gobernada la del catálogo esta línea se volvió recursiva —`capabilities:enable`
        // ejecutándose a sí misma— hasta que la suite lo cazó. Se arma aquí, del nombre del paquete
        // que ya se resolvió, en vez de heredarse de una entrada que existe para mostrarse.
        $comando = 'composer require '
            . (self::isDevOnly((string) $objetivo['package'], $index) ? '--dev ' : '')
            . (string) $objetivo['package'];

        // DRY-RUN SALE AQUÍ y no en la operación, para que la línea que se enseña sea LA MISMA que se
        // ejecutaría. Armarla aparte permitiría que el texto dijera una cosa y el código hiciera otra,
        // y quien autoriza estaría consintiendo la versión escrita.
        if ($dryRun) {
            return [
                'ok' => true,
                'capability' => $objetivo['package'],
                'command' => $comando,
                'dry_run' => true,
                'hint' => 'nothing ran — call again without `dry_run` to install',
            ];
        }

        // WHAT WAS HERE BEFORE, so what arrives WITH the capability can be told apart from it below.
        $antes = array_keys(self::declaredBy($vendor));

        // COMPOSER BOOTS A STAGE BEFORE IT LANDS (greenhouse decisions/0527). The house's own witness runs the
        // `require` on a staged copy — `vendor/` a copy of its own — boots it, and swaps it in only if it booted:
        // a package whose autoloaded files kill every boot, or a require that moves a dependency the house cannot
        // boot with, is refused with the live `vendor/` untouched. A witness that is not the house's (a test's)
        // has no stage, and the runner runs where it always did.
        $composed = ['said' => []];
        if ($witness instanceof HouseBootWitness) {
            $composed = $witness->composeIfItBoots($comando, $runner === null ? null : static fn (string $cmd, string $cwd): array => $runner($cmd, $cwd));
            if ($composed['refused'] !== null) {
                return [
                    'ok' => false,
                    'capability' => $objetivo['package'],
                    'command' => $comando,
                    'error' => $composed['refused'],
                    'installed' => false,
                    // A refusal for want of confinement booted nothing: say so, and say who accepts that boot and where
                    // (decisions/0627; C11 review of 0627, L-1; decisions/0630).
                    'hint' => \array_key_exists('unconfined_accepted', $composed['said']) && $composed['said']['unconfined_accepted'] === null
                        ? 'this machine cannot confine (no bwrap), so nothing was installed. Enable it where bwrap can confine; or a person '
                            . 'accepts the unconfined boot by name, on the console: `' . self::cli() . 'capabilities:enable '
                            . (string) $objetivo['package'] . ' --sign --accept-unconfined="<the risk you accept>"`. No operation carries '
                            . 'that acceptance in its input.'
                        : (\array_key_exists('house_boots', $composed['said'])
                            ? 'the house does not boot with what composer would install, so nothing was installed: '
                                . 'the house boots as before. Fix the package, or require a version that boots.'
                            : 'nothing was installed, and the house is as it was.'),
                ] + $composed['said'];
            }
            [$codigo, $salida] = [$composed['code'], $composed['output']];
        } else {
            if ($runner === null) {
                $raiz = self::raizDeLaApp();
                $runner = static function (string $cmd) use ($raiz): array {
                    $salida = [];
                    $codigo = 1;
                    exec('cd ' . ShellArgument::quote($raiz) . ' && ' . $cmd . ' --no-interaction 2>&1', $salida, $codigo);

                    return [$codigo, $salida];
                };
            }
            [$codigo, $salida] = $runner($comando);
        }

        if ($codigo !== 0) {
            return [
                'ok' => false,
                'capability' => $objetivo['package'],
                'command' => $comando,
                // THE REAL OUTPUT, not a summary. Composer refuses for reasons only it knows — a
                // version conflict, no network, a locked platform — and hiding them turns a fixable
                // problem into "it did not work".
                'error' => implode("\n", \array_slice($salida, -12)),
            ] + $composed['said'];
        }

        // UN CERO DE COMPOSER NO ES LA PRUEBA DE QUE LA CAPACIDAD LLEGÓ.
        //
        // El código de salida es una afirmación del subproceso **sobre sí mismo**: dice que composer
        // terminó, no que esta app pueda algo nuevo. Los dos casos se separan porque se dan en la
        // vida real — un `require` que resuelve a una versión sin la declaración, un paquete que la
        // trae mal formada, un «Nothing to install or update» sobre un nombre que no existía.
        //
        // Sin esta comprobación el resultado sería `ok: true` con `unlocked: []`, y un campo que
        // siempre puede venir vacío es la clase de defecto que este repositorio lleva una semana
        // cazando: algo declarado que nunca aterriza. La capacidad se comprueba donde existe —el
        // disco— releyendo lo que el paquete declara de sí mismo.
        // LO QUE COMPOSER ESCRIBIÓ CLAVA LA CASA, y hay que corregirlo aquí porque aquí se causó.
        //
        // `composer require milpa/data` graba `^0.3.1`, que en un paquete 0.x significa
        // `>=0.3.1 <0.4.0`: un techo de MINOR. Esta familia corta minors constantemente —`live-web`
        // pasó de 0.19 a 0.23 en un día— así que instalar una capacidad dejaba a la casa fuera de
        // todos sus minors siguientes, en silencio y sin que nada fallara: composer simplemente ya no
        // ofrece la combinación (greenhouse decisions/0252).
        $ensanchado = self::widenFirstPartyPin((string) $objetivo['package'], $root);

        $llego = self::unlocksOf((string) $objetivo['package'], $vendorAfter);
        $delivered0 = self::declaredBy($vendorAfter)[(string) $objetivo['package']] ?? null;
        if ($delivered0 === null) {
            return [
                'ok' => false,
                'capability' => $objetivo['package'],
                'command' => $comando,
                'error' => sprintf(
                    'el comando terminó bien pero la capacidad «%s» no apareció: el paquete no está '
                    . 'declarando su capacidad en este vendor.',
                    (string) $objetivo['package'],
                ),
                // La salida real, por lo mismo que en el fallo de arriba: composer sabe por qué.
                'output' => implode("\n", \array_slice($salida, -12)),
                'hint' => 'corre el comando a mano para ver qué resolvió',
            ];
        }

        // The capability's operations must be DECLARED to project — composer landed the code, but a
        // third-party package's provider does not register itself (its ops live in the package, not in
        // app-runtime's gated list). The capability names its providers; enable writes them.
        // THE RUNNING LOADER LEARNS THE TREE COMPOSER JUST WROTE: the booted autoloader caches its maps (and
        // its misses) for the life of the process, so a provider installed a moment ago would stay
        // «class not found» for the very sequence that installed it — and its next step UNJUDGEABLE
        // (greenhouse decisions/0226, measured on cattle). A fresh loader over the new maps, prepended.
        self::teachTheRunningLoader($vendorAfter ?? self::raizDeLaApp() . '/vendor');
        $root ??= self::raizDeLaApp();
        $deliveredId = \is_string($delivered0['id'] ?? null) ? $delivered0['id'] : '';
        $announced = self::pluginsDeclaredBy($delivered0);
        // WHAT IS DECLARED BOOTS FIRST (greenhouse decisions/0515). Composer has landed the code; the lines
        // below name it in the lists the kernel boots from. They are written to a scratch `config/` first,
        // the house is booted with them in a copy, and they land only if it booted — a package whose plugin
        // does not compile stays installed and undeclared, and the house keeps booting.
        // What it requires that was ALREADY installed, and never declared, is wired too (decisions/0520) — judged once,
        // on the live house; what arrives by this act is `arrived_with_it`'s, not a requirement's.
        $arriving = array_values(array_diff(array_keys(self::declaredBy($vendorAfter)), $antes, [(string) $objetivo['package']]));
        $requirements = self::planRequirements($root, $vendorAfter, (string) $objetivo['package'], $arriving);
        [$wrote, $boot] = self::declareIfItBoots($root, static function (string $at) use ($delivered0, $deliveredId, $objetivo, $antes, $vendorAfter, $requirements): array {
            $registered = self::registerOperations($at, self::providersFor($delivered0));
            // THE DOOR, DECLARED: a capability that brings one of this package's plugins gets it named in
            // config/plugins.php, and identity gets its relying party declared — the enable that leaves the
            // human three hand edits away from the door has not enabled anything (decisions/0216, F6).
            $pluginsDeclared = self::registerPlugins($at, self::pluginsFor($delivered0));
            // WHAT ARRIVED WITH IT IS WIRED LIKE WHAT WAS ASKED FOR (greenhouse decisions/0498). A capability
            // that another one requires lands by composer's hand, and «installed is not wired» (evidence/0993)
            // held for it too: `milpa/admin` requires `milpa/auth`, and the panel arrived with a door nobody
            // declared. Each capability that is new in this vendor gets the same two writers and, for the door,
            // its relying party — and the result names it.
            $arrived = [];
            $identityArrived = false;
            foreach (self::declaredBy($vendorAfter) as $package => $manifest) {
                if ($package === (string) $objetivo['package'] || \in_array($package, $antes, true)) {
                    continue;
                }
                $arrived[] = [
                    'package' => $package,
                    'registered' => self::registerOperations($at, self::providersFor($manifest)),
                    'plugins_declared' => self::registerPlugins($at, self::pluginsFor($manifest)),
                ];
                $identityArrived = $identityArrived || ($manifest['id'] ?? null) === 'identity';
            }
            $relyingParty = $deliveredId === 'identity' || $identityArrived ? self::declareRelyingParty($at) : null;
            $requiredWired = self::applyRequirements($at, $requirements['wire']);

            return [$registered, $pluginsDeclared, $arrived, $identityArrived, $relyingParty, $requiredWired];
        }, $witness);
        if ($boot['refused'] !== null) {
            return [
                'ok' => false,
                'capability' => $objetivo['package'],
                'command' => $comando,
                'error' => $boot['refused'],
                'installed' => true,
                'hint' => 'composer installed it, and the house does not boot with it declared, so nothing was declared: '
                    . 'the house boots as before. Fix the package, or remove it with `composer remove ' . $objetivo['package'] . '`.',
            ] + $boot['said'];
        }
        [$registered, $pluginsDeclared, $arrived, $identityArrived, $relyingParty, $requiredWired] = $wrote + [[], [], [], false, null, []];
        $phpstanWired = self::registerPhpstanExtensions($root, self::phpstanExtensionsFor((string) $objetivo['package'], $delivered0));
        $doorWired = $deliveredId === 'identity' || $identityArrived || self::wiresTheDoor($requiredWired);
        $okOut = [
            'ok' => true,
            'capability' => $objetivo['package'],
            'command' => $comando,
            'registered' => $registered,
            'plugins_declared' => $pluginsDeclared,
            // A plugin the manifest declared and the house REFUSED to wire, with why. Silence here
            // would read as «nothing to declare» on a package that declared something wrong.
            'plugins_refused' => $announced['refused'],
            // WHAT IT UNLOCKED, read AFTER installing — the package could not declare anything
            // before it was on disk, so reading `$objetivo` here would always return an empty list:
            // a field that is always empty is the same defect this repo keeps finding, something
            // declared that never lands.
            // SAID, NOT DONE QUIETLY. The install changed a line in composer.json beyond what
            // `composer require` writes, so the result names the constraint it left behind.
            'pinned' => $ensanchado,
            'unlocked' => $llego,
            'hint' => $doorWired
                // The invocation comes from the one authority here too: a hint is something a person is
                // told to RUN, so it is held to the same rule as a `command` field.
                // The first key is enrolled by the invitation a SIGNED enable mints on a house that recognizes
                // nobody (greenhouse decisions/0498) — the page alone registers, it does not recognize.
                ? 'the passkey door is declared: run `' . self::cli() . 'serve` and open the first_passkey invitation this act printed (a signed enable on a house that recognizes nobody mints it; `' . self::cli() . 'identity:invite --sign` mints another)'
                : 'run `' . self::cli() . 'list` to see the new operations',
        ];
        $okOut += $boot['said'];
        if ($composed['said'] !== []) {
            // What the stage said about composer's own write (decisions/0527): it booted, and how it landed.
            $okOut['composer'] = $composed['said'];
        }
        if ($relyingParty !== null) {
            $okOut['relying_party'] = $relyingParty;
        }
        if ($arrived !== []) {
            $okOut['arrived_with_it'] = $arrived;
        }
        if ($requiredWired !== []) {
            $okOut['wired_with_it'] = $requiredWired;
        }
        if ($phpstanWired !== []) {
            $okOut['phpstan_extensions_wired'] = $phpstanWired;
        }
        if ($requirements['not_wired'] !== []) {
            $okOut['not_wired'] = $requirements['not_wired'];
        }

        // ── THE PROMISE IS COMPARED WITH THE DELIVERY, and any difference is RECORDED ────────────
        //
        // The index holds what the registry PROMISED for this package; `installed.json` holds what
        // ARRIVED. By GOV-11 a package's declaration about itself is a claim, not a classification —
        // so a difference does not refuse (deciding what to do about it has no evidence yet, and is
        // deferred SAID), but it never passes in silence either: the chain-of-supply risk gets its
        // record here, which is what makes the question answerable later.
        $promise = \is_array($index['capabilities'][(string) $objetivo['package']] ?? null)
            ? $index['capabilities'][(string) $objetivo['package']]
            : null;
        if ($promise !== null) {
            $okOut['promised_version'] = \is_string($promise['version'] ?? null) ? $promise['version'] : '';

            $contract = static fn (array $c): array => [
                'id' => $c['id'] ?? null,
                'provides' => \is_array($c['provides'] ?? null) ? array_values($c['provides']) : [],
                'unlocks' => \is_array($c['unlocks'] ?? null) ? array_values($c['unlocks']) : [],
            ];
            [$promised, $delivered] = [$contract($promise), $contract($delivered0)];
            if ($promised !== $delivered) {
                $okOut['promise_mismatch'] = ['promised' => $promised, 'delivered' => $delivered];
            }
        }

        return $okOut;
    }

    /**
     * Lo que un paquete YA INSTALADO dice que desbloquea.
     *
     * @return list<mixed>
     */
    private static function unlocksOf(string $paquete, ?string $vendor): array
    {
        $cap = self::declaredBy($vendor)[$paquete] ?? null;

        return \is_array($cap['unlocks'] ?? null) ? array_values($cap['unlocks']) : [];
    }

    /**
     * La pista, y sólo cuando falta algo.
     *
     * Vive aquí y no dentro de la operación porque así se prueba sobre una lista y no sobre el estado
     * del vendor. Una app completa que igual dijera «puedes instalar» pediría trabajo que no hace
     * falta.
     *
     * @param list<array<string, mixed>> $faltantes
     */
    public static function hintFor(array $faltantes): ?string
    {
        return $faltantes === []
            ? null
            : 'Every `available` entry carries its `command`, ready to run.';
    }
}
