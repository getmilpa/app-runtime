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

use Milpa\Command\Operation;

/**
 * The door of `coa mcp` for one `tools/call`: the answer when the house answers it here, or null to let it run.
 *
 * An MCP client sees what any tool failure looks like on this server — a `tools/call` RESULT, not a JSON-RPC error:
 * `isError: true` and the one text part every tool of this house answers with (`success`, `error`, `meta`), so a model
 * reads why and what to type instead of seeing its request fail as a protocol fault. `meta.code` says which refusal
 * (`UNSIGNED_LASTING_CHANGE` or `CONSENT_NEEDS_SIGNATURE`) and `meta.sign` carries the terminal line that runs it signed
 * (greenhouse decisions/0526). A call that continues a signed sequence is answered here too, cited through the terminal's
 * runner. A tool the house does not declare as an operation is not judged here.
 */
final readonly class McpDoor
{
    /**
     * Hold the operations by the name of their tool, and the door each call passes.
     *
     * @param array<string, Operation>                                             $operations
     * @param \Closure(Operation, array<string, mixed>, \Closure(): object): mixed $door       gives back what the closure gives when the call may run
     */
    public function __construct(private array $operations, private \Closure $door)
    {
    }

    /**
     * Answer the request, or null to let the server run it.
     *
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>|null
     */
    public function answer(array $request): ?array
    {
        $params = \is_array($request['params'] ?? null) ? $request['params'] : [];
        $tool = \is_string($params['name'] ?? null) ? $params['name'] : '';
        $operation = $this->operations[$tool] ?? null;
        if ($operation === null) {
            return null;
        }
        /** @var array<string, mixed> $input the call's own arguments — a confirm token is the transport's, not the operation's */
        $input = array_diff_key(\is_array($params['arguments'] ?? null) ? $params['arguments'] : [], ['confirm_token' => true]);
        $goesOn = new \stdClass();
        $answer = ($this->door)($operation, $input, static fn (): object => $goesOn);
        if ($answer === $goesOn) {
            return null;
        }

        $answer = \is_array($answer) ? $answer : ['ok' => false, 'error' => 'the call answered nothing'];
        $ok = ($answer['ok'] ?? true) !== false;

        return [
            'jsonrpc' => '2.0',
            'id' => $request['id'] ?? null,
            'result' => ['content' => [['type' => 'text', 'text' => json_encode([
                'success' => $ok,
                'data' => $ok ? $answer : null,
                'message' => null,
                'error' => $ok ? null : ($answer['error'] ?? 'refused'),
                'meta' => self::meta($tool, $answer),
            ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)]], 'isError' => !$ok],
        ];
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>
     */
    private static function meta(string $tool, array $answer): array
    {
        $meta = ['tool' => $tool, 'channel' => 'mcp'];

        return !\is_string($answer['refused'] ?? null) ? $meta : $meta + [
            'code' => $answer['refused'] === 'consent' ? 'CONSENT_NEEDS_SIGNATURE' : 'UNSIGNED_LASTING_CHANGE',
            'type' => 'error',
            'sign' => $answer['sign'] ?? null,
        ];
    }
}
