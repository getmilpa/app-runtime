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

namespace Milpa\AppRuntime\Agent;

use Milpa\Console\McpProjector;

/**
 * Only the reference to a credential belongs in a conversation. A permission question is a
 * durable call that a later process plays verbatim. Replacing its value with a mask would
 * authorize a different credential. The signed terminal operation keeps its original contract.
 *
 * @internal
 */
final class ChatProviderDeclaration
{
    public const REFUSAL = 'Nothing ran. In chat, provider:declare accepts an absolute file path outside this app or forget=true. Never paste a credential into chat.';

    private const OPERATION = 'provider:declare';

    private const array FIELDS = ['key' => true, 'file' => true, 'forget' => true];

    /**
     * Narrow a copy, including tools discovered after the turn started.
     *
     * @param list<array<string, mixed>> $tools
     *
     * @return list<array<string, mixed>>
     */
    public static function catalogue(array $tools): array
    {
        $name = McpProjector::toolName(self::OPERATION);
        foreach ($tools as $index => $tool) {
            if (($tool['name'] ?? null) !== $name) {
                continue;
            }
            $schema = (array) ($tool['inputSchema'] ?? []);
            $schema['properties'] = array_intersect_key((array) ($schema['properties'] ?? []), self::FIELDS);
            $schema['properties']['file'] = ['type' => 'string', 'description' => 'Absolute path to a file outside this app. The first line is read after approval. Never send its contents.'];
            $schema['additionalProperties'] = false;
            $tools[$index]['inputSchema'] = $schema;
            $tools[$index]['description'] = 'Declare a provider credential from a file outside this app, or remove it with forget=true. Never supply a credential in chat.';
        }

        return $tools;
    }

    /**
     * The gateway appends a reply to history before it checks the offer or calls a tool. A forbidden declaration
     * can also appear in prose and sibling calls. Refuse that whole batch before the first call, leaving only
     * an empty call for the ordinary refusal receipt. A valid reply needs no replacement.
     *
     * @param array<string, mixed> $reply
     *
     * @return array<string, mixed>|null
     */
    public static function refusalFor(#[\SensitiveParameter] array $reply): ?array
    {
        foreach (\is_array($reply['tool_calls'] ?? null) ? $reply['tool_calls'] : [] as $call) {
            $name = $call['function']['name'] ?? null;
            if (!\is_string($name) || !self::isDeclaration($name)) {
                continue;
            }
            $raw = $call['function']['arguments'] ?? null;
            $arguments = \is_string($raw) ? json_decode($raw, true) : null;
            if (!\is_array($arguments) || self::refuses($name, $arguments)) {
                return ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                    'id' => 'refused-' . bin2hex(random_bytes(8)),
                    'type' => 'function',
                    'function' => ['name' => $name, 'arguments' => '{}'],
                ]]];
            }
        }

        return null;
    }

    /**
     * Check the shape before requesting consent. Only the authorized handler may open a file.
     * Even a null inline field or one sent alongside a valid reference must stay out of the log.
     *
     * @param array<string, mixed> $arguments
     */
    public static function refuses(string $tool, #[\SensitiveParameter] array $arguments): bool
    {
        if (!self::isDeclaration($tool)) {
            return false;
        }
        if (array_diff_key($arguments, self::FIELDS) !== []
            || !\is_string($arguments['key'] ?? null) || trim($arguments['key']) === ''
            || (\array_key_exists('forget', $arguments) && !\is_bool($arguments['forget']))) {
            return true;
        }
        if (($arguments['forget'] ?? false) === true) {
            return \array_key_exists('file', $arguments);
        }
        $file = $arguments['file'] ?? null;

        return !\is_string($file) || !str_starts_with($file, '/') || strpbrk($file, "\0\r\n") !== false;
    }

    private static function isDeclaration(string $tool): bool
    {
        // A model may qualify a name or vary its case and separators. Protect the arguments even when
        // the tool is unknown. This comparison must never turn a misspelling into an executable alias.
        return preg_match('/(?:^|[^a-z0-9])provider[^a-z0-9]*declare[^a-z0-9]*\z/i', $tool) === 1;
    }
}
