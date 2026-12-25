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

namespace Milpa\AppRuntime\Tui;

use Milpa\Agent\Session;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\Live\Contracts\Tui\TerminalInterface;
use Milpa\Live\Tui\RetainedTuiLoop;
use Milpa\Live\ValueObjects\Tui\TuiNode;

/**
 * La conversación con el agente de esta app, en la terminal.
 *
 * Escribes lo que quieres, Enter, y el agente trabaja con las operaciones de esta app. Lo que esta
 * pantalla agrega sobre `coa agent "…"` no es cosmético: se VE la conversación acumulada y se ve
 * cuántos pasos lleva, así que preguntar dos cosas seguidas no obliga a volver a explicar la primera.
 *
 * ── EL BUCLE NO VIVE AQUÍ ───────────────────────────────────────────────────────────────────────
 *
 * La pantalla recibe una función que responde. `AgentOperations` es quien sabe armar el orquestador,
 * elegir proveedor y catálogo, y decir qué falta cuando no hay llave — repetirlo aquí sería un
 * segundo camino a lo mismo, que es como se llega a que la terminal y el TUI contesten distinto.
 *
 * ── ES SÍNCRONA, Y SE DICE ──────────────────────────────────────────────────────────────────────
 *
 * Mientras el agente piensa, la terminal no repinta: PHP no tiene hilos aquí y este bucle es de un
 * solo camino. Por eso el frame ANTES de preguntar dice «pensando…», y no un spinner con reloj
 * propio: una interfaz que finge actividad que no ocurre entrena a no creerle.
 *
 * Lo que SÍ ocurre es que los hechos llegan por el broadcaster mientras el agente trabaja, y el
 * indicador avanza un cuadro con cada uno. **Cada giro es un evento**: si se queda quieto no es que
 * la pantalla se colgó, es que todavía no ha pasado nada — y eso también es información.
 */
final class AgentScreen implements SurfaceBroadcaster
{
    /**
     * Cuál de las tres afordancias está elegida cuando hay una pregunta abierta.
     *
     * `0` y `1` son las respuestas de una palabra que la operación ya declara; `2` es escribir la
     * tuya. Antes había que TECLEAR «sí» —y una respuesta de dos letras que se puede equivocar es una
     * fricción que ningún humano debería pagar por autorizar algo—; ahora son dos teclas y Enter.
     *
     * No se usan `s` y `n` como atajo directo a propósito: chocarían con escribir una respuesta que
     * empiece con esas letras, y «sí» empieza con `s`. Las flechas eligen, escribir se va solo a la
     * tercera.
     */
    private int $opcionPregunta = 0;

    /**
     * The id of the question `opcionPregunta` currently belongs to — so a NEW question can pre-select
     * its safe default once, without snapping back over a human who has since arrowed elsewhere.
     */
    private ?string $preguntaVista = null;

    /**
     * What the last frame painted of the waiting question — its id and the digest it named — and what an answer from this
     * screen names (greenhouse decisions/0633).
     *
     * @var array{question?: string, digest?: string}
     */
    private array $painted = [];


    /** La próxima respuesta es una CONTRAOFERTA (la opción «la tuya»), no una respuesta que otorga. */
    private bool $contraofertando = false;

    private RetainedTuiLoop $loop;

    private string $entrada = '';

    /** Whether the person pressed Enter on a stale kernel: what they typed is still {@see borrador()}, unsent (0519). */
    private bool $retenida = false;

    private readonly AgentActivity $activity;
    private readonly AgentConversation $conversation;
    private readonly AgentDialogue $dialogue;
    private readonly AgentQuestionView $questions;
    private readonly AgentScreenLayout $layout;
    private readonly AgentSessionMenu $menu;
    private readonly AgentTranscript $transcript;

    /**
     * @param \Closure(string): array{ok: bool, answer?: string, steps?: int, tools?: int, compacted?: bool, error?: string, hint?: string, paused?: bool, exhausted?: bool, interrupted?: bool} $responder
     * @param \Closure(): (Session|null)|null                                                                                                                                                    $sesion    la sesión en curso, releída
     *                                                                                                                                                                                                      en cada frame — cambia
     *                                                                                                                                                                                                      después de cada vuelta
     * @param \Closure(string, array<string, string>=): array{ok: bool, granted?: string|null, error?: string}|null                                                                              $contestar cómo se responde una
     *                                                                                                                                                                                                      pregunta pendiente
     */
    public function __construct(
        private readonly \Closure $responder,
        private readonly ?\Closure $sesion = null,
        private readonly ?\Closure $contestar = null,
        // El ancho SE GUARDA, no sólo se pasa al loop: la conversación necesita preguntarle a cada
        // renderer cuántos renglones ocupa su nodo A ESTE ANCHO, y sin el dato el cálculo sería una
        // suposición sobre la terminal de alguien más.
        private readonly int $width = 80,
        private readonly int $height = 24,
        bool $ansi = true,
        /**
         * Con qué se abre: modelo, herramientas disponibles, id de la sesión.
         *
         * Se recibe armado y no se deduce aquí a propósito — quién es el proveedor y cuántas
         * herramientas tiene esta app lo sabe quien montó el agente, y esta pantalla sólo lo pinta.
         *
         * @var array{model?: string, tools?: int, session?: string, nueva?: bool}
         */
        private readonly array $bienvenida = [],
        /** Cómo se enumeran las sesiones para `/sessions`; `null` si esta app no guarda ninguna. */
        private readonly ?\Closure $catalogo = null,
        /** Cómo se cambia de sesión al elegir una en `/sessions`. */
        private readonly ?\Closure $continuar = null,
        /**
         * La pregunta abierta de un sub-agente de esta sesión, releída al preguntar y al pintar
         * (Q-P19-Q). `null` si esta app no delega. El tipo es laxo A PROPÓSITO: lo provee el host,
         * y esta pantalla valida la forma en vez de confiarla — un closure ajeno que devuelva otra
         * cosa no puede romper el pintado.
         *
         * @var \Closure(): (array<string, mixed>|null)|null
         */
        private readonly ?\Closure $preguntaDeHijo = null,
        /**
         * Cómo se le contesta a un sub-agente: (sesión hija, respuesta) → eco.
         *
         * @var \Closure(string, string, array<string, string>=): array{ok: bool, granted?: string|null, error?: string}|null
         */
        private readonly ?\Closure $contestarHijo = null,
        /**
         * Cómo se CONTRAOFERTA una pregunta abierta: el texto libre del humano se manda como `counter`
         * — no autoriza, re-encola para que el agente re-proponga con esa restricción (decisions/0064).
         * `null` hace que la opción «la tuya» caiga a `contestar` como antes.
         *
         * @var \Closure(string, array<string, string>=): array{ok: bool, countered?: string, granted?: string|null, error?: string}|null
         */
        private readonly ?\Closure $contraofertar = null,
        /**
         * How the human APRIETA — the structural counter: the effect envelope goes to agent:answer,
         * which meets it against the gate's declared ceiling and grants the SAME call if it fits,
         * without returning to the agent (greenhouse evidence/0299, decisions/0067).
         *
         * @var \Closure(array<string, string>, array<string, string>=): array{ok: bool, granted?: string|null, tightened?: list<string>, error?: string}|null
         */
        private readonly ?\Closure $apretar = null,
        /**
         * The agent:board fold for the current session, re-read each frame so the board region
         * follows the stream. Absent → no board region (greenhouse evidence/0297).
         *
         * @var \Closure(): array<string, mixed>|null
         */
        private readonly ?\Closure $tablero = null,
        /**
         * Whether the kernel behind this screen is still the one the house would boot now — asked right before
         * anything the person typed goes out. `null`: nobody watches (a test, a screen with no supervisor).
         *
         * @var \Closure(): bool|null
         */
        private readonly ?\Closure $vigente = null,
        /** What the person was typing when the previous process of this chat left for a clean one (greenhouse decisions/0519). */
        string $borrador = '',
        /** Whether that text had already been sent — and held, because the kernel had gone stale — so it goes out on opening. */
        private bool $enviarAlAbrir = false,
        /** Whether what was held was a counter-offer (the «yours» option to an open question), so it goes out as one. */
        bool $contraoferta = false,
    ) {
        $this->conversation = new AgentConversation();
        $this->activity = new AgentActivity();
        $this->menu = new AgentSessionMenu($this->height, $this->bienvenida, $this->catalogo);
        $this->layout = new AgentScreenLayout($this->width, $this->height, $this->tablero);
        $this->transcript = new AgentTranscript($this->layout);
        $this->questions = new AgentQuestionView($this->width);
        $this->dialogue = new AgentDialogue(
            $this->conversation,
            $this->sesion,
            $this->contestar,
            $this->preguntaDeHijo,
            $this->contestarHijo,
            $this->contraofertar,
            $this->apretar,
        );
        $this->entrada = $borrador;
        $this->contraofertando = $contraoferta;
        $this->loop = new RetainedTuiLoop(
            $this->layout->renderer(),
            fn (): TuiNode => $this->tree(),
            ['prompt'],
            'prompt',
            $width,
            $this->height,
            $ansi,
            fn (string $key, RetainedTuiLoop $loop): bool => $this->handleKey($key, $loop),
            // EL LATIDO. Sin él la pantalla sólo se redibuja cuando alguien teclea: la M salía
            // completa y quieta —trece granos de golpe— y el estado no podía tener movimiento. Una
            // marca que no germina es un dibujo; germinando es lo que esta casa dice de sí misma.
            tick: function (): void {
                $this->menu->tick();
                $this->activity->tick();
                // WHAT THE LAST PROCESS HELD GOES OUT HERE, ONCE (greenhouse decisions/0519): the person pressed
                // Enter on a kernel that had gone stale; it never ran there, so it runs now, on this one. The
                // session's history comes first — a conversation with a turn in it no longer rehydrates.
                if ($this->enviarAlAbrir) {
                    $this->enviarAlAbrir = false;
                    $this->conversation->restore($this->dialogue->current());
                    $this->preguntar();
                }
            },
            // SIN `escape` Y SIN `q`.
            //
            // `q` porque aquí se teclea texto: con ella, una `q` escrita en un campo cerraba la
            // pantalla y no había forma de teclear «query» ni «plugin».
            //
            // `escape` porque Esc es la tecla de INTERRUMPIR, no la de salir. Mientras el agente
            // trabaja, {@see \Milpa\AppRuntime\Agent\StepWatcher} la lee entre pasos y detiene la vuelta; con la
            // pantalla en reposo, limpia lo escrito. Salir es Ctrl-C, que es lo que una terminal ya
            // enseña. Tenerla como salida hacía que el gesto natural para frenar al agente cerrara la
            // sesión — el peor mapeo posible, porque el error es irreversible y frecuente.
            quitKeys: ['ctrl+c'],
        );
    }

    /** El loop armado, para correrlo contra una terminal. */
    public function loop(): RetainedTuiLoop
    {
        return $this->loop;
    }

    /**
     * Un hecho de la sesión, ya traducido, mientras está pasando.
     *
     * ── ES LA MISMA TUBERÍA QUE EL TABLERO ──────────────────────────────────────────────────────
     *
     * Esta pantalla no tiene un canal propio: se registra como {@see SurfaceBroadcaster} y recibe lo
     * que `BroadcastingEventStore` empuja al apendar cada hecho — exactamente lo que recibiría una
     * página web suscrita al mismo tópico. Una segunda vía para «lo que el agente está haciendo»
     * sería la copia que la spec del tablero prohíbe, y divergiría en el hecho que nadie probó.
     *
     * Filtra `activity` y **ignora lo demás** a propósito. Una tarjeta que se mueve es del tablero;
     * aquí no hay dónde pintarla, y fingir que sí sería inventar una vista.
     */
    public function broadcast(string $topic, array $payload): void
    {
        $this->activity->observe($payload);
    }

    /** Quien tiene la terminal dice cómo escribir un frame; la pantalla no la conoce (ADR-0025). */
    public function paintWith(\Closure $repintar): void
    {
        $this->activity->paintWith($repintar);
    }

    /**
     * La forma normal de lo anterior: pintar en ESTA terminal.
     *
     * Recibe la terminal, no la busca — la pantalla sigue sin saber si hay una, que es lo que la hace
     * probable sin ella. Y usa `nextFrameBytes()`, el mismo diff que escribe el bucle en cada vuelta:
     * un frame pintado a media espera no pelea con el siguiente, ES el siguiente, adelantado.
     */
    public function paintOn(TerminalInterface $terminal, ?\Closure $interrupted = null): void
    {
        $interrupted ??= static function (): never {
            // Ends the process as Ctrl-C did when it was a signal — the exit code a shell reports for it — but
            // through exit(), so the terminal's shutdown restore runs and the person gets their echo back.
            exit(130);
        };
        $this->paintWith(function () use ($terminal, $interrupted): void {
            $bytes = $this->loop->nextFrameBytes();
            if ($bytes !== '') {
                $terminal->write($bytes);
            }
            // A turn holds the loop, and Ctrl-C is a key now, not a signal (greenhouse decisions/0524): the screen
            // promises «Ctrl-C to leave» while it asks, so each repaint of the turn reads what was typed. Typing
            // ahead is kept for after the turn; Ctrl-C leaves now.
            if ($this->loop->readWhileBusy($terminal)) {
                $interrupted();
            }
        });
    }

    /**
     * La pantalla completa, en texto, lista para que el pintor le ponga color.
     *
     * Se devuelve una CADENA y no se escribe en ninguna salida: quien decide dónde va —la terminal,
     * una prueba, un archivo— es quien llama. Los marcadores de actor (`›` humano, `■` sistema,
     * sangría para el modelo, `└` sub-agente) viajan en el texto porque son lo que el pintor lee
     * para saber de quién salió cada bloque; si se pintaran aquí, la pantalla sólo serviría en una
     * terminal ANSI.
     */
    public function render(): string
    {
        return $this->loop->renderScreen();
    }

    /** What the person has typed and not sent — what a clean process of this chat opens with (greenhouse decisions/0519). */
    public function borrador(): string
    {
        return $this->entrada;
    }

    /** Whether {@see borrador()} was already sent and held because the kernel had gone stale — the next process sends it. */
    public function retenida(): bool
    {
        return $this->retenida;
    }

    /** Whether what is held goes out as a counter-offer to the open question, not as an answer. */
    public function contraofertaRetenida(): bool
    {
        return $this->retenida && $this->contraofertando;
    }

    /** Manda una tecla, como si alguien la hubiera tecleado. */
    public function press(string $key): bool
    {
        return $this->loop->dispatchKey($key);
    }

    /**
     * Lo dicho hasta ahora, por turnos.
     *
     * @return list<array{quien: string, texto: string, voz?: string}>
     */
    public function conversation(): array
    {
        return $this->conversation->turns();
    }

    /** The argument summary is independent of terminal state and usable before the first frame. */
    private function sobreQue(?string $why): string
    {
        return AgentQuestionView::summary($why);
    }

    /**
     * The rows of a waiting question — the session's own or a sub-agent's — built before the transcript is budgeted, so
     * the chrome counts what they measure (the independent review of greenhouse decisions/0633's terminal half, M1: a
     * fixed three rows left the answer and the input off the bottom of the screen once the code filled the transcript).
     *
     * @param array{session: string, question: string, options: list<string>, id: ?string, why: ?string}|null $deHijo
     *
     * @return list<TuiNode>
     */
    private function questionNodes(?\Milpa\Agent\PendingQuestion $pendiente, ?array $deHijo): array
    {
        $nodos = [];
        if ($pendiente === null && $deHijo === null) {
            // No question on screen: nothing was painted, and the next one opens on its own default.
            $this->painted = [];
            $this->preguntaVista = null;
        }
        if ($pendiente !== null) {
            $this->alinearDefault($pendiente);
            $nodos[] = new TuiNode('pregunta', 'text', props: ['text' => '■ ⏸ ' . $pendiente->question]);
            if ($pendiente->why !== null) {
                // The claim carries the trial's paths and the agent's arguments: drawn, never obeyed (0633, M1).
                $nodos[] = new TuiNode('pregunta-por', 'text', props: ['text' => '  con ' . AgentQuestionView::visible($this->sobreQue($pendiente->why))]);
            }
            $techo = $this->questions->ceiling($pendiente->why);
            if ($techo !== null) {
                // The ceiling in axes, and the one write on this gate that is not sí/no — «sí, pero…».
                $nodos[] = new TuiNode('pregunta-techo', 'text', props: ['text' => '  techo: ' . $techo]);
                $nodos[] = new TuiNode('pregunta-aprieta', 'text', props: ['text' => '  aprieta con «eje=nivel» (p.ej. authority=read)']);
            }
            $nodos[] = new TuiNode('pregunta-op', 'text', props: [
                'text' => '  ' . $this->howToAnswer($pendiente->options),
            ]);
        } elseif ($deHijo !== null) {
            // La pausa del sub-agente ocupa el mismo lugar que ocuparía la propia: es lo que hay que
            // hacer. El id va adentro para que quien conteste sepa A QUIÉN le está contestando.
            $nodos[] = new TuiNode('pregunta', 'text', props: [
                // `└` porque es trabajo de OTRA sesión, con su propio techo de autonomía: la esquina
                // dice subordinación sin explicarla, y confundir al hijo con el principal ya costó un
                // defecto —`--continue` abría la sesión de un hijo y quedabas hablando con el hijo de
                // nadie—.
                'text' => '└ ⏸ (sub-agente ' . $deHijo['session'] . ') ' . $deHijo['question'],
            ]);
            $this->defaultFor($deHijo['id'] ?? '', $deHijo['why'] ?? null);
            $nodos[] = new TuiNode('pregunta-op', 'text', props: [
                'text' => '  ' . $this->howToAnswer($deHijo['options']),
            ]);
        }

        return $nodos;
    }

    /**
     * When a NEW question appears, pre-select its SAFE default — decline for the promotion gate.
     *
     * The promote gate is the door into the house (greenhouse decisions/0068), so a tired human
     * pressing Enter must get «not promoted», not «promoted» (0071, Rod's ruling: only the promotion
     * defaults to decline; every other permission keeps the low-friction Enter = sí). It fires only on
     * a CHANGE of question, so once the human has arrowed to a choice, the same question standing does
     * not override them.
     */
    private function alinearDefault(\Milpa\Agent\PendingQuestion $pregunta): void
    {
        $this->defaultFor($pregunta->id, $pregunta->why);
    }

    /**
     * The option a question opens on, by its id — also a sub-agent's question, which arrives without its object
     * (greenhouse decisions/0633: a child's promotion opened on «yes»).
     */
    private function defaultFor(string $id, ?string $why = null): void
    {
        // WHAT WAS PAINTED IS WHAT THE ANSWER NAMES (the second independent review of 0633's terminal half, M2): the
        // question and the digest of this frame, kept for the key that answers it — never re-read at that moment, when
        // another promotion may already be waiting. Every promotion shares its id, so the default is re-armed by the
        // bytes too: a later promotion opens on «no» again.
        $this->painted = ['question' => $id] + $this->questions->claim($id, $why);
        $key = $id . '|' . ($this->painted['digest'] ?? '');
        if ($key === $this->preguntaVista) {
            return;
        }
        $this->preguntaVista = $key;
        // index 1 is the decline option («no»); 0 is «sí». Only the promotion door defaults to decline.
        $this->opcionPregunta = $id === 'perm:sandbox:promote' ? 1 : 0;
    }

    /**
     * Answer the promotion on screen with what the person typed, which must end in the start of its digest: «yes 9f63»,
     * «no 9f63», or a «sí, pero…» with the same ending. Anything else answers nothing and says how.
     */
    private function answerThePromotion(): void
    {
        $prefix = $this->questions->digestPrefix($this->painted['digest'] ?? null);
        $answer = preg_match('/\A(.*\S)\s+([0-9a-f]{4})\z/iu', trim($this->entrada), $typed) === 1 && $prefix !== '' && strtolower($typed[2]) === $prefix
            ? trim($typed[1])
            : null;
        $plain = $answer !== null && (\Milpa\AppRuntime\Agent\AffirmativeAnswer::is($answer) || \in_array(mb_strtolower($answer), ['no', 'n'], true));
        // A sub-agent's answer travels as a plain answer, and to a promotion anything but a yes discards its trial: there,
        // only yes or no is taken (the sixth independent review of 0633, M1 — a «sí, pero…» typed for a child discarded it).
        $child = $this->dialogue->current()?->question === null;
        if ($answer === null || ($child && ! $plain)) {
            $this->conversation->notice(
                $prefix === ''
                    ? '· this promotion names its changes in a shape the house does not write: it cannot be answered here'
                    : "· a promotion is answered by typing «yes {$prefix}» or «no {$prefix}» — the start of the digest on screen — then Enter"
                        . ($child ? ' (a sub-agent\'s takes only yes or no)' : ''),
            );
            $this->loop->repintarTodo();

            return;
        }
        $this->contraofertando = ! $plain;
        $this->entrada = $answer;
        $this->opcionPregunta = 0;
        $this->preguntaVista = null;
        $this->preguntar();
    }

    /**
     * How the question on screen is answered: a promotion by naming its bytes, any other by the three choices.
     *
     * @param list<string> $opciones
     */
    private function howToAnswer(array $opciones): string
    {
        $digest = $this->painted['digest'] ?? null;

        return $this->questions->instructions(
            $opciones,
            $this->opcionPregunta,
            $digest,
            $digest !== null && $this->dialogue->current()?->question === null,
        );
    }

    private function handleKey(string $key, RetainedTuiLoop $loop): bool
    {
        if ($this->menu->isOpen()) {
            if ($this->menu->handleKey($key, $this->selectSession(...))) {
                $this->loop->repintarTodo();
            }

            return true;
        }

        $moved = $this->transcript->scroll($key);
        if ($moved !== null) {
            if ($moved) {
                $this->loop->repintarTodo();
            }

            return $moved;
        }

        // ESC EN REPOSO LIMPIA LO ESCRITO.
        //
        // Su trabajo grande es interrumpir, y eso pasa mientras el agente trabaja —lo lee
        // {@see \Milpa\AppRuntime\Agent\StepWatcher} entre pasos, porque en ese rato esta pantalla está bloqueada
        // y no ve teclas—. Con la pantalla en reposo no hay nada que interrumpir, así que hace lo que
        // Esc hace en cualquier campo de texto: borra el borrador.
        //
        // Se comprueba que el selector esté cerrado porque con la lista abierta Esc la cierra, que es
        // lo que ya hacía y sigue siendo lo correcto.
        if ($key === 'escape') {
            if ($this->entrada !== '') {
                $this->entrada = '';
                $this->loop->repintarTodo();
            }

            return true;
        }

        // ── CON UNA PREGUNTA ABIERTA, LAS FLECHAS ELIGEN Y ENTER ACTÚA ──────────────────────────
        //
        // Tres afordancias, que son las tres cosas que un humano quiere hacer ante una pregunta del
        // agente: decir que sí, decir que no, o contestar otra cosa —corregir, dar contexto, poner
        // una condición—. Antes las tres pasaban por teclear, y las dos primeras no tienen por qué.
        $abierta = $this->dialogue->options();
        if ($abierta !== null) {
            // A PROMOTION IS ANSWERED BY NAMING ITS BYTES (greenhouse decisions/0633; Rod chose this over a wait after
            // five reviews of timing races). Its yes lands agent-written code and its no discards the trial, so neither is
            // a bare Enter or an arrow: the person types the answer with the first characters of the digest the frame
            // shows. Keys typed for one promotion cannot carry the start of another's digest, however fast they arrive.
            if (isset($this->painted['digest']) && $key === 'enter') {
                $this->answerThePromotion();

                return true;
            }
            if ($key === 'left' || $key === 'right') {
                $this->opcionPregunta = $key === 'left'
                    ? max(0, $this->opcionPregunta - 1)
                    : min(2, $this->opcionPregunta + 1);
                $this->loop->repintarTodo();

                return true;
            }

            if ($key === 'enter') {
                $eleccion = match ($this->opcionPregunta) {
                    0 => $abierta[0] ?? \Milpa\AppRuntime\Agent\AffirmativeAnswer::YES,
                    1 => $abierta[1] ?? 'no',
                    // La tuya: si no escribiste nada, no se manda una cadena vacía como respuesta.
                    default => trim($this->entrada),
                };

                // NO SE CALLA. Antes esta rama devolvía true y no pasaba absolutamente nada: ni
                // avanzaba, ni avisaba, ni marcaba error, y el humano pulsaba Enter tres veces
                // creyendo que la terminal se había colgado (greenhouse evidence/0165).
                if ($eleccion === '') {
                    $this->conversation->notice(
                        '· escribe tu respuesta antes de Enter, o elige «' . ($abierta[0] ?? \Milpa\AppRuntime\Agent\AffirmativeAnswer::YES)
                            . '» o «' . ($abierta[1] ?? 'no') . '» con ← →',
                    );
                    $this->loop->repintarTodo();

                    return true;
                }

                // La opción «la tuya» (2) es una CONTRAOFERTA; «sí»/«no» (0/1) son respuestas.
                $this->contraofertando = $this->opcionPregunta === 2;
                $this->entrada = $eleccion;
                $this->opcionPregunta = 0;
                // Forget the answered question so the NEXT one re-aligns its default — otherwise a
                // second promote (same id) would keep the reset «sí» instead of pre-selecting decline.
                $this->preguntaVista = null;
                $this->preguntar();

                return true;
            }
        }

        if ($key === 'enter') {
            $this->preguntar();

            return true;
        }

        if ($key === 'backspace') {
            $this->entrada = mb_substr($this->entrada, 0, -1);

            return true;
        }

        // El crudo, no el nombre canónico: éste viene en minúscula para que un atajo declarado como
        // `l` case con `L`, y una pregunta al agente sin mayúsculas se lee como un telegrama.
        $crudo = $loop->lastRawKey();
        if (mb_strlen($crudo) === 1 && preg_match('/\A[[:print:]]\z/u', $crudo) === 1) {
            $this->entrada .= $crudo;
            // ESCRIBIR ES ELEGIR LA TERCERA. Nadie teclea una respuesta para después tener que
            // caminar hasta la opción de escribirla.
            if ($this->dialogue->options() !== null) {
                $this->opcionPregunta = 2;
            }
            $this->loop->repintarTodo();

            return true;
        }

        return false;
    }

    private function selectSession(string $id): void
    {
        if ($this->continuar !== null) {
            ($this->continuar)($id);
            $this->conversation->switchSession();
        }
    }

    private function preguntar(): void
    {
        $pregunta = trim($this->entrada);
        if ($pregunta === '') {
            return;
        }

        // `/sessions` es de la PANTALLA, no del agente: preguntarle a un modelo cuáles sesiones hay
        // sería pedirle que adivine algo que el stream sabe con certeza.
        if ($pregunta === '/sessions' || $pregunta === '/sesiones') {
            $this->entrada = '';
            $this->menu->open();
            // El árbol cambia de FORMA, no sólo de contenido: la lista tiene menos filas que la
            // conversación que tapa, y el pintado por diferencias dejaría las de abajo intactas —
            // el selector saldría montado sobre la charla anterior.
            $this->loop->repintarTodo();

            return;
        }

        // A STALE KERNEL DOES NOT RUN IT (greenhouse decisions/0519). Another process changed the house since
        // this one booted — a plugin disabled, a config written —, and a turn here would offer the agent the
        // tools and the model of before. Nothing is sent and nothing is cleared: the screen closes, and the
        // clean process that opens on this session sends exactly this.
        if ($this->vigente !== null && !($this->vigente)()) {
            $this->retenida = true;

            return;
        }

        // PREGUNTAR DEVUELVE LA VISTA AL FINAL. Es una conversación, no un archivo: quien acaba de
        // preguntar quiere ver la respuesta, y el aviso paga el costo diciendo qué quedó arriba.
        $this->transcript->follow();
        $this->conversation->ask($pregunta);
        $this->entrada = '';

        // CONTESTAR es lo primero. Con una pregunta abierta, la sesión no es corrible: mandarla al
        // agente devolvería «está esperando una respuesta» y habría que salirse del TUI a correr
        // `coa agent:answer`. El lugar natural para contestar es donde te la están preguntando.
        $sesion = $this->dialogue->current();
        $esContra = $this->contraofertando;
        $this->contraofertando = false;
        $next = $this->dialogue->submit($sesion, $pregunta, $esContra, $this->painted);
        if (isset($next['repaint'])) {
            $this->loop->repintarTodo();
        }
        if (isset($next['draft'])) {
            $this->entrada = $next['draft'];
        }
        if (isset($next['resume'])) {
            $this->correrVuelta($next['resume']);
        }
    }

    /**
     * Correr una vuelta del agente y pintar lo que devuelva.
     *
     * Vive aparte desde que contestar continúa el flujo solo: la pantalla necesita el mismo camino
     * desde dos lugares —lo que tecleas y lo que sigue después de autorizar— y dos copias de «correr
     * y pintar» divergirían en el primer arreglo que se le hiciera a una.
     */
    private function correrVuelta(string $pregunta): void
    {
        $this->activity->announce('preguntando al agente… (Ctrl-C para salir)');

        $respuesta = ($this->responder)($pregunta);

        $this->activity->finish();

        // REPINTAR ENTERO AL VOLVER, y no es paranoia: mientras el agente trabajaba corrió código de
        // terceros —herramientas, plugins, el cliente del modelo— y cualquiera pudo escribir en la
        // terminal. El bucle pinta por diferencias contra lo que cree que hay; una línea ajena deja
        // esas filas «sin cambios» y por tanto sin repintar nunca. Aquí es donde se sabe que hubo
        // riesgo, así que aquí se olvida lo que se creía y se vuelve a pintar todo.
        $this->loop->repintarTodo();
        $this->conversation->answer($pregunta, $respuesta);
    }

    private function tree(): TuiNode
    {
        $this->conversation->restore($this->dialogue->current());
        if ($this->menu->isOpen()) {
            return $this->menu->picker();
        }
        if ($this->conversation->turns() === [] && !$this->activity->isBusy() && $this->dialogue->isBlank()) {
            return $this->menu->welcome($this->entrada, $this->conversation->tokens(), $this->activity->badge('estado'));
        }

        $session = $this->dialogue->current();
        $header = $this->layout->header($session, $this->conversation);
        // One child reading supplies the diff, the question and the claim carried back with the answer.
        $pending = $session?->question;
        $child = $pending === null ? $this->dialogue->pendingChild() : null;
        $lands = $this->questions->lands($pending !== null ? $pending->why : ($child['why'] ?? null));
        $questions = $this->questionNodes($pending, $child);
        $prompt = $this->layout->prompt($this->entrada, $pending !== null);
        $budget = $this->layout->transcriptHeight($header, $questions, $prompt, $this->activity->tableHeight());

        return $this->layout->frame(
            $header,
            $this->transcript->nodes($this->conversation->turns(), $lands, $budget),
            $questions,
            $this->activity->nodes($this->conversation->lastCost()),
            $prompt,
            $pending !== null,
        );
    }
}
