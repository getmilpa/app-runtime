<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AiGateway\OutputTruncatedException;

/**
 * Preserve the provider stop and the session without manufacturing an
 * answer or restarting the leg (greenhouse decisions/0334, 0542 and 0661).
 *
 * @internal
 */
final class TruncatedOutput
{
    /**
     * Describe the known reason the leg stopped and keep resumption under human control.
     *
     * @param array<string, mixed> $termination
     *
     * @return array{ok: false, error: string, session: ?string, hint: string, lastStep: ?int, truncationReason: string, ...}
     */
    public static function report(OutputTruncatedException $error, array $termination, ?string $session): array
    {
        // Gateway 0.42.0 already reports an exhausted retry. Earlier
        // releases of that series cannot identify the last step.
        $retry = $error->retried;
        $last = get_object_vars($error)['lastStep'] ?? null;
        $step = !$retry && is_int($last) && $last > 0 ? $last : null;

        return [
            'ok' => false,
            'error' => $error->getMessage(),
            'truncated' => true,
            'termination' => $termination,
            'provider' => $error->provider,
            'outputLimit' => $error->maxTokens,
            'stopReason' => $error->stopReason,
            'session' => $session,
            'truncationReason' => $retry ? 'retry_exhausted' : ($step === null ? 'unknown' : 'last_step'),
            'lastStep' => $step,
            'hint' => 'Review prior effects. Resume the session only with authorization, one small section or tool call at a time.',
        ];
    }
}
