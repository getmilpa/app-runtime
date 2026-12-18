<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolDefinition;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ToolRuntime\ToolResult;

/**
 * A disposable copy can rehearse a call whose projected tool requests confirmation. The
 * registry still checks the caller and consumes its own one-use token. Promotion is a
 * separate operation whose authority comes from the person approving the exact diff.
 *
 * @internal
 */
final readonly class TrialRehearsalConsent
{
    public function __construct(private ToolRegistry $registry, private ?string $sessionId)
    {
    }

    /**
     * Keep the workspace selector in the grant even when a closed schema excludes it.
     *
     * @param array<string, mixed>                                                    $args
     * @param array<string, mixed>                                                    $dispatchArgs
     * @param \Closure(ToolDefinition, array<string, mixed>, ToolContext): ToolResult $execute
     */
    public function dispatch(ToolDefinition $tool, array $args, array $dispatchArgs, ToolContext $caller, \Closure $execute): ToolResult
    {
        if (!$this->needsGrant($tool, $caller, $args)) {
            return $this->registry->executeWith($tool->name, $dispatchArgs, $caller, $execute);
        }
        if (\array_key_exists('confirm_token', $args)) {
            return ToolResult::error('A confined trial cannot reuse a confirmation token.', null, ['code' => ToolResult::VALIDATION_ERROR]);
        }

        $grant = new ConsentGrant(
            operation: new OperationId($tool->name),
            principal: $caller->principal,
            session: $this->sessionId,
            grantedAt: new \DateTimeImmutable(),
            provenance: 'trial.rehearsal',
            arguments: $args,
        );
        // Revoke the temporary slot even in contexts retained by an observer after a veto or an error.
        $trial = self::withExtra($caller, [...$caller->extra, 'consent.grant' => &$grant, 'consent.arguments' => $args]);
        try {
            $attempt = $this->registry->executeWith(
                $tool->name,
                $dispatchArgs,
                $trial,
                static fn (): ToolResult => ToolResult::error('Expected a rehearsal confirmation.'),
            );
            $token = self::issuedToken($attempt);
            if ($token === null) {
                return $attempt;
            }

            return $this->registry->executeWith(
                $tool->name,
                ['confirm_token' => $token] + $dispatchArgs,
                $trial,
                static function (ToolDefinition $definition, array $validated, ToolContext $resolved) use ($execute, $caller, $trial, &$grant): ToolResult {
                    $grant = null;
                    $context = $resolved === $trial ? $caller : self::restoreConsent($resolved, $caller);

                    return $execute($definition, $validated, $context);
                },
            );
        } finally {
            $grant = null;
        }
    }

    /** @param array<string, mixed> $args */
    private function needsGrant(ToolDefinition $tool, ToolContext $caller, array $args): bool
    {
        $gate = $this->registry->getPolicyGate();

        // A verified signer already satisfies the gate. ConsentBridge owns the person's token exchange.
        return \in_array($caller->channel, ['cli', 'tui'], true)
            && ($gate->channelPolicy($caller->channel)['confirmation_requires_signature'] ?? false)
            && $gate->requiresConfirmation($caller, $tool)
            && !$this->alreadyGranted($tool, $caller, $args);
    }

    /** @param array<string, mixed> $args */
    private function alreadyGranted(ToolDefinition $tool, ToolContext $caller, array $args): bool
    {
        $grants = $caller->extra['consent.grants'] ?? [];
        foreach ([$caller->extra['consent.grant'] ?? null, ...(\is_array($grants) ? $grants : [])] as $grant) {
            if ($grant instanceof ConsentGrant && $grant->covers($tool->name, $args, $this->sessionId)) {
                return true;
            }
        }

        return false;
    }

    /** Only the registry's first-pass confirmation can start the second pass. */
    private static function issuedToken(ToolResult $result): ?string
    {
        if (!$result->success || ($result->meta['type'] ?? null) !== 'confirmation'
            || ($result->data['requires_confirmation'] ?? false) !== true) {
            return null;
        }
        $token = $result->data['confirm_token'] ?? null;

        return \is_string($token) && $token !== '' ? $token : null;
    }

    /** Keep any scopes and annotations resolved by the admission decorator. */
    private static function restoreConsent(ToolContext $resolved, ToolContext $caller): ToolContext
    {
        $extra = $resolved->extra;
        unset($extra['consent.grant'], $extra['consent.arguments']);
        $original = array_intersect_key($caller->extra, ['consent.grant' => true, 'consent.arguments' => true]);

        return self::withExtra($resolved, $extra + $original);
    }

    /** @param array<string, mixed> $extra */
    private static function withExtra(ToolContext $context, array $extra): ToolContext
    {
        return new ToolContext(
            principal: $context->principal,
            channel: $context->channel,
            scopes: $context->scopes,
            request_id: $context->request_id,
            ip: $context->ip,
            userAgent: $context->userAgent,
            extra: $extra,
            mode: $context->mode,
            resultBudget: $context->resultBudget,
        );
    }
}
