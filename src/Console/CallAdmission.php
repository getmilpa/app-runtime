<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Console;

use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\Auth\AuthContext;
use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Console\McpProjector;
use Milpa\Console\OperationPermissionPolicy;
use Milpa\Console\PermissionCallPolicy;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Policy\AuthorizationResult;
use Milpa\ToolRuntime\PolicyGate;
use Milpa\ToolRuntime\ToolDefinition;

/**
 * Admission for callers that already have an identity and cannot ask the CLI to sign a second time.
 * A finite caller keeps its own restrictions even when the enclosing call was signed.
 *
 * @internal
 */
final class CallAdmission
{
    /** Use the same caller for the initial scope check and for the operation itself. */
    public static function caller(?AuthContext $identity): ToolContext
    {
        $base = ToolContext::cli();

        return $identity === null ? $base : new ToolContext(
            principal: $identity->actor->id ?? $base->principal,
            channel: $base->channel,
            scopes: PresentedToken::scopes($identity, array_values($base->scopes)),
        );
    }

    /**
     * Ask the terminal's scope, call policy and permission judges before dispatching a nested operation.
     *
     * The same three questions {@see CliRunner} asks of a caller before it runs anything, over the token's own
     * context: the scopes the operation declares ({@see PolicyGate::authorizeCall()}), the host's call policy, and —
     * for an operation typed by `permission` and a caller without the wildcard — the host's permission judge. A door
     * that runs a handler itself asks them here; nothing is decided here that the terminal decides otherwise.
     *
     * @param array<string, mixed> $input
     */
    public static function judge(DIContainerInterface $container, ToolContext $caller, Operation $operation, array $input): AuthorizationResult
    {
        $gate = new PolicyGate();
        $host = $container->has(CallPolicy::class) ? $container->get(CallPolicy::class) : null;
        if ($host instanceof CallPolicy) {
            $gate->setCallPolicy($host);
        }
        $verdict = $gate->authorizeCall($caller, new ToolDefinition(
            McpProjector::toolName($operation->name),
            $operation->description,
            $operation->inputSchema ?? [],
            $operation->handler,
            scopes: $operation->scopes,
            mutating: $operation->mutating,
        ), $input);
        if (!$verdict->allowed || $operation->permission === null || $caller->hasScope('*')) {
            return $verdict;
        }
        $judge = $container->has(OperationPermissionPolicy::class) ? $container->get(OperationPermissionPolicy::class) : null;

        return $judge instanceof OperationPermissionPolicy
            ? PermissionCallPolicy::judge($judge, $operation, $caller, $input)
            : AuthorizationResult::denied("Operation '{$operation->name}' requires the permission '{$operation->permission}' and this host wired no judge for it. Nothing ran.");
    }
}
