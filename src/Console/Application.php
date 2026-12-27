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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Config\Containment;
use Milpa\AppRuntime\Framework\HttpTemplates;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Support\AcceptedOnTheConsole;
use Milpa\AppRuntime\Support\AnswersAProgram;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\CommandProvider;
use Milpa\Command\Operation;
use Milpa\Console\OperationSigner;
use Milpa\Console\Rendering\JsonCliRenderer;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Console\Tui\OperationsScreen;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Identity\SignatureVerifier;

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
    /** @var list<Operation>|null resolved once per run */
    private ?array $operations = null;

    private ?Kernel $booted = null;

    /**
     * @param string                 $root        where the app lives
     * @param OperationSigner|null   $firmante    who signs a `--sign` on either door — the ordinary one and the one
     *                                            without a kernel ({@see HouseRecovery}); null is gpg
     * @param SignatureVerifier|null $verificador who verifies it; null is gpg. Both exist so the two doors can be
     *                                            asked the same question with the same key (greenhouse decisions/0506)
     * @param BootProbe|null         $bootProbe   who asks a fresh process whether the house boots, for `coa doctor` — and
     *                                            whether the stage of `coa update`/`coa repair` can boot confined (0627);
     *                                            null is the real one (greenhouse decisions/0533)
     * @param TrialRunner|null       $trialRunner who says whether this machine can confine a trial, for `coa doctor`;
     *                                            null is the one the house runs its trials with (greenhouse decisions/0607)
     */
    public function __construct(
        private readonly string $root,
        private readonly ?OperationSigner $firmante = null,
        private readonly ?SignatureVerifier $verificador = null,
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
            // The selected kernel and its catalogue belong to one invocation, including when embedded.
            return (clone $this)->dispatch($argv);
        } catch (\Throwable $e) {
            // Un arranque que se niega —una operación protegida expuesta sin política, un plugin que
            // pide algo que nadie provee— tiene un mensaje que dice qué arreglar. Sin este catch ese
            // mensaje sale enterrado bajo una traza, y el error se lee como un defecto del framework
            // en vez de como una configuración por corregir.
            return ConsoleOutput::refused([\in_array('--json', $argv, true)
                ? json_encode(['ok' => false, 'error' => $e->getMessage()], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)
                : '✗ ' . $e->getMessage()]);
        }
    }

    /**
     * Which command this is, and who attends it.
     *
     * ASKING FOR THE HELP OF A COMMAND CANNOT RUN THE COMMAND: `--help` was attended only when it WAS the command, so
     * `coa chat --help` put whoever asked inside an interactive session (greenhouse evidence/0199). Whoever needs the
     * text as a VALUE types `--key=--help`.
     *
     * `doctor`, `repair` and `update` live here and not in `config/operations.php` because an operation runs with the
     * kernel up, and these attend the house whose kernel does not come up. The screens are no operations either: an
     * operation runs with what it was given and answers, and a screen CONVERSES until somebody leaves.
     *
     * @param list<string> $argv
     */
    private function dispatch(array $argv): int
    {
        $comando = $argv[1] ?? 'help';
        $json = \in_array('--json', $argv, true);
        $help = new ConsoleHelp($this->house());
        if (\in_array($comando, ['help', 'list', '--help', '-h'], true)) {
            $named = $comando === 'help' ? $argv[2] ?? '-' : '-';

            return match (true) {
                !str_starts_with($named, '-') => $help->of($named, $json),
                $json => $help->document(),
                default => $help->all(),
            };
        }
        if (\in_array('--help', $argv, true) || \in_array('-h', $argv, true)) {
            return $help->of($comando, $json);
        }
        if (\in_array($comando, ['doctor', 'repair', 'update'], true) && !Capabilities::installed('devtools')) {
            return ConsoleHelp::missing(
                '`' . $comando . '` lives in the dev tools, and this app does not have them yet.',
                Capabilities::enableCommand() . 'milpa/devtools --sign',
            );
        }
        if ($comando === 'chat' && !Capabilities::installed('agent')) {
            return ConsoleHelp::missing(
                '`chat` needs the agent, and this app does not have it yet.',
                Capabilities::enableCommand() . 'milpa/agent --sign',
            );
        }

        $resto = \array_slice($argv, 2);

        return match ($comando) {
            'mcp' => (new McpCommand($this->house(), 'milpa · ' . Capabilities::CLI . 'mcp — ', $this->mcpPorLaPuerta(...)))->run($argv),
            'doctor' => $this->doctor($resto),
            'update' => $this->upkeep()->update($resto),
            'repair' => $this->upkeep()->repair($resto),
            'shell' => (new ShellCommand($this->house(), new ScreenHost($this->house())))->run($argv, $this->pantallaDelShell(...)),
            'panel' => (new PanelCommand($this->house(), new ScreenHost($this->house())))->run($argv),
            'chat' => (new ChatCommand(
                $this->house(),
                new ScreenHost($this->house()),
                $this->ultimaSesion(...),
                $this->sesionesParaElegir(...),
                $this->correr(...),
            ))->run($argv),
            default => (new HouseRecovery($this->root, $this->signer(), new BootProbe()))->attempt($comando, $resto)
                ?? $this->operacion($comando, $argv),
        };
    }

    /**
     * An operation of the house, called by its name.
     *
     * A PERSON'S ACCEPTANCE OF AN UNCONFINED BOOT IS SAID HERE, FOR ONE OPERATION (greenhouse decisions/0630). The
     * words leave the call before it becomes the operation's input — no input carries them (decisions/0627) — and are
     * held for this one call ({@see AcceptedOnTheConsole}). On any other operation the flag is refused, not dropped;
     * so is a spelling of it that would not be read, and so is the flag where the host signs: whoever approves there
     * is shown the call and not this.
     *
     * @param list<string> $argv
     */
    private function operacion(string $comando, array $argv): int
    {
        $operacion = $this->find($comando);
        if ($operacion === null) {
            return (new ConsoleHelp($this->house()))->unknown($comando, \in_array('--json', $argv, true));
        }

        $resto = \array_slice($argv, 2);
        $json = \in_array('--json', $resto, true);
        $renderer = $json ? new JsonCliRenderer() : new PlainTextCliRenderer();
        $aceptado = null;
        $dichos = array_values(array_filter($resto, static fn (string $a): bool => str_starts_with($a, '--') && UnsignedTerminal::keptForAPerson($a)));
        if ($dichos !== []) {
            $malDicho = match (true) {
                $operacion->name !== 'capabilities:enable' => '--accept-unconfined is how a person accepts an unconfined boot, and «' . $operacion->name
                    . '» does not take it: `capabilities:enable`, `update` and `repair` do. Nothing ran.',
                array_filter($dichos, static fn (string $a): bool => !str_starts_with($a, '--accept-unconfined')) !== [] => 'the flag is spelled --accept-unconfined="<the risk you accept>". Nothing ran.',
                default => UnconfinedAcceptance::in($resto)[1],
            };
            if ($malDicho === null && $this->firmanteEfectivo() instanceof RemoteOperationSigner) {
                $malDicho = 'this house signs through its host, and the host is shown the call, not an acceptance of an unconfined boot: '
                    . '--accept-unconfined is not taken here. Enable the capability where bwrap can confine. Nothing ran.';
            }
            if ($malDicho !== null) {
                return ConsoleOutput::refused($renderer->presentError($malDicho));
            }
            [$aceptado] = UnconfinedAcceptance::in($resto);
            $resto = array_values(array_diff($resto, $dichos));
        }

        return (new TerminalCall($this->house(), $this->signer()))->run(
            $operacion,
            $resto,
            $renderer,
            static fn (\Closure $call): int => AnswersAProgram::during($json, static fn (): int => AcceptedOnTheConsole::during($aceptado, $call)),
        );
    }

    /**
     * The doctor, who alone asks whether this house says it runs contained — and what this machine confines.
     *
     * @param list<string> $typed
     */
    private function doctor(array $typed): int
    {
        $contained = function (array $delApp): string {
            $trials = $this->trialRunner ?? new TrialRunner();

            // The runner is asked whether bubblewrap is there at all, so the step never tells a person to install what
            // is installed and merely refused a namespace (greenhouse decisions/0612).
            return Containment::of($delApp, $this->root)->said($trials->available(), $trials->installed());
        };

        return (new HouseDoctor($this->house(), $this->bootProbe ?? new BootProbe(), $contained))->report($typed);
    }

    private function upkeep(): HouseUpkeep
    {
        return new HouseUpkeep($this->root, $this->bootProbe ?? new BootProbe());
    }

    /** The house of this very run: a collaborator reaches the kernel, the catalogue and the sessions through it. */
    private function house(): ConsoleHouse
    {
        return new ConsoleHouse($this->root, $this->kernel(...), $this->all(...), $this->almacenDeSesiones(...));
    }

    private function signer(): ConsoleSigner
    {
        return new ConsoleSigner($this->house(), $this->firmante, $this->verificador);
    }

    /** Who signs a `--sign` here ({@see ConsoleSigner::signer()}). */
    private function firmanteEfectivo(): ?OperationSigner
    {
        return $this->signer()->signer();
    }

    /** The last session a person talked in ({@see ChatSessions::last()}). */
    private function ultimaSesion(): ?string
    {
        return (new ChatSessions($this->house()))->last();
    }

    /**
     * The sessions `/sessions` shows ({@see ChatSessions::choices()}).
     *
     * @return list<array{id: string, goal: string, turns: int, state: string, seq: int}>
     */
    private function sesionesParaElegir(): array
    {
        return (new ChatSessions($this->house()))->choices();
    }

    /**
     * The sessions of this app, or null when the agent package is not here.
     *
     * The same store the `agent` operation resolves, by the same way: two places that decide where the sessions live
     * are two places that can stop agreeing, and that day the chat would paint a session the agent is not writing.
     */
    private function almacenDeSesiones(): ?SessionStore
    {
        return class_exists(SessionStore::class) ? (new AgentOperations($this->kernel()->container()))->sessionStore() : null;
    }

    /**
     * An operation by its name as the chat runs it, or null when this app does not declare it.
     *
     * THE CHAT SIGNS FOR NOBODY EITHER (greenhouse decisions/0526): a turn is an `agent` call on the chat's session and
     * an answer is an `agent:answer` — both lasting changes.
     *
     * @param array<string, mixed> $entrada
     *
     * @return array<string, mixed>|null
     */
    private function correr(string $nombre, array $entrada): ?array
    {
        foreach ($this->all() as $operacion) {
            $handler = $operacion->handler;
            if ($operacion->name !== $nombre || !\is_callable($handler)) {
                continue;
            }
            $r = $this->porLaPuertaSinFirma(Capabilities::CLI . 'chat', $operacion, $entrada, static fn (array $e): mixed => $handler($e));

            return \is_array($r) ? $r : null;
        }

        return null;
    }

    /** The shell's screen, as `coa shell` opens it: its catalogue behind the door ({@see operacionesDelShell()}). */
    private function pantallaDelShell(): OperationsScreen
    {
        return (new ShellCommand($this->house(), new ScreenHost($this->house())))->screen($this->operacionesDelShell());
    }

    /**
     * The shell's catalogue: every operation, each behind the door of a surface that cannot sign (decisions/0526).
     *
     * @return list<Operation>
     */
    private function operacionesDelShell(): array
    {
        $superficie = Capabilities::CLI . 'shell';

        return ShellCommand::behind(
            $this->all(),
            $this->kernel()->container(),
            fn (Operation $operacion, array $entrada, \Closure $correr): mixed => $this->porLaPuertaSinFirma($superficie, $operacion, $entrada, $correr),
        );
    }

    /**
     * The door of `coa mcp` for one `tools/call`: the answer when the house answers it here, or null to let it run.
     *
     * Over MCP nobody holds the keys: a call continues only under a receipt its own operation signed (0546), and the
     * server's registry judges a presented token itself.
     *
     * @param array<string, mixed>     $pedido
     * @param array<string, Operation> $porHerramienta
     *
     * @return array<string, mixed>|null
     */
    private function mcpPorLaPuerta(array $pedido, array $porHerramienta): ?array
    {
        return (new McpDoor(
            $porHerramienta,
            fn (Operation $operacion, array $entrada, \Closure $sigue): mixed => $this->porLaPuertaSinFirma(Capabilities::CLI . 'mcp', $operacion, $entrada, $sigue, soloSuRecibo: true, judgedAfter: true),
        ))->answer($pedido);
    }

    /**
     * A call through the door of a surface that cannot sign ({@see UnsignedDoor::through()}).
     *
     * @param array<string, mixed>                  $entrada
     * @param \Closure(array<string, mixed>): mixed $correr
     */
    private function porLaPuertaSinFirma(string $superficie, Operation $operacion, array $entrada, \Closure $correr, bool $soloSuRecibo = false, bool $judgedAfter = false): mixed
    {
        return (new UnsignedDoor($this->house(), $this->signer()))->through($superficie, $operacion, $entrada, $correr, $soloSuRecibo, $judgedAfter);
    }

    private function find(string $comando): ?Operation
    {
        if (($source = AppKernel::sourceCommand($this->root, $comando)) !== null) {
            [$this->booted, $operation] = $source;

            return $operation;
        }

        return CommandName::find($comando, $this->all());
    }

    /**
     * The atoms of the two sources: the plugins that booted and what this app lists.
     *
     * @return list<Operation>
     */
    private function all(): array
    {
        return $this->operations ??= Operations::all($this->kernel(), $this->root);
    }

    private function kernel(): Kernel
    {
        if ($this->booted === null) {
            HttpTemplates::refuseWhatStopsAnswering($this->root);
        }

        return $this->booted ??= AppKernel::boot($this->root);
    }
}
