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

use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolDefinition;
use Milpa\ToolRuntime\ToolResult;

/**
 * Formats trial failure/success outcomes, step diffs, and unverified partial staging notes for
 * {@see TrialAwareRegistry}.
 *
 * @internal
 */
final class TrialCallOutcome
{
    private const JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR;

    /** Project the checked host evidence, even if the process exited zero. */
    public static function state(TrialPlan $plan, TrialRun $run): TrialStagingState
    {
        return $run->stagingLost ? TrialStagingState::corrupt($plan->workspace->id)
            : TrialPromotionStagingGuard::state($plan->workspace, $run->report)->select($run->stagingStep);
    }

    /**
     * Carry the host veto and its recovery actions through both tool result channels.
     *
     * @param array<string, mixed> $meta
     */
    public static function refused(TrialStagingRefusal $refusal, array $meta = []): ToolResult
    {
        $result = $refusal->result();
        return ToolResult::error(json_encode($result, self::JSON_FLAGS), $result, $meta);
    }

    /**
     * Formats a failed trial run, preserving structured diagnostics and stripping success-only guidance.
     *
     * @param array<string, mixed>      $executionInput
     * @param array<string, mixed>|null $prepared
     * @param array<string, mixed>      $meta
     */
    public static function failure(
        Operation $operation,
        string $executionName,
        array $executionInput,
        TrialPlan $plan,
        TrialRun $run,
        ?array $prepared,
        bool $recorded,
        array $meta,
        ?TrialStagingState $state = null,
    ): ToolResult {
        $state ??= self::state($plan, $run);
        $flow = $state->feedback();
        $direct = $state->name === 'clean_ready' ? $run->output : $flow + ($run->output ?? []);
        if ($operation->name === 'test' || ($executionName === 'implement' && \is_array($run->output['diagnostic'] ?? null))) {
            return ToolResult::error(self::structuredFailure($operation, $executionName, $executionInput, $plan, $run, $prepared, $recorded, $state), $direct, $meta);
        }

        $output = array_diff_key(\is_array($run->output) ? $run->output : [], array_flip(['partial', 'note', 'to_apply', 'to_discard']));
        if ($state->manualOnly() || array_diff(array_keys($output), ['ok', 'error']) !== []) {
            $payload = ['ok' => false, 'ran_in_trial' => true, 'applied' => false, 'workspace' => $plan->workspace->id] + $flow + $output;

            return ToolResult::error(json_encode($payload, self::JSON_FLAGS), $flow + $output, $meta);
        }

        return ToolResult::error(self::plainFailureMessage($run), $direct, $meta);
    }

    /**
     * Paths whose status or content digest changed during THIS call inside a trial workspace.
     *
     * @param array<string, array{status: string, sha256: ?string}> $before
     * @param array<string, array{status: string, sha256: ?string}> $after
     *
     * @return array<string, string>
     */
    public static function stepDelta(array $before, array $after): array
    {
        $changed = array_filter($after, static fn (array $entry, string|int $path): bool => ($before[$path] ?? null) !== $entry, ARRAY_FILTER_USE_BOTH);

        return array_map(static fn (array $entry): string => $entry['status'], $changed)
            + array_fill_keys(array_keys(array_diff_key($before, $after)), 'reverted');
    }

    /**
     * Builds the base self-describing payload for a successful trial run, sealing any evidence to `trial`.
     *
     * @param array<string, array{status: string, sha256: ?string}> $diffBefore
     * @param array<string, string>                                 $changed
     * @param array<string, string>                                 $workspaceChanged
     * @param array<string, mixed>|null                             $prepared
     *
     * @return array<string, mixed>
     */
    public static function baseSuccessPayload(
        string $workspaceId,
        TrialRun $run,
        array $diffBefore,
        array $changed,
        array $workspaceChanged,
        ?array $prepared,
    ): array {
        $output = $run->output;
        if (\is_array($output) && \is_array($output['evidence'] ?? null)) {
            $output['evidence']['environment'] = ['kind' => 'trial', 'workspace' => $workspaceId];
            $output['evidence']['promoted'] = false;
        }

        return [
            'ran_in_trial' => true,
            'applied' => false,
            'workspace' => $workspaceId,
            'changed' => $changed,
            ...($diffBefore !== [] ? ['workspace_changed' => $workspaceChanged] : []),
            'output' => $output,
            ...($prepared === null ? [] : ['repair' => $prepared['provenance']]),
        ];
    }

    /**
     * Strips the router-injected composable `workspace` selector before schema validation when the
     * underlying tool schema does not declare it, leaving every other extra property intact to fail closed.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public static function validationArgs(?ToolDefinition $definition, bool $isComposable, array $args): array
    {
        $props = $definition->inputSchema['properties'] ?? [];

        return !$isComposable || !\array_key_exists('workspace', $args)
            || ($definition->inputSchema['additionalProperties'] ?? true) !== false
            || ((\is_array($props) || $props instanceof \stdClass) && \array_key_exists('workspace', (array) $props))
            ? $args : array_diff_key($args, ['workspace' => true]);
    }

    /**
     * Resolves the execution input and observed args for a confined trial, inferring a scoped test path when absent.
     *
     * @param array<string, mixed>      $args
     * @param array<string, mixed>|null $prepared
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function resolveTrialInputs(
        string $executionName,
        TrialWorkspace $workspace,
        array $args,
        ?array $prepared,
        ?PluginAuthoringPolicy $policy,
        ToolContext $ctx,
    ): array {
        $executionInput = $prepared['input'] ?? TrialRouter::stripWorkspace($args);
        $path = $executionInput['path'] ?? null;
        $inferred = $executionName === 'test' && !(\is_string($path) && trim($path) !== '')
            ? self::inferTestPath($workspace, $args, $policy, $ctx) : null;
        if ($inferred !== null) {
            $executionInput['path'] = $inferred;
            unset($executionInput['plugin']);
            $args['path'] = $inferred;
        }

        return [$executionInput, $args];
    }

    /**
     * @param array<string, mixed> $args
     */
    private static function inferTestPath(
        TrialWorkspace $workspace,
        array $args,
        ?PluginAuthoringPolicy $policy,
        ToolContext $ctx,
    ): ?string {
        if ($policy !== null && !$ctx->hasScope('*')) {
            return $policy->resolveScopedTestTarget($args, $ctx)[1];
        }
        $bound = TrialRouter::boundPlugin($workspace);

        return $bound !== null ? 'tests/Plugins/' . $bound : null;
    }

    /**
     * Builds the guidance note for an admitted operation whose verified trial the house applies next.
     */
    public static function autoApplyNote(string $contract): string
    {
        return sprintf(
            'This ran in a disposable TRIAL and verified. The house applies the verified trial of %s — a person of '
            . 'this house admitted it: it calls sandbox:promote for it next, under the same checks as if you had, '
            . 'and its result follows. Do not call it yourself.',
            $contract,
        );
    }

    /**
     * @param array<string, mixed>      $executionInput
     * @param array<string, mixed>|null $prepared
     */
    private static function structuredFailure(
        Operation $operation,
        string $executionName,
        array $executionInput,
        TrialPlan $plan,
        TrialRun $run,
        ?array $prepared,
        bool $recorded,
        TrialStagingState $state,
    ): string {
        return json_encode([
            'schema' => $operation->name === 'test' ? 'milpa.trial-test-failure/v1' : 'milpa.trial-authoring-failure/v1',
            'ok' => false,
            'ran_in_trial' => true,
            'applied' => false,
            'workspace' => $plan->workspace->id,
            'trial_exit' => $run->exit,
            'summary' => TrialFailureSummary::from($executionName, $run->output, $run->stderr, $executionInput, $recorded, $state),
            ...$state->feedback(),
            'output' => $run->output,
            'stderr' => $run->stderr,
            ...($prepared === null ? [] : ['repair' => $prepared['provenance']]),
        ], self::JSON_FLAGS);
    }

    private static function plainFailureMessage(TrialRun $run): string
    {
        return \is_string($run->output['error'] ?? null)
            ? $run->output['error'] : ($run->stderr !== '' ? $run->stderr : 'the trial did not succeed');
    }

    /**
     * Recognize a partial declaration only if it carries no verification claim.
     *
     * @param array<string, mixed>|null $output
     *
     * @phpstan-assert-if-true =array{staging: string, sha256: string, ...} $output
     */
    public static function hasVerifiedPartialOutput(?array $output): bool
    {
        $partial = $output['partial'] ?? null;

        return ($output['ok'] ?? null) === true && (!array_key_exists('verified', $output) || $output['verified'] === false)
            && \is_string($partial) && trim($partial) !== '' && self::hasValidStagingFile($output);
    }

    /**
     * @param array<string, mixed> $output
     */
    private static function hasValidStagingFile(array $output): bool
    {
        $file = $output['file'] ?? null;
        $sha = $output['sha256'] ?? null;

        return \is_string($file) && str_ends_with($file, '.php')
            && ($output['staging'] ?? null) === $file . '.milpa-part'
            && \is_string($sha) && preg_match('/^[a-f0-9]{64}$/D', $sha) === 1;
    }
}
