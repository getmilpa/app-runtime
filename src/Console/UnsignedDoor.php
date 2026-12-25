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

use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Console\Consent;
use Milpa\Console\Rendering\JsonCliRenderer;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\VerifiedSigner;

/**
 * The door of a surface that cannot sign a call — `coa chat`, `coa shell`, `coa mcp` (greenhouse decisions/0526).
 *
 * They used to run every call as `local-shell` (or `stdio`) with `*`: the terminal's default, which 0522 took away
 * from the terminal's own door and left standing here. The same rule now, read from the same declaration
 * ({@see UnsignedTerminal::refusalOver()}):
 *
 * - a token the house minted is presented → the call runs, as it runs at the terminal with one: the token's actor
 *   and scopes are what the operation's own code and the gates read ({@see PresentedToken}); a consent is still a
 *   signature over the call, and none travels here, so it is refused. AND THE DOOR ASKS WHAT THE TOKEN HOLDS
 *   ({@see CallAdmission::judge()}) where nothing behind it does: the shell's form and the chat call the handler
 *   themselves, and until v0.220.2 they asked only WHETHER a token was presented (greenhouse decisions/0616). Over
 *   `coa mcp` the server's registry judges the same token on every call, so the door leaves that verdict to it;
 * - the call continues a sequence whose receipt stands → it is cited through the terminal's runner, which re-verifies
 *   the receipt and runs it as its signer, or refuses — one judge, not two;
 * - it changes nothing that lasts → it runs as it always did;
 * - otherwise it is refused before it runs, with the terminal line that signs it.
 */
final readonly class UnsignedDoor
{
    /** Hold the house whose calls pass here and who signs for them at the terminal. */
    public function __construct(private ConsoleHouse $house, private ConsoleSigner $signer)
    {
    }

    /**
     * Run a call through the door, or refuse it.
     *
     * @param array<string, mixed>                  $input
     * @param \Closure(array<string, mixed>): mixed $run            runs the call as the surface always did
     * @param bool                                  $ownReceiptOnly cite only a receipt this very operation signed (`coa mcp`, 0546)
     * @param bool                                  $judgedAfter    what runs the call judges a presented token itself (`coa mcp`: the server's registry)
     *
     * @return mixed what the call returned, or the refusal as the `{ok: false, error, sign}` every surface already paints
     */
    public function through(string $surface, Operation $operation, array $input, \Closure $run, bool $ownReceiptOnly = false, bool $judgedAfter = false): mixed
    {
        $receipts = $this->house->receipts();
        $identity = $this->house->identity();
        // SCOPE BEFORE CONSENT, as at the terminal (greenhouse decisions/0314): a call the token may not make is told
        // so, never «sign it» — a signature does not widen a presented token.
        $admitted = $identity !== null && !$judgedAfter
            ? CallAdmission::judge($this->house->container(), CallAdmission::caller($identity), $operation, $input)
            : null;
        if ($admitted !== null && !$admitted->allowed) {
            return ['ok' => false, 'error' => PresentedToken::refusal($identity, (string) $admitted->reason)];
        }
        $consent = Consent::demanded($operation, $input);
        $refusal = $identity !== null && !$consent
            ? null
            : UnsignedTerminal::refusalOver($surface, $operation, $input, $identity !== null ? null : $receipts, $ownReceiptOnly);
        if ($refusal !== null) {
            return [
                'ok' => false,
                'error' => implode("\n", $refusal),
                'refused' => $consent ? 'consent' : 'unsigned',
                'sign' => UnsignedTerminal::signedLineOrNull($operation, $input),
            ];
        }

        return $identity === null && UnsignedTerminal::continuesASignedSequence($operation, $input, $receipts, $ownReceiptOnly)
            ? $this->cite($operation, $input)
            : $run($input);
    }

    /**
     * Runs a call that continues a signed sequence through the terminal's runner, which cites the standing receipt.
     *
     * The receipt is re-verified, bound to its sequence and judged against who its signer is TODAY by exactly one
     * judge — {@see CliRunner} — so a surface that cannot sign never carries a second copy of that judgment. The call
     * reaches the runner as the terminal would type it, and the result comes back as the JSON the runner prints.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function cite(Operation $operation, array $input): array
    {
        $lines = [];
        $exit = (new CliRunner(
            signer: $this->signer->signer(),
            renderer: new JsonCliRenderer(),
            verifier: $this->signer->verifier,
            callerAuthority: ToolContext::cli(),
            signerAuthority: fn (VerifiedSigner $signer): ?ToolContext => $this->signer->authority($signer, null),
            dispatcher: $this->house->kernel()->dispatcher(),
            receipts: $this->house->receipts(),
        ))->run($operation, self::typed($input), $this->house->container(), static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        // The runner says what it cited on a line of its own, and prints the result as ONE JSON document after it.
        $document = json_decode((string) end($lines), true);
        if (\is_array($document) && \is_array($document['result'] ?? null)) {
            return $document['result'];
        }

        return [
            'ok' => false,
            'error' => \is_array($document) && \is_string($document['error'] ?? null)
                ? $document['error']
                : implode("\n", array_filter($lines, static fn (string $line): bool => trim($line) !== '')),
            'exit' => $exit,
        ];
    }

    /**
     * A call's input as the terminal would type it.
     *
     * @param array<string, mixed> $input
     *
     * @return list<string>
     */
    private static function typed(array $input): array
    {
        $tokens = [];
        foreach ($input as $name => $value) {
            if ($value === null || $value === false) {
                continue;
            }
            $tokens[] = '--' . $name . ($value === true ? '' : '=' . (\is_scalar($value) ? (string) $value : (string) json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)));
        }

        return $tokens;
    }
}
