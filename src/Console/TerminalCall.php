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
use Milpa\AppRuntime\Standing\StandingOperations;
use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Console\McpProjector;
use Milpa\Console\Rendering\CliRenderer;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use Milpa\ToolRuntime\PolicyGate;

/** One operation, called by its name at the terminal: judged by the house before it asks for a signature, then run. */
final readonly class TerminalCall
{
    /** Hold the house the call runs in and who signs it. */
    public function __construct(private ConsoleHouse $house, private ConsoleSigner $signer)
    {
    }

    /**
     * Judge the call and run it, or print why it does not run.
     *
     * @param list<string>                   $typed  what followed the command's name
     * @param \Closure(\Closure(): int): int $during runs the call itself, holding what a person accepted for exactly this one
     */
    public function run(Operation $operation, array $typed, CliRenderer $renderer, \Closure $during): int
    {
        // The caller's declared scope is judged before this surface asks for a signature. Use the SAME scope verdict as
        // the agent door; consent remains CliRunner's concern (greenhouse decisions/0314). An absent/unverifiable token
        // keeps 0311's local default.
        $identity = $this->house->identity();
        $caller = CallAdmission::caller($identity);
        $scope = (new PolicyGate())->authorizeScopes($caller, McpProjector::toolName($operation->name), $operation->scopes);
        if (!$scope->allowed) {
            return ConsoleOutput::refused($renderer->presentError(PresentedToken::refusal($identity, (string) $scope->reason)));
        }

        $receipts = $this->house->receipts();
        [$tokens, $unheard] = RunnerInput::terminal($operation, StandingOperations::stopAsTyped($operation->name, $typed));
        if ($unheard !== null) {
            return ConsoleOutput::refused($renderer->presentError($unheard));
        }
        $container = $this->house->container();
        // The bearer of a token is asked the same one question as whoever signs ({@see ConsoleSigner::authority()}).
        // AND AN UNSIGNED CALL NEVER MAKES A LASTING CHANGE AS THE TERMINAL (greenhouse decisions/0522). With no
        // signature and no token, a call that changes something that lasts either continues a sequence whose receipt
        // stands — the runner cites it or refuses — or demands consent, or is refused here before anything runs.
        // Measured (evidence/1050): with the seat's receipt released, 21 build operations of the resident ran as
        // `local-shell`.
        $refusal = PluginAuthoringPolicy::closedTo($container, $this->house->root, $caller)
            ?? ($identity === null ? RunnerInput::unsignedRefusal($operation, $tokens, $receipts) : null);
        if ($refusal !== null) {
            return ConsoleOutput::refused($renderer->presentError($refusal));
        }
        $changed = RunnerInput::planRefusal($operation, $tokens, $container);
        if ($changed !== null) {
            return ConsoleOutput::refused($renderer->present($changed, false));
        }

        // Normalize the reason for a stop before signing the call (0615, D15).
        $tokens = StandingOperations::atATerminal($operation->name, $tokens);
        $runner = new CliRunner(
            signer: $this->signer->signer(),
            renderer: $renderer,
            verifier: $this->signer->verifier,
            callerAuthority: $caller,
            signerAuthority: fn (VerifiedSigner $signer): ?ToolContext => $this->signer->authority($signer, $identity, $operation, $tokens),
            // The kernel's dispatcher travels to the runner: without it, a listener that audits operations would see
            // them over MCP and not at the terminal.
            dispatcher: $this->house->kernel()->dispatcher(),
            receipts: $receipts,
        );

        return $during(static fn (): int => $runner->run($operation, $tokens, $container, ConsoleOutput::line(...)));
    }
}
