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

/**
 * Keeps the visible history, speaker attribution and cost of a terminal conversation.
 *
 * @internal
 */
final class AgentConversation
{
    /** @var list<array{quien: string, texto: string, voz?: string}> */
    private array $conversation = [];

    /** Si ya se trajo a la pantalla lo que la sesión traía — una sola vez por pantalla. */
    private bool $rehidratada = false;

    /** Lo que costó la última vuelta, ya redactado — `null` mientras no haya habido ninguna. */
    private ?string $ultimoCosto = null;

    /** Estimated usage for this session, including the prompt and response of each successful turn. */
    private int $tokensGastados = 0;

    /**
     * The messages accumulated since opening or selecting the session.
     *
     * @return list<array{quien: string, texto: string, voz?: string}>
     */
    public function turns(): array
    {
        return $this->conversation;
    }

    /** Estimated session usage shown on the welcome screen. */
    public function tokens(): int
    {
        return $this->tokensGastados;
    }

    /** The most recent completed turn's cost, retained until the next successful turn. */
    public function lastCost(): ?string
    {
        return $this->ultimoCosto;
    }

    /** Open a different session. Its history will be read on its first frame. */
    public function switchSession(): void
    {
        $this->conversation = [];
        $this->tokensGastados = 0;
        $this->rehidratada = false;
    }

    /** Keep the exact text submitted by the person. */
    public function ask(string $text): void
    {
        $this->conversation[] = ['quien' => 'tú', 'texto' => $text];
    }

    /** System messages are literal text, including variable names and other Markdown punctuation. */
    public function notice(string $text): void
    {
        $this->conversation[] = ['quien' => 'agente', 'voz' => 'sistema', 'texto' => $text];
    }

    /**
     * Trae a la pantalla lo que la sesión ya vivió — retomar sin ver es no retomar.
     *
     * La conversación es del PROCESO y los turnos son del STREAM: al abrir sobre una sesión que ya
     * existe, la pantalla arrancaba en blanco y `--continue` se sentía igual que empezar de cero,
     * aunque el agente sí llevara su historial. Se lee del stream porque es la única fuente — y se
     * traen los últimos, no todos: lo que cabe es la cola, igual que en el resto de esta pantalla.
     */
    public function restore(?Session $sesion): void
    {
        if ($sesion === null || $this->conversation !== [] || $this->rehidratada) {
            return;
        }

        $this->rehidratada = true;
        // Los turnos de HERRAMIENTA no se traen como conversación. El stream los guarda —y hace
        // bien, son la evidencia de lo que el agente miró— pero su contenido es el JSON crudo que la
        // herramienta contestó: pegado en la charla es ruido que tapa lo que el humano vino a leer.
        // La sesión no pierde nada; `agent:show` y `agent:timeline` siguen enseñándolos enteros.
        $conversables = array_values(array_filter(
            $sesion->turns,
            static fn (array $t): bool => \in_array($t['role'], ['user', 'assistant'], true) && trim($t['content']) !== '',
        ));

        foreach (\array_slice($conversables, -6) as $turno) {
            $this->conversation[] = [
                'quien' => $turno['role'] === 'user' ? 'tú' : 'agente',
                'texto' => $turno['content'],
            ];
        }
    }

    /**
     * Record the outcome of one model turn. Interrupted, paused and exhausted turns have distinct messages.
     *
     * @param array{ok: bool, answer?: string, steps?: int, tools?: int, compacted?: bool, error?: string, hint?: string, paused?: bool, exhausted?: bool, interrupted?: bool} $respuesta
     */
    public function answer(string $pregunta, array $respuesta): void
    {
        if ($respuesta['ok']) {
            // ESTIMADOS, y por eso se dicen con «≈». El proveedor sabe el número exacto y la
            // operación no lo devuelve; inventar precisión sería peor que dar la magnitud. Cuatro
            // caracteres por token es la regla de dedo de siempre — sirve para saber si una sesión
            // va por cien o por cien mil, que es la pregunta real.
            $this->tokensGastados += (int) ceil((mb_strlen($pregunta) + mb_strlen((string) ($respuesta['answer'] ?? ''))) / 4);
            $this->ultimoCosto = 'última vuelta: ' . (int) ($respuesta['steps'] ?? 0) . ' paso(s) · '
                . (int) ($respuesta['tools'] ?? 0) . ' herramientas'
                . (($respuesta['compacted'] ?? false) ? ' · se compactó' : '');
        }

        $paso = '   [' . (int) ($respuesta['steps'] ?? 0) . ' paso(s) · ' . (int) ($respuesta['tools'] ?? 0) . ' herramientas]';

        // UNA PREGUNTA ABIERTA NO SE PINTA DOS VECES.
        //
        // Cuando la vuelta termina pausada, el texto de la respuesta ES la pregunta — y abajo el
        // widget la pinta otra vez, con sus opciones. Salían las dos, idénticas, y la de arriba sin
        // botones. Aquí se deja SÓLO el widget, que es el que se puede contestar.
        //
        // Se decide por `paused`, que la operación declara, y no leyendo la cadena: adivinar el estado
        // por el contenido del texto es el tipo de inferencia que se rompe cuando alguien reescribe una
        // frase.
        // INTERRUMPIR NO ES FALLAR, y se pinta como lo que fue: una decisión del humano. Con la voz
        // del sistema, porque esto no lo dijo el modelo.
        if (($respuesta['interrupted'] ?? false) === true) {
            $this->conversation[] = [
                'quien' => 'agente',
                'voz' => 'sistema',
                'texto' => '⏹ la vuelta se interrumpió' . $paso
                    . (($respuesta['hint'] ?? null) !== null ? "\n  " . $respuesta['hint'] : ''),
            ];

            return;
        }

        if (($respuesta['paused'] ?? false) === true) {
            $this->conversation[] = [
                'quien' => 'agente',
                'voz' => 'sistema',
                'texto' => '⏸ la vuelta se detuvo a preguntar' . $paso,
            ];

            return;
        }

        $this->conversation[] = $respuesta['ok']
            ? [
                'quien' => 'agente',
                // AGOTAR EL TECHO NO TIENE LA VOZ DEL AGENTE. Es un estado del sistema, y pintarlo
                // como prosa del modelo lo volvía indistinguible de algo que el agente decidió decir.
                ...(($respuesta['exhausted'] ?? false) === true ? ['voz' => 'sistema'] : []),
                'texto' => (($respuesta['exhausted'] ?? false) === true ? '⚠ ' : '')
                    . (string) ($respuesta['answer'] ?? '')
                    . ((($respuesta['exhausted'] ?? false) === true && ($respuesta['hint'] ?? null) !== null)
                        ? "\n  " . $respuesta['hint'] : '')
                    . $paso,
            ]
            : [
                'quien' => 'agente',
                // `sistema` y no `agente`: esto no lo escribió el modelo, y rendirlo como markdown
                // se comería justo lo que hay que copiar — un nombre de variable, una ruta.
                'voz' => 'sistema',
                // El motivo y la pista, tal cual vienen: quien las lee necesita esa frase para saber
                // qué arreglar, y reformularla la empeora.
                'texto' => '✗ ' . ($respuesta['error'] ?? 'no pudo contestar')
                    . (($respuesta['hint'] ?? null) !== null ? "\n  " . $respuesta['hint'] : ''),
            ];
    }
}
