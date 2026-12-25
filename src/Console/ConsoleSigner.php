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

namespace Milpa\AppRuntime\Console;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\SignerAuthority;
use Milpa\AppRuntime\Policy\PolicyConfig;
use Milpa\Auth\AuthContext;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Console\OperationSigner;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\SignatureVerifier;
use Milpa\ToolRuntime\Identity\VerifiedSigner;

/** Who signs a call at this terminal, and what that signer may do in this house. */
final readonly class ConsoleSigner
{
    /**
     * Hold the house and the keys the host handed in.
     *
     * @param OperationSigner|null   $given    a signer of the host's own (a test, another host)
     * @param SignatureVerifier|null $verifier who verifies a signature; null is gpg
     */
    public function __construct(private ConsoleHouse $house, private ?OperationSigner $given, public ?SignatureVerifier $verifier)
    {
    }

    /**
     * Who signs a `--sign` here. A signer the host handed in stands (a test, another host). Otherwise, when a
     * CONTAINED house was given a host sign-socket (greenhouse decisions/0611 (b): the Desktop signs on the host and
     * the person approves each call there), the signing crosses to it through a {@see RemoteOperationSigner} and this
     * house holds no key; with no socket it is null, and the runner signs with gpg on this machine as before.
     */
    public function signer(): ?OperationSigner
    {
        if ($this->given !== null) {
            return $this->given;
        }
        $socket = getenv(RemoteOperationSigner::SIGN_SOCKET_ENV);

        return \is_string($socket) && $socket !== '' ? new RemoteOperationSigner($socket) : null;
    }

    /**
     * What a verified signer may do in this house — one judgment for every door of the terminal.
     *
     * The enrollment ledger and the policy file are read from disk, never from the kernel: the same judgment has to
     * hold when the kernel does not boot ({@see HouseRecovery}), and two copies of it would disagree the day it
     * matters.
     *
     * @param list<string> $tokens the call's own tokens, so that the house knows WHICH call of `$for` this is
     */
    public function authority(VerifiedSigner $signer, ?AuthContext $identity, ?Operation $for = null, array $tokens = []): ?ToolContext
    {
        $signed = (new SignerAuthority(
            new FileEnrollmentStore($this->house->root . '/storage/identity/enrollments.json'),
            PolicyConfig::load($this->house->root),
        ))->forSigner($signer);
        if ($signed === null && $identity === null) {
            return null;
        }

        $context = new ToolContext(
            principal: 'key:' . $signer->fingerprint,
            channel: 'cli',
            scopes: self::narrowed($signed->scopes ?? ['*'], PresentedToken::scopes($identity, ['*'])),
            extra: ['signer.fingerprint' => $signer->fingerprint],
        );

        // The recovery door of a house that does not boot names no operation: it has no kernel to ask.
        return $for === null ? $context : $this->forTheCall($context, $for, $tokens);
    }

    /**
     * A second credential cannot widen a presented token for delegated tools.
     *
     * @param array<string> $signed
     * @param array<string> $token
     *
     * @return array<string>
     */
    private static function narrowed(array $signed, array $token): array
    {
        return match (true) {
            \in_array('*', $token, true) => $signed,
            \in_array('*', $signed, true) => $token,
            default => array_values(array_intersect($token, $signed)),
        };
    }

    /**
     * What the house's policy adds to that signer for exactly this call.
     *
     * THIS PROCESS RUNS ONE OPERATION, and when a seat signs for a verb a capability of this house declares, what
     * decides is whether a person admitted it — not the word the verb declares, which the runner asks for first
     * (greenhouse decisions/0590). The house's own policy hands that call its words and then judges it; any other
     * policy in its place hands nothing.
     *
     * @param list<string> $tokens
     */
    private function forTheCall(ToolContext $context, Operation $for, array $tokens): ToolContext
    {
        $container = $this->house->container();
        // THE ONE QUESTION, where this door reads who is calling (greenhouse decisions/0615, the sixth review, 6-M4).
        $closed = PluginAuthoringPolicy::closedTo($container, $this->house->root, $context);
        if ($closed !== null) {
            throw new \RuntimeException($closed);
        }
        $policy = $container->has(CallPolicy::class) ? $container->get(CallPolicy::class) : null;
        if (!$policy instanceof PluginAuthoringPolicy) {
            return $context;
        }

        // A STANDING GRANT LENDS TO THE CALL IT NAMES, so the policy is told which call this process is about to make
        // (greenhouse decisions/0615, «Lo que la revisión encontró», 1): the same input the runner derives from the
        // same tokens. A call whose input cannot be derived runs nothing, and is lent nothing.
        try {
            $arguments = RunnerInput::of($for, $tokens);
        } catch (\Throwable) {
            $arguments = [];
        }
        $tool = McpProjector::toolName($for->name);
        $context = $policy->contextFor($context, $tool, $arguments);
        // A GRANT THAT DOES NOT STAND LENDS NOTHING, and the runner's gate would refuse this seat for the word it
        // lacks without a word about why. The house says it here, in the refusal the runner prints: the gate's own
        // sentence, then the judge's reason — and writes that refusal down.
        $refusal = $policy->refusalAtTheGate($context, $tool, $for->scopes, $arguments);
        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }

        return $context;
    }
}
