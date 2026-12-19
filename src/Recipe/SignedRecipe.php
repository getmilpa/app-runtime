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

namespace Milpa\AppRuntime\Recipe;

use Milpa\AppRuntime\Agent\SequenceStep;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\AppRuntime\Console\CallAdmission;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Console\OperationRunner;
use Milpa\Runtime\Kernel;
use Milpa\Support\CanonicalJson;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;

/**
 * Spend one verified terminal grant on its exact expansion. The planner supplied the
 * arguments. The host still judges each concrete call under the signer's effective scopes.
 *
 * @internal
 */
final class SignedRecipe
{
    /** @var array<string, Operation> */
    private array $operations;

    /** @var list<array{operation: string, ok: bool, capability?: string}> */
    private array $steps = [];

    /** @var list<array{operation: string, guidance: string}> */
    private array $remaining = [];

    /** @var list<string> */
    private array $enabled = [];

    private int $runs = 0;

    private function __construct(
        private readonly Kernel $kernel,
        private readonly InvocationContext $context,
        private readonly ToolContext $caller,
    ) {
    }

    /**
     * CliRunner publishes the grant after verification, nonce consumption and policy admission.
     * MCP and agent tools can inherit a caller or find a previous grant in the container. Only
     * the runner of this exact call also supplies its verified invocation and payload identity.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public static function apply(Kernel $kernel, Recipe $recipe, array $input, ?InvocationContext $context, ?ToolContext $caller): array
    {
        $root = $kernel->root();
        $plan = new RecipePlan($recipe, $root, Capabilities::installedPackages($root . '/vendor'));
        $refusal = $plan->refusal($input['plan'] ?? null);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($context === null || !$context->verified || $context->channel !== 'cli'
            || $caller === null || $caller->channel !== 'cli' || !$caller->isExecuteMode()
            || !self::signed($kernel, $context, $caller, $input)) {
            return ['ok' => false, 'applied' => false, 'error' => 'signed_plan_required'];
        }

        return (new self($kernel, $context, $caller))->execute($plan);
    }

    /** @param array<string, mixed> $input */
    private static function signed(Kernel $kernel, InvocationContext $context, ToolContext $caller, array $input): bool
    {
        $container = $kernel->container();
        $grant = $container->has(GrantedAuthorization::class) ? $container->get(GrantedAuthorization::class) : null;

        return $caller->hasScope('recipe:apply') && \in_array($caller->principal, ['local-shell', $context->actor], true)
            && $grant instanceof GrantedAuthorization
            && $grant->authorization->operation === 'recipe:apply'
            && $context->actor === 'key:' . $grant->signer->fingerprint
            && $context->authorizationId === 'sha256:' . hash('sha256', $grant->payload)
            && CanonicalJson::encode($grant->authorization->arguments) === CanonicalJson::encode($input);
    }

    /** @return array<string, mixed> */
    private function execute(RecipePlan $plan): array
    {
        $error = null;
        try {
            $this->refresh();
            $runner = new OperationRunner($this->kernel->container(), AppKernel::dispatcherOf($this->kernel));
            if ($plan->found !== null) {
                $this->run($runner, new SequenceStep('foundation:found', $plan->found));
            }
            if ($plan->missing !== []) {
                $this->enable($plan->missing);
                $this->refresh();
            }
            foreach ($plan->work as $step) {
                $this->run($runner, $step);
            }
        } catch (RecipeRefusal $failure) {
            $error = SecretRedaction::inText($failure->getMessage(), $this->kernel->root());
        } catch (\Throwable) {
            $error = 'recipe_execution_failed';
        }

        return [
            'ok' => $error === null,
            'applied' => $error === null,
            'paused' => false,
            'plan_digest' => $plan->report['plan_digest'],
            'composer_runs' => $this->runs,
            'capabilities_enabled' => $this->enabled,
            'executed_count' => \count(array_filter(array_column($this->steps, 'ok'))),
            'steps_total' => (int) ($plan->found !== null) + \count($plan->missing) + \count($plan->work),
            'steps' => $this->steps,
            'remaining' => $this->remaining,
        ] + ($error === null ? [] : ['error' => $error]);
    }

    private function refresh(): void
    {
        $this->operations = array_column(Operations::all($this->kernel, $this->kernel->root()), null, 'name');
    }

    private function admit(SequenceStep $step): Operation
    {
        $op = $this->operations[$step->operation] ?? null;
        if ($op === null || !$op->supportsSurface('cli')
            || !$op->ceilingForCall($step->arguments)->isNoWiderThan($this->operations['recipe:apply']->effectCeiling())
            || !CallAdmission::judge($this->kernel->container(), $this->caller, $op, $step->arguments)->allowed) {
            throw new RecipeRefusal('Recipe step unavailable or refused: ' . $step->operation);
        }

        return $op;
    }

    /** @param list<string> $packages */
    private function enable(array $packages): void
    {
        foreach ($packages as $package) {
            $this->admit(new SequenceStep('capabilities:enable', ['capability' => $package]));
        }
        $batch = Capabilities::installBatch($packages, $this->kernel->root());
        $this->runs = $batch['composer_runs'];
        $this->enabled = $batch['capabilities_enabled'];
        foreach ($this->enabled as $package) {
            $this->steps[] = ['operation' => 'capabilities:enable', 'ok' => true, 'capability' => $package];
        }
        if (!$batch['ok'] || $batch['locked_dev'] !== []) {
            throw new RecipeRefusal($batch['error'] ?? 'Development requirements are locked but absent from this production vendor.');
        }
    }

    private function run(OperationRunner $runner, SequenceStep $step): void
    {
        $operation = $this->admit($step);
        $result = $runner->run($operation, $step->arguments, 'cli', $this->context, $this->caller);
        $ok = OperationRunner::verdict($result);
        $this->steps[] = ['operation' => $operation->name, 'ok' => $ok];
        $guidance = \is_array($result) ? $result['guidance'] ?? null : null;
        if (\is_string($guidance) && trim($guidance) !== '') {
            $this->remaining[] = ['operation' => $operation->name, 'guidance' => SecretRedaction::inText($guidance, $this->kernel->root())];
        }
        if (!$ok) {
            throw new RecipeRefusal('Recipe step failed: ' . $operation->name);
        }
    }
}
