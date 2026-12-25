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

namespace Milpa\AppRuntime\Operations\Session;

use Milpa\AppRuntime\Identity\FirstHuman;
use Milpa\AppRuntime\Identity\ResidentSeat;
use Milpa\Command\InvocationContext;
use Milpa\ToolRuntime\Contracts\ToolContext;

/** The one-time invitations: a person's passkey, a resident's seat, and the key that takes that seat. */
final readonly class IdentityInvites
{
    /** Hold the house that keeps the invitations, the signature of the call and the judge of who decides. */
    public function __construct(private SessionHouse $house, private CallSignature $signature, private CallDecider $decider)
    {
    }

    /**
     * Mint an invitation vouched by the signer — or refuse (greenhouse decisions/0498).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function invite(array $input, ?InvocationContext $caller): array
    {
        $granted = $this->signature->granted();
        if ($granted === null || $granted->authorization->operation !== 'identity:invite') {
            return ['ok' => false, 'error' => 'an invitation is answered for by whoever signs it; re-run with --sign'];
        }
        // The signed arguments ARE the invitation: a signature over other scopes does not cover these.
        if (($granted->authorization->arguments['scopes'] ?? null) !== ($input['scopes'] ?? null)) {
            return ['ok' => false, 'error' => 'the granted signature does not cover inviting with THESE scopes — nothing was minted'];
        }
        if ($caller !== null && $caller->channel !== 'cli' && $caller->channel !== 'tui') {
            return ['ok' => false, 'error' => 'an invitation\'s secret is shown only at the terminal that signed it'];
        }
        $root = $this->house->kernel()?->root();
        if ($root === null) {
            return ['ok' => false, 'error' => 'this app has no root to keep an invitation in'];
        }
        $scopes = \is_array($input['scopes'] ?? null) ? CallInput::scopes($input['scopes']) : null;
        if ($scopes === []) {
            return ['ok' => false, 'error' => '`scopes` was given empty — an invitation that grants nothing admits nobody'];
        }

        return self::minted(static fn (): array => FirstHuman::invite($root, 'key:' . $granted->signer->fingerprint, $scopes));
    }

    /**
     * Mint a resident's seat invitation, vouched by the principal proven for THIS call — or refuse
     * (greenhouse decisions/0499).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function seat(array $input, ?ToolContext $authority): array
    {
        $label = CallInput::text($input, 'label');
        if ($label === '') {
            return ['ok' => false, 'error' => '`label` is required — the seat needs a name the person reading the panel recognizes'];
        }
        $fingerprint = CallInput::text($input, 'fingerprint');
        $call = ['label' => $label] + ($fingerprint === '' ? [] : ['fingerprint' => $fingerprint]);

        $voucher = $this->decider->of('identity:seat', $call, ResidentSeat::INTENT_SESSION, $input['assertion'] ?? null, $authority, 'minted');
        if (\is_array($voucher)) {
            return $voucher;
        }
        $root = $this->house->kernel()?->root();
        if ($root === null) {
            return ['ok' => false, 'error' => 'this app has no root to keep an invitation in'];
        }
        // One seat per name (greenhouse decisions/0536) — judged after WHO asks, so a caller the house does not admit
        // learns nothing about which names are taken.
        $held = ResidentSeat::holder($root, $label);
        if ($held !== null) {
            return ResidentSeat::nameTaken($label, $held);
        }

        return self::minted(static fn (): array => ResidentSeat::invite($root, $voucher, $label, $fingerprint === '' ? null : $fingerprint));
    }

    /**
     * Seat the key that signed this acceptance, with what its invitation promised — or refuse, having written nothing
     * (greenhouse decisions/0499).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function accept(array $input): array
    {
        $invite = CallInput::text($input, 'invite');
        if ($invite === '') {
            return ['ok' => false, 'error' => '`invite` is required — it is in the command identity:seat printed'];
        }
        $granted = $this->signature->covering(
            'identity:accept',
            ['invite' => $invite],
            'the key that takes the seat is the key that signs; re-run with --sign',
            'the granted signature does not cover accepting THIS invitation — nothing was seated',
        );
        if (\is_array($granted)) {
            return $granted;
        }
        $root = $this->house->kernel()?->root();

        return $root === null
            ? ['ok' => false, 'error' => 'this app has no root to seat a key in']
            : ResidentSeat::accept($root, $invite, $granted->signer->fingerprint);
    }

    /**
     * @param \Closure(): array<string, mixed> $mint
     *
     * @return array<string, mixed>
     */
    private static function minted(\Closure $mint): array
    {
        try {
            return ['ok' => true, ...$mint()];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was minted: ' . $e->getMessage()];
        }
    }
}
