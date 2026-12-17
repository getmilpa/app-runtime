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

namespace Milpa\AppRuntime\Console;

use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Config\Containment;
use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\SignerAuthority;
use Milpa\AppRuntime\Policy\PolicyConfig;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\AppRuntime\Agent\SurfaceComposition;
use Milpa\AppRuntime\Support\AcceptedOnTheConsole;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\AppRuntime\Support\PhpBinary;
use Milpa\AppRuntime\Support\StagedComposerRunner;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\DevTools\Doctor\Repair;
use Milpa\Command\CommandProvider;
use Milpa\Command\Operation;
use Milpa\Command\RollbackContracts;
use Milpa\Console\CliProjector;
use Milpa\Console\CliRunner;
use Milpa\Console\McpProjector;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\PolicyGate;
use Milpa\Console\Rendering\JsonCliRenderer;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\Runtime\Config;
use Milpa\AppRuntime\Tui\AgentScreen;
use Milpa\Agent\Session;
use Milpa\DevTools\Doctor\AppDoctor;
use Milpa\Console\State\InspectableSections;
use Milpa\Console\Tui\ConsoleScreen;
use Milpa\Console\Tui\OperationsScreen;
use Milpa\Live\Tui\StreamTerminal;
use Milpa\Runtime\Kernel;

/**
 * El `coa` de esta app: arranca el kernel, junta los átomos y despacha uno.
 *
 * ── POR QUÉ ESTO CABE EN DOSCIENTAS LÍNEAS ──────────────────────────────────────────────────────
 *
 * Porque no sabe hacer nada. No trae `doctor`, ni `validate`, ni `make`, ni `inspect`: los recibe.
 * Cada capacidad es una {@see Operation} que alguien declaró —un paquete, un plugin, esta app— y
 * este archivo sólo la proyecta a la terminal y la corre.
 *
 * El punto de entrada anterior de la familia, `milpa/skeleton`, escribía quince comandos a mano en
 * 1402 líneas. La diferencia no es de estilo: allá agregar una capacidad significaba editar el
 * despachador, y exponerla a un agente significaba escribirla otra vez. Aquí un plugin que implementa
 * {@see CommandProvider} aparece en la terminal, en MCP y en la TUI sin que este archivo se entere.
 *
 * ── SIN SYMFONY CONSOLE, A PROPÓSITO ────────────────────────────────────────────────────────────
 *
 * La tesis de este paquete es un piso mínimo. `milpa/console` publica la proyección y el runner sin
 * atarse a ningún renderer —ésa es la cláusula 2 de ADR-0035— así que un despachador de argv de este
 * tamaño basta. Meter `symfony/console` traería un framework de comandos entero para volver a
 * declarar lo que el átomo ya declara: su nombre, su descripción y sus entradas.
 *
 * Quien quiera esa ergonomía la instala; que sea una decisión suya y no una herencia es la misma
 * regla que rige el resto de esta app.
 *
 * ── LOS NOMBRES ─────────────────────────────────────────────────────────────────────────────────
 *
 * Un `_` o un `.` del átomo se escriben `:` en la terminal: `plugins.list` se invoca `plugins:list`
 * y `fs_read` se invoca `fs:read`. Los dos separadores dicen jerarquía y la familia usa los dos —el
 * host escribe `_`, `milpa/plugin` escribe `.`—; traducir aquí deja que cada paquete conserve su
 * convención y que la terminal tenga la suya. No hay prefijo `coa:` porque el binario ya se llama así.
 */
final class Application
{
    /** The recovery doors that run when the house does not boot (greenhouse decisions/0506) — nothing else does. */
    private const RECUPERACION = ['sandbox:undo', 'plugins:disable-unsafe'];

    /** @var list<Operation>|null resueltos una vez por corrida */
    private ?array $operations = null;

    /** The watch of the screen running now, when a supervisor started it — what a chat asks before it sends (0519). */
    private ?StaleWatchTerminal $vigia = null;

    /** Sobre cuál sesión corre `coa chat`. Se fija al despachar el comando. */
    private string $sesionDelChatId = 'chat';

    /**
     * El id de una sesión nueva: la fecha y un sufijo corto.
     *
     * Legible a propósito —`chat-0802-a3f1`— porque quien la va a retomar la elige de una lista y
     * no de un hash: un identificador que nadie puede leer obliga a abrir cada sesión para saber
     * cuál era. La fecha ordena; el sufijo evita el choque de dos chats del mismo día.
     */
    private function sesionNueva(): string
    {
        return 'chat-' . date('md') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    }

    /**
     * La última sesión que se tocó, o `null` si esta app no tiene ninguna.
     *
     * «Última» es por el evento más reciente y no por el nombre: una sesión que se retomó ayer está
     * más viva que otra que se creó hoy y nadie usó. El almacén sabe el orden porque el stream lo
     * sabe — preguntarle es más barato que recordarlo aparte, y no puede desincronizarse.
     */
    private function ultimaSesion(): ?string
    {
        $almacen = $this->almacenDeSesiones();
        if ($almacen === null) {
            return null;
        }

        $ultima = null;
        $masReciente = -1;
        // ONE read of the log, not one per session — the same quadratic as the /sessions selector
        // (greenhouse evidence/0265). `coa chat --continue` runs this at startup, so a many-session
        // store made even opening the last chat hang.
        foreach ($almacen->loadAll() as $id => $sesion) {
            // UNA HIJA NO ES UNA CONVERSACIÓN QUE ALGUIEN TUVO, y por eso no se retoma.
            //
            // Visto manejando el TUI el 2026-08-04: `coa chat --continue` abrió
            // `jornada-f73aba.sub-real` —una sesión de sub-agente que dejó una prueba unitaria— y el
            // humano se encontró conversando con el hijo de nadie. La última sesión del almacén no es
            // la última CHARLA: los hijos escriben en el mismo stream y suelen ser los más recientes,
            // porque nacen a mitad de una vuelta.
            //
            // Un hijo se retoma con `agent_resume`, que es otro verbo y otra autoridad. Aquí se busca
            // con quién estabas hablando tú.
            if ($sesion->parentId !== null) {
                continue;
            }

            $seq = $sesion->turns === [] ? 0 : (int) ($sesion->turns[\count($sesion->turns) - 1]['seq'] ?? 0);
            if ($seq >= $masReciente) {
                $masReciente = $seq;
                $ultima = $id;
            }
        }

        return $ultima;
    }

    /**
     * Con qué modelo se va a hablar, dicho como lo declara el entorno.
     *
     * `proveedor:modelo` y no sólo el modelo: `qwen3-coder:30b` en un endpoint local y el mismo
     * nombre contra un proxy remoto no son la misma cosa para quien va a pagar la corrida.
     */
    private function modeloDelAgente(): string
    {
        // THE BANNER DOES NOT RESOLVE ANY MORE, and that is the fix rather than a refactor.
        //
        // It used to read getenv() and nothing else, while the call itself read the governed
        // configuration first. A human who configured their agent through `config:set` opened this
        // screen and was told they had configured nothing, while the request went exactly where
        // they had asked — measured on the wire in greenhouse evidence/0165. A lie on the first
        // screen is worse than a wrong value: it teaches that the governed path does not work.
        return AgentEndpoint::describe($this->configDelAgente());
    }

    /** The configuration the agent resolves against, or null before the kernel can answer. */
    private function configDelAgente(): ?Config
    {
        try {
            $contenedor = $this->kernel()->container();
        } catch (\Throwable) {
            return null;
        }

        if (! $contenedor->has(Config::class)) {
            return null;
        }

        $config = $contenedor->get(Config::class);

        return $config instanceof Config ? $config : null;
    }

    /** El almacén de sesiones de esta app, o `null` si el paquete no está. */
    private function almacenDeSesiones(): ?\Milpa\Agent\SessionStore
    {
        if (!class_exists(\Milpa\Agent\SessionStore::class)) {
            return null;
        }

        $agente = new AgentOperations($this->kernel()->container());
        $m = new \ReflectionMethod($agente, 'sessions');

        $almacen = $m->invoke($agente);

        return $almacen instanceof \Milpa\Agent\SessionStore ? $almacen : null;
    }

    /**
     * Las sesiones de esta app, de la más reciente a la más vieja, para que `/sessions` las muestre.
     *
     * @return list<array{id: string, goal: string, turns: int, state: string, seq: int}>
     */
    private function sesionesParaElegir(): array
    {
        $almacen = $this->almacenDeSesiones();
        if ($almacen === null) {
            return [];
        }

        // ONE read of the log, not one per session. `load()` in a loop over `ids()` replayed the whole
        // log per session — O(sessions × events), which froze the `/sessions` selector in the TUI even
        // after the same fix landed in the `agent:sessions` operation. `loadAll()` reads it once
        // (greenhouse evidence/0265: the CLI and the TUI selector were two paths, and only the pin's
        // terminal method caught the one left behind).
        $filas = [];
        foreach ($almacen->loadAll() as $id => $sesion) {
            $filas[] = [
                'id' => $id,
                'goal' => $sesion->goal,
                'turns' => \count($sesion->turns),
                'state' => $sesion->endedBecause !== null
                    ? 'terminada'
                    : ($sesion->question !== null ? 'espera respuesta' : 'viva'),
                'seq' => $sesion->turns === [] ? 0 : (int) ($sesion->turns[\count($sesion->turns) - 1]['seq'] ?? 0),
            ];
        }

        usort($filas, static fn (array $a, array $b): int => $b['seq'] <=> $a['seq']);

        return $filas;
    }

    /**
     * @param string                                             $root        where the app lives
     * @param \Milpa\Console\OperationSigner|null                $firmante    who signs a `--sign` on either door — the ordinary one and the one
     *                                                                        without a kernel ({@see recuperarSinKernel()}); null is gpg
     * @param \Milpa\ToolRuntime\Identity\SignatureVerifier|null $verificador who verifies it; null is gpg. Both exist so the two doors can be
     *                                                                        asked the same question with the same key (greenhouse decisions/0506)
     * @param BootProbe|null                                     $bootProbe   who asks a fresh process whether the house boots, for `coa doctor` — and
     *                                                                        whether the stage of `coa update`/`coa repair` can boot confined (0627);
     *                                                                        null is the real one (greenhouse decisions/0533)
     * @param TrialRunner|null                                   $trialRunner who says whether this machine can confine a trial, for `coa doctor`;
     *                                                                        null is the one the house runs its trials with (greenhouse decisions/0607)
     */
    public function __construct(
        private readonly string $root,
        private readonly ?\Milpa\Console\OperationSigner $firmante = null,
        private readonly ?\Milpa\ToolRuntime\Identity\SignatureVerifier $verificador = null,
        private readonly ?BootProbe $bootProbe = null,
        private readonly ?TrialRunner $trialRunner = null,
    ) {
    }

    /**
     * Corre el comando que traiga `$argv` y devuelve el código de salida del proceso.
     *
     * Es la única puerta del CLI: todo —`coa` a secas, un comando con nombre, la TUI, el chat de una
     * sola vuelta— entra por aquí. El código de retorno es el contrato con la shell, así que ninguna
     * rama puede terminar sin darlo, ni siquiera las que sólo imprimen ayuda.
     *
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        try {
            return $this->dispatch($argv);
        } catch (\Throwable $e) {
            // Un arranque que se niega —una operación protegida expuesta sin política, un plugin que
            // pide algo que nadie provee— tiene un mensaje que dice qué arreglar. Sin este catch ese
            // mensaje sale enterrado bajo una traza, y el error se lee como un defecto del framework
            // en vez de como una configuración por corregir.
            if (\in_array('--json', $argv, true)) {
                $this->line(json_encode([
                    'ok' => false,
                    'error' => $e->getMessage(),
                ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

                return 1;
            }
            $this->line('✗ ' . $e->getMessage());

            return 1;
        }
    }

    /**
     * @param list<string> $argv
     */
    private function dispatch(array $argv): int
    {
        $comando = $argv[1] ?? null;

        if ($comando === null || \in_array($comando, ['help', '--help', '-h', 'list'], true)) {
            return $this->help();
        }

        // PEDIR AYUDA DE UN COMANDO NO PUEDE CORRER EL COMANDO.
        //
        // `--help` sólo se atendía cuando ERA el comando, así que `coa chat --help` caía en el
        // despacho de `chat` y metía a quien preguntaba dentro de una sesión interactiva — en una
        // terminal eso no es ayuda, es una trampa (greenhouse evidence/0199). Y no era sólo `chat`:
        // cualquier `coa <lo que sea> --help` corría la cosa.
        //
        // Quien necesite pasar el texto `--help` como VALOR lo hace con `--clave=--help`, que es la
        // forma con la que ya viajan los valores.
        if (\in_array('--help', $argv, true) || \in_array('-h', $argv, true)) {
            return $this->help();
        }

        // ANTES DE BOOTEAR, y ésa es toda la razón de que viva aquí y no en `config/operations.php`.
        // Una operación se despacha con el kernel arriba; si el grafo de capacidades no cierra, el
        // kernel no arranca y NINGUNA operación corre — incluidas las de diagnóstico. Medido en esta
        // misma app con una capacidad sin proveedor: `plugins:list`, `validate` y `test` caídas, y una
        // línea de error como único dato. La herramienta que explica por qué no arranca no puede
        // necesitar que arranque.
        // Las dos guardas de abajo dicen lo mismo y a propósito no comparten un helper: cada una
        // nombra SU capability y SU `composer require`, y un helper genérico las habría vuelto un
        // «falta algo, mira el catálogo» que obliga a un segundo paso para saber cuál.
        // THE MCP SURFACE, as an operation of the runtime and not a file the skeleton copied (greenhouse
        // decisions/0507): a copied `bin/mcp-server.php` never receives a fix, and the one every house received
        // booted a different kernel than this one — without the machine's config or its secrets.
        if ($comando === 'mcp') {
            return $this->mcp($argv);
        }

        if ($comando === 'doctor' && !Capabilities::installed('devtools')) {
            return $this->faltaCapability(
                '`doctor` lives in the dev tools, and this app does not have them yet.',
                Capabilities::enableCommand() . 'milpa/devtools --sign',
            );
        }

        if ($comando === 'doctor') {
            return $this->doctor();
        }

        // ── REPARAR TAMPOCO PUEDE NECESITAR QUE ARRANQUE ────────────────────────────────────────
        //
        // `repair` existe también como operación, y ahí la ve el agente. Pero una operación se
        // despacha con el kernel arriba, y el caso que esta reparación atiende es justo aquel en que
        // el kernel NO levanta: medido el 2026-08-04, con una capacidad requerida sin proveedor
        // mueren `coa:doctor`, `coa repair` y cualquier otra operación, las tres con el mismo
        // `[Initialization Error]`.
        //
        // Es el argumento que `doctor` ya había ganado aquí arriba, un paso más adelante: si la
        // herramienta que explica por qué algo no arranca no puede necesitar que arranque, la que lo
        // arregla tampoco.
        //
        // La DECISIÓN es la misma en las dos superficies —`Milpa\DevTools\Doctor\Repair`, junto al
        // doctor que la recomienda— porque dos versiones de
        // «¿procede reparar esto?» discreparían el día que importa: el CLI diciendo que sí y el
        // agente que no, sobre la misma app.
        // Y CON SU GUARDA, como `doctor` tres líneas arriba: la reparación vive en las dev tools, que
        // son OPT-IN. Sin ellas esto reventaba con un `Class not found` — un fatal en vez de una
        // instrucción, que es el peor modo de decir «te falta algo». Lo cazó la ceremonia de release
        // corriendo la suite contra el paquete instalado desde Packagist, no una prueba local.
        // ACTUALIZAR TAMBIÉN CORRE SIN KERNEL, por lo mismo que `doctor` y `repair`: una app que no
        // arranca es justo la que puede necesitar mover sus versiones.
        if ($comando === 'update' && !Capabilities::installed('devtools')) {
            return $this->faltaCapability(
                '`update` lives in the dev tools, and this app does not have them yet.',
                Capabilities::enableCommand() . 'milpa/devtools --sign',
            );
        }

        if ($comando === 'update') {
            return $this->actualizarSinKernel(\array_slice($argv, 2));
        }

        if ($comando === 'repair' && !Capabilities::installed('devtools')) {
            return $this->faltaCapability(
                '`repair` lives in the dev tools, and this app does not have them yet.',
                Capabilities::enableCommand() . 'milpa/devtools --sign',
            );
        }

        if ($comando === 'repair') {
            return $this->repararSinKernel(\array_slice($argv, 2));
        }

        // ── DESHACER TAMPOCO PUEDE NECESITAR QUE ARRANQUE (greenhouse decisions/0506) ────────────
        //
        // Lo mismo que `doctor`, `repair` y `update`, medido en evidence/1038 (n5): una promoción que
        // rompe el arranque deja a `sandbox:undo` muriendo del mismo fatal que vino a deshacer. Un fatal
        // no se atrapa: se pregunta ANTES, en un proceso aparte, si la casa arranca. Si arranca, nada
        // cambia; si no, la reversa corre sin tocar un solo archivo de la app.
        // Y la otra vía de recuperación que la casa ya ofrecía, `plugins:disable-unsafe` («Recovery only»):
        // en evidence/1036 (R1) también murió al arrancar, igual que `coa list`.
        if (\in_array($comando, self::RECUPERACION, true)) {
            $porQue = (new \Milpa\AppRuntime\Support\BootProbe())->whyNot($this->root);
            if ($porQue !== null) {
                return $this->recuperarSinKernel($comando, \array_slice($argv, 2), $porQue);
            }
        }

        // Las dos pantallas. No son operaciones y no lo fingen: una operación se ejecuta con lo que
        // trae y contesta, y esto CONVERSA — captura teclas hasta que alguien sale. Que vivan aquí y
        // no en `config/operations.php` es la misma distinción que dejó fuera a `coa:run`.
        if ($comando === 'shell') {
            // THE SHELL OUTLIVES WHAT DEFINES IT TOO (greenhouse decisions/0519, the same split as the panel's in
            // 0507): its list is the catalogue of the kernel it booted, so a plugin disabled in another terminal kept
            // its operations on screen. On a terminal the process the person sees holds no kernel; a child does, and
            // a clean one opens on the operation that had the focus.
            if (!\in_array('--child', $argv, true) && \function_exists('stream_isatty') && @stream_isatty(\STDIN)) {
                return KernelSupervisor::terminal(
                    fn (?string $foco): array => [PhpBinary::path(), $this->coa(), 'shell', '--child'],
                    $this->root,
                    surface: 'shell',
                );
            }

            $definicion = \in_array('--child', $argv, true) ? KernelDefinition::before($this->root) : null;
            $foco = $definicion !== null ? KernelSupervisor::handedOver() : null;
            $shell = $this->pantallaDelShell();
            $definicion?->takeInIncluded();
            // Only an operation this kernel still offers: one that left with its plugin is not a place to reopen on.
            foreach ($shell->operations() as $operacion) {
                if ('op:' . $operacion->name === $foco) {
                    $shell->loop()->focus($foco);
                }
            }

            return $this->pantalla($shell, $definicion);
        }

        // THE THIRD SCREEN: the app's own panel, in the terminal.
        //
        // `milpa/console` has carried this dashboard — sections, navigation, a state table per section —
        // with no command to open it since the panel it came from was rewritten (greenhouse
        // decisions/0220). Built, tested, unreachable: the shape decisions/0213 names as debt that looks
        // like a capability.
        //
        // It shows whatever exposes state, and `milpa/admin` exposes EVERY section of the panel — its own
        // and every plugin's — so a plugin that declared a section for the web gains this one without
        // saying a word about a terminal. With nothing installed that exposes state, the screen says so
        // rather than pretending: that is why the help below only announces it when the panel is here.
        if ($comando === 'panel') {
            $json = \in_array('--json', $argv, true);
            $hijo = \in_array('--child', $argv, true);
            $pedida = \is_string($argv[2] ?? null) && !str_starts_with($argv[2], '-') ? $argv[2] : null;

            // THE PANEL OUTLIVES WHAT DEFINES IT (greenhouse decisions/0507). A person keeps it open while a plugin
            // is installed, disabled or promoted and a config is written; the kernel it booted saw none of it — a
            // disabled plugin's section stayed on screen (evidence/1040, p0). So on a terminal the process the
            // person sees holds no kernel: it opens a child that does, and opens a clean one, on the same section,
            // whenever that child finds itself stale.
            if (!$json && !$hijo && \function_exists('stream_isatty') && @stream_isatty(\STDIN)) {
                return KernelSupervisor::terminal(
                    fn (?string $mostrando): array => [PhpBinary::path(), $this->coa(), 'panel', ...($mostrando !== null ? [$mostrando] : []), '--child'],
                    $this->root,
                    $pedida,
                );
            }

            $definicion = $hijo ? KernelDefinition::before($this->root) : null;
            $secciones = new InspectableSections($this->kernel()->plugins());

            // THE TWO AUDIENCES, ONE ENGINE. `InspectableSections`' own docblock says it exists so the
            // JSON an agent reads and the dashboard a person navigates come from the same place —
            // building them twice is how the two end up answering differently about one app. Only the
            // dashboard was ever wired; this is the other half.
            if (\in_array('--json', $argv, true)) {
                return $this->panelEnJson($secciones);
            }

            $definicion?->takeInIncluded();

            return $this->pantalla(new ConsoleScreen($secciones, ...$this->tamano(), initialSection: $pedida), $definicion);
        }

        if ($comando === 'chat' && !Capabilities::installed('agent')) {
            return $this->faltaCapability(
                '`chat` needs the agent, and this app does not have it yet.',
                Capabilities::enableCommand() . 'milpa/agent --sign',
            );
        }

        if ($comando === 'chat') {
            // ── THE CHAT OUTLIVES WHAT DEFINES IT (greenhouse decisions/0519) ────────────────────────
            //
            // A person keeps a chat open for an afternoon; the kernel it booted offered the agent the same tools and
            // the same model all along — a plugin disabled elsewhere kept answering, a model written with
            // `config:set` never reached a turn (evidence/1053, p0). The split of 0507: on a terminal the process
            // the person sees holds no kernel; a child does, and when it finds itself stale a clean one opens on the
            // SAME session, with what the person was typing.
            $hijo = \in_array('--child', $argv, true);
            if (!$hijo && \function_exists('stream_isatty') && @stream_isatty(\STDIN)) {
                $pedidos = array_values(array_filter(\array_slice($argv, 2), static fn (string $a): bool => $a !== '--child'));

                return KernelSupervisor::terminal(
                    function (?string $entrega) use ($pedidos): array {
                        $sesion = ChatHandoff::decode($entrega)?->session;

                        return [PhpBinary::path(), $this->coa(), 'chat', ...($sesion !== null ? [$sesion] : $pedidos), '--child'];
                    },
                    $this->root,
                    surface: 'chat',
                    held: ChatHandoff::lostOnClose(...),
                );
            }

            $definicionDelChat = $hijo ? KernelDefinition::before($this->root) : null;
            $entregada = $definicionDelChat !== null ? ChatHandoff::decode(KernelSupervisor::handedOver()) : null;

            // ── CADA CHAT ES UNA SESIÓN NUEVA, salvo que digas lo contrario ─────────────────────
            //
            // Antes todo caía en una sesión llamada `chat`, y eso mezclaba trabajos que no tenían
            // nada que ver: preguntar por los plugins un martes y depurar un plugin el jueves
            // compartían plan, pendientes y permisos concedidos. Un permiso otorgado para una tarea
            // no debería seguir vigente en otra que nadie relacionó con ella.
            //
            //   coa chat              → sesión nueva
            //   coa chat --continue   → retoma la última que se tocó
            //   coa chat <id>         → ésa, exista o no (nombrarla es crearla)
            //
            // Lo viejo NO se pierde: `/sessions` las lista y deja elegir, y `agent:sessions` sigue
            // siendo la vía por fuera del TUI.
            $pedido = \is_string($argv[2] ?? null) ? trim($argv[2]) : '';
            $this->sesionDelChatId = match (true) {
                $pedido === '--continue' || $pedido === '-c' => $this->ultimaSesion() ?? $this->sesionNueva(),
                $pedido !== '' && !str_starts_with($pedido, '-') => $pedido,
                default => $this->sesionNueva(),
            };

            [$ancho, $alto] = $this->tamano();

            // EL VIGÍA SE REGISTRA ANTES DE ABRIR EL CHAT, y sólo aquí.
            //
            // Es lo que le deja al humano decir «para» a media vuelta: la operación lo consulta entre
            // pasos. Va en el contenedor porque la pantalla no tiene handle sobre la operación —la
            // llama por el registro, que devuelve un arreglo—, y es la misma vía por la que `Config` y
            // `SessionStore` llegan hasta ahí.
            //
            // Sólo en `chat`: una corrida de `coa agent` desde un script no tiene humano mirando, y un
            // vigía leyendo su STDIN se comería la entrada de la tubería.
            $this->kernel()->container()->registerService(\Milpa\AppRuntime\Agent\StepWatcher::class, new \Milpa\AppRuntime\Agent\StepWatcher());

            $chat = new AgentScreen(
                $this->preguntarAlAgente(...),
                $this->sesionDelChat(...),
                $this->contestarEnElChat(...),
                $ancho,
                $alto,
                bienvenida: [
                    // Con qué se está trabajando, contestado ANTES de que alguien teclee. Sale de
                    // las mismas fuentes que el agente usa: la credencial declarada y el catálogo
                    // de operaciones — no de una constante que pueda envejecer aparte.
                    'model' => $this->modeloDelAgente(),
                    'tools' => \count($this->all()),
                    'session' => $this->sesionDelChatId,
                    'nueva' => $pedido !== '--continue' && $pedido !== '-c' && $entregada === null,
                ],
                catalogo: $this->sesionesParaElegir(...),
                continuar: function (string $id): void {
                    $this->sesionDelChatId = $id;
                },
                preguntaDeHijo: $this->preguntaDeHijoPausado(...),
                contestarHijo: $this->contestarAlHijo(...),
                contraofertar: $this->contraofertarEnElChat(...),
                apretar: $this->apretarEnElChat(...),
                // The board region in the chat, from the ONE Live component (greenhouse evidence/0297):
                // hand the screen a closure that folds the CURRENT session via agent:board each frame,
                // so it follows the stream — the same fold the web host renders.
                tablero: function (): array {
                    foreach ((new \Milpa\AppRuntime\Operations\SessionOperations($this->kernel()->container()))->operations() as $op) {
                        if ($op->name === 'agent:board') {
                            return ($op->handler)(['session' => $this->sesionDelChatId]);
                        }
                    }

                    return ['ok' => false, 'error' => 'no board'];
                },
                vigente: $definicionDelChat !== null ? fn (): bool => $this->vigia?->staleNow() === null : null,
                borrador: $entregada->draft ?? '',
                enviarAlAbrir: $entregada->send ?? false,
                contraoferta: $entregada->counter ?? false,
            );

            // THE SCREEN REGISTERS AS A SURFACE, which is how it receives what the agent does while
            // it does it: `AgentOperations` builds the store with `BroadcastingEventStore` as soon
            // as it finds a `SurfaceBroadcaster` in the container. No new channel — it is the same
            // bridge a web page learns from.
            //
            // AND FOR THAT VERY REASON IT NEVER REGISTERS ALONE. The screen and whatever transport
            // the app declared (a Surface registers one from config during boot) are audiences of
            // the same fact, not rivals for the channel: {@see SurfaceComposition} fans them out and
            // says so, instead of the bare screen displacing the transport — or colliding with it,
            // which is what a real `coa chat` with `transport: websocket` did (greenhouse evidence/0294).
            //
            // It goes BEFORE running: the store is built on the first question, and a broadcaster
            // registered later would be late to its own session.
            $contenedor = $this->kernel()->container();
            if ($contenedor instanceof \Milpa\Container\DIContainer) {
                SurfaceComposition::compose($contenedor, $chat);
            }
            $definicionDelChat?->takeInIncluded();

            return $this->pantalla($chat, $definicionDelChat);
        }

        $operacion = $this->find($comando);
        if ($operacion === null) {
            $this->line(self::words('terminal.no_such_command', $comando));
            $this->line('');
            // A NAME THAT IS NO COMMAND IS ANSWERED WITH THE ONES NEAR IT, WHEN THERE ARE ANY.
            //
            // `coa plugins` is what a person types to see what the group has; a slip of a finger is a name away
            // from a command. Both were answered like a made-up word — the sentence, and the whole catalogue
            // under it — so the lines that mattered had to be found among all of them. Only a name that
            // resembles nothing still gets the whole catalogue: there, showing what DOES exist is the answer.
            //
            // A program that asked with `--json` keeps the answer it always had: its shape is not this change's.
            $near = \in_array('--json', $argv, true) ? null : $this->near($comando);
            if ($near === null) {
                $this->help();
            } else {
                $this->section(self::words($near['words'], $near['subject']), $near['rows']);
                $this->line(self::words('terminal.everything'));
            }

            // A NAME THAT IS NOT THERE HAS TO LEAVE A FAILING STATUS BEHIND IT.
            //
            // The catalogue still prints, because showing what DOES exist is the useful answer. What
            // this used to return was `help()`'s zero, so the sentence above was the only trace the
            // failure left: text, and nothing a shell, a Makefile, a CI step or an agent chaining
            // `coa a && coa b` can read. `set -e` does not catch a success.
            //
            // It matters more here than in most runtimes, because this one's whole claim is that an
            // agent can drive it. Asking for a name the app does not carry got told so in prose and
            // told everything was fine by the exit code, and those two answers disagreed.
            return 1;
        }

        $resto = \array_slice($argv, 2);
        $renderer = \in_array('--json', $resto, true) ? new JsonCliRenderer() : new PlainTextCliRenderer();

        // A PERSON'S ACCEPTANCE OF AN UNCONFINED BOOT IS SAID HERE, FOR ONE OPERATION (greenhouse decisions/0630). The
        // words leave the call before it becomes the operation's input — no input carries them (decisions/0627) — and
        // are held for this one call ({@see AcceptedOnTheConsole}). On any other operation the flag is refused, not
        // dropped; so is a spelling of it that would not be read, and so is the flag where the host signs: whoever
        // approves there is shown the call and not this.
        $aceptado = null;
        $dichos = array_values(array_filter($resto, static fn (string $a): bool => str_starts_with($a, '--') && UnsignedTerminal::keptForAPerson($a)));
        if ($dichos !== []) {
            $malDicho = match (true) {
                $operacion->name !== 'capabilities:enable' => '--accept-unconfined is how a person accepts an unconfined boot, and «' . $operacion->name
                    . '» does not take it: `capabilities:enable`, `update` and `repair` do. Nothing ran.',
                array_filter($dichos, static fn (string $a): bool => !str_starts_with($a, '--accept-unconfined')) !== [] => 'the flag is spelled --accept-unconfined="<the risk you accept>". Nothing ran.',
                default => self::unconfinedAccepted($resto)[1],
            };
            if ($malDicho === null && $this->firmanteEfectivo() instanceof RemoteOperationSigner) {
                $malDicho = 'this house signs through its host, and the host is shown the call, not an acceptance of an unconfined boot: '
                    . '--accept-unconfined is not taken here. Enable the capability where bwrap can confine. Nothing ran.';
            }
            if ($malDicho !== null) {
                foreach ($renderer->presentError($malDicho) as $line) {
                    $this->line($line);
                }

                return 1;
            }
            [$aceptado] = self::unconfinedAccepted($resto);
            $resto = array_values(array_diff($resto, $dichos));
        }

        // The caller's declared scope is judged before this surface asks for a signature.
        // Use the SAME scope verdict as the agent door; consent remains CliRunner's concern
        // (greenhouse decisions/0314). An absent/unverifiable token keeps 0311's local default.
        $identity = PresentedToken::identity($this->kernel()->container());
        $base = ToolContext::cli();
        $scope = (new PolicyGate())->authorizeScopes(
            new ToolContext(
                principal: $identity->actor->id ?? $base->principal,
                channel: $base->channel,
                scopes: PresentedToken::scopes($identity, $base->scopes),
            ),
            McpProjector::toolName($operacion->name),
            $operacion->scopes,
        );
        if (!$scope->allowed) {
            foreach ($renderer->presentError(PresentedToken::refusal($identity, (string) $scope->reason)) as $line) {
                $this->line($line);
            }

            return 1;
        }

        $receipts = $this->recibos();
        $tokens = $this->tokens($operacion, $resto);
        // A WORD GIVEN WITH NO FLAG, where the operation takes none that way, was dropped in silence — and an operation
        // whose optional argument has a powerful default then ran on that default: `identity:invite agent:read` minted
        // the widest invitation (greenhouse decisions/0616). An operation that closes its schema takes nothing it does
        // not declare: a flag it does not know is refused by the runner, and a word with no place is refused here.
        $surplus = ($operacion->inputSchema['additionalProperties'] ?? null) === false ? $this->surplus($operacion, $resto) : null;
        if ($surplus !== null) {
            foreach ($renderer->presentError($surplus) as $line) {
                $this->line($line);
            }

            return 1;
        }
        $caller = new ToolContext(
            principal: $identity->actor->id ?? $base->principal,
            channel: $base->channel,
            scopes: PresentedToken::scopes($identity, $base->scopes),
        );
        // AN UNSIGNED CALL NEVER MAKES A LASTING CHANGE AS THE TERMINAL (greenhouse decisions/0522). With no signature
        // and no token, a call that changes something that lasts either continues a sequence whose receipt stands — the
        // runner cites it or refuses — or demands consent, or is refused here before anything runs. Measured
        // (evidence/1050): with the seat's receipt released, 21 build operations of the resident ran as `local-shell`.
        // …and the bearer of a token is asked the same one question as whoever signs ({@see autoridadDelFirmante()}).
        $closed = \Milpa\AppRuntime\Agent\PluginAuthoringPolicy::closedTo($this->kernel()->container(), $this->root, $caller);
        if ($closed !== null) {
            foreach ($renderer->presentError($closed) as $line) {
                $this->line($line);
            }

            return 1;
        }
        if ($identity === null && !\in_array('--sign', $tokens, true)) {
            try {
                $input = $operacion->inputSchema !== null ? (new CliRunner())->deriveInput($operacion, $tokens) : [];
            } catch (\Throwable) {
                $input = null; // the runner says what is wrong with the arguments, and runs nothing
            }
            $refusal = $input !== null ? UnsignedTerminal::refusal($operacion, $input, $receipts) : null;
            if ($refusal !== null) {
                foreach ($renderer->presentError(implode("\n", $refusal)) as $line) {
                    $this->line($line);
                }

                return 1;
            }
        }

        // A STOP IS NEVER REFUSED FOR ITS REASON — NOT BY THE SIGNATURE EITHER (greenhouse decisions/0615, D15; the
        // fifth review, 5-L1): a reason that is not text is spelled before anybody is asked to sign the call.
        $tokens = \Milpa\AppRuntime\Standing\StandingOperations::atATerminal($operacion->name, $tokens);

        $runner = new CliRunner(
            signer: $this->firmanteEfectivo(),
            renderer: $renderer,
            verifier: $this->verificador,
            callerAuthority: $caller,
            signerAuthority: fn (VerifiedSigner $signer): ?ToolContext => $this->autoridadDelFirmante($signer, $identity, $operacion, $tokens),
            // El despachador del kernel viaja al runner: sin él, un listener que audita operaciones
            // las vería por MCP y no por la terminal — que es el hueco que el runner vino a cerrar.
            dispatcher: $this->kernel()->dispatcher(),
            receipts: $receipts,
        );
        $container = $this->kernel()->container();

        return AcceptedOnTheConsole::during($aceptado, fn (): int => $runner->run($operacion, $tokens, $container, $this->line(...)));
    }

    /**
     * Corre una pantalla contra la terminal — o pinta un frame y sale, si no hay terminal.
     *
     * Si el destino no es una terminal —una tubería, un redirect, CI— no hay con qué ser
     * interactivo. Es un hecho del DESTINO y lo sabe quien tiene el stream (ADR-0025): la pantalla
     * no se entera, y por eso se puede probar sin una.
     */
    /**
     * The panel as one document — every section, its title and its state — for a program to read.
     *
     * The same sections, in the same order, with the state read the same way: what the dashboard paints
     * is what this prints.
     */
    /**
     * `coa mcp`: the house's operations over MCP on stdio — a supervisor that holds the pipe, and a child with the kernel.
     *
     * STDOUT is the protocol, one JSON-RPC message per line; everything a person reads goes to STDERR. The process
     * the client started never boots a kernel ({@see KernelSupervisor}): `--child` is the one that does, and it
     * leaves with {@see KernelSupervisor::STALE} when what it read changed (greenhouse decisions/0507).
     *
     * @param list<string> $argv
     */
    private function mcp(array $argv): int
    {
        // The MCP surface is opt-in: `milpa/mcp-server` does not ship with the app. An app without it is the honest
        // default, not an error — the same exit the skeleton's `bin/mcp-server.php` always gave, on STDERR because
        // STDOUT belongs to the protocol.
        if (!Capabilities::installed('mcp') || !class_exists(\Milpa\McpServer\JsonRpcService::class)) {
            fwrite(\STDERR, 'MCP surface not enabled. Run: php bin/coa capabilities:enable milpa/mcp-server  (or: composer require milpa/mcp-server)' . \PHP_EOL);

            return 0;
        }

        if (\in_array('--child', $argv, true)) {
            // A kernel that refuses to boot must not say so on STDOUT: `run()` would print its `✗` there, and there
            // is the protocol. It goes to STDERR, where the supervisor reads the last line to tell the client why.
            try {
                return $this->mcpChild();
            } catch (\Throwable $e) {
                fwrite(\STDERR, '✗ ' . $e->getMessage() . \PHP_EOL);

                return 1;
            }
        }

        $hijo = [PhpBinary::path(), $this->coa(), 'mcp', '--child'];
        fwrite(\STDERR, 'milpa · ' . Capabilities::CLI . 'mcp — MCP stdio server ready (close stdin to stop)' . \PHP_EOL);

        return (new KernelSupervisor(static fn (): array => $hijo, $this->root, \STDIN, \STDOUT, \STDERR))->relay();
    }

    /**
     * The child of `coa mcp`: boots the SAME kernel as `coa` and serves until the client closes or the house changes.
     *
     * It asks {@see KernelDefinition} twice per request. BEFORE: if another process changed the house, this child
     * does not run the request — it leaves, and the supervisor hands the same line to a clean child. AFTER: if the
     * request itself changed the house (a promotion, a plugin enabled, a config written), it has already answered;
     * it leaves so the next request meets the kernel of now.
     */
    private function mcpChild(): int
    {
        $definicion = KernelDefinition::before($this->root);
        $kernel = $this->kernel();
        $registro = $kernel->toolRegistry();
        if (!$registro instanceof \Milpa\ToolRuntime\ToolRegistry) {
            fwrite(\STDERR, 'milpa · ' . Capabilities::CLI . 'mcp — no tool registry wired, exiting.' . \PHP_EOL);

            return 1;
        }
        // Everything the app declares, not only what the plugins booted — the same catalogue the skeleton's
        // `bin/mcp-server.php` projected, so a client sees the same tools it always saw.
        $operaciones = \Milpa\AppRuntime\Support\Operations::all($kernel, $this->root);
        $dispatcher = \Milpa\AppRuntime\Support\AppKernel::dispatcherOf($kernel);
        (new McpProjector($dispatcher))->projectAll($operaciones, $registro, $kernel->container());
        $servicio = new \Milpa\McpServer\JsonRpcService($registro, $dispatcher);
        $porHerramienta = [];
        foreach ($operaciones as $operacion) {
            $porHerramienta[McpProjector::toolName($operacion->name)] = $operacion;
        }
        // WHO CALLS OVER THIS PIPE (greenhouse decisions/0526): a token the house minted, presented in the environment
        // the client launched this server with, is its actor and its scopes — the channel's policy judges them. Without
        // one, `stdio` keeps its `*` for what changes nothing; what lasts is refused at the door below.
        $identidad = PresentedToken::identity($kernel->container());
        $quien = static fn (string $id): ToolContext => $identidad !== null
            ? ToolContext::stdio($id, $identidad->actor->id ?? 'stdio', PresentedToken::scopes($identidad, ['*']))
            : ToolContext::stdio($id);
        if (PresentedToken::declaresNoScopes($identidad)) {
            // The client reads the judge's sentence call by call; whoever launched the server reads why, once, here.
            fwrite(\STDERR, PresentedToken::refusal($identidad, 'milpa · ' . Capabilities::CLI . 'mcp — the token in ' . PresentedToken::ENV . ' verifies: every call that asks for a scope is refused.') . \PHP_EOL);
        }
        $definicion->takeInIncluded();

        $escribir = static function (array $respuesta): void {
            fwrite(\STDOUT, json_encode($respuesta, \JSON_UNESCAPED_SLASHES) . "\n");
            fflush(\STDOUT);
        };

        while (($linea = fgets(\STDIN)) !== false) {
            $linea = trim($linea);
            if ($linea === '') {
                continue;
            }
            if (($porque = $definicion->staleBecause()) !== null) {
                return $this->mcpSale($definicion, $porque, 'before running a request');
            }

            $pedido = json_decode($linea, true);
            if (!\is_array($pedido)) {
                $escribir(['jsonrpc' => '2.0', 'error' => ['code' => -32700, 'message' => 'Parse error'], 'id' => null]);
                continue;
            }

            if (($pedido['method'] ?? null) === 'ping') {
                // MCP's liveness check — and the supervisor's way to ask, in silence, whether this kernel is current.
                if (\array_key_exists('id', $pedido)) {
                    $escribir(['jsonrpc' => '2.0', 'id' => $pedido['id'], 'result' => new \stdClass()]);
                }
            } elseif (($pedido['method'] ?? null) === 'tools/call' && ($negada = $this->mcpPorLaPuerta($pedido, $porHerramienta)) !== null) {
                $escribir($negada);
            } else {
                // This transport carries no auth: ToolContext::stdio() is the context for exactly this case.
                /** @var array<string, mixed> $pedido */
                $respuesta = $servicio->handle($pedido, $quien((string) ($pedido['id'] ?? uniqid('mcp-', true))));
                if ($respuesta !== null) {
                    $escribir($respuesta);
                }
            }

            if (($porque = $definicion->staleBecause()) !== null) {
                return $this->mcpSale($definicion, $porque, 'after the request that changed it');
            }
        }

        return 0;
    }

    /**
     * The door of `coa mcp` for one `tools/call`: the answer when the house answers it here, or null to let it run.
     *
     * An MCP client sees what any tool failure looks like on this server — a `tools/call` RESULT, not a JSON-RPC
     * error: `isError: true` and the one text part every tool of this house answers with (`success`, `error`, `meta`),
     * so a model reads why and what to type instead of seeing its request fail as a protocol fault. `meta.code` says
     * which refusal (`UNSIGNED_LASTING_CHANGE` or `CONSENT_NEEDS_SIGNATURE`) and `meta.sign` carries the terminal line
     * that runs it signed (greenhouse decisions/0526). A call that continues a signed sequence is answered here too,
     * cited through the terminal's runner. A tool the house does not declare as an operation is not judged here.
     *
     * @param array<string, mixed>     $pedido
     * @param array<string, Operation> $porHerramienta
     *
     * @return array<string, mixed>|null
     */
    private function mcpPorLaPuerta(array $pedido, array $porHerramienta): ?array
    {
        $params = \is_array($pedido['params'] ?? null) ? $pedido['params'] : [];
        $nombre = \is_string($params['name'] ?? null) ? $params['name'] : '';
        $operacion = $porHerramienta[$nombre] ?? null;
        if ($operacion === null) {
            return null;
        }
        /** @var array<string, mixed> $entrada the call's own arguments — a confirm token is the transport's, not the operation's */
        $entrada = array_diff_key(\is_array($params['arguments'] ?? null) ? $params['arguments'] : [], ['confirm_token' => true]);
        $sigue = new \stdClass();
        // Over MCP nobody holds the keys: a call continues only under a receipt its own operation signed (0546).
        $r = $this->porLaPuertaSinFirma(Capabilities::CLI . 'mcp', $operacion, $entrada, static fn (): object => $sigue, soloSuRecibo: true, judgedAfter: true);
        if ($r === $sigue) {
            return null;
        }
        $r = \is_array($r) ? $r : ['ok' => false, 'error' => 'the call answered nothing'];
        $ok = ($r['ok'] ?? true) !== false;
        $meta = ['tool' => $nombre, 'channel' => 'mcp'];
        if (\is_string($r['refused'] ?? null)) {
            $meta += [
                'code' => $r['refused'] === 'consent' ? 'CONSENT_NEEDS_SIGNATURE' : 'UNSIGNED_LASTING_CHANGE',
                'type' => 'error',
                'sign' => $r['sign'] ?? null,
            ];
        }
        $texto = json_encode([
            'success' => $ok,
            'data' => $ok ? $r : null,
            'message' => null,
            'error' => $ok ? null : ($r['error'] ?? 'refused'),
            'meta' => $meta,
        ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return [
            'jsonrpc' => '2.0',
            'id' => $pedido['id'] ?? null,
            'result' => ['content' => [['type' => 'text', 'text' => $texto]], 'isError' => !$ok],
        ];
    }

    /** A stale child of `coa mcp` leaves: it says why on STDERR and lets the next process compile what changed. */
    private function mcpSale(KernelDefinition $definicion, string $porque, string $cuando): int
    {
        $definicion->forgetCompiled();
        fwrite(\STDERR, 'milpa · ' . Capabilities::CLI . "mcp — the house changed ({$porque}), {$cuando}: a clean process takes over" . \PHP_EOL);

        return KernelSupervisor::STALE;
    }

    /** The script a supervisor starts its children with — this app's `bin/coa`. */
    private function coa(): string
    {
        $script = $this->root . '/bin/coa';

        return is_file($script) ? $script : (string) (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: $script);
    }

    private function panelEnJson(InspectableSections $secciones): int
    {
        $salida = [];
        foreach ($secciones->all() as $seccion) {
            $salida[] = [
                'id' => $seccion['id'],
                'title' => $seccion['title'],
                'state' => $seccion['provider']->state(),
            ];
        }

        $this->line((string) json_encode(['sections' => $salida], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

        return 0;
    }

    private function pantalla(OperationsScreen|AgentScreen|ConsoleScreen $pantalla, ?KernelDefinition $definicion = null): int
    {
        if (!(\function_exists('stream_isatty') && @stream_isatty(\STDIN))) {
            $this->line($pantalla->render());

            return 0;
        }

        // LA PANTALLA ES DE LA PANTALLA, Y NADIE MÁS ESCRIBE EN ELLA.
        //
        // Un TUI pinta con secuencias ANSI sobre la terminal completa, así que CUALQUIER escritura
        // ajena la destruye: un `PHP Warning` de una operación, un `echo` olvidado en un plugin, un
        // aviso de deprecación de una dependencia. No es hipotético — un desajuste de versiones
        // escupió un stack trace de PHP encima de la conversación y la pantalla quedó ilegible, con
        // el agente funcionando perfectamente detrás.
        //
        // Los avisos NO se pierden: van al log de la app, que es donde se leen sin pelearse por el
        // mismo espacio. Lo que se apaga es el canal, no el hecho. Y sólo mientras el TUI corre —
        // fuera de él, la CLI sigue diciendo lo que tenga que decir por su salida de siempre.
        $mostrarErrores = \ini_get('display_errors');
        \ini_set('display_errors', '0');
        $bitacora = \ini_get('error_log');
        $log = $this->root . '/var/coa-tui.log';
        if (@is_dir(\dirname($log)) || @mkdir(\dirname($log), 0o775, true)) {
            \ini_set('error_log', $log);
        }

        // Y SE LE AVISA A QUIEN ESCRIBE A PROPÓSITO. `display_errors` sólo gobierna los avisos que
        // PHP emite; un `fwrite(STDERR)` explícito pasa por encima — verificado. El logger de esta
        // app es justo eso, así que se le dice que la pantalla está tomada.
        \Milpa\AppRuntime\Support\StderrLogger::pantallaTomada(true);

        try {
            return $this->correrPantalla($pantalla, $definicion);
        } finally {
            \Milpa\AppRuntime\Support\StderrLogger::pantallaTomada(false);
            // Se restaura PASE LO QUE PASE: dejar los avisos apagados después de salir del TUI
            // convertiría un arreglo de superficie en una ceguera del proceso entero.
            \ini_set('display_errors', $mostrarErrores === false ? '1' : $mostrarErrores);
            if ($bitacora !== false) {
                \ini_set('error_log', $bitacora);
            }
        }
    }

    /** El bucle en sí, para que el restaurador de arriba tenga un `finally` que lo abrace. */
    private function correrPantalla(OperationsScreen|AgentScreen|ConsoleScreen $pantalla, ?KernelDefinition $definicion = null): int
    {
        $terminal = new StreamTerminal('coa');
        $vigia = $definicion !== null ? new StaleWatchTerminal($terminal, $definicion) : null;
        $this->vigia = $vigia;

        // CON QUÉ PINTAR SIN SALIR DEL BUCLE: la pantalla del agente es síncrona y, mientras el
        // agente trabaja, el bucle no vuelve a pasar. Sin esto se queda idéntica los ~16 segundos que
        // tarda una vuelta, y quedarse idéntica es indistinguible de estar colgada.
        if ($pantalla instanceof AgentScreen) {
            $pantalla->paintOn($terminal);
        }

        $pantalla->loop()->runOn($vigia ?? $terminal);

        // A stale child leaves with what it was showing, so its supervisor opens the next one there: the section of
        // the panel, the operation the shell had the focus on, the chat's session and what the person had typed —
        // and whether it was already sent and held (greenhouse decisions/0507, 0519).
        if ($vigia !== null && $vigia->staleBecause() !== null) {
            $definicion->forgetCompiled();
            $mostrando = match (true) {
                $pantalla instanceof ConsoleScreen => $pantalla->currentSectionId(),
                $pantalla instanceof OperationsScreen => $pantalla->loop()->focusedId(),
                default => (new ChatHandoff($this->sesionDelChatId, $pantalla->borrador(), $pantalla->retenida(), $pantalla->contraofertaRetenida()))->encode(),
            };
            $entrega = @fopen('php://fd/3', 'w');
            if (\is_resource($entrega)) {
                fwrite($entrega, $mostrando . "\n" . ($vigia->settled() ? KernelSupervisor::SETTLED : ''));
                fclose($entrega);
            }

            return KernelSupervisor::STALE;
        }

        return 0;
    }

    /**
     * El ancho y el alto de la terminal, o un tamaño razonable si no hay una.
     *
     * @return array{0: int, 1: int}
     */
    private function tamano(): array
    {
        $terminal = new StreamTerminal('coa');

        return [$terminal->columns(), $terminal->rows()];
    }

    /**
     * Le pregunta al agente, por el MISMO camino que `coa agent`.
     *
     * La pantalla no arma el orquestador ni elige proveedor: eso lo sabe `AgentOperations`, y
     * repetirlo aquí sería un segundo camino a lo mismo — como se llega a que la terminal y el TUI
     * contesten distinto.
     *
     * @return array{ok: bool, answer?: string, steps?: int, tools?: int, error?: string, hint?: string}
     */
    private function preguntarAlAgente(string $prompt): array
    {
        // `/sessions` y `/sessions <id>` SE ATIENDEN AQUÍ, antes de llegar al agente.
        //
        // Cambiar de sesión no es una pregunta: es cambiar el sujeto de la conversación. Mandarlo al
        // modelo gastaría una vuelta y una llamada al proveedor para que conteste sobre algo que el
        // sistema ya sabe — y peor, lo contestaría interpretando en vez de haciendo.
        //
        // Y traer «todo el contexto» no cuesta nada: el chat relee la sesión en cada frame, así que
        // cambiar el id ES traerse el plan, los pendientes, los permisos y la pregunta abierta de la
        // otra. El estado no vive en la pantalla.
        if (str_starts_with($prompt, '/sessions')) {
            return $this->cambiarDeSesion(trim(mb_substr($prompt, \strlen('/sessions'))));
        }

        /** @var array{ok: bool, answer?: string, steps?: int, tools?: int, compacted?: bool, error?: string, hint?: string, paused?: bool, exhausted?: bool, interrupted?: bool} $r */
        $r = $this->correr('agent', ['prompt' => $prompt, 'session' => $this->sesionDelChatId])
            ?? ['ok' => false, 'error' => 'esta app no declara la operación `agent`'];

        return $r;
    }

    /**
     * Lista las sesiones, o se cambia a una — el `/sessions` del chat.
     *
     * Sin argumento enumera con lo que hace falta para elegir: en qué va cada una, cuántos pendientes
     * tiene, y **cuánto quedó sin explicar** ({@see SessionOperations}). Con un id, cambia — y si ese
     * id no existe, lo dice en vez de abrir una sesión vacía con ese nombre, que es lo que haría un
     * default silencioso y dejaría a alguien hablándole a una sesión que creía que ya tenía historia.
     *
     * @return array{ok: bool, answer?: string, error?: string}
     */
    private function cambiarDeSesion(string $id): array
    {
        /** @var array{ok: bool, sessions?: list<array<string, mixed>>}|null $listado */
        $listado = $this->correr('agent:sessions', []);
        $sesiones = \is_array($listado) && \is_array($listado['sessions'] ?? null) ? $listado['sessions'] : [];

        if ($id === '') {
            if ($sesiones === []) {
                return ['ok' => true, 'answer' => 'no hay sesiones todavía. Escribe algo y ésta se abre sola.'];
            }

            $lineas = ['sesiones — escribe `/sessions <id>` para cambiarte:'];
            foreach ($sesiones as $s) {
                $sin = \is_int($s['unexplained'] ?? null) ? $s['unexplained'] : 0;
                $lineas[] = sprintf(
                    '  %-18s %-20s %d pendiente(s)%s%s',
                    (string) ($s['session'] ?? '?'),
                    (string) ($s['state'] ?? '?'),
                    \is_int($s['pending'] ?? null) ? $s['pending'] : 0,
                    $sin > 0 ? sprintf(' · %d cambio(s) sin explicar', $sin) : '',
                    ((string) ($s['session'] ?? '')) === $this->sesionDelChatId ? '   ← estás aquí' : '',
                );
            }

            return ['ok' => true, 'answer' => implode("\n", $lineas)];
        }

        $existe = false;
        foreach ($sesiones as $s) {
            if (((string) ($s['session'] ?? '')) === $id) {
                $existe = true;

                break;
            }
        }

        if (!$existe) {
            return ['ok' => false, 'error' => "no existe la sesión «{$id}» — `/sessions` te las lista"];
        }

        $this->sesionDelChatId = $id;

        return ['ok' => true, 'answer' => "ahora estás en «{$id}». Su plan y sus pendientes ya están aquí."];
    }

    /**
     * La sesión sobre la que corre el chat, releída en cada frame.
     *
     * Se relee y no se guarda porque cambia con cada vuelta: el plan que el agente acaba de escribir,
     * el pendiente que acaba de cerrar, la pregunta que acaba de dejar abierta. Una copia guardada en
     * la pantalla sería la de hace un rato, y una interfaz que enseña un estado viejo con cara de
     * actual es peor que una que no lo enseña.
     */
    private function sesionDelChat(): ?Session
    {
        // El mismo almacén que resuelve la operación `agent`, por la misma vía: dos lugares que
        // decidan dónde viven las sesiones son dos lugares donde pueden dejar de coincidir, y el día
        // que lo hicieran el TUI pintaría una sesión que el agente no está escribiendo.
        return (new AgentOperations($this->kernel()->container()))
            ->sessionStore()
            ?->load($this->sesionDelChatId);
    }

    /**
     * @return array{ok: bool, granted?: string|null, error?: string}
     */
    /**
     * La pregunta abierta de un sub-agente DIRECTO de la sesión del chat, o `null` (Q-P19-Q).
     *
     * Se relee del almacén en cada consulta — reproyección, no foto: un hijo que pausó mientras el
     * humano leía tiene que aparecer sin reabrir nada. Sólo hijos directos: la profundidad 1 es la
     * del spawner, y esta lectura no debe ver más árbol que el que existe.
     *
     * @return array{session: string, question: string, options: list<string>}|null
     */
    private function preguntaDeHijoPausado(): ?array
    {
        $almacen = $this->almacenDeSesiones();
        if ($almacen === null) {
            return null;
        }

        foreach ($almacen->ids() as $id) {
            if (!str_starts_with($id, $this->sesionDelChatId . '.sub-')) {
                continue;
            }
            $hijo = $almacen->load($id);
            // `parentId` del stream, no el prefijo del nombre: el nombre es convención del spawner,
            // la filiación es un hecho apendado — y es el hecho el que decide.
            if ($hijo === null || $hijo->parentId !== $this->sesionDelChatId || $hijo->question === null) {
                continue;
            }

            return [
                'session' => $id,
                'question' => $hijo->question->question,
                'options' => $hijo->question->options,
                // What the screen needs to show a promotion's code and to say which question it answers
                // (greenhouse decisions/0633): the id and the fact, not only the sentence.
                'id' => $hijo->question->id,
                'why' => $hijo->question->why,
            ];
        }

        return null;
    }

    /**
     * Contesta la pregunta de un sub-agente, por la MISMA operación que contesta las propias.
     *
     * @param array<string, mixed> $seen what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, granted?: string|null, error?: string}
     */
    private function contestarAlHijo(string $hijo, string $respuesta, array $seen = []): array
    {
        /** @var array{ok: bool, granted?: string|null, error?: string} $r */
        $r = $this->correr('agent:answer', ['session' => $hijo, 'answer' => $respuesta] + self::seen($seen))
            ?? ['ok' => false, 'error' => 'esta app no declara la operación `agent:answer`'];

        return $r;
    }

    /**
     * Contesta la pregunta pendiente de la sesión del chat — el `agent:answer` sin salir del TUI.
     *
     * @param array<string, mixed> $seen what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, granted?: string|null, error?: string}
     */
    private function contestarEnElChat(string $respuesta, array $seen = []): array
    {
        /** @var array{ok: bool, granted?: string|null, error?: string} $r */
        $r = $this->correr('agent:answer', ['session' => $this->sesionDelChatId, 'answer' => $respuesta] + self::seen($seen))
            ?? ['ok' => false, 'error' => 'esta app no declara la operación `agent:answer`'];

        return $r;
    }

    /**
     * Cómo contraoferta el chat: el texto libre va como `counter`, no como `answer` (decisions/0064).
     *
     * @param array<string, mixed> $seen what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, countered?: string, granted?: string|null, error?: string}
     */
    private function contraofertarEnElChat(string $contra, array $seen = []): array
    {
        /** @var array{ok: bool, countered?: string, granted?: string|null, error?: string} $r */
        $r = $this->correr('agent:answer', ['session' => $this->sesionDelChatId, 'counter' => $contra] + self::seen($seen))
            ?? ['ok' => false, 'error' => 'esta app no declara la operación `agent:answer`'];

        return $r;
    }

    /**
     * The chat's «sí, pero…»: a structural envelope goes to agent:answer as `envelope`, which meets it
     * against the gate's declared ceiling AT THE GATE and runs the same call if it fits — the TUI
     * projection of the structural counter (greenhouse evidence/0299, decisions/0067).
     *
     * @param array<string, string> $sobre
     * @param array<string, mixed>  $seen  what the screen showed of the question (greenhouse decisions/0633)
     *
     * @return array{ok: bool, granted?: string|null, envelope?: array<string, mixed>, tightened?: list<string>, error?: string}
     */
    private function apretarEnElChat(array $sobre, array $seen = []): array
    {
        /** @var array{ok: bool, granted?: string|null, envelope?: array<string, mixed>, tightened?: list<string>, error?: string} $r */
        $r = $this->correr('agent:answer', ['session' => $this->sesionDelChatId, 'envelope' => $sobre] + self::seen($seen))
            ?? ['ok' => false, 'error' => 'esta app no declara la operación `agent:answer`'];

        return $r;
    }

    /**
     * What the screen showed, as the answer carries it (greenhouse decisions/0633): the question's id and, for a
     * question that names its bytes, their digest — nothing else rides along.
     *
     * @param array<string, mixed> $seen
     *
     * @return array<string, string>
     */
    private static function seen(array $seen): array
    {
        return array_filter(
            ['question' => $seen['question'] ?? null, 'digest' => $seen['digest'] ?? null],
            static fn (mixed $value): bool => \is_string($value) && $value !== '',
        );
    }

    /**
     * Corre una operación por nombre, o `null` si esta app no la declara.
     *
     * @param array<string, mixed> $entrada
     *
     * @return array<string, mixed>|null
     */
    private function correr(string $nombre, array $entrada): ?array
    {
        foreach ($this->all() as $operacion) {
            if ($operacion->name !== $nombre) {
                continue;
            }

            $handler = $operacion->handler;
            if (\is_callable($handler)) {
                // THE CHAT SIGNS FOR NOBODY EITHER (greenhouse decisions/0526): a turn is an `agent` call on the chat's
                // session and an answer is an `agent:answer` — both lasting changes, run as the terminal's `*` until now.
                $r = $this->porLaPuertaSinFirma(Capabilities::CLI . 'chat', $operacion, $entrada, static fn (array $e): mixed => $handler($e));

                return \is_array($r) ? $r : null;
            }
        }

        return null;
    }

    /**
     * Lo que esta app sabe hacer, agrupado por si muta.
     *
     * La lista se DERIVA de los átomos, así que no puede quedar desactualizada respecto de lo que
     * realmente hay. Una ayuda escrita a mano es el primer archivo que miente cuando alguien instala
     * un plugin.
     */
    /**
     * Explica el estado arquitectónico de esta app SIN bootearla.
     *
     * Aquí sólo se RENDERIZA: el diagnóstico lo produce {@see AppDoctor} como valor, para que el mismo
     * cálculo sirva a una terminal, a un TUI y a un agente sin que ninguno tenga que parsear lo que
     * otro imprimió — y para que se pueda probar sin capturar salida.
     */
    /**
     * `coa update [paquete…] [--dry-run] [--accept-unconfined=<risk>]` — sin kernel, y en seco por defecto no: se pide.
     *
     * @param list<string> $resto
     */
    private function actualizarSinKernel(array $resto): int
    {
        [$aceptado, $malDicho] = self::unconfinedAccepted($resto);
        if ($malDicho !== null) {
            $this->line('✗ ' . $malDicho);

            return 1;
        }
        $seco = \in_array('--dry-run', $resto, true);
        $paquetes = array_values(array_filter($resto, static fn (string $a): bool => !str_starts_with($a, '-')));

        // THE UPDATE BOOTS A STAGE BEFORE IT LANDS (greenhouse decisions/0527): no kernel is needed for that either.
        $staged = new StagedComposerRunner($this->root, new HouseBootWitness($this->root, $this->bootProbe ?? new BootProbe(), unconfinedAccepted: $aceptado));
        $r = \Milpa\DevTools\Doctor\Update::apply($this->root, $seco, $paquetes, $staged) + $staged->said();

        foreach ($r as $clave => $valor) {
            if ($clave === 'would' && \is_array($valor)) {
                $this->line('would:');
                foreach ($valor as $linea) {
                    $this->line('  ' . (string) $linea);
                }

                continue;
            }
            if ($clave === 'changed' && \is_array($valor)) {
                $this->line('changed:' . ($valor === [] ? ' nada se movió' : ''));
                foreach ($valor as $nombre => $par) {
                    $this->line(sprintf('  %-26s %s → %s', $nombre, (string) ($par['from'] ?? '—'), (string) ($par['to'] ?? '—')));
                }

                continue;
            }
            $this->line(sprintf('%-12s %s', $clave . ':', \is_scalar($valor) ? (string) $valor : (string) json_encode($valor)));
        }

        return ($r['ok'] ?? false) === true ? 0 : 1;
    }

    /**
     * The risk a person accepts BY NAME with `--accept-unconfined="<the risk>"` — what lets the boot of what Composer
     * would install run unconfined on a machine that cannot confine it (greenhouse decisions/0627, Rod's answer 1).
     * This console is the only door that carries it: no operation carries it in its input (C11 review of 0627, H-1),
     * and `capabilities:enable` receives it from here, beside its input (greenhouse decisions/0630).
     * Whether the words name a risk is the witness's to judge ({@see HouseBootWitness::acceptance()}).
     *
     * The flag without `=` is refused, not read: its words would become a package name. Given twice, it is refused
     * too — which of the two was meant is not this parser's to guess (C11 review of 0627, L-2).
     *
     * @param list<string> $resto
     *
     * @return array{0: ?string, 1: ?string} the words given (null when none), and why the flag was refused (null when it was not)
     */
    private static function unconfinedAccepted(array $resto): array
    {
        $dichos = [];
        foreach ($resto as $arg) {
            if ($arg === '--accept-unconfined') {
                return [null, '--accept-unconfined takes its words after "=": --accept-unconfined="<the risk you accept>". Nothing ran.'];
            }
            if (str_starts_with($arg, '--accept-unconfined=')) {
                $dichos[] = substr($arg, \strlen('--accept-unconfined='));
            }
        }
        if (\count($dichos) > 1) {
            return [null, '--accept-unconfined was given more than once: say the risk you accept once. Nothing ran.'];
        }

        return [$dichos[0] ?? null, null];
    }

    /**
     * `coa repair <paquete> [--accept-unconfined=<risk>]` — sin kernel, por lo mismo que {@see doctor()}.
     *
     * @param list<string> $resto
     */
    private function repararSinKernel(array $resto): int
    {
        [$aceptado, $malDicho] = self::unconfinedAccepted($resto);
        if ($malDicho !== null) {
            $this->line('✗ ' . $malDicho);

            return 1;
        }
        $paquete = '';
        $seco = false;
        foreach ($resto as $arg) {
            if (str_starts_with($arg, '--package=')) {
                $paquete = substr($arg, 10);
            } elseif ($arg === '--dry-run') {
                $seco = true;
            } elseif ($paquete === '' && !str_starts_with($arg, '-')) {
                // POSICIONAL TAMBIÉN, como el resto de esta CLI: lo obligatorio se teclea sin bandera.
                $paquete = $arg;
            }
        }

        if ($paquete === '') {
            $this->line('usage: php bin/coa repair <package>   — the one `coa doctor` names in its `action`');

            return 1;
        }

        // As recovery (decisions/0527): what a repair installs is what a house that may not boot is missing.
        $staged = new StagedComposerRunner($this->root, new HouseBootWitness($this->root, $this->bootProbe ?? new BootProbe(), unconfinedAccepted: $aceptado), recovery: true);
        $r = Repair::apply($this->root, $paquete, $seco, null, $staged) + $staged->said();

        foreach ($r as $clave => $valor) {
            $this->line(sprintf('%-12s %s', $clave . ':', \is_scalar($valor) ? (string) $valor : (string) json_encode($valor)));
        }

        return ($r['ok'] ?? false) === true ? 0 : 1;
    }

    private function doctor(): int
    {
        $declarados = $this->root . '/config/plugins.php';
        if (!is_file($declarados)) {
            $this->line('✗ no config/plugins.php — this app declares no plugins');

            return 1;
        }

        /** @var list<string> $clases */
        $clases = require $declarados;
        $reporte = (new AppDoctor())->diagnose($clases, $this->root);

        $this->line('coa doctor · ' . \count($clases) . ' plugin(s) declared');
        $this->line('');

        // LO QUE LOS DOS ARCHIVOS DECLARAN A LA VEZ (greenhouse evidence/0145).
        //
        // `.milpa/agent.json` gana sobre `config/app.php`, así que una llave declarada en ambos deja
        // de tener efecto en el archivo que la persona abre — y sin esto se entera cambiando el valor
        // y viendo que no pasa nada. Prohibir la edición a mano no está a nuestro alcance; que la
        // divergencia sea invisible sí lo estaba.
        $delApp = @include $this->root . '/config/app.php';
        $delApp = \is_array($delApp) ? $delApp : [];
        $enAmbos = MachineOverlay::divergencias($delApp, $this->root);

        foreach ($enAmbos as $ruta) {
            $this->line("  ! «{$ruta}» está en config/app.php Y en .milpa/agent.json — gana el segundo");
        }

        // THE DOOR ON ORIGINS NOBODY WROTE (greenhouse decisions/0533): a house made before 0.201 declared its
        // rpId alone, and boots on the origins derived from it. Said here, with the act that writes them.
        $origenes = \in_array(PasskeyPlugin::class, $clases, true) && \is_array($delApp['passkey'] ?? null)
            ? PasskeyPlugin::undeclaredOrigins($delApp['passkey'])
            : null;
        if ($origenes !== null) {
            $this->line('  ! ' . $origenes);
        }
        // …and the origins the process serving it adds (greenhouse decisions/0534): the Desktop's port is in no file.
        $servidos = \in_array(PasskeyPlugin::class, $clases, true) && \is_array($delApp['passkey'] ?? null)
            ? PasskeyPlugin::servedOriginsNotice($delApp['passkey'])
            : null;
        if ($servidos !== null) {
            $this->line('  · ' . $servidos);
        }

        if ($enAmbos !== [] || $origenes !== null || $servidos !== null) {
            $this->line('');
        }

        foreach ($reporte->unreadable as $ilegible) {
            $this->line('  ✗ ' . $ilegible);
        }

        // Surface AppDoctor disk warnings (invalid screens/components JSON, unwired phpstan-rules/testing,
        // unregistered plugins) and installed-but-unwired capabilities (greenhouse decisions/0650).
        /** @var list<string> $doctorWarnings */
        $rawWarnings = get_object_vars($reporte)['warnings'] ?? [];
        $doctorWarnings = \is_array($rawWarnings)
            ? array_values(array_filter($rawWarnings, 'is_string'))
            : [];
        $vendorDir = $this->root . '/vendor';
        if (is_dir($vendorDir)) {
            foreach (Capabilities::declaredBy($vendorDir) as $package => $manifest) {
                $missingWiring = Capabilities::unwired($this->root, $manifest, $package);
                if ($missingWiring !== []) {
                    $doctorWarnings[] = \sprintf(
                        'Capability %s is installed but unwired: %s',
                        $package,
                        implode(', ', $missingWiring),
                    );
                }
            }
        }
        $proposalSummary = (new \Milpa\AppRuntime\Proposals\ProposalStore($this->root))->summary();
        if ($proposalSummary['open'] > 0) {
            $doctorWarnings[] = \sprintf(
                '%d open agent proposal(s) awaiting human review — run: %sproposals:list',
                $proposalSummary['open'],
                Capabilities::cli(),
            );
        }
        if ($doctorWarnings !== []) {
            foreach ($doctorWarnings as $warning) {
                $this->line('  ! ' . $warning);
            }
            $this->line('');
        }

        foreach ($reporte->plugins as $plugin) {
            $provee = $plugin['provides'] === [] ? '—' : implode(', ', $plugin['provides']);
            $pide = $plugin['requires'] === [] ? '—' : implode(', ', $plugin['requires']);
            $this->line(sprintf('  %-22s provee: %-24s pide: %s', $plugin['name'], $provee, $pide));
        }

        $this->line('');

        foreach ($reporte->missing as $falta) {
            $id = \is_string($falta['id'] ?? null) ? $falta['id'] : (string) json_encode($falta);
            $this->line("  ✗ nadie provee «{$id}»");
        }

        // Lo aprendible del resolver, tal cual viene: qué pasó, POR QUÉ, cómo se arregla y a qué
        // lección lleva. Reformularlo aquí sería empeorarlo — y las `recommendedActions` son lo que un
        // agente puede aplicar sin interpretar nada, que es la diferencia entre un error que se lee y
        // uno que se opera.
        foreach ($reporte->errors as $error) {
            $this->line('');
            $this->line('  ' . (string) $error['code'] . ': ' . (string) $error['message']);
            $this->line('    why:   ' . (string) $error['why']);
            foreach ((array) $error['fixes'] as $arreglo) {
                $this->line('    fix:   ' . (string) $arreglo);
            }
            foreach ((array) $error['recommendedActions'] as $accion) {
                $this->line('    action: ' . (string) json_encode($accion));
            }
            $aprende = (array) $error['learn'];
            $academia = $aprende['academy'] ?? null;
            if (\is_array($academia) && \is_string($academia['es'] ?? null)) {
                $this->line('    learn: ' . $academia['es']);
            }
        }

        $this->line('');
        $this->line($reporte->ok() ? '✓ el grafo cierra' : '✗ esta app no va a arrancar así');

        // A SECRET HAS ONE PLACE TO LIVE (greenhouse evidence/1161). Stopping a trial from copying the envelope
        // does not remove a copy a house already made: a trial opened before the update keeps it until it is
        // decided. Name each one, with the step that erases it, so no secret lingers unseen.
        foreach (SecretFiles::trialsHoldingASecret($this->root) as $ensayo) {
            $this->line("  ! trial «{$ensayo}» still holds a copy of a file this house keeps a secret in — "
                . 'discard it: ' . Capabilities::cli() . "sandbox:discard --workspace={$ensayo} --sign");
        }

        // WHAT CONTAINS WHAT AN AGENT RUNS HERE (greenhouse decisions/0607, annex; evidence/1181). Two things can:
        // this machine confines a trial, or the house runs inside something that holds it and says so. Without the
        // first there is no trial — the change is asked for and then written in the house itself — and nothing said
        // so. One line, never a failure: this exit is `coa update`'s boot check. The runner is asked, not probed again.
        //
        // IN EVERY STATE (greenhouse decisions/0612): a declared house is always said — «declared, not checked» —
        // because the house cannot check what it declares, and a doctor that says nothing reads as a house that is
        // safe (evidence/1186). And the runner is asked whether bubblewrap is there at all, so the step never tells
        // a person to install what is installed and merely refused a namespace.
        $ensayos = $this->trialRunner ?? new TrialRunner();
        $this->line(Containment::of($delApp, $this->root)->said($ensayos->available(), $ensayos->installed()));

        // WHAT A SERVER OF A HOUSE THAT LENDS RUNS IS NOT ASKED OF OPCACHE (greenhouse decisions/0615, the seventh
        // review; decided by Rod, 2026-10-13: a limit of whoever operates the house, said here). One line, to a house
        // that keeps a book of standing grants, and never a failure.
        if (\Milpa\AppRuntime\Standing\StandingLedger::forRoot($this->root)->exists()) {
            $this->line(\Milpa\AppRuntime\Support\CompiledCode::saidToAHouseThatLends(\ini_get('opcache.validate_timestamps'), \ini_get('opcache.revalidate_freq')));
        }

        // A GRAPH THAT CLOSES IS NOT A HOUSE THAT BOOTS (greenhouse evidence/1067): a 0.200.3 house moved to
        // 0.201.0 died in a plugin's boot() while this said «✓ el grafo cierra», exit 0 — and `coa update` reads
        // this exit as its boot check, so it printed `boots: 1`. The same fresh process the recovery path asks.
        $porQue = $reporte->ok() ? ($this->bootProbe ?? new BootProbe())->whyNot($this->root) : null;
        if ($porQue !== null) {
            $this->line('✗ this house does not boot: ' . $porQue);

            return 1;
        }

        // LAS PROMESAS QUE ESTA APP NO PUEDE CUMPLIR, cuando hay tabla que preguntar.
        //
        // `Reversibility::Guaranteed` compra menos escrutinio, y el perfil ya rechaza la prosa. Lo que
        // un perfil solo NO puede ver es si el nombre que declaró existe: `nothing-to-roll-back` es un
        // nombre bien formado para una operación que nadie escribió. Eso lo sabe la tabla.
        //
        // Va aquí y no al arranque porque es una pregunta de GRADUACIÓN: una app que prometió algo que
        // no puede hacer no está rota, está en deuda, y el doctor es donde esta casa dice en qué estado
        // arquitectónico está. Y va DESPUÉS del veredicto del grafo, envuelta, porque el doctor existe
        // justamente para el caso en que el kernel NO levanta — y una sección que necesita la tabla no
        // puede quitarle esa razón de ser.
        $this->promesasDeReversa();

        return $reporte->ok() ? 0 : 1;
    }

    /**
     * Reports the guaranteed rollbacks whose inverse this app does not offer.
     *
     * Silent when everything resolves: a report that prints a heading to say «nothing» trains people to
     * skip it. Silent too when the table cannot be composed — the graph verdict above already said the
     * app will not boot, and repeating it as a second failure would read as a second defect.
     */
    private function promesasDeReversa(): void
    {
        try {
            $rotas = RollbackContracts::findings($this->all());
        } catch (\Throwable $noSePudo) {
            // NO DEBER NADA Y NO HABER PODIDO PREGUNTAR NO SE VEN IGUAL.
            //
            // Esto callaba en los dos casos, así que un control positivo —«con la casa limpia, calla»—
            // no distinguía una casa sin deudas de una tabla que no se pudo componer. Un control que no
            // separa esas dos no controla nada, y `PluginManagementPlugin::operations()` lanza a
            // propósito cuando no hay registro en el contenedor: el silencio era alcanzable de verdad.
            $this->line('');
            $this->line('  ? no se pudieron leer las promesas de reversa: ' . $noSePudo->getMessage());

            return;
        }

        if ($rotas === []) {
            return;
        }

        $this->line('');
        $this->line('  promesas de reversa que esta app no puede cumplir:');
        foreach ($rotas as $hallazgo) {
            $this->line('  ✗ ' . $hallazgo);
        }
    }

    private function help(): int
    {
        $this->line('coa — the runtime of this app. Every command is a declared operation.');
        $this->line('');

        $lee = [];
        $muta = [];
        foreach ($this->all() as $operacion) {
            $fila = [$this->commandName($operacion), $operacion->description, $operacion->requiresConfirmation];
            $operacion->mutating ? $muta[] = $fila : $lee[] = $fila;
        }

        $this->section('They read', $lee);
        $this->section('They change something', $muta);

        // `doctor`, `shell` y `chat` NO son operaciones y por eso la lista derivada no las trae: se
        // enumeran aquí, que es la única excepción honesta a «la ayuda se deriva». Una capacidad que
        // existe y no se anuncia no la encuentra nadie — y `doctor` es justamente la que hace falta
        // cuando lo demás no corre.
        $this->line('  Also:');
        foreach ($this->also() as [, $written, $description]) {
            $this->line(\sprintf('    %-16s %s', $written, $description));
        }
        $this->line('');

        $this->line('  An operation that demands a signature runs with --sign; --json turns the output');
        $this->line('  into a one-line document, for a program.');

        return 0;
    }

    /**
     * What this terminal carries that is no operation, as the help announces it: the word a person types, how the
     * help writes it, and what it is. One list, so that a name near one of them is answered with it too.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function also(): array
    {
        $also = [];
        if (Capabilities::installed('devtools')) {
            $also[] = ['doctor', 'doctor', 'Explain the architectural state of this app WITHOUT booting it'];
            $also[] = ['repair', 'repair <package>', 'Install a package recommended by `' . Capabilities::cli() . 'doctor` and verify boot'];
            $also[] = ['update', 'update [--dry-run]', 'Update `milpa/*` packages and verify the app still boots'];
        }
        if (Capabilities::installed('mcp-server')) {
            $also[] = ['mcp', 'mcp', 'Serve this app\'s operations over MCP stdio'];
        }
        $also[] = ['shell', 'shell', 'Every operation, on one screen'];
        // `panel` only with the admin: it is what puts sections in the terminal. Without it the screen
        // would open on an empty state, and announcing a screen with nothing to show teaches that the
        // help lies — the same rule `chat` follows one line below.
        if (Capabilities::installed('admin')) {
            $also[] = ['panel', 'panel', 'Every section of this app, on one screen (or one: `panel <section>`, `--json`)'];
        }
        // `chat` sólo si el agente está instalado. Este framework es tiny por default: anunciar una
        // pantalla que no puede abrirse enseñaría que la ayuda miente, y `coa capabilities` es donde
        // se ve lo que falta con el `composer require` que lo enciende.
        if (Capabilities::installed('agent')) {
            $also[] = ['chat', 'chat [<session>]', 'The agent, in a session that outlives the process'];
        }

        return $also;
    }

    /**
     * Lo que falta, cómo se enciende, y dónde está el resto.
     *
     * Se dice **al intentar usarlo**, que es el único momento en que a alguien le importa. Un
     * mensaje que sólo dijera «no existe ese comando» dejaría a quien pregunta —persona o agente—
     * creyendo que se equivocó de nombre, cuando lo que pasa es que la app todavía no crece hasta ahí.
     */
    private function faltaCapability(string $queFalta, string $comando): int
    {
        $this->line('  ' . $queFalta);
        $this->line('');
        $this->line('    ' . $comando);
        $this->line('');
        $this->line('  `php bin/coa capabilities` lists everything this app can switch on.');

        return 1;
    }

    /**
     * What the terminal says to a person about a name that is no command: each sentence under a key, with its
     * English default. The dispatcher has no way yet for a host to pass its own words — the panel has one
     * ({@see \Milpa\Console\Tui\ScreenLabels}) — so today these keys only name the sentences; they are where a
     * catalogue would hang.
     */
    private const WORDS = [
        'terminal.no_such_command' => '✗ no such command «%s»',
        'terminal.a_group' => '«%s» is a group of commands, not one — it has',
        'terminal.begin_with' => 'these begin with «%s»',
        'terminal.did_you_mean' => 'did you mean',
        'terminal.everything' => '  `coa` alone lists every command.',
    ];

    private static function words(string $key, string ...$with): string
    {
        return \sprintf(self::WORDS[$key], ...$with);
    }

    /**
     * The commands a name that is no command may have meant, or null when it resembles none.
     *
     * A group without its verb is answered with what the group has; the beginning of a name, with the names that
     * begin so. A name a slip or two away is answered with the ones within reach — and, when it is a group that
     * was mistyped, with what that group has. How far «near» reaches grows with the name and stops at two: past
     * that, two different words start to look alike.
     *
     * @return array{words: string, subject: string, rows: list<array{0: string, 1: string, 2: bool}>}|null
     */
    private function near(string $comando): ?array
    {
        $word = rtrim($comando, ':');
        if ($word === '') {
            return null;
        }

        $rows = [];
        foreach ($this->all() as $operacion) {
            $name = $this->commandName($operacion);
            $rows[$name] = [$name, $operacion->description, $operacion->requiresConfirmation];
        }
        foreach ($this->also() as [$name, , $description]) {
            $rows[$name] ??= [$name, $description, false];
        }
        $beginning = static fn (string $with): array => array_filter($rows, static fn (array $row): bool => str_starts_with($row[0], $with));

        if (($its = $beginning($word . ':')) !== []) {
            return ['words' => 'terminal.a_group', 'subject' => $word, 'rows' => array_values($its)];
        }
        if (($those = $beginning($word)) !== []) {
            return ['words' => 'terminal.begin_with', 'subject' => $word, 'rows' => array_values($those)];
        }

        $reach = min(2, max(1, intdiv(\strlen($word), 4)));
        $far = static fn (string $name): int => levenshtein(strtolower($word), strtolower($name));
        $within = array_filter($rows, static fn (array $row): bool => $far($row[0]) <= $reach);

        if (!str_contains($word, ':')) {
            $groups = [];
            foreach (array_keys($rows) as $name) {
                if (str_contains($name, ':')) {
                    $group = explode(':', $name, 2)[0];
                    $groups[$group] = $far($group);
                }
            }
            asort($groups);
            $closest = array_key_first($groups);
            if ($closest !== null && $groups[$closest] <= $reach) {
                $within += $beginning($closest . ':');
            }
        }

        return $within === [] ? null : ['words' => 'terminal.did_you_mean', 'subject' => $word, 'rows' => array_values($within)];
    }

    /**
     * @param list<array{0: string, 1: string, 2: bool}> $filas
     */
    private function section(string $titulo, array $filas): void
    {
        if ($filas === []) {
            return;
        }

        usort($filas, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $ancho = max(array_map(static fn (array $f): int => mb_strlen($f[0]), $filas));

        $this->line($titulo . ':');
        foreach ($filas as [$nombre, $descripcion, $firma]) {
            $this->line(\sprintf(
                '  %s  %s%s',
                $nombre . str_repeat(' ', $ancho - mb_strlen($nombre)),
                $descripcion,
                $firma ? '  [firma]' : '',
            ));
        }
        $this->line('');
    }

    /**
     * The refusal for a word given with no flag that no required argument takes, or null when every word has a place.
     *
     * {@see tokens()} gives each bare word to the next REQUIRED argument, in order, and has always dropped the ones
     * left over. This names the first of those, and the flags the operation does declare.
     *
     * @param list<string> $argv tokens after the command name
     */
    private function surplus(Operation $operacion, array $argv): ?string
    {
        $modelo = (new CliProjector())->project($operacion);
        $required = \count(array_filter($modelo->flags, static fn (array $flag): bool => $flag['required']));
        $words = array_values(array_filter($argv, static fn (string $token): bool => !str_starts_with($token, '--')));
        if (!isset($words[$required])) {
            return null;
        }
        $flags = array_map(static fn (string $name): string => '--' . str_replace('_', '-', $name), array_keys($modelo->flags));

        return "«{$words[$required]}» was given without a flag, and «" . $this->commandName($operacion) . '» takes '
            . ($required === 0 ? 'no argument' : "only {$required}") . ' that way. Nothing ran. '
            . ($flags === [] ? 'It declares no flags.' : 'Name what it is: ' . implode(', ', $flags) . '.');
    }

    /**
     * Rearma los tokens que el runner espera, traduciendo de vuelta los nombres de la terminal.
     *
     * Lo OBLIGATORIO se escribe posicional —`make entity MiPlugin Cosa`— porque es la convención de
     * cualquier CLI; lo opcional va como `--bandera`. Y una llave `dry_run` del esquema se escribe
     * `--dry-run`: un esquema JSON no lleva guiones en sus llaves y una terminal no lleva guiones
     * bajos en sus opciones, y traducir cuesta menos que pedirle a alguna de las dos que ceda.
     *
     * @param list<string> $argv
     *
     * @return list<string>
     */
    private function tokens(Operation $operacion, array $argv): array
    {
        $modelo = (new CliProjector())->project($operacion);

        $posicionales = [];
        foreach ($modelo->flags as $nombre => $definicion) {
            if ($definicion['required']) {
                $posicionales[] = $nombre;
            }
        }

        $tokens = [];
        $siguiente = 0;

        foreach ($argv as $token) {
            if (!str_starts_with($token, '--')) {
                if (isset($posicionales[$siguiente])) {
                    $tokens[] = '--' . $posicionales[$siguiente] . '=' . $token;
                    ++$siguiente;
                }

                continue;
            }

            [$clave, $valor] = str_contains($token, '=')
                ? explode('=', substr($token, 2), 2)
                : [substr($token, 2), null];

            // `--sign` es de la compuerta de consentimiento, no del esquema: viaja tal cual.
            if ($clave === 'sign') {
                $tokens[] = '--sign';

                continue;
            }
            if ($clave === 'json') {
                continue;
            }

            $enEsquema = str_replace('-', '_', $clave);
            $tokens[] = $valor === null ? '--' . $enEsquema : '--' . $enEsquema . '=' . $valor;
        }

        return $tokens;
    }

    private function find(string $comando): ?Operation
    {
        foreach ($this->all() as $operacion) {
            if ($this->commandName($operacion) === $comando) {
                return $operacion;
            }
        }

        return null;
    }

    private function commandName(Operation $operacion): string
    {
        return CommandName::of($operacion->name);
    }

    /**
     * Los átomos de las dos fuentes: los plugins que arrancaron y lo que esta app enlista.
     *
     * @return list<Operation>
     */
    private function all(): array
    {
        if ($this->operations !== null) {
            return $this->operations;
        }

        $kernel = $this->kernel();
        \Milpa\AppRuntime\Agent\PluginAuthoringPolicy::install($kernel->container(), $this->root);
        /** @var list<Operation> $operaciones */
        $operaciones = $kernel->commands();

        $declarados = $this->root . '/config/operations.php';
        if (is_file($declarados)) {
            /** @var list<class-string<CommandProvider>> $proveedores */
            $proveedores = require $declarados;
            foreach ($proveedores as $proveedor) {
                if (!class_exists($proveedor)) {
                    continue;
                }
                $reflexion = new \ReflectionClass($proveedor);
                /** @var CommandProvider $instancia */
                $instancia = ($reflexion->getConstructor()?->getNumberOfParameters() ?? 0) > 0
                    ? $reflexion->newInstance($kernel->container())
                    : $reflexion->newInstance();

                foreach ($instancia->operations() as $operacion) {
                    $operaciones[] = $operacion;
                }
            }
        }

        // The boundary learns which of them are typed by `permission`, so a finite caller's is judged, not refused as
        // a mutation that declares no authority (greenhouse decisions/0545).
        return $this->operations = \Milpa\AppRuntime\Agent\PluginAuthoringPolicy::catalogue($kernel->container(), $operaciones);
    }

    private ?Kernel $booted = null;

    /**
     * Who signs a `--sign` here. A signer the host handed in stands (a test, another host). Otherwise, when a
     * CONTAINED house was given a host sign-socket (greenhouse decisions/0611 (b): the Desktop signs on the host and
     * the person approves each call there), the signing crosses to it through a {@see RemoteOperationSigner} and this
     * house holds no key; with no socket it is null, and {@see CliRunner} signs with gpg on this machine as before.
     */
    private function firmanteEfectivo(): ?\Milpa\Console\OperationSigner
    {
        if ($this->firmante !== null) {
            return $this->firmante;
        }
        $socket = getenv(RemoteOperationSigner::SIGN_SOCKET_ENV);

        return \is_string($socket) && $socket !== '' ? new RemoteOperationSigner($socket) : null;
    }

    /**
     * What a verified signer may do in this house — one judgment for every door of the terminal.
     *
     * The enrollment ledger and the policy file are read from disk, never from the kernel: the same
     * judgment has to hold when the kernel does not boot ({@see recuperarSinKernel()}), and two copies
     * of it would disagree the day it matters.
     *
     * @param list<string> $tokens the call's own tokens, so that the house knows WHICH call of `$for` this is
     */
    private function autoridadDelFirmante(VerifiedSigner $signer, ?\Milpa\Auth\AuthContext $identity, ?Operation $for = null, array $tokens = []): ?ToolContext
    {
        $signed = (new SignerAuthority(
            new FileEnrollmentStore($this->root . '/storage/identity/enrollments.json'),
            PolicyConfig::load($this->root),
        ))->forSigner($signer);
        // A second credential cannot widen a presented token for delegated tools.
        $tokenScopes = PresentedToken::scopes($identity, ['*']);
        if ($signed === null && $identity === null) {
            return null;
        }
        $signedScopes = $signed->scopes ?? ['*'];
        $scopes = \in_array('*', $tokenScopes, true) ? $signedScopes
            : (\in_array('*', $signedScopes, true) ? $tokenScopes : array_values(array_intersect($tokenScopes, $signedScopes)));

        $context = new ToolContext(principal: 'key:' . $signer->fingerprint, channel: 'cli', scopes: $scopes, extra: ['signer.fingerprint' => $signer->fingerprint]);
        if ($for === null) {
            return $context; // the recovery door of a house that does not boot: it has no kernel to ask
        }
        // THE ONE QUESTION, where this door reads who is calling (greenhouse decisions/0615, the sixth review, 6-M4).
        $closed = \Milpa\AppRuntime\Agent\PluginAuthoringPolicy::closedTo($this->kernel()->container(), $this->root, $context);
        if ($closed !== null) {
            throw new \RuntimeException($closed);
        }
        // THIS PROCESS RUNS ONE OPERATION, and when a seat signs for a verb a capability of this house declares,
        // what decides is whether a person admitted it — not the word the verb declares, which the runner asks for
        // first (greenhouse decisions/0590). The house's own policy hands that call its words and then judges it;
        // any other policy in its place hands nothing.
        $policy = $this->kernel()->container()->has(\Milpa\ToolRuntime\Contracts\CallPolicy::class)
            ? $this->kernel()->container()->get(\Milpa\ToolRuntime\Contracts\CallPolicy::class) : null;

        if (!$policy instanceof \Milpa\AppRuntime\Agent\PluginAuthoringPolicy) {
            return $context;
        }
        // A STANDING GRANT LENDS TO THE CALL IT NAMES, so the policy is told which call this process is about to make
        // (greenhouse decisions/0615, «Lo que la revisión encontró», 1): the same input the runner derives from the
        // same tokens — for an operation with no schema too, where the runner hands on every flag it was typed with
        // and this used to say «nothing» ({@see RunnerInput}). A call whose input cannot be derived runs nothing,
        // and is lent nothing.
        try {
            $arguments = RunnerInput::of($for, $tokens);
        } catch (\Throwable) {
            $arguments = [];
        }

        $tool = McpProjector::toolName($for->name);
        $context = $policy->contextFor($context, $tool, $arguments);
        // A GRANT THAT DOES NOT STAND LENDS NOTHING, and the runner's gate would refuse this seat for the word it
        // lacks without a word about why. The house says it here, in the refusal the runner prints: the gate's own
        // sentence, then the judge's reason — and writes that refusal down.
        $refusal = $policy->refusalAtTheGate($context, $tool, $for->scopes, $arguments);
        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }

        return $context;
    }

    /** The shell's screen, as `coa shell` opens it: its catalogue behind the door ({@see operacionesDelShell()}). */
    private function pantallaDelShell(): OperationsScreen
    {
        // N-1 (greenhouse CH, hueco C): the form runs with the session's presented-token context, exactly as the
        // terminal builds it, so the authoring policy confines a FINITE principal instead of falling to the local
        // wildcard and running `test`/`make` IN THE HOUSE. With no token this is the local wildcard (the operator,
        // unchanged); with a token it is that token's actor and scopes.
        $identity = PresentedToken::identity($this->kernel()->container());
        $base = ToolContext::cli();
        $caller = new ToolContext(
            principal: $identity->actor->id ?? $base->principal,
            channel: $base->channel,
            scopes: PresentedToken::scopes($identity, $base->scopes),
        );

        return new OperationsScreen(
            $this->operacionesDelShell(),
            $this->kernel()->container(),
            ...$this->tamano(),
            dispatcher: $this->kernel()->dispatcher(),
            authority: $caller,
        );
    }

    /**
     * The shell's catalogue: every operation, each behind the door of a surface that cannot sign (decisions/0526).
     *
     * The shell's form calls the handler itself ({@see \Milpa\Console\Tui\OperationScreen}), so the door stands in
     * front of the handler: the same operation, the same declaration, a handler that asks first. What the form already
     * refuses — a call that demands consent — never reaches it.
     *
     * @return list<Operation>
     */
    private function operacionesDelShell(): array
    {
        $superficie = Capabilities::CLI . 'shell';
        $contenedor = $this->kernel()->container();

        return array_map(
            function (Operation $operacion) use ($superficie, $contenedor): Operation {
                $handler = $operacion->handler;
                // A handler is a callable or a [service, method] pair the container resolves — the two shapes
                // OperationRunner invokes; the door stands in front of both.
                $interior = \is_callable($handler)
                    ? $handler
                    : static function (mixed ...$argumentos) use ($handler, $contenedor, $operacion): mixed {
                        [$clase, $metodo] = $handler;
                        $instancia = $contenedor->get($clase);
                        if (!\is_object($instancia)) {
                            throw new \RuntimeException("operation '{$operacion->name}': its handler did not resolve to an object.");
                        }

                        return $instancia->{$metodo}(...$argumentos);
                    };

                return UnsignedTerminal::withHandler(
                    $operacion,
                    fn (array $entrada, mixed ...$resto): mixed => $this->porLaPuertaSinFirma(
                        $superficie,
                        $operacion,
                        $entrada,
                        static fn (array $e): mixed => $interior($e, ...$resto),
                    ),
                );
            },
            $this->all(),
        );
    }

    /**
     * Where the sequences of this house keep their receipts — the book every door cites from.
     *
     * ONE SIGNATURE PER SEQUENCE (greenhouse decisions/0458, 0500): the first signed call of a session keeps its
     * receipt there, and the calls that continue it cite it instead of signing again. Without the agent package there
     * are no sessions, and nothing to cite.
     */
    private function recibos(): ?\Milpa\Console\SequenceReceipts
    {
        return class_exists(\Milpa\Agent\SessionStore::class)
            ? new \Milpa\AppRuntime\Agent\SessionSequenceReceipts(fn (): ?\Milpa\Agent\SessionStore => $this->almacenDeSesiones())
            : null;
    }

    /**
     * The door of a surface that cannot sign a call — `coa chat`, `coa shell`, `coa mcp` (greenhouse decisions/0526).
     *
     * They used to run every call as `local-shell` (or `stdio`) with `*`: the terminal's default, which 0522 took away
     * from the terminal's own door and left standing here. The same rule now, read from the same declaration
     * ({@see UnsignedTerminal::refusalOver()}):
     *
     * - a token the house minted is presented → the call runs, as it runs at the terminal with one: the token's actor
     *   and scopes are what the operation's own code and the gates read ({@see PresentedToken}); a consent is still a
     *   signature over the call, and none travels here, so it is refused. AND THE DOOR ASKS WHAT THE TOKEN HOLDS
     *   ({@see admission()}) where nothing behind it does: the shell's form and the chat call the handler themselves,
     *   and until v0.220.2 they asked only WHETHER a token was presented — a token holding one unrelated scope, or
     *   none, made any lasting change that demands no consent (greenhouse decisions/0616). Over `coa mcp` the
     *   server's registry judges the same token on every call, so the door leaves that verdict to it;
     * - the call continues a sequence whose receipt stands → it is cited through the terminal's runner
     *   ({@see citar()}), which re-verifies the receipt and runs it as its signer, or refuses — one judge, not two;
     * - it changes nothing that lasts → it runs as it always did;
     * - otherwise it is refused before it runs, with the terminal line that signs it.
     *
     * @param array<string, mixed>                  $entrada
     * @param \Closure(array<string, mixed>): mixed $correr       runs the call as the surface always did
     * @param bool                                  $soloSuRecibo cite only a receipt this very operation signed (`coa mcp`, 0546)
     * @param bool                                  $judgedAfter  what runs the call judges a presented token itself (`coa mcp`: the server's registry)
     *
     * @return mixed what the call returned, or the refusal as the `{ok: false, error, sign}` every surface already paints
     */
    private function porLaPuertaSinFirma(string $superficie, Operation $operacion, array $entrada, \Closure $correr, bool $soloSuRecibo = false, bool $judgedAfter = false): mixed
    {
        $recibos = $this->recibos();
        $identidad = PresentedToken::identity($this->kernel()->container());
        // SCOPE BEFORE CONSENT, as at the terminal (greenhouse decisions/0314): a call the token may not make is told
        // so, never «sign it» — a signature does not widen a presented token.
        $admitida = $identidad !== null && !$judgedAfter ? $this->admission($identidad, $operacion, $entrada) : null;
        if ($admitida !== null && !$admitida->allowed) {
            return ['ok' => false, 'error' => PresentedToken::refusal($identidad, (string) $admitida->reason)];
        }
        $negativa = $identidad !== null && !\Milpa\Console\Consent::demanded($operacion, $entrada)
            ? null
            : UnsignedTerminal::refusalOver($superficie, $operacion, $entrada, $identidad !== null ? null : $recibos, $soloSuRecibo);
        if ($negativa !== null) {
            return [
                'ok' => false,
                'error' => implode("\n", $negativa),
                'refused' => \Milpa\Console\Consent::demanded($operacion, $entrada) ? 'consent' : 'unsigned',
                'sign' => UnsignedTerminal::signedLineOrNull($operacion, $entrada),
            ];
        }
        if ($identidad === null && UnsignedTerminal::continuesASignedSequence($operacion, $entrada, $recibos, $soloSuRecibo)) {
            return $this->citar($operacion, $entrada);
        }

        return $correr($entrada);
    }

    /**
     * What the judges say of a call made by the bearer of a presented token — the admission the terminal asks first.
     *
     * The same three questions {@see CliRunner} asks of a caller before it runs anything, over the token's own
     * context: the scopes the operation declares ({@see PolicyGate::authorizeCall()}), the host's call policy, and —
     * for an operation typed by `permission` and a caller without the wildcard — the host's permission judge. A door
     * that runs a handler itself asks them here; nothing is decided here that the terminal decides otherwise.
     *
     * @param array<string, mixed> $input
     */
    private function admission(\Milpa\Auth\AuthContext $identity, Operation $operation, array $input): \Milpa\ToolRuntime\Policy\AuthorizationResult
    {
        $base = ToolContext::cli();
        $caller = new ToolContext(
            principal: $identity->actor->id ?? $base->principal,
            channel: $base->channel,
            scopes: PresentedToken::scopes($identity, $base->scopes),
        );
        $container = $this->kernel()->container();
        $gate = new PolicyGate();
        $host = $container->has(\Milpa\ToolRuntime\Contracts\CallPolicy::class) ? $container->get(\Milpa\ToolRuntime\Contracts\CallPolicy::class) : null;
        if ($host instanceof \Milpa\ToolRuntime\Contracts\CallPolicy) {
            $gate->setCallPolicy($host);
        }
        $verdict = $gate->authorizeCall($caller, new \Milpa\ToolRuntime\ToolDefinition(
            McpProjector::toolName($operation->name),
            $operation->description,
            $operation->inputSchema ?? [],
            $operation->handler,
            scopes: $operation->scopes,
            mutating: $operation->mutating,
        ), $input);
        if (!$verdict->allowed || $operation->permission === null || $caller->hasScope('*')) {
            return $verdict;
        }
        $judge = $container->has(\Milpa\Console\OperationPermissionPolicy::class) ? $container->get(\Milpa\Console\OperationPermissionPolicy::class) : null;

        return $judge instanceof \Milpa\Console\OperationPermissionPolicy
            ? \Milpa\Console\PermissionCallPolicy::judge($judge, $operation, $caller, $input)
            : \Milpa\ToolRuntime\Policy\AuthorizationResult::denied("Operation '{$operation->name}' requires the permission '{$operation->permission}' and this host wired no judge for it. Nothing ran.");
    }

    /**
     * Runs a call that continues a signed sequence through the terminal's runner, which cites the standing receipt.
     *
     * The receipt is re-verified, bound to its sequence and judged against who its signer is TODAY by exactly one
     * judge — {@see CliRunner} — so a surface that cannot sign never carries a second copy of that judgment (the
     * copy that would disagree the day it matters). The call reaches the runner as the terminal would type it, and
     * the result comes back as the JSON the runner prints.
     *
     * @param array<string, mixed> $entrada
     *
     * @return array<string, mixed>
     */
    private function citar(Operation $operacion, array $entrada): array
    {
        $tokens = [];
        foreach ($entrada as $nombre => $valor) {
            if ($valor === null || $valor === false) {
                continue;
            }
            $tokens[] = '--' . $nombre . ($valor === true ? '' : '=' . (\is_scalar($valor) ? (string) $valor : (string) json_encode($valor, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)));
        }
        $lineas = [];
        $salida = (new CliRunner(
            signer: $this->firmanteEfectivo(),
            renderer: new JsonCliRenderer(),
            verifier: $this->verificador,
            callerAuthority: ToolContext::cli(),
            signerAuthority: fn (VerifiedSigner $signer): ?ToolContext => $this->autoridadDelFirmante($signer, null),
            dispatcher: $this->kernel()->dispatcher(),
            receipts: $this->recibos(),
        ))->run($operacion, $tokens, $this->kernel()->container(), function (string $linea) use (&$lineas): void {
            $lineas[] = $linea;
        });

        // The runner says what it cited on a line of its own, and prints the result as ONE JSON document after it.
        $documento = json_decode((string) end($lineas), true);
        if (\is_array($documento) && \array_key_exists('result', $documento) && \is_array($documento['result'])) {
            return $documento['result'];
        }

        return [
            'ok' => false,
            'error' => \is_array($documento) && \is_string($documento['error'] ?? null)
                ? $documento['error']
                : implode("\n", array_filter($lineas, static fn (string $l): bool => trim($l) !== '')),
            'exit' => $salida,
        ];
    }

    /**
     * `sandbox:undo` and `plugins:disable-unsafe` for a house that does not boot — the ways back that used to exist only by hand.
     *
     * Measured in greenhouse evidence/1038 (n5): a promotion registered a plugin whose class misses an
     * interface method, and `coa sandbox:undo` booted that same house and died of the same compile fatal.
     * The pre-image (decisions/0069) was there, and only a person with a shell and the know-how could
     * put it back; on the published train the same happened to `plugins:disable-unsafe` (evidence/1036, R1).
     * A fatal cannot be caught; it can be avoided: this path boots nothing of the app — it reads `vendor/`,
     * `var/trials/`, `storage/` and the identity files, and `config/plugins.php` only as a list of names.
     *
     * THE SAME AUTHORITY, NEVER A WIDER ONE (greenhouse decisions/0506). The call goes through the same
     * `CliRunner` as always: the consent gate asks for `--sign`, the signer is judged by the same
     * enrollment ledger and policy file ({@see autoridadDelFirmante()}), and the house's own boundary
     * ({@see PluginAuthoringPolicy}) judges the write set of the undo — the same checks, from the same
     * files. What is NOT here is refused rather than skipped: a presented `MILPA_TOKEN` is judged by the
     * token store a plugin registers, which lives in the kernel that does not boot — so it is refused,
     * never read as «no token» (that would widen a narrow token to the terminal's wildcard). And a signed
     * sequence is not continued from its receipt: every call here signs.
     *
     * @param list<string> $argv tokens after the command name
     */
    private function recuperarSinKernel(string $comando, array $argv, string $porQue): int
    {
        $this->line('✗ The house does not boot: ' . $porQue);
        $this->line('  Recovering without booting it: only ' . $comando . ' runs here, under the same signature, scope and write-set checks.');

        $token = getenv(PresentedToken::ENV);
        if (\is_string($token) && trim($token) !== '') {
            $this->line('✗ ' . PresentedToken::ENV . ' is presented, and a token is judged by the token store the house registers when it boots — it does not boot.');
            $this->line('  Nothing ran. Unset ' . PresentedToken::ENV . ' and sign the call with --sign.');

            return 1;
        }

        $container = new \Milpa\Container\DIContainer();
        $container->registerService(\Milpa\Plugin\Contracts\AppRoot::class, new \Milpa\Plugin\Contracts\AppRoot($this->root));
        $policy = new \Milpa\AppRuntime\Agent\PluginAuthoringPolicy($this->root);
        $container->registerService(\Milpa\ToolRuntime\Contracts\CallPolicy::class, $policy);
        $container->registerService(\Milpa\Console\OperationBoundary::class, $policy);
        $operacion = null;
        foreach ($this->operacionesDeRecuperacion($container) as $op) {
            if ($this->commandName($op) === $comando) {
                $operacion = $op;
            }
        }
        if ($operacion === null) {
            $this->line('✗ ' . $comando . ' cannot be offered without the kernel on this install.');

            return 1;
        }

        $renderer = \in_array('--json', $argv, true) ? new JsonCliRenderer() : new PlainTextCliRenderer();
        $base = ToolContext::cli();
        // The same scope check the ordinary door runs before the runner (`plugins:disable-unsafe` declares
        // `plugins:write`); with no token here, the local shell's default is what it judges.
        $scope = (new PolicyGate())->authorizeScopes($base, McpProjector::toolName($operacion->name), $operacion->scopes);
        if (!$scope->allowed) {
            foreach ($renderer->presentError((string) $scope->reason) as $line) {
                $this->line($line);
            }

            return 1;
        }
        // THE SAME RULE FOR AN UNSIGNED CALL AS THE ORDINARY DOOR (greenhouse decisions/0522): a lasting change is never
        // made as the terminal. No receipt is cited here: every call signs.
        $tokens = $this->tokens($operacion, $argv);
        if (!\in_array('--sign', $tokens, true)) {
            try {
                $input = $operacion->inputSchema !== null ? (new CliRunner())->deriveInput($operacion, $tokens) : [];
            } catch (\Throwable) {
                $input = null; // the runner says what is wrong with the arguments, and runs nothing
            }
            $refusal = $input !== null ? UnsignedTerminal::refusal($operacion, $input, null) : null;
            if ($refusal !== null) {
                foreach ($renderer->presentError(implode("\n", $refusal)) as $line) {
                    $this->line($line);
                }

                return 1;
            }
        }
        $salida = (new CliRunner(
            signer: $this->firmanteEfectivo(),
            renderer: $renderer,
            callerAuthority: $base,
            verifier: $this->verificador,
            signerAuthority: fn (VerifiedSigner $signer): ?ToolContext => $this->autoridadDelFirmante($signer, null),
        ))->run($operacion, $tokens, $container, $this->line(...));

        if ($salida === 0) {
            $despues = (new \Milpa\AppRuntime\Support\BootProbe())->whyNot($this->root);
            $this->line($despues === null ? '✓ The house boots again.' : '✗ The house still does not boot: ' . $despues);
        }

        return $salida;
    }

    /**
     * The recovery operations, built from disk alone: the trial doors and the plugin registry's own file.
     *
     * `plugins.disable-unsafe` is milpa/plugin's, over the same `storage/plugins.json` the boot reads
     * (`ActivePlugins::wire`). Its record of a declared plugin is read from the class's metadata, so the
     * declared list is read from `config/plugins.php` — and if that very file is what broke, from nothing:
     * a stored record can still be turned off. A declared class whose file does not even compile would take
     * this process down when its metadata is read; that shape is `sandbox:undo`'s, which reads no app code.
     *
     * @return list<Operation>
     */
    private function operacionesDeRecuperacion(\Milpa\Container\DIContainer $container): array
    {
        $ops = (new \Milpa\AppRuntime\Operations\TrialOperations($container, null, $this->root, null))->operations();
        if (class_exists(\Milpa\Plugin\Operations\PluginOperations::class)) {
            $declarados = [];
            try {
                $leidos = is_file($this->root . '/config/plugins.php') ? require $this->root . '/config/plugins.php' : [];
                $declarados = \is_array($leidos) ? array_values(array_filter($leidos, 'is_string')) : [];
            } catch (\Throwable) {
            }
            $registro = new \Milpa\Plugin\Registry\FilePluginRegistry($this->root . '/storage/plugins.json');
            $container->registerService(\Milpa\Plugin\Contracts\PluginRegistryInterface::class, $registro);
            // The way back boots in a copy first too, as recovery (greenhouse decisions/0515): never refused
            // because this house does not boot, only when it would break one that does.
            $testigo = new \Milpa\AppRuntime\Support\HouseBootWitness($this->root);
            foreach ((new \Milpa\Plugin\Operations\PluginOperations($registro, null, $declarados, null, $this->root, null, $testigo))->operations() as $op) {
                if ($op->name === 'plugins.disable-unsafe') {
                    $ops[] = $op;
                }
            }
        }

        return $ops;
    }

    private function kernel(): Kernel
    {
        if ($this->booted !== null) {
            return $this->booted;
        }

        return $this->booted = \Milpa\AppRuntime\Support\AppKernel::boot($this->root);
    }

    /**
     * Una línea a la salida estándar.
     *
     * `echo` y no `fwrite(STDOUT, …)`, y la diferencia importa: `fwrite` a la constante STDOUT se
     * salta el buffer de salida de PHP, así que una prueba en proceso no puede capturarlo. La
     * alternativa era inyectar un stream, y un `create-project` cuya tesis es un piso mínimo no
     * debería necesitar una capa de abstracción de salida para imprimir un renglón.
     */
    private function line(string $texto): void
    {
        echo $texto, \PHP_EOL;
    }
}
