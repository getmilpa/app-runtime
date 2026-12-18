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

use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Principal;
use Milpa\Agent\Session;
use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Operations\DryRunOperation;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;

/**
 * One explicit permission can settle the missing package name and authorize the same call.
 * The grant stays bound to the complete arguments at both gates, including an absent dry_run.
 *
 * @internal
 */
final class CapabilityConsent
{
    public const TARGET = ['field' => 'capability', 'permission' => 'exact_call'];
    private const OPERATION = 'capabilities:enable';
    public const PROVENANCE = 'session.capability_permission';

    /** Only the built-in provider can ask this combined question, even if a plugin reuses the name. */
    public static function native(Operation $operation): bool
    {
        return $operation instanceof DryRunOperation
            && $operation->name === self::OPERATION
            && $operation->namedTarget === 'capability'
            && $operation->handler instanceof \Closure
            && (new \ReflectionFunction($operation->handler))->getClosureThis() instanceof CapabilityOperations;
    }

    /**
     * Make both decisions explicit while preserving the policy's question ID and expiry.
     *
     * @param array<string, mixed> $arguments
     */
    public static function question(PendingQuestion $permission, array $arguments): PendingQuestion
    {
        $act = ($arguments['dry_run'] ?? null) === true ? 'preview only' : 'installation';

        return new PendingQuestion(
            id: $permission->id,
            question: "The request does not name «{$arguments['capability']}». Confirm that package and authorize "
                . "this exact capabilities:enable call ($act)?",
            options: $permission->options,
            why: $permission->why,
            expiresAt: $permission->expiresAt,
            reason: $permission->reason,
        );
    }

    /**
     * Rebuild an affirmative answer only for a verified principal and an active session permission.
     *
     * @param array<string, mixed> $decision
     * @param array<string, mixed> $fact
     * @param list<Operation>      $catalogue
     */
    public static function grant(array $decision, array $fact, ?Session $session, ?string $sessionId, array $catalogue, \DateTimeImmutable $now): ?ConsentGrant
    {
        $by = $decision['by'] ?? null;
        if (($decision['reason'] ?? null) !== 'permission' || !$by instanceof Principal || !$by->verified
            || $fact['target_not_named'] !== self::TARGET || $fact['operation'] !== self::OPERATION
            || $session === null || $session->id !== $sessionId) {
            return null;
        }

        return self::forPackage($fact, $by, $session, $catalogue, $now);
    }

    /**
     * @param array<string, mixed> $fact
     * @param list<Operation>      $catalogue
     */
    private static function forPackage(array $fact, Principal $by, Session $session, array $catalogue, \DateTimeImmutable $now): ?ConsentGrant
    {
        $arguments = $fact['arguments'] ?? null;
        if (!\is_array($arguments) || \array_key_exists('confirm_token', $arguments)
            || !\is_string($arguments['capability'] ?? null) || trim($arguments['capability']) === '') {
            return null;
        }

        foreach ($catalogue as $operation) {
            if (self::native($operation) && $session->allows(self::OPERATION, $operation->effectCeiling())) {
                return new ConsentGrant(new OperationId(self::OPERATION), $by->id, $session->id, $now, self::PROVENANCE, $arguments);
            }
        }

        return null;
    }

    /**
     * Only a combined grant can answer the missing-target question on resume.
     *
     * @param list<ConsentGrant>   $grants
     * @param array<string, mixed> $arguments
     */
    public static function confirmed(array $grants, array $arguments): bool
    {
        foreach ($grants as $grant) {
            if ($grant->provenance === self::PROVENANCE && self::covers($grant, self::OPERATION, $arguments)) {
                return true;
            }
        }

        return false;
    }

    /** A combined answer rejected during reconstruction must never fall back to a name-only grant. */
    public static function wasAsked(Session $session, string $operation): bool
    {
        if ($operation !== self::OPERATION) {
            return false;
        }
        foreach ($session->decisions as $decision) {
            $fact = SessionGrants::affirmedFact($decision);
            if (($fact['operation'] ?? null) === self::OPERATION && \array_key_exists('target_not_named', $fact)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Preserve ordinary scopes and require exact arguments for a combined grant.
     *
     * @param array<string, mixed> $arguments
     */
    public static function covers(ConsentGrant $grant, string $tool, array $arguments): bool
    {
        return $grant->covers($tool, $arguments)
            && ($grant->provenance !== self::PROVENANCE || IntentAdmissibility::exact($grant->arguments, $arguments));
    }

    /**
     * The bridge adds a one-use registry token on its internal retry. Only the innermost active
     * attempt can identify that exact payload. The registry still receives and verifies the token.
     *
     * @param array<string, mixed>                                                                    $arguments
     * @param array{tool: string, arguments: array<string, mixed>, confirmation: ?ConsentGrant}|false $attempt
     *
     * @return array<string, mixed>
     */
    public static function forJudgment(Operation $operation, string $tool, array $arguments, array|false $attempt): array
    {
        if ($attempt === false) {
            return $arguments;
        }
        $grant = $attempt['confirmation'];
        if ($grant === null || $grant->provenance !== self::PROVENANCE || !self::native($operation)
            || $attempt['tool'] !== $tool || $attempt['arguments'] !== $arguments) {
            return $arguments;
        }
        $original = $arguments;
        unset($original['confirm_token']);

        return self::covers($grant, $tool, $original) ? $original : $arguments;
    }

    /**
     * PolicyGate accepts a subset match on ordinary grants. Only forward a combined grant for its exact call.
     *
     * @param list<ConsentGrant>   $grants
     * @param array<string, mixed> $arguments
     *
     * @return list<ConsentGrant>
     */
    public static function forCall(array $grants, string $tool, array $arguments): array
    {
        return array_values(array_filter($grants, static fn (ConsentGrant $grant): bool =>
            $grant->provenance !== self::PROVENANCE || self::covers($grant, $tool, $arguments)));
    }
}
