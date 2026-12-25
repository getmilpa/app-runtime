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
 * Reads pending session questions and routes answers, counteroffers and child requests.
 *
 * @internal
 */
final readonly class AgentDialogue
{
    /**
     * @param \Closure(): (Session|null)|null                                                                                                                $sesion
     * @param \Closure(string, array<string, string>=): array{ok: bool, granted?: string|null, error?: string}|null                                          $contestar
     * @param \Closure(): (array<string, mixed>|null)|null                                                                                                   $preguntaDeHijo
     * @param \Closure(string, string, array<string, string>=): array{ok: bool, granted?: string|null, error?: string}|null                                  $contestarHijo
     * @param \Closure(string, array<string, string>=): array{ok: bool, countered?: string, granted?: string|null, error?: string}|null                      $contraofertar
     * @param \Closure(array<string, string>, array<string, string>=): array{ok: bool, granted?: string|null, tightened?: list<string>, error?: string}|null $apretar
     */
    public function __construct(
        private AgentConversation $conversation,
        private ?\Closure $sesion,
        private ?\Closure $contestar,
        private ?\Closure $preguntaDeHijo,
        private ?\Closure $contestarHijo,
        private ?\Closure $contraofertar,
        private ?\Closure $apretar,
    ) {
    }

    /** La sesión ahora mismo, o `null` si esta pantalla no corre sobre una. */
    public function current(): ?Session
    {
        if ($this->sesion === null) {
            return null;
        }

        $sesion = ($this->sesion)();

        return $sesion instanceof Session ? $sesion : null;
    }

    /**
     * Si la sesión no tiene todavía nada que mostrar.
     *
     * La portada reemplaza a la pantalla vacía, NO al estado: una sesión retomada con plan,
     * pendientes o una pregunta esperando tiene que enseñar eso en cuanto abre — es lo que hace
     * retomable una jornada larga, y taparlo con una bienvenida sería perder el hilo por decorar.
     */
    public function isBlank(): bool
    {
        $sesion = $this->current();

        return ($sesion === null
            || ($sesion->turns === []
                && $sesion->question === null
                && $sesion->plan === null
                && $sesion->todos === []))
            // La pausa de un sub-agente ES estado que enseñar: taparla con la portada dejaría a un
            // hijo esperando detrás de una bienvenida (Q-P19-Q).
            && $this->pendingChild() === null;
    }

    /**
     * Las opciones de la pregunta abierta —propia o de un sub-agente—, o `null` si no hay ninguna.
     *
     * Una sola fuente para las teclas y para el pintado: dos lecturas de «¿hay pregunta?» acabarían
     * pintando botones que no responden, o respondiendo botones que no se ven.
     *
     * @return list<string>|null
     */
    public function options(): ?array
    {
        $propia = $this->current()?->question;
        if ($propia !== null) {
            return $propia->options;
        }

        $hijo = $this->pendingChild();

        return $hijo === null ? null : $hijo['options'];
    }

    /**
     * La pregunta pendiente de un sub-agente, si la sesión propia no tiene una.
     *
     * LA DEL PADRE VA PRIMERO: con las dos abiertas, lo tecleado contesta la propia — es la que
     * bloquea esta pantalla. La del hijo espera su turno, visible en cuanto la propia se libere.
     *
     * @return array{session: string, question: string, options: list<string>, id: ?string, why: ?string}|null
     */
    public function pendingChild(): ?array
    {
        if ($this->preguntaDeHijo === null || $this->current()?->question !== null) {
            return null;
        }

        $hijo = ($this->preguntaDeHijo)();

        return \is_array($hijo)
            && \is_string($hijo['session'] ?? null)
            && \is_string($hijo['question'] ?? null)
            ? [
                'session' => $hijo['session'],
                'question' => $hijo['question'],
                'options' => \is_array($hijo['options'] ?? null) ? array_values(array_filter($hijo['options'], 'is_string')) : [],
                // Its id and its fact (greenhouse decisions/0633): what the screen shows of a child's promotion, and
                // what the answer names.
                'id' => \is_string($hijo['id'] ?? null) ? $hijo['id'] : null,
                'why' => \is_string($hijo['why'] ?? null) ? $hijo['why'] : null,
            ]
            : null;
    }

    /**
     * Identify the recipient before starting another model turn. The displayed claim travels with
     * every response, even if a different question now waits in the store.
     *
     * @param array{question?: string, digest?: string} $painted
     *
     * @return array{resume?: string, draft?: string, repaint?: true}
     */
    public function submit(?Session $session, string $text, bool $counter, array $painted): array
    {
        if ($session?->question !== null) {
            if ($counter) {
                $result = $this->counter($text, $painted);
                if ($result !== null) {
                    return $result;
                }
            }
            if ($this->contestar !== null) {
                $echo = ($this->contestar)($text, $painted);
                if (!$echo['ok']) {
                    $this->conversation->notice('✗ ' . ($echo['error'] ?? ''));

                    return [];
                }
                $granted = $echo['granted'] ?? null;
                if ($granted === null) {
                    $this->conversation->notice('✓ contestado — pero tu respuesta NO autorizó ninguna operación');
                    $this->conversation->notice(
                        $session->question->id === 'perm:sandbox:promote'
                            ? '· the promotion was not granted, and its trial was discarded; to go on, ask for something else'
                            : '· para autorizarla, elige «' . ($session->question->options[0] ?? \Milpa\AppRuntime\Agent\AffirmativeAnswer::YES)
                                . '» con ← → y Enter; para seguir sin ella, pide otra cosa',
                    );

                    return ['repaint' => true];
                }

                $this->conversation->notice('✓ contestado · autorizado: ' . $granted);
                // Resume the interrupted request. A yes is consent, and the session goal may be many turns old.
                return ['resume' => $this->peticionInterrumpida($session)];
            }
        }

        $child = $this->pendingChild();
        if ($child === null || $this->contestarHijo === null) {
            return ['resume' => $text];
        }

        $echo = ($this->contestarHijo)($child['session'], $text, $painted);
        if (!$echo['ok']) {
            $this->conversation->notice('✗ ' . ($echo['error'] ?? ''));

            return [];
        }
        $this->conversation->notice(
            '✓ contestado al sub-agente ' . $child['session']
                . (($echo['granted'] ?? null) !== null ? ' · autorizado: ' . $echo['granted'] : ''),
        );

        // A child's answer only proposes resumption. The parent still needs the person's next Enter.
        return ['draft' => 'Retoma al sub-agente ' . $child['session'] . ' con agent_resume.'];
    }

    /**
     * An effect envelope tightens the pending call. Free text asks the agent to propose a new one.
     * A missing counter handler leaves the normal answer path in charge.
     *
     * @param array{question?: string, digest?: string} $painted
     *
     * @return array{resume?: string}|null
     */
    private function counter(string $text, array $painted): ?array
    {
        $envelope = EnvelopeInput::parse($text);
        if ($envelope !== [] && $this->apretar !== null) {
            $echo = ($this->apretar)($envelope, $painted);
            if (!$echo['ok']) {
                $this->conversation->notice('✗ ' . ($echo['error'] ?? ''));

                return [];
            }
            $axes = \is_array($echo['tightened'] ?? null) ? implode(', ', $echo['tightened']) : '';
            $grant = \is_string($echo['granted'] ?? null) ? $echo['granted'] : null;
            $this->conversation->notice(
                '✓ apretado' . ($axes !== '' ? " ({$axes})" : '') . ' — el sobre cabe en el techo'
                    . ($grant !== null ? ", «{$grant}» otorgado dentro de él" : ''),
            );
        } elseif ($this->contraofertar !== null) {
            $echo = ($this->contraofertar)($text, $painted);
            if (!$echo['ok']) {
                $this->conversation->notice('✗ ' . ($echo['error'] ?? ''));

                return [];
            }
            $this->conversation->notice('✓ contraoferta enviada — el agente la re-propone, y volverá a pedirte permiso');
        } else {
            return null;
        }

        return ['resume' => 'continúa'];
    }

    /**
     * La petición que la compuerta interrumpió: el último turno del usuario.
     *
     * Cae al `goal` sólo si la sesión no tiene turnos —una que se pausó antes de decir nada— y a una
     * frase neutra si tampoco hay goal. El orden importa: el goal es un respaldo, no la respuesta.
     */
    private function peticionInterrumpida(Session $sesion): string
    {
        foreach (array_reverse($sesion->turns) as $turno) {
            if ($turno['role'] === 'user' && $turno['content'] !== '') {
                return (string) $turno['content'];
            }
        }

        return $sesion->goal !== '' ? $sesion->goal : 'continúa con lo que estabas haciendo';
    }
}
