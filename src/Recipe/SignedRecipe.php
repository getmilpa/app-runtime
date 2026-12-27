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
use Milpa\ToolRuntime\Policy\AuthorizationResult;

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

    /** @var list<string> the plugins this run registered */
    private array $registered = [];

    /** @var list<string> */
    private array $enabled = [];

    private int $runs = 0;

    /** Where an operation says why it refused, in the order a person reads it. */
    private const array REASONS = ['error', 'reason', 'message', 'refused', 'errors'];

    /** A reason is a sentence or a few of them. Past this it is a log. */
    private const int REASON_LENGTH = 1000;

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
        $error = $reason = null;
        try {
            $this->refresh();
            $runner = new OperationRunner($this->kernel->container(), AppKernel::dispatcherOf($this->kernel));
            $found = $plan->found === null ? null : new SequenceStep('foundation:found', $plan->found);
            if ($found !== null) {
                $this->admit($found);
            }
            // The capabilities go before the foundation. Composer, the network and the confinement can each refuse them, and a
            // batch that does not land has written nothing: the house is left unfounded, and the same plan can be applied again.
            if ($plan->missing !== []) {
                $this->enable($plan->missing);
                $this->refresh();
            }
            if ($found !== null) {
                $this->run($runner, $found);
            }
            foreach ($plan->work as $step) {
                $this->run($runner, $step);
            }
        } catch (RecipeRefusal $failure) {
            $error = SecretRedaction::inText($failure->getMessage(), $this->kernel->root());
        } catch (\Throwable $thrown) {
            // An exception can carry private input, so its message stays here; which step it ended, and in what, does not.
            $last = $this->steps === [] ? null : $this->steps[array_key_last($this->steps)];
            $error = 'recipe_execution_failed';
            $reason = ($last === null || $last['ok'] ? 'The recipe' : "«{$last['operation']}»") . ' ended in ' . get_debug_type($thrown)
                . '. Its message can carry private input, so it is not repeated here.';
        }

        return [
            'ok' => $error === null,
            'applied' => $error === null,
            'paused' => false,
            'plan_digest' => $plan->report['plan_digest'],
            'kind' => $plan->report['kind'],
            'composer_runs' => $this->runs,
            'capabilities_enabled' => $this->enabled,
            'executed_count' => \count(array_filter(array_column($this->steps, 'ok'))),
            'steps_total' => (int) ($plan->found !== null) + \count($plan->missing) + \count($plan->work),
            'steps' => $this->steps,
            'remaining' => RecipeRemaining::filterRegistered($this->remaining, $this->registered),
        ] + array_filter([
            'error' => $error,
            'reason' => $reason,
            // A run that stopped left neither a starter nor a whole scaffold.
            'delivery' => $error === null ? $plan->report['delivery'] : null,
            'note' => $error === null && $plan->report['kind'] === Recipe::KIND_SCAFFOLD ? $plan->report['delivery'] : null,
        ], \is_string(...));
    }

    private function refresh(): void
    {
        $this->operations = array_column(Operations::all($this->kernel, $this->kernel->root()), null, 'name');
    }

    private function admit(SequenceStep $step): Operation
    {
        $op = $this->operations[$step->operation] ?? null;
        $why = match (true) {
            $op === null => $this->unknown($step->operation),
            !$op->supportsSurface('cli') => 'the terminal does not offer it',
            !$op->ceilingForCall($step->arguments)->isNoWiderThan($this->operations['recipe:apply']->effectCeiling()) => 'it can do more than a signed recipe:apply may',
            default => self::refusal(CallAdmission::judge($this->kernel->container(), $this->caller, $op, $step->arguments)),
        };
        if ($op === null || $why !== null) {
            throw new RecipeRefusal("Recipe step unavailable or refused: {$step->operation}: {$why}");
        }

        return $op;
    }

    /** The terminal takes `plugins:register`, and the operation is called `plugins.register`: a recipe needs the second. */
    private function unknown(string $operation): string
    {
        $named = str_replace(':', '.', $operation);

        return isset($this->operations[$named]) ? "a recipe names it «{$named}»" : 'this house offers no operation by that name';
    }

    private static function refusal(AuthorizationResult $verdict): ?string
    {
        return $verdict->allowed ? null : $verdict->reason ?? 'this signer may not call it';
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
        $ok = false;
        try {
            $result = $runner->run($operation, $step->arguments, 'cli', $this->context, $this->caller);
            $ok = OperationRunner::verdict($result);
        } finally {
            $this->steps[] = ['operation' => $operation->name, 'ok' => $ok];
        }
        $this->registered = [...$this->registered, ...array_filter([RecipeRemaining::registeredBy($operation->name, $step->arguments, $result)])];
        $guidance = \is_array($result) ? $result['guidance'] ?? null : null;
        if (\is_string($guidance) && trim($guidance) !== '') {
            $this->remaining[] = ['operation' => $operation->name, 'guidance' => SecretRedaction::inText($guidance, $this->kernel->root())];
        }
        if (!$ok) {
            throw new RecipeRefusal("Recipe step failed: {$operation->name}: " . $this->why($result));
        }
    }

    /** What a refused step said about it. The secrets go out before the text is cut: half a secret is one nothing recognizes. */
    private function why(mixed $result): string
    {
        $said = [];
        $told = \is_array($result) ? array_replace(array_fill_keys(self::REASONS, null), array_intersect_key($result, array_flip(self::REASONS))) : [];
        array_walk_recursive($told, static function (mixed $line) use (&$said): void {
            if (\is_string($line) && trim($line) !== '') {
                $said[] = trim($line);
            }
        });
        $why = SecretRedaction::inText(implode('; ', array_unique($said)), $this->kernel->root());

        return match (true) {
            $why === '' => 'it gave no reason',
            mb_strlen($why) > self::REASON_LENGTH => mb_substr($why, 0, self::REASON_LENGTH) . '…',
            default => $why,
        };
    }
}
