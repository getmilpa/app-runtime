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

namespace Milpa\AppRuntime\Web;

use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\AppRoot;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Console\Consent;
use Milpa\Console\OperationPermissionPolicy;
use Milpa\Console\OperationRunner;
use Milpa\Console\OperationStoppedException;
use Milpa\Console\PermissionCallPolicy;
use Milpa\Console\SchemaCoercer;
use Milpa\Console\SchemaCoercionException;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Live\Contracts\Actions\ActionOperationInvokerInterface;
use Milpa\Live\ValueObjects\InteractionRequest;
use Milpa\Live\ValueObjects\OperationInvocationResult;
use Milpa\Live\ValueObjects\SecurityPrincipal;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Bridges a live component action declaring {@see \Milpa\Live\ValueObjects\ActionContract::$invokes}
 * onto the host's governed {@see OperationRunner} (greenhouse decisions/0214, 0650).
 *
 * Enforces the same governance gates every other surface obeys — operation lookup, input schema
 * coercion, operation scopes against the live principal, {@see OperationPermissionPolicy} when
 * declared, fail-closed {@see Consent::demanded()} refusal without a separate consent ceremony,
 * and `operation.executing`/`operation.executed` events through the kernel's dispatcher.
 */
final readonly class GovernedActionOperationInvoker implements ActionOperationInvokerInterface
{
    public function __construct(
        private DIContainerInterface $container,
    ) {
    }

    /**
     * Resolves and executes `$operationName` under `$principal` with `$interaction->payload` as arguments.
     */
    public function invoke(
        string $operationName,
        InteractionRequest $interaction,
        ?SecurityPrincipal $principal = null,
    ): OperationInvocationResult {
        $operation = $this->findOperation($operationName);
        if ($operation === null) {
            return OperationInvocationResult::refused(
                404,
                'operation_not_found',
                \sprintf('Governed operation "%s" is not registered in this application.', $operationName),
            );
        }

        if (!$operation->supportsSurface('http') && !$operation->supportsSurface('live')) {
            return OperationInvocationResult::refused(
                403,
                'surface_not_supported',
                \sprintf('Operation "%s" is not exposed on the web surface.', $operationName),
            );
        }

        if ($operation->scopes !== []) {
            if ($principal === null) {
                return OperationInvocationResult::refused(
                    401,
                    'authentication_required',
                    \sprintf('Operation "%s" requires an authenticated principal.', $operationName),
                );
            }
            foreach ($operation->scopes as $scope) {
                if (!$principal->can($scope)) {
                    return OperationInvocationResult::refused(
                        403,
                        'missing_scope',
                        \sprintf('Missing required operation scope "%s" for "%s".', $scope, $operationName),
                        ['scope' => $scope],
                    );
                }
            }
        }

        $fixed = $this->fixedArgsFor($interaction);
        $rawInput = $interaction->payload;
        foreach ($fixed as $key => $expected) {
            if (\array_key_exists($key, $rawInput) && $rawInput[$key] !== $expected) {
                return OperationInvocationResult::refused(
                    403,
                    'fixed_argument_tampered',
                    \sprintf('Fixed argument "%s" cannot be overridden by the client.', $key),
                    ['argument' => $key],
                );
            }
            $rawInput[$key] = $expected;
        }

        try {
            $coerced = $operation->inputSchema !== null && $operation->inputSchema !== []
                ? (new SchemaCoercer())->coerce($operation->inputSchema, $rawInput)
                : $rawInput;
        } catch (SchemaCoercionException $error) {
            return OperationInvocationResult::refused(
                422,
                'invalid_operation_input',
                $error->getMessage(),
                ['errors' => $error->errors],
            );
        }

        if ($operation->permission !== null) {
            $psr11 = $this->container->getContainer();
            $policy = $psr11->has(OperationPermissionPolicy::class)
                ? $this->container->get(OperationPermissionPolicy::class)
                : null;
            if (!$policy instanceof OperationPermissionPolicy) {
                return OperationInvocationResult::refused(
                    403,
                    'permission_policy_unconfigured',
                    \sprintf('Operation "%s" requires permission "%s" and no OperationPermissionPolicy is configured.', $operationName, $operation->permission),
                );
            }
            $caller = new ToolContext(
                principal: $principal?->id,
                channel: 'web',
                scopes: $principal !== null ? $principal->scopes : [],
            );
            $verdict = PermissionCallPolicy::judge($policy, $operation, $caller, $coerced);
            if (!$verdict->allowed) {
                return OperationInvocationResult::refused(
                    403,
                    'permission_denied',
                    $verdict->reason ?? 'Operation permission denied.',
                );
            }
        }

        if (Consent::demanded($operation, $coerced)) {
            return OperationInvocationResult::refused(
                428,
                'confirmation_required',
                \sprintf(
                    'Operation "%s" requires explicit human confirmation. Complete the passkey intent at /webauthn/intent or run `php bin/coa %s --sign`.',
                    $operationName,
                    $operationName,
                ),
                [
                    'intent_url' => '/webauthn/intent',
                    'cli_hint' => 'php bin/coa ' . $operationName . ' --sign',
                    'operation' => $operationName,
                ],
            );
        }

        $runner = new OperationRunner($this->container->getContainer(), $this->dispatcher());
        $context = new InvocationContext(
            actor: $principal?->id,
            verified: $principal !== null,
            channel: 'web',
        );

        try {
            $result = $runner->run($operation, $coerced, 'live', $context);
        } catch (OperationStoppedException $stopped) {
            return OperationInvocationResult::refused(
                403,
                'operation_vetoed',
                $stopped->getMessage(),
            );
        } catch (\Throwable) {
            // Never expose raw exception messages, paths, or internals to browser clients (greenhouse decisions/0675).
            return OperationInvocationResult::refused(
                500,
                'operation_failed',
                'The operation could not be completed.',
            );
        }

        if (\is_array($result)) {
            if (($result['ok'] ?? null) === false) {
                return OperationInvocationResult::refused(
                    422,
                    'operation_refused',
                    \is_string($result['error'] ?? null) ? $result['error'] : 'Operation returned ok: false.',
                    $result,
                );
            }

            return OperationInvocationResult::ok($result);
        }

        return OperationInvocationResult::ok(['result' => $result]);
    }

    private function findOperation(string $name): ?Operation
    {
        $psr11 = $this->container->getContainer();
        $kernel = $psr11->has(Kernel::class) ? $this->container->get(Kernel::class) : null;
        $root = AppRoot::of($this->container, 'GovernedActionOperationInvoker');

        $operations = $kernel instanceof Kernel
            ? Operations::forNames($kernel, $root, [$name])
            : Operations::declaredForNames($this->container, [], $root, [$name]);

        foreach ($operations as $operation) {
            if ($operation->name === $name) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * Server-bound fixed arguments carried inside the verified signed component state.
     *
     * @return array<string, mixed>
     */
    private function fixedArgsFor(InteractionRequest $interaction): array
    {
        $data = $interaction->state->data;
        $byAction = $data['fixedArgs'] ?? null;
        if (\is_array($byAction) && \is_array($byAction[$interaction->action] ?? null)) {
            /** @var array<string, mixed> $scoped */
            $scoped = $byAction[$interaction->action];

            return $scoped;
        }
        if (\is_array($data['operationArgs'] ?? null)) {
            /** @var array<string, mixed> $shared */
            $shared = $data['operationArgs'];

            return $shared;
        }

        return [];
    }

    private function dispatcher(): ?MilpaEventDispatcherInterface
    {
        $psr11 = $this->container->getContainer();
        if ($psr11->has(MilpaEventDispatcherInterface::class)) {
            $candidate = $this->container->get(MilpaEventDispatcherInterface::class);
            if ($candidate instanceof MilpaEventDispatcherInterface) {
                return $candidate;
            }
        }
        $kernel = $psr11->has(Kernel::class) ? $this->container->get(Kernel::class) : null;

        return $kernel instanceof Kernel ? AppKernel::dispatcherOf($kernel) : null;
    }
}
