<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\ModelCallIntake;
use Milpa\Agent\SessionStore;
use Milpa\Agent\WindowMessageClass;
use Milpa\AiGateway\ChannelObserver;
use Milpa\AiGateway\ReasoningObserver;
use Milpa\AiGateway\ReturnObserver;
use Milpa\AppRuntime\Config\SecretArguments;
use Milpa\AppRuntime\Config\SecretRedaction;

/**
 * El cable entre el canal y el stream.
 *
 * Los dos extremos ya estaban probados: la puerta de enlace entrega lo que serializó, el almacén
 * graba lo que le entregan. Lo que faltaba era que alguien los conectara — y mientras nadie lo haga,
 * una superficie de desarrollador reporta con toda razón que nadie observó la entrada, para siempre.
 *
 * ── ESTO NO PUEDE ROMPER LO QUE OBSERVA ─────────────────────────────────────────────────────────
 *
 * Un grabador que truena convertiría un agente que funciona en uno roto en el momento en que alguien
 * pide verlo, y la falla se leería como del agente y no del instrumento. Así que una escritura mala
 * pierde la observación y nada más.
 *
 * The wire payload and the declared session window remain separate facts. The first says what the
 * provider received after gateway composition; the second says why each Session-composed history
 * message existed. Joining them here by index or content would turn this reader into the classifier.
 */
final class IntakeObserver implements ChannelObserver, ReasoningObserver, ReturnObserver
{
    /** @var list<array{role: string, content: string, class: value-of<WindowMessageClass>}>|null */
    private readonly ?array $window;

    /** @var list<array{string, string}>|null */
    private ?array $pending = null;

    /** @param list<array{role: string, content: string, class: string}>|null $window */
    public function __construct(
        private readonly SessionStore $sessions,
        private readonly string $session,
        ?array $window = null,
        // The house root whose secret values are taken out of what the model's return and reasoning record on the
        // stream — the same exact-value set a tool result goes through (greenhouse decisions/0608, 0589).
        private readonly ?string $root = null,
    ) {
        $this->window = $window === null ? null : self::classifiedWindow($window);
    }

    /**
     * Keep the wire record even if the declared window is incomplete or uses an unknown class.
     *
     * @param array<mixed> $window
     *
     * @return list<array{role: string, content: string, class: value-of<WindowMessageClass>}>|null
     */
    private static function classifiedWindow(array $window): ?array
    {
        $classified = [];
        foreach ($window as $message) {
            if (!\is_array($message) || !\is_string($message['role'] ?? null) || !\is_string($message['content'] ?? null)
                || !\is_string($message['class'] ?? null) || ($class = WindowMessageClass::tryFrom($message['class'])) === null) {
                return null;
            }
            $classified[] = ['role' => $message['role'], 'content' => $message['content'], 'class' => $class->value];
        }

        return $classified;
    }

    /**
     * Records what travelled as a fact of the session, beside what the agent did with it.
     *
     * The payload is kept AS IT TRAVELLED: {@see RedactedLlmService} is what takes the secrets out, before it leaves, and
     * a record cleaned here would vouch for a request that was not. The window never travelled — it is composed from the
     * log, whose questions keep the value a person was asked about — so it is redacted here.
     */
    public function observe(string $uri, array $payload): void
    {
        try {
            $this->sessions->recordModelCall($this->session, ModelCallIntake::fromChannelPayload(
                $uri,
                $payload,
                window: $this->windowWithoutSecrets(),
            ));
        } catch (\Throwable) {
            // Se pierde la observación, no la corrida. Observar no puede cambiar lo observado, y eso
            // incluye no poder tumbarlo.
        }
    }

    /** @return list<array{role: string, content: string, class: value-of<WindowMessageClass>}>|null */
    private function windowWithoutSecrets(): ?array
    {
        if ($this->window === null) {
            return null;
        }
        $proposed = SecretArguments::proposedIn($this->sessions->stream($this->session));

        return array_map(
            fn (array $message): array => [...$message, 'content' => SecretRedaction::inText($message['content'], $this->root, $proposed)],
            $this->window,
        );
    }

    /**
     * Records what the model call cost as its own fact on the same session, beside what it was given.
     *
     * The gateway already normalized the usage across providers; this only lands it on the stream. It
     * follows {@see observe()}'s discipline exactly: an observer may not fell the run it observes, so
     * a failed write loses the cost, never the corrida.
     *
     * @param array<string, mixed> $meta
     */
    public function observeReturn(string $uri, array $meta): void
    {
        try {
            $kept = SecretRedaction::inResult($meta, $this->root);
            $this->sessions->recordModelReturn($this->session, \is_array($kept) ? $kept : $meta);
        } catch (\Throwable) {
            // Same contract as observe(): observing a channel may not change it.
        }
    }

    /** The gateway reports reasoning before returning the tool calls that determine whether this reply can be kept. */
    public function holdReasoning(): void
    {
        $this->pending = [];
    }

    /** Release the pending observation once per reply. A refused or interrupted reply contributes no text. */
    public function releaseReasoning(bool $accepted): void
    {
        $pending = $this->pending ?? [];
        $this->pending = null;
        foreach ($pending as [$uri, $reasoning]) {
            $this->observeReasoning($uri, $accepted ? $reasoning : SecretRedaction::REDACTED);
        }
    }

    /**
     * Records what the model call reasoned as its own fact on the same session, beside its input and its
     * cost. The gateway hands over the provider's `reasoning_content` verbatim and only when it exists;
     * this lands it on the stream under {@see observe()}'s discipline — a failed write loses the
     * reasoning, never the corrida.
     */
    public function observeReasoning(string $uri, string $reasoning): void
    {
        if ($this->pending !== null) {
            $this->pending[] = [$uri, $reasoning];

            return;
        }
        try {
            $this->sessions->recordModelReasoning($this->session, SecretRedaction::inText($reasoning, $this->root));
        } catch (\Throwable) {
            // Same contract as observe(): observing a channel may not change it.
        }
    }
}
