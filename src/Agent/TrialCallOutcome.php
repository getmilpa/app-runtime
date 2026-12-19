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

    private const STAGING_MODES = ['start', 'append', 'amend', 'reset'];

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
    ): ToolResult {
        if ($operation->name === 'test' || ($executionName === 'implement' && \is_array($run->output['diagnostic'] ?? null))) {
            return ToolResult::error(self::structuredFailure($operation, $executionName, $executionInput, $plan, $run, $prepared, $recorded), $run->output, $meta);
        }

        $output = array_diff_key(\is_array($run->output) ? $run->output : [], array_flip(['partial', 'note', 'to_apply', 'to_discard']));
        if (array_diff(array_keys($output), ['ok', 'error']) !== []) {
            $payload = ['ok' => false, 'ran_in_trial' => true, 'applied' => false, 'workspace' => $plan->workspace->id, ...$output];

            return ToolResult::error(json_encode($payload, self::JSON_FLAGS), $run->output, $meta);
        }

        return ToolResult::error(self::plainFailureMessage($run), $run->output, $meta);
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
     * Whether this step staged a single `.milpa-part` file during a multipart `implement` operation.
     *
     * @param array<string, mixed>  $args
     * @param array<string, string> $changed
     */
    public static function isMultipartStage(Operation $operation, array $args, TrialRun $run, array $changed): bool
    {
        $file = $run->output['file'] ?? null;
        $staging = $run->output['staging'] ?? null;

        return self::isStagingMode($operation->name, $args) && \is_string($file)
            && $staging === $file . '.milpa-part' && array_keys($changed) === [$staging];
    }

    /**
     * Builds the guidance note for a trial that produced file changes in `$workspaceId`.
     */
    public static function changeNote(string $workspaceId, bool $explicitWorkspace, bool $isMultipartStage, mixed $staging): string
    {
        return match (true) {
            !$explicitWorkspace => sprintf(
                'This ran in a disposable TRIAL and is NOT applied to the app yet. To apply the change, '
                    . 'call sandbox:promote with {"workspace":"%s"}. To throw it away, call sandbox:discard.',
                $workspaceId,
            ),
            $isMultipartStage => sprintf(
                'The accepted part is staged inside open trial workspace "%s" (%s). '
                    . 'Continue directly with implement (mode=append, mode=amend, or mode=finish) passing workspace="%s" — '
                    . 'do NOT call sandbox:promote until mode=finish verifies the complete PHP class. To abandon this trial, call sandbox:discard.',
                $workspaceId,
                \is_string($staging) ? $staging : '',
                $workspaceId,
            ),
            default => sprintf(
                'This ran inside open trial workspace "%s" and is NOT applied to the app yet. '
                    . 'Keep passing workspace="%s" on follow-up authoring, registration, and test calls for this plugin, '
                    . 'then call sandbox:promote with {"workspace":"%s"} ONCE when the whole slice is tested and ready.',
                $workspaceId,
                $workspaceId,
                $workspaceId,
            ),
        };
    }

    /**
     * Keep the individual handoff available for manual use. A new agent
     * invocation reads this explicit evidence instead of inferring it from prose.
     *
     * @return array{composable: true, to_discard: array{operation: string, arguments: array{workspace: string}}, note: string}
     */
    public static function openPart(string $id, mixed $staging): array
    {
        return [
            'composable' => true,
            'to_discard' => ['operation' => 'sandbox:discard', 'arguments' => ['workspace' => $id]],
            'note' => self::changeNote($id, true, true, $staging),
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
     * Builds the guidance note for an open workspace step that added no new file changes.
     */
    public static function pendingOpenNote(string $workspaceId): string
    {
        return sprintf(
            'This ran inside open trial workspace "%s" and added no new file changes; the workspace still holds pending changes not yet applied to the app. '
            . 'Keep passing workspace="%s" for further steps, or call sandbox:promote with {"workspace":"%s"} once the slice is ready.',
            $workspaceId,
            $workspaceId,
            $workspaceId,
        );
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
     * Describe an unverified part only when one producer hash matches the whole diff.
     *
     * @param array<string, mixed>                $input
     * @param array<string, mixed>|null           $output
     * @param array<string, array<string, mixed>> $report
     */
    public static function partialTrialNote(string $operation, array $input, ?array $output, array $report): ?string
    {
        if (!self::isStagingMode($operation, $input) || \count($report) !== 1
            || !self::hasVerifiedPartialOutput($output) || !self::matchesSingleDiffEntry($output, $report)) {
            return null;
        }

        return 'The accepted part exists only in this trial. Before another reset, append, amend or finish, '
            . 'call the returned to_apply operation and check that its domain result succeeded. '
            . 'That promotion transfers staging only: the PHP class remains unchanged and unverified. '
            . 'candidate:state describes producer-verified candidates, so it cannot verify this partial. '
            . 'The producer output describes work inside the trial, not a change already applied to the app.';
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
    ): string {
        return json_encode([
            'schema' => $operation->name === 'test' ? 'milpa.trial-test-failure/v1' : 'milpa.trial-authoring-failure/v1',
            'ok' => false,
            'ran_in_trial' => true,
            'applied' => false,
            'workspace' => $plan->workspace->id,
            'trial_exit' => $run->exit,
            'summary' => TrialFailureSummary::from($executionName, $run->output, $run->stderr, $executionInput, $recorded),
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
     * @param array<string, mixed> $input
     */
    private static function isStagingMode(string $operation, array $input): bool
    {
        return $operation === 'implement' && \in_array($input['mode'] ?? null, self::STAGING_MODES, true);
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

        return ($output['ok'] ?? null) === true && !array_key_exists('verified', $output)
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

    /**
     * @param array{staging: string, sha256: string} $output
     * @param array<string, array<string, mixed>>    $report
     */
    private static function matchesSingleDiffEntry(array $output, array $report): bool
    {
        $entry = $report[$output['staging']] ?? null;

        return \is_array($entry) && \in_array($entry['status'] ?? null, ['added', 'modified'], true)
            && $entry === ['status' => $entry['status'], 'sha256' => $output['sha256']];
    }
}
