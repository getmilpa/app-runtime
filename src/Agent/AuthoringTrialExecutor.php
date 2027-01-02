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

use Milpa\Command\Operation;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Executes an authorized authoring call inside a write-confined trial when the caller
 * is finite or performing a recorded repair.
 */
final class AuthoringTrialExecutor
{
    /**
     * @param TrialRunner|\Closure(): TrialRunner           $runner   a closure is asked only when a call runs in a trial
     * @param (\Closure(): ?\Milpa\Agent\SessionStore)|null $sessions
     */
    public function __construct(
        private readonly string $root,
        private readonly TrialRunner|\Closure $runner,
        private readonly ?\Closure $sessions,
        private readonly AuthoringWriteSetPolicy $writeSet,
    ) {
    }

    /**
     * Run the call straight through, or in a write-confined trial whose result says how to apply it.
     *
     * @param array<string, mixed> $input
     * @param \Closure(): mixed    $next
     */
    public function run(Operation $operation, array $input, ToolContext $context, string $name, \Closure $next): mixed
    {
        $recorded = RecordedEdit::usesSource($operation, $input);
        if (($context->hasScope('*') && !$recorded) || !\in_array($name, PluginAuthoringPolicy::BUILD, true)) {
            return $next();
        }
        $prepared = null;
        if ($recorded) {
            $sessions = $this->sessions === null ? null : ($this->sessions)();
            if ($sessions === null) {
                throw new \RuntimeException('Recorded repair requires the host session store.');
            }
            $prepared = (new RecordedEdit($this->root, $sessions))->prepare($input, $context);
        }
        $runner = $this->runner instanceof \Closure ? ($this->runner)() : $this->runner;
        $router = new TrialRouter($this->root, $runner, \dirname(__DIR__, 2) . '/resources/trial-run.php', confinedTesting: true);
        $plan = $router->planFor($operation, $input);
        if ($plan === null) {
            throw new \RuntimeException('This authoring call cannot run in a confined trial.');
        }
        if ($prepared !== null) {
            RecordedEdit::assertBaseline($plan->workspace->copy, $prepared['provenance']['subject'], $prepared['provenance']['baseline_sha256']);
        }
        $executionInput = $prepared['input'] ?? TrialRouter::stripWorkspace($input);
        if ($prepared === null && $operation->name === 'test' && (!\is_string($executionInput['path'] ?? null) || trim($executionInput['path']) === '')) {
            [, $executionInput['path']] = $this->writeSet->resolveScopedTestTarget($input, $context);
            unset($executionInput['plugin']);
        }
        try {
            $run = $runner->run(
                $plan->workspace,
                $prepared === null ? $operation->name : 'implement',
                $executionInput,
                $this->writeSet->writePaths($context, $name, $input),
            );
        } catch (TrialStagingRefusal $refusal) {
            return $refusal->result();
        }
        $state = TrialCallOutcome::state($plan, $run);
        if ($state->name === 'pending_corrupt') {
            return (new TrialStagingRefusal($state))->result();
        }
        $data = ['workspace' => $plan->workspace->id, 'output' => $run->output,
            ...($prepared === null ? [] : ['repair' => $prepared['provenance']])];

        if ($run->ok()) {
            return $data + ['ok' => true, 'ran_in_trial' => true, 'applied' => false,
                'changed' => TrialCallOutcome::stepDelta([], $run->report)] + $state->project(TrialRouter::composes($operation, $input));
        }

        $resolvedFile = self::resolvedTargetFile($operation->name, $executionInput, $plan->workspace->copy, $run->output);
        $discarded = !TrialRouter::hasExplicitWorkspace($operation, $input)
            && $state->name === 'clean_ready'
            && $run->report === []
            && self::discardIfUnchanged($plan->workspace, $this->root);

        return $data
            + ($resolvedFile !== null ? ['file' => $resolvedFile] : [])
            + ['ok' => false, 'error' => $run->output['error'] ?? ($run->stderr !== '' ? $run->stderr : 'the trial did not succeed')]
            + ($discarded
                ? ['workspace_discarded' => true, 'staging_state' => $state->name, 'allowed_next' => []]
                : ['ran_in_trial' => true] + $state->feedback());
    }

    /**
     * Resolves the single relative file path targeted by a failed `edit`/`implement` call when the
     * handler output did not already record one and `(plugin, class)` unambiguously names one scaffold.
     * Returns `null` on ambiguous or missing scaffolds so no unverified path is ever emitted.
     *
     * @param array<string, mixed>      $executionInput
     * @param array<string, mixed>|null $output
     */
    private static function resolvedTargetFile(string $operationName, array $executionInput, string $copyRoot, ?array $output): ?string
    {
        if (!\in_array($operationName, ['edit', 'implement'], true) || !\is_array($output)) {
            return null;
        }
        if (
            (\is_string($output['file'] ?? null) && trim($output['file']) !== '')
            || (\is_array($output['diagnostic'] ?? null) && \is_string($output['diagnostic']['subject'] ?? null) && trim($output['diagnostic']['subject']) !== '')
        ) {
            return null;
        }

        $plugin = $executionInput['plugin'] ?? null;
        $class = $executionInput['class'] ?? null;
        if (!\is_string($plugin) || !\is_string($class) || !class_exists(ImplementHandler::class)) {
            return null;
        }

        $realCopy = realpath($copyRoot);
        if ($realCopy === false) {
            return null;
        }

        $resolved = ImplementHandler::resolveScaffold($realCopy, trim($plugin), trim($class));
        if ($resolved['ambiguous'] !== [] || !\is_string($resolved['file']) || is_link($resolved['file'])) {
            return null;
        }

        $prefix = rtrim($realCopy, '/') . '/';

        return str_starts_with($resolved['file'], $prefix)
            ? substr($resolved['file'], \strlen($prefix))
            : null;
    }

    /**
     * Discards a newly created failed trial only when its working copy is verified unchanged,
     * swallowing cleanup warnings/errors so the original authoring error is never masked, and
     * confirming the directory actually disappeared on disk before reporting it discarded.
     */
    private static function discardIfUnchanged(TrialWorkspace $workspace, string $root): bool
    {
        $base = $workspace->baseDirectory();
        set_error_handler(static fn (): bool => true);
        try {
            if ($workspace->diff() !== []) {
                return false;
            }
            $workspace->discard();
            @rmdir(rtrim($root, '/\\') . '/var/trials');
        } catch (\Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }

        clearstatcache(true, $base);

        return !file_exists($base) && !is_link($base);
    }
}
