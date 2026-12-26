<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AiGateway\LlmService;
use Milpa\AppRuntime\Config\SecretArguments;
use Milpa\AppRuntime\Config\SecretRedaction;
use Psr\Log\LoggerInterface;

/**
 * The model client of a house: no request leaves it with a value the house keeps as a secret.
 *
 * Every tool RESULT was already redacted at its door ({@see ConsentBridge}, greenhouse decisions/0569). What was not is
 * the request that carries them: the prompt, the history the session's log is read back into, the calls of the model and
 * the ones the house plays. Measured on the published runtime, a credential declared by an agent went out in every one of
 * the 94 requests that followed its declaration, when the house already knew its value.
 *
 * Redact the complete request, so observers see exactly what travelled. Accepted calls still run with their own
 * arguments. Refuse an inline declaration in the provider's reply before the gateway adds it to the conversation.
 *
 * WHAT CANNOT BE ENUMERATED IS NOT SENT. A house whose secrets file cannot be read does not know what to take out.
 */
final class RedactedLlmService extends LlmService
{
    /** What the protocol reads, and no one writes prose in: masked, the provider would refuse the request. */
    private const array STRUCTURE = ['role', 'type', 'id', 'name', 'tool_call_id'];

    private readonly ?IntakeObserver $intake;

    /**
     * @param string|null              $root      the house whose secrets are taken out, read on every request: a leg can declare one
     * @param \Closure(): list<string> $proposed  what the session was asked to declare, whether or not the house kept it
     * @param mixed                    ...$wiring what the client of the gateway takes by name
     */
    public function __construct(
        private readonly ?string $root,
        private readonly \Closure $proposed,
        #[\SensitiveParameter]
        string $apiKey,
        string $model,
        string $provider,
        ?LoggerInterface $logger = null,
        mixed ...$wiring,
    ) {
        $observer = $wiring['channelObserver'] ?? null;
        $this->intake = $observer instanceof IntakeObserver ? $observer : null;
        parent::__construct($apiKey, $model, $provider, $logger, ...$wiring);
    }

    /** The answer to the same request, without the secrets of the house. */
    public function generateResponse(string $prompt, array $tools = [], array $messages = [], int $maxTokens = 4096): array
    {
        try {
            $secrets = SecretRedaction::values($this->root, [...self::proposed($messages), ...($this->proposed)()]);
        } catch (\RuntimeException $unknown) {
            throw new \RuntimeException('Nothing was sent to the model: this house could not read what its secrets are. ' . $unknown->getMessage(), previous: $unknown);
        }

        $accepted = false;
        $this->intake?->holdReasoning();

        try {
            $reply = parent::generateResponse(
                str_replace($secrets, SecretRedaction::REDACTED, $prompt),
                $tools,
                array_map(static fn (array $message): array => (array) self::without($message, $secrets), $messages),
                $maxTokens,
            );
            $refusal = ChatProviderDeclaration::refusalFor($reply);
            $accepted = $refusal === null;

            return $refusal ?? $reply;
        } finally {
            $this->intake?->releaseReasoning($accepted);
        }
    }

    /**
     * What the calls of this very request were asked to declare: the log has no question about a call that was refused
     * before one was asked.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<string>
     */
    private static function proposed(array $messages): array
    {
        $proposed = [];
        foreach ($messages as $message) {
            foreach (\is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
                $name = $call['function']['name'] ?? null;
                $raw = $call['function']['arguments'] ?? null;
                $arguments = \is_string($raw) ? json_decode($raw, true) : $raw;
                if (\is_string($name) && \is_array($arguments)) {
                    array_push($proposed, ...SecretArguments::of($name, $arguments));
                }
            }
        }

        return $proposed;
    }

    /** @param list<string> $secrets */
    private static function without(mixed $said, array $secrets, int|string $field = ''): mixed
    {
        if (\is_array($said)) {
            foreach ($said as $inner => $value) {
                $said[$inner] = self::without($value, $secrets, $inner);
            }

            return $said;
        }
        if (!\is_string($said) || \in_array($field, self::STRUCTURE, true)) {
            return $said;
        }
        $kept = str_replace($secrets, SecretRedaction::REDACTED, $said);

        // The arguments of a call are JSON inside a string: a number masked in it is no longer JSON, and the provider
        // refuses the whole request.
        return $field === 'arguments' && json_validate($said) && !json_validate($kept)
            ? (string) json_encode(['withheld' => SecretRedaction::REDACTED])
            : $kept;
    }
}
