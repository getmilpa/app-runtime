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

use Milpa\Live\ValueObjects\Tui\TuiNode;

/**
 * The activity a running turn exposes on the terminal, including its latest tool result.
 *
 * @internal
 */
final class AgentActivity
{
    /**
     * Los cuadros del indicador mientras hay trabajo.
     *
     * Braille y no puntos: ocupa una celda, gira sin saltar, y se distingue de cualquier carácter que
     * el modelo pueda escribir — un spinner que se confunde con el contenido deja de informar.
     */
    private const PULSO = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];

    /**
     * En qué está la pantalla AHORA: `null` cuando espera al humano, o la línea que describe el
     * trabajo en curso.
     *
     * Deja de ser un booleano porque «pensando» y «corriendo `plugins_list`» son hechos distintos, y
     * el segundo es el que le dice a quien mira que el sistema NO está colgado: un nombre de
     * herramienta cambiando es actividad observable, un texto fijo no.
     */
    private ?string $actividad = null;

    /** Late en cada tick. De aquí sale el cuadro del spinner mientras el agente trabaja. */
    private int $pulso = 0;

    /**
     * Lo último que una herramienta contestó, ya con forma de tabla, o `null` si no la tenía.
     *
     * @var array{columnas: list<string>, filas: list<array<string, string>>}|null
     */
    private ?array $tabla = null;

    /** De qué herramienta salió la tabla de arriba. */
    private ?string $tablaDe = null;

    /**
     * Cómo se pinta un frame sin salir del bucle.
     *
     * Existe porque esta pantalla es SÍNCRONA: mientras el agente trabaja, el bucle no vuelve a
     * pasar. Sin esto, el frame que dice «pensando…» se calcula y nunca se escribe — que es
     * exactamente lo que pasaba: el docblock de arriba lo afirmaba y el código lo desmentía, con la
     * bandera puesta y quitada dentro del mismo tick.
     */
    private ?\Closure $repintar = null;

    /** Advance the spinner on a heartbeat even if no new event arrived. */
    public function tick(): void
    {
        ++$this->pulso;
    }

    /** Whether a turn is currently running. */
    public function isBusy(): bool
    {
        return $this->actividad !== null;
    }

    /** End a turn, leaving the last tool result available until another tool runs. */
    public function finish(): void
    {
        $this->actividad = null;
    }

    /** Paint an intermediate frame while a synchronous turn is running. */
    public function paintWith(\Closure $repintar): void
    {
        $this->repintar = $repintar;
    }

    /**
     * Project an activity event onto the status bar and tool preview.
     *
     * @param array<string, mixed> $payload
     */
    public function observe(array $payload): void
    {
        if (($payload['kind'] ?? null) !== 'activity') {
            return;
        }

        $estado = $payload['activity']['state'] ?? null;
        $detalle = $payload['activity']['detail'] ?? null;

        // LA PANTALLA ARMA LA VISTA DEL DATO, no repite la transcripción del modelo.
        //
        // Un `plugins_list` devuelve una lista de objetos con las mismas llaves — eso es una tabla, y
        // enseñarla como tabla es la diferencia entre mirar datos y leer el JSON que el modelo copió
        // en su respuesta. Si no parsea o no tiene forma de tabla, no se inventa ninguna: se queda
        // como estaba.
        if ($estado === 'tool') {
            $this->tabla = $this->tablaDe($payload['activity']['result'] ?? null);
            $this->tablaDe = \is_string($detalle) ? $detalle : null;
        }

        $this->announce(match ($estado) {
            'tool' => '  ' . (\is_string($detalle) ? $detalle : 'herramienta')
                . (($payload['activity']['mutating'] ?? false) === true ? ' · toca algo' : '') . '…',
            'ready' => 'ordenando la respuesta…',
            // `thinking` y cualquier estado que este paquete todavía no conozca caen aquí: decir «el
            // modelo tiene la palabra» ante algo desconocido es menos preciso que un nombre, pero es
            // cierto — el hecho llegó, así que algo está pasando.
            default => 'el modelo tiene la palabra…',
        });
    }

    /**
     * Decir en qué se está, y ENSEÑARLO.
     *
     * Las dos mitades son una sola cosa: cambiar el estado sin pintar es lo que hacía la versión
     * anterior, y desde afuera es indistinguible de no haber cambiado nada. Si nadie dio con qué
     * pintar —una tubería, una prueba— el estado igual queda escrito y `render()` lo muestra.
     */
    public function announce(string $que): void
    {
        $this->actividad = $que;

        // EL PULSO AVANZA CON EL HECHO, no con un reloj — y ésa es toda la diferencia.
        //
        // El indicador se quedaba clavado en el mismo cuadro: `announce()` repintaba y nadie movía el
        // contador, así que la pantalla enseñaba un spinner congelado y eso se lee como «se colgó».
        // Rod lo reportó desde el uso real.
        //
        // La tentación era animarlo con un temporizador, y este archivo ya explica por qué no: la
        // vuelta es SÍNCRONA —PHP no tiene hilos aquí— así que un spinner con reloj propio giraría
        // igual con el agente trabajando que con el proceso muerto. *Una interfaz que finge actividad
        // que no ocurre entrena a no creerle.*
        //
        // Avanzarlo aquí conserva esa honestidad y arregla el síntoma: `announce()` sólo se llama
        // cuando llegó un hecho del stream —una herramienta que corrió, un cambio de estado—, así que
        // **cada giro es un evento**. Si no gira, no es que se colgó la pantalla: es que no ha pasado
        // nada, y eso también es información.
        $this->tick();

        if ($this->repintar !== null) {
            ($this->repintar)();
        }
    }

    /** The same semantic badge appears on the welcome screen and beside the conversation. */
    public function badge(string $id): TuiNode
    {
        return new TuiNode($id, 'badge', props: [
            'label' => $this->etiquetaDeEstado(),
            'role' => $this->rolDeEstado(),
            'width' => 16,
        ]);
    }

    /** The preview shows up to eight rows, plus the heading, caption and border. */
    public function tableHeight(): int
    {
        return $this->tabla !== null ? min(\count($this->tabla['filas']), 8) + 3 : 0;
    }

    /**
     * Build the activity rows above the input, keeping the draft visible throughout the turn.
     *
     * @return list<TuiNode>
     */
    public function nodes(?string $lastCost): array
    {
        $hijos = [];
        if ($this->tabla !== null) {
            $hijos[] = new TuiNode('tabla', 'data-table', props: [
                'columns' => array_map(
                    static fn (string $c): array => ['key' => $c, 'label' => $c],
                    $this->tabla['columnas'],
                ),
                'rows' => \array_slice($this->tabla['filas'], 0, 8),
                'caption' => $this->tablaDe !== null ? 'lo que devolvió ' . $this->tablaDe : '',
                'showHeader' => true,
                'height' => $this->tableHeight(),
            ]);
        }
        $hijos[] = $this->badge('estado-insignia');
        $hijos[] = new TuiNode('estado-barra', 'status-bar', props: [
            'indicator' => $this->actividad !== null ? self::PULSO[$this->pulso % \count(self::PULSO)] : '○',
            // THE LEFT IS THE ACTIVITY, and at rest there is none — so it stays empty.
            //
            // It read `?? 'listo'` and the screen ended with «listo» twice in a row: once in the
            // badge, which exists to name the state and give it colour, and once here. Rod caught it
            // in a capture. Two pieces saying the same thing do not reinforce each other: they teach
            // the reader that one of them is not worth reading, and then nobody knows which.
            'left' => $this->actividad ?? '',
            // A la derecha lo que costó la última vuelta, que es la otra pregunta que uno se hace
            // mirando una pantalla: no sólo «¿está viva?», también «¿cuánto lleva?».
            'right' => $lastCost ?? '',
        ]);

        return $hijos;
    }

    /**
     * Cómo se llama lo que está pasando — dos palabras, no una frase.
     *
     * El badge es angosto a propósito: es lo que se lee de reojo. La frase completa vive en la barra
     * de al lado, que sí tiene sitio para el nombre de la herramienta.
     */
    private function etiquetaDeEstado(): string
    {
        if ($this->actividad === null) {
            return 'listo';
        }
        if (str_contains($this->actividad, 'preguntando')) {
            return 'pensando';
        }

        return str_contains($this->actividad, 'toca algo') ? 'mutando' : 'mirando';
    }

    /**
     * El rol semántico del estado, que es lo que le da color.
     *
     * `warning` para lo que MUTA y `info` para lo que sólo mira: la distinción que este programa
     * lleva un mes midiendo tiene que verse sin leer. Verde cuando no está haciendo nada, porque
     * «listo» es el único estado en que nadie tiene que vigilar la pantalla.
     */
    private function rolDeEstado(): string
    {
        return match ($this->etiquetaDeEstado()) {
            'listo' => 'success',
            'mutando' => 'warning',
            'pensando' => 'neutral',
            default => 'info',
        };
    }

    /**
     * Convierte lo que una herramienta contestó en una tabla, o devuelve `null` si no la tiene.
     *
     * Reconoce la forma, no la herramienta: **una lista de objetos con llaves en común es una
     * tabla**, venga de `plugins_list`, de `capabilities` o de una operación que un plugin declaró
     * ayer. Atarlo a nombres conocidos habría dejado fuera todo lo que esta app no conoce todavía,
     * que es justo lo que un framework extensible no puede hacer.
     *
     * Devuelve `null` sin ruido cuando el texto no parsea —viene recortado por el stream—, cuando no
     * hay ninguna lista, o cuando sus elementos no comparten llaves. Un resultado a medias es un
     * texto: fingir una tabla sería inventar filas que nadie devolvió.
     *
     * @return array{columnas: list<string>, filas: list<array<string, string>>}|null
     */
    private function tablaDe(mixed $crudo): ?array
    {
        if (!\is_string($crudo) || trim($crudo) === '') {
            return null;
        }

        $doc = json_decode($crudo, true);
        if (!\is_array($doc)) {
            return null;
        }

        // La lista puede ser la raíz o vivir bajo una llave —`{"plugins": [...]}`— y se toma la
        // PRIMERA que sirva: el resultado de una operación trae su veredicto al lado (`ok`, `total`)
        // y la lista es lo único que se puede tabular.
        $candidatas = array_is_list($doc) ? [$doc] : array_values(array_filter($doc, '\is_array'));

        foreach ($candidatas as $lista) {
            if (!array_is_list($lista) || \count($lista) === 0) {
                continue;
            }

            /** @var list<string> $columnas */
            $columnas = [];
            /** @var list<array<string, string>> $filas */
            $filas = [];
            $primera = true;
            foreach ($lista as $fila) {
                if (!\is_array($fila) || array_is_list($fila)) {
                    continue 2;   // una lista de escalares no es una tabla
                }
                $planas = array_filter($fila, static fn ($v): bool => !\is_array($v));
                $llaves = array_map('strval', array_keys($planas));
                $columnas = $primera ? $llaves : array_values(array_intersect($columnas, $llaves));
                $primera = false;
                $filas[] = array_map(
                    static fn ($v): string => \is_bool($v) ? ($v ? 'sí' : 'no') : (string) ($v ?? '—'),
                    $planas,
                );
            }

            if ($columnas === []) {
                continue;
            }

            // Cuatro columnas como mucho: una tabla que no cabe en la pantalla deja de ser una
            // tabla. Las que quedan son las primeras que la herramienta declaró, que es el orden en
            // que ella misma las considera importantes.
            $columnas = \array_slice($columnas, 0, 4);

            return [
                'columnas' => $columnas,
                'filas' => array_map(
                    static fn (array $f): array => array_intersect_key($f, array_flip($columnas)),
                    \array_slice($filas, 0, 12),
                ),
            ];
        }

        return null;
    }
}
