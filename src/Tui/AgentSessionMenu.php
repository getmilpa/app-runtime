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

use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Live\ValueObjects\Tui\TuiNode;

/**
 * Presents the start of a session and the scrollable list of sessions a person can continue.
 *
 * @internal
 */
final class AgentSessionMenu
{
    private int $granos = 0;
    private bool $open = false;
    private int $cursor = 0;

    /**
     * @param array{model?: string, tools?: int, session?: string, nueva?: bool}                $bienvenida
     * @param \Closure(): list<array{id: string, goal: string, state: string, turns: int}>|null $catalogo
     */
    public function __construct(
        private readonly int $height,
        private readonly array $bienvenida,
        private readonly ?\Closure $catalogo,
    ) {
    }

    /** The logo fills on the first thirteen heartbeats. */
    public function tick(): void
    {
        $this->granos = min(13, $this->granos + 1);
    }

    /** Each visit starts at the top of the current catalogue. */
    public function open(): void
    {
        $this->open = true;
        $this->cursor = 0;
    }

    /** Whether the picker owns keyboard input. */
    public function isOpen(): bool
    {
        return $this->open;
    }

    /**
     * Handle a key in the session picker and return whether the whole screen needs repainting.
     *
     * @param callable(string): void $select
     */
    public function handleKey(string $key, callable $select): bool
    {
        $rows = $this->rows();
        if ($key === 'down') {
            $this->cursor = min(max(0, \count($rows) - 1), $this->cursor + 1);
        } elseif ($key === 'up') {
            $this->cursor = max(0, $this->cursor - 1);
        } elseif ($key === 'enter' || $key === 'escape') {
            $id = $rows[$this->cursor]['id'] ?? null;
            if ($key === 'enter' && \is_string($id)) {
                $select($id);
            }
            $this->open = false;

            return true;
        }

        return false;
    }

    /** @return list<array{id: string, goal: string, state: string, turns: int}> */
    private function rows(): array
    {
        return $this->catalogo !== null ? ($this->catalogo)() : [];
    }

    /** La portada: la M germinando, con qué se está trabajando, y por dónde empezar. */
    public function welcome(string $draft, int $tokens, TuiNode $badge): TuiNode
    {
        $modelo = (string) ($this->bienvenida['model'] ?? 'sin modelo declarado');
        $herramientas = (int) ($this->bienvenida['tools'] ?? 0);
        $id = (string) ($this->bienvenida['session'] ?? '');
        $nueva = (bool) ($this->bienvenida['nueva'] ?? true);

        // SE ARMA POR PRESUPUESTO, no por deseo. Esta pantalla mide lo que mide, y una portada que
        // no cabe colapsa el árbol entero — el mismo defecto que este archivo ya tuvo con las
        // respuestas largas, cometido otra vez al decorar. Lo que cede primero es el adorno: el
        // logo y el aire; lo que nunca cede es el estado, el prompt y con qué se está trabajando.
        $datos = [
            new TuiNode('m-modelo', 'text', props: ['text' => '  modelo        ' . $modelo]),
            new TuiNode('m-tools', 'text', props: ['text' => '  herramientas  ' . $herramientas . ' operaciones de esta app']),
            new TuiNode('m-tokens', 'text', props: ['text' => '  gastado       ≈' . $tokens . ' tokens (estimado) en esta sesión']),
            new TuiNode('m-sesion', 'text', props: [
                'text' => '  sesión        ' . ($id !== '' ? $id : '—') . ($nueva ? '  (nueva)' : '  (retomada)'),
            ]),
        ];

        $pie = [
            $badge,
            new TuiNode('prompt', 'text', props: ['text' => '› ' . $draft . '▏'], focusable: true),
            new TuiNode('pie', 'text', props: ['text' => '[Enter] preguntar · [Esc] limpiar · [Ctrl-C] salir']),
        ];

        $lema = [
            new TuiNode('lema', 'text', props: [
                'text' => 'El agente de esta app · trabaja con TUS operaciones',
                'align' => 'center',
            ]),
        ];

        $ayudas = [
            new TuiNode('sep-2', 'text', props: ['text' => str_repeat('─', 44)]),
            new TuiNode('ayuda-1', 'text', props: ['text' => '  escribe y Enter para preguntar']),
            new TuiNode('ayuda-2', 'text', props: ['text' => '  /sessions  elegir otra sesión y continuarla']),
            new TuiNode('ayuda-3', 'text', props: ['text' => '  ' . Capabilities::cli() . 'chat --continue  retoma la última al abrir']),
        ];

        // La M germinando: cinco filas de granos que crecen de las esquinas de abajo al centro. Es
        // lo primero que se sacrifica si la terminal es chica — una marca que tapa el estado deja
        // de ser marca y pasa a ser estorbo.
        $logo = [
            // `height: 5` porque la M es una rejilla de 5×5 y el renderer RECORTA a lo que el
            // layout le dé: sin declararlo le tocaban tres filas y la marca salía descabezada.
            new TuiNode('logo', 'milpa-logo', props: [
                'frame' => $this->granos,
                'grain' => '◆',
                'empty' => ' ',
                'align' => 'center',
                'height' => 5,
                'lines' => 5,
            ]),
            new TuiNode('aire-2', 'spacer', props: ['height' => 1, 'lines' => 1]),
        ];

        $fijo = \count($datos) + \count($pie) + \count($lema) + 1;
        $hijos = $lema;
        $hijos[] = new TuiNode('sep', 'text', props: ['text' => str_repeat('─', 44)]);

        // 5 filas del logo más su aire; sólo si sobra sitio para él Y para las ayudas.
        if ($this->height >= $fijo + 6 + \count($ayudas)) {
            $hijos = [new TuiNode('aire-1', 'spacer', props: ['height' => 1, 'lines' => 1]), ...$logo, ...$hijos];
        }

        $hijos = [...$hijos, ...$datos];

        if ($this->height >= \count($hijos) + \count($ayudas) + \count($pie) + 1) {
            $hijos = [...$hijos, ...$ayudas];
        }

        return new TuiNode('raiz', 'container', props: ['direction' => 'vertical'], children: [...$hijos, ...$pie]);
    }

    /** El selector de `/sessions`: cuál retomar, con lo que hace falta para reconocerla. */
    public function picker(): TuiNode
    {
        $filas = $this->rows();
        $hijos = [
            new TuiNode('sel-titulo', 'text', props: ['text' => 'sesiones de esta app — ↑↓ para elegir, Enter para continuar, Esc para volver']),
            new TuiNode('sel-sep', 'text', props: ['text' => str_repeat('─', 60)]),
        ];

        if ($filas === []) {
            $hijos[] = new TuiNode('sel-vacio', 'text', props: ['text' => '  (ninguna todavía — la de ahora es la primera)']);
        }

        // LA VENTANA SIGUE AL CURSOR. Antes se cortaba SIEMPRE desde la primera fila, así que al
        // bajar más allá de la última visible el marcador salía de pantalla: no se veía nada
        // seleccionado y Enter abría una sesión que el humano NUNCA VIO (greenhouse evidence/0165).
        //
        // Es el mismo defecto que el transcript acababa de tener, en la pantalla de al lado: una
        // lista que se puede recorrer y no se puede ver.
        $caben = max(3, $this->height - 8);
        $desde = max(0, min($this->cursor - intdiv($caben - 1, 2), \count($filas) - $caben));

        if ($desde > 0) {
            $hijos[] = new TuiNode('sel-arriba', 'text', props: ['text' => sprintf('  ↑ %d más arriba', $desde)]);
        }

        // LA SONDA: el estado interno, en una línea, y sólo si alguien lo pide.
        //
        // Medir esta pantalla desde una captura no funcionó. El marcador es un carácter que `grep`
        // no encontraba, la captura plana escondía y `cat -A` sí mostraba, y tres corridas dieron
        // tres respuestas que no concordaban (greenhouse evidence/0169). No se puede afirmar que la
        // ventana sigue al cursor mirando píxeles: hay que poder LEER el cursor.
        //
        // Va detrás de una variable de entorno porque es un instrumento, no una función: un humano
        // no tiene por qué ver índices, y un instrumento que se cuela en la pantalla de todos deja
        // de ser instrumento y pasa a ser ruido.
        if (TuiProbe::pedida()) {
            $hijos[] = new TuiNode('sel-sonda', 'text', props: [
                'text' => sprintf(
                    '  [sonda] cursor=%d ventana=%d..%d caben=%d total=%d',
                    $this->cursor,
                    $desde,
                    min($desde + $caben - 1, max(0, \count($filas) - 1)),
                    $caben,
                    \count($filas),
                ),
            ]);
        }

        // SIN `preserve_keys`, y el índice real se suma. Conservar las claves parecía lo correcto
        // —el cursor cuenta sobre la lista entera— y dejó el marcador SIN PINTAR: `$filas` no viene
        // indexada 0..n, así que `$i` no era un entero comparable con el cursor. Se veía como una
        // lista sin nada seleccionado, que es peor que el defecto que esto vino a arreglar.
        //
        // Lo cazó el ganado, no la suite: 407 pruebas verdes y el marcador ausente en la pantalla.
        foreach (\array_slice($filas, $desde, $caben) as $j => $fila) {
            $i = $desde + $j;
            $marca = $i === $this->cursor ? '›' : ' ';
            $objetivo = (string) $fila['goal'];
            $hijos[] = new TuiNode("sel:{$i}", 'text', props: [
                'text' => sprintf(
                    '%s %-22s %-14s %2d turnos  %s',
                    $marca,
                    (string) $fila['id'],
                    (string) $fila['state'],
                    (int) $fila['turns'],
                    mb_strlen($objetivo) > 40 ? mb_substr($objetivo, 0, 39) . '…' : $objetivo,
                ),
            ]);
        }

        $hijos[] = new TuiNode('sel-pie', 'text', props: ['text' => '[Enter] continuar · [Esc] volver']);

        return new TuiNode('raiz', 'container', props: ['direction' => 'vertical'], children: $hijos);
    }
}
