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
use Milpa\Agent\TodoStatus;
use Milpa\Live\Tui\NodeRenderers\BoxRenderer;
use Milpa\Live\Tui\NodeRenderers\StatusBarRenderer;
use Milpa\Live\Tui\NodeRenderers\TextRenderer;
use Milpa\Live\Tui\RetainedTuiRenderer;
use Milpa\Live\Tui\SimpleTuiLayoutEngine;
use Milpa\Live\Contracts\Tui\MeasurableTuiNodeRendererInterface;
use Milpa\Live\Tui\TuiNodeRendererRegistry;
use Milpa\Live\ValueObjects\Tui\TuiNode;
use Milpa\Live\Tui\NodeRenderers\ComponentTuiNodeRenderer;
use Milpa\Live\Runtime\InMemoryComponentRegistry;
use Milpa\AppRuntime\Board\BoardComponent;
use Milpa\AppRuntime\Board\BoardTuiRenderer;

/**
 * Measures the fixed regions of a terminal frame and assembles them around the conversation.
 *
 * @internal
 */
final readonly class AgentScreenLayout
{
    /**
     * Filas que el tablero necesita A SU ALREDEDOR para mostrarse sin comerse la barra de entrada:
     * título, estado, separadores, y el chrome de abajo (separador · badge · barra · campo · pie).
     * Si `alto < heightFor(tablero) + esto`, el tablero cede (greenhouse evidence/0307). Medido: un
     * tablero de nueve filas coexiste con todo a partir de veinte filas de terminal.
     */
    private const FILAS_MINIMAS_JUNTO_AL_TABLERO = 11;

    private TuiNodeRendererRegistry $registry;

    /** @param \Closure(): array<string, mixed>|null $tablero */
    public function __construct(private int $width, private int $height, private ?\Closure $tablero = null)
    {
        $this->registry = self::renderers();
    }

    /** Measure and paint with the same set of renderers. */
    public function renderer(): RetainedTuiRenderer
    {
        return new RetainedTuiRenderer(new SimpleTuiLayoutEngine(), $this->registry);
    }

    /**
     * Cuántos renglones ocupa este nodo al ancho de la pantalla.
     *
     * Se lo pregunta al renderer que va a pintarlo. El que no sepa contestar —`instanceof` falla—
     * recibe UN renglón: es la respuesta conservadora, y una entrada que se ve corta de más se nota
     * al instante, mientras que una que se pasa de alto empuja al resto fuera de la pantalla sin
     * síntoma. Hoy los dos tipos que usa la conversación saben medirse.
     */
    public function heightOf(TuiNode $nodo): int
    {
        $renderer = $this->registry->resolve($nodo);

        return $renderer instanceof MeasurableTuiNodeRendererInterface
            ? max(1, $renderer->measureHeight($nodo, $this->width))
            : 1;
    }

    private static function renderers(): TuiNodeRendererRegistry
    {
        $registry = new TuiNodeRendererRegistry();
        // TODO LO QUE LA SUPERFICIE PUEDE PINTAR, registrado.
        //
        // `live-tui` publica veinticuatro renderers y esta pantalla usaba cinco: la respuesta del
        // agente llegaba como texto plano —sin negritas, sin listas, sin bloques de código— porque
        // `MarkdownRenderer` nunca se registró, y no había forma de enseñar una tabla ni un estado
        // con color. Un árbol que declara un nodo que ningún renderer atiende se pinta como nada, y
        // ésa es la manera más silenciosa de que una capacidad no llegue a nadie (ADR-0038).
        //
        // Operar a un agente es ENTENDER qué está haciendo, y para eso la pantalla tiene que poder
        // distinguir: lo que él dice (markdown), lo que una herramienta devolvió (tabla), en qué
        // estado está (badge con color) y cuánto lleva (barra).
        $registry->register(new TextRenderer());
        // El campo donde escribe el humano. Sin registrarlo, el nodo `text-input` no lo atiende
        // NADIE y se pinta como nada — la manera más silenciosa de que una capacidad no llegue.
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\TextInputRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\MilpaLogoRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\SpacerRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\MarkdownRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\DataTableRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\BadgeRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\DividerRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\LoaderRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\ProgressBarRenderer());
        $registry->register(new \Milpa\Live\Tui\NodeRenderers\ContainerRenderer());
        $registry->register(new BoxRenderer());
        // La barra de estado viene del catálogo de componentes de `milpa/live-tui`, no de aquí: una
        // pantalla que dibuja su propia barra es una barra que se ve distinta en cada pantalla.
        $registry->register(new StatusBarRenderer());
        // THE BOARD IS A LIVE COMPONENT NOW (greenhouse evidence/0297): a `component` node renders it
        // through BoardTuiRenderer — the same definition the browser serves (0296) — so the chat hosts
        // the board without a bespoke tree. Registry and renderer are stateless, built here.
        $componentes = new InMemoryComponentRegistry();
        $componentes->register(BoardComponent::CONTRACT_NAME, new BoardComponent());
        $registry->register(new ComponentTuiNodeRenderer($componentes, new BoardTuiRenderer()));

        return $registry;
    }

    /**
     * Build the session heading, reserving room for the prompt before adding the board.
     *
     * @return list<TuiNode>
     */
    public function header(?Session $sesion, AgentConversation $conversation): array
    {
        $hijos = [new TuiNode('titulo', 'text', props: [
            'text' => $sesion !== null
                ? "sesión {$sesion->id} · {$sesion->mode->value}"
                : 'El agente de esta app · trabaja con tus operaciones',
        ])];

        // EL ESTADO ANTES QUE LA CONVERSACIÓN, y eso es P16.7 entero. Lo que hace usable una corrida
        // de cuarenta pasos no es releer lo que dijo: es ver en qué va. La transcripción es lo que
        // sobra cuando la pantalla es chica, no lo que se conserva.
        if ($sesion !== null) {
            foreach ($this->estado($sesion, $conversation->lastCost()) as $i => $linea) {
                $hijos[] = new TuiNode("estado:{$i}", 'text', props: ['text' => $linea]);
            }
            $hijos[] = new TuiNode('sep-estado', 'text', props: ['text' => str_repeat('─', 40)]);
        }

        // THE BOARD, PAINTED BY THE ONE COMPONENT (greenhouse evidence/0297): a `component` node
        // renders BoardComponent through BoardTuiRenderer from the fold the closure hands it — the
        // same definition the browser serves. Height is set up front because the component renderer
        // is not measurable, so a node without a height would collapse to a single line.
        if ($sesion !== null && $this->tablero !== null) {
            $fold = ($this->tablero)();
            if (($fold['ok'] ?? false) === true && self::tieneTarjetas($fold)) {
                $alturaTablero = BoardTuiRenderer::heightFor($fold);

                // EL TABLERO CEDE EN PANTALLA DIMINUTA — la barra de entrada no.
                //
                // El estado va antes que la conversación (P16.7), pero la BARRA DE ENTRADA va antes
                // que todo: en una terminal chica se puede prescindir de VER el trabajo, nunca de
                // PODER teclear el siguiente turno. Con el tablero, título, estado y el chrome de
                // abajo (separador, badge, barra, campo, pie) el `SimpleTuiLayoutEngine` recortaba en
                // silencio a alto 0 los últimos hijos —el campo y el pie— por debajo de ~18 filas
                // (greenhouse evidence/0307, arista 2/2). Se muestra el tablero sólo si sobra sitio
                // para él Y para lo esencial —mismo criterio que la M de la portada, que es lo primero
                // que se sacrifica—. El umbral escala con el alto del tablero (más cartas, más filas).
                if ($this->height >= $alturaTablero + self::FILAS_MINIMAS_JUNTO_AL_TABLERO) {
                    $hijos[] = new TuiNode('tablero', 'component', props: [
                        'component' => BoardComponent::CONTRACT_NAME,
                        'props' => $fold,
                        'height' => $alturaTablero,
                    ]);
                    $hijos[] = new TuiNode('sep-tablero', 'text', props: ['text' => str_repeat('─', 40)]);
                }
            }
        }

        if ($conversation->turns() === []) {
            $hijos[] = new TuiNode('vacio', 'text', props: [
                'text' => $sesion !== null && $sesion->question !== null
                    ? 'Está esperando tu respuesta.'
                    : 'Pregúntale algo. Por ejemplo: «¿qué plugins están encendidos?»',
            ]);
        }

        return $hijos;
    }

    /**
     * Whether a board fold has anything worth a region in the chat — a card, or a pending question.
     *
     * @param array<string, mixed> $fold
     */
    private static function tieneTarjetas(array $fold): bool
    {
        $columns = \is_array($fold['columns'] ?? null) ? $fold['columns'] : [];
        foreach ($columns as $cards) {
            if (\is_array($cards) && $cards !== []) {
                return true;
            }
        }

        return \is_string($fold['pending_question'] ?? null) && $fold['pending_question'] !== '';
    }

    /**
     * Las líneas del estado: objetivo, plan, pendientes, permisos y qué costó la última vuelta.
     *
     * Los pendientes van con su marca —`[x]`, `[~]`, `[!]`, `[ ]`— porque lo que se busca de un
     * vistazo es cuáles faltan, y un estado escrito con palabras obliga a leer cada renglón para
     * saberlo.
     *
     * @return list<string>
     */
    private function estado(Session $sesion, ?string $lastCost): array
    {
        $lineas = ['  ' . $sesion->goal];

        if ($sesion->plan !== null && trim($sesion->plan) !== '') {
            foreach (explode("\n", trim($sesion->plan)) as $linea) {
                $lineas[] = '  ' . $linea;
            }
        }

        foreach ($sesion->todos as $todo) {
            $marca = match ($todo->status) {
                TodoStatus::Done => '[x]',
                TodoStatus::InProgress => '[~]',
                TodoStatus::Blocked => '[!]',
                TodoStatus::Pending => '[ ]',
            };
            $lineas[] = "  {$marca} {$todo->text}";
        }

        if ($sesion->permissions !== []) {
            $lineas[] = '  autorizado: ' . implode(', ', $sesion->permissions);
        }

        // Lo que se está gastando. Los pasos son el presupuesto de una vuelta y las herramientas son
        // el alcance que tuvo — sin los dos, «el agente contestó» no distingue entre haber trabajado
        // y haber contestado de memoria.
        if ($lastCost !== null) {
            $lineas[] = '  ' . $lastCost;
        }

        if ($sesion->compactedThrough > 0) {
            // Que se haya compactado se DICE: la sesión empieza a contestar sobre un resumen y no
            // sobre lo que se lee arriba, y no saberlo se depura durante una hora.
            $lineas[] = '  (compactada — el registro completo sigue en la sesión)';
        }

        return $lineas;
    }

    /** The field grows up to six rows, taking space from the transcript as the draft wraps. */
    public function prompt(string $draft, bool $answering): TuiNode
    {
        $field = new TuiNode('prompt', 'text-input', props: [
            'value' => $draft,
            'prompt' => '› ',
            'placeholder' => $answering ? 'tu respuesta…' : 'escribe tu pregunta…',
            'multiline' => true,
            'maxLines' => 6,
            'focused' => true,
        ]);

        return new TuiNode(
            $field->id,
            $field->type,
            props: [...$field->props, 'height' => $this->heightOf($field)],
        );
    }

    /**
     * Measure both fixed regions, including multiline question rows and the board's explicit height.
     *
     * @param list<TuiNode> $header
     * @param list<TuiNode> $questions
     */
    public function transcriptHeight(array $header, array $questions, TuiNode $prompt, int $tableHeight): int
    {
        // Reserve six rows for controls and padding, plus one for the scroll indicator.
        $controls = 6 + (int) $prompt->props['height'] + $this->rows($questions) + $tableHeight;

        return max(3, $this->height - $this->rows($header) - $controls - 1);
    }

    /** @param list<TuiNode> $nodes */
    private function rows(array $nodes): int
    {
        return array_sum(array_map(
            fn (TuiNode $node): int => (int) ($node->props['height'] ?? $this->heightOf($node)),
            $nodes,
        ));
    }

    /**
     * Keep all controls at their measured height. The spacer alone absorbs any remaining space.
     *
     * @param list<TuiNode> $header
     * @param list<TuiNode> $transcript
     * @param list<TuiNode> $questions
     * @param list<TuiNode> $activity
     */
    public function frame(
        array $header,
        array $transcript,
        array $questions,
        array $activity,
        TuiNode $prompt,
        bool $answering,
    ): TuiNode {
        $hijos = [
            ...$header,
            ...$transcript,
            new TuiNode('empuje', 'spacer'),
            new TuiNode('separador', 'text', props: ['text' => str_repeat('─', 40)]),
            ...$questions,
            ...$activity,
            $prompt,
            new TuiNode('ayuda', 'text', props: [
                'text' => $answering
                    ? '  [Enter] contestar · [Esc] limpiar · [Ctrl-C] salir'
                    : '  [Enter] preguntar · [Esc] limpiar · [Ctrl-C] salir',
            ]),
        ];

        return new TuiNode('root', 'box', props: ['title' => 'coa · agent'], children: array_map(
            fn (TuiNode $n): TuiNode => isset($n->props['height']) || $n->id === 'empuje'
                ? $n
                : new TuiNode($n->id, $n->type, props: [...$n->props, 'height' => $this->heightOf($n)], children: $n->children),
            $hijos,
        ));
    }
}
