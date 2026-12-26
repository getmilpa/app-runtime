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
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Console\McpProjector;
use Milpa\Console\OperationBoundary;
use Milpa\Console\Rendering\JsonCliRenderer;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Container\DIContainer;
use Milpa\Plugin\Contracts\AppRoot;
use Milpa\Plugin\Contracts\PluginRegistryInterface;
use Milpa\Plugin\Operations\PluginOperations;
use Milpa\Plugin\Registry\FilePluginRegistry;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use Milpa\ToolRuntime\PolicyGate;

/**
 * `sandbox:undo` and `plugins:disable-unsafe` for a house that does not boot — the ways back that used to exist only by hand.
 *
 * Measured in greenhouse evidence/1038 (n5): a promotion registered a plugin whose class misses an interface method, and
 * `coa sandbox:undo` booted that same house and died of the same compile fatal. The pre-image (decisions/0069) was there,
 * and only a person with a shell and the know-how could put it back; on the published train the same happened to
 * `plugins:disable-unsafe` (evidence/1036, R1). A fatal cannot be caught; it can be avoided: this path boots nothing of
 * the app — it reads `vendor/`, `var/trials/`, `storage/` and the identity files, and `config/plugins.php` only as a list
 * of names.
 *
 * THE SAME AUTHORITY, NEVER A WIDER ONE (greenhouse decisions/0506). The call goes through the same {@see CliRunner} as
 * always: the consent gate asks for `--sign`, the signer is judged by the same enrollment ledger and policy file
 * ({@see ConsoleSigner::authority()}), and the house's own boundary ({@see PluginAuthoringPolicy}) judges the write set
 * of the undo — the same checks, from the same files. What is NOT here is refused rather than skipped: a presented
 * `MILPA_TOKEN` is judged by the token store a plugin registers, which lives in the kernel that does not boot — so it is
 * refused, never read as «no token» (that would widen a narrow token to the terminal's wildcard). And a signed sequence
 * is not continued from its receipt: every call here signs.
 */
final readonly class HouseRecovery
{
    /** The recovery doors that run when the house does not boot (greenhouse decisions/0506) — nothing else does. */
    private const DOORS = ['sandbox:undo', 'plugins:disable-unsafe'];

    /** Hold where the app lives, who signs here and who asks a fresh process whether the house boots. */
    public function __construct(private string $root, private ConsoleSigner $signer, private BootProbe $probe)
    {
    }

    /**
     * Run a recovery door when the house does not boot; null when this is no such command, or when the house boots.
     *
     * A fatal is not caught: it is asked for BEFORE, in a process of its own. If the house boots, nothing changes.
     *
     * @param list<string> $argv tokens after the command name
     */
    public function attempt(string $command, array $argv): ?int
    {
        $why = \in_array($command, self::DOORS, true) ? $this->probe->whyNot($this->root) : null;

        return $why === null ? null : $this->recover($command, $argv, $why);
    }

    /** @param list<string> $argv */
    private function recover(string $command, array $argv, string $why): int
    {
        ConsoleOutput::line('✗ The house does not boot: ' . $why);
        ConsoleOutput::line('  Recovering without booting it: only ' . $command . ' runs here, under the same signature, scope and write-set checks.');

        $token = getenv(PresentedToken::ENV);
        if (\is_string($token) && trim($token) !== '') {
            return ConsoleOutput::refused([
                '✗ ' . PresentedToken::ENV . ' is presented, and a token is judged by the token store the house registers when it boots — it does not boot.',
                '  Nothing ran. Unset ' . PresentedToken::ENV . ' and sign the call with --sign.',
            ]);
        }

        $container = $this->container();
        foreach ($this->operations($container) as $operation) {
            if (CommandName::of($operation->name) === $command) {
                return $this->call($operation, $argv, $container);
            }
        }

        return ConsoleOutput::refused(['✗ ' . $command . ' cannot be offered without the kernel on this install.']);
    }

    /** @param list<string> $argv */
    private function call(Operation $operation, array $argv, DIContainer $container): int
    {
        $renderer = \in_array('--json', $argv, true) ? new JsonCliRenderer() : new PlainTextCliRenderer();
        $caller = ToolContext::cli();
        // The same scope check the ordinary door runs before the runner (`plugins:disable-unsafe` declares
        // `plugins:write`); with no token here, the local shell's default is what it judges.
        $scope = (new PolicyGate())->authorizeScopes($caller, McpProjector::toolName($operation->name), $operation->scopes);
        if (!$scope->allowed) {
            return ConsoleOutput::refused($renderer->presentError((string) $scope->reason));
        }
        // THE SAME RULE FOR AN UNSIGNED CALL AS THE ORDINARY DOOR (greenhouse decisions/0522): a lasting change is never
        // made as the terminal. No receipt is cited here: every call signs.
        [$tokens, $unheard] = RunnerInput::terminal($operation, $argv);
        $refusal = $unheard ?? RunnerInput::unsignedRefusal($operation, $tokens, null);
        if ($refusal !== null) {
            return ConsoleOutput::refused($renderer->presentError($refusal));
        }
        $exit = (new CliRunner(
            signer: $this->signer->signer(),
            renderer: $renderer,
            callerAuthority: $caller,
            verifier: $this->signer->verifier,
            signerAuthority: fn (VerifiedSigner $signer): ?ToolContext => $this->signer->authority($signer, null),
        ))->run($operation, $tokens, $container, ConsoleOutput::line(...));

        if ($exit === 0) {
            $after = $this->probe->whyNot($this->root);
            ConsoleOutput::line($after === null ? '✓ The house boots again.' : '✗ The house still does not boot: ' . $after);
        }

        return $exit;
    }

    /** A container with where the app lives and the house's own boundary, and nothing the app wrote. */
    private function container(): DIContainer
    {
        $policy = new PluginAuthoringPolicy($this->root);
        $container = new DIContainer();
        $container->registerService(AppRoot::class, new AppRoot($this->root));
        $container->registerService(CallPolicy::class, $policy);
        $container->registerService(OperationBoundary::class, $policy);

        return $container;
    }

    /**
     * The recovery operations, built from disk alone: the trial doors and the plugin registry's own file.
     *
     * `plugins.disable-unsafe` is milpa/plugin's, over the same `storage/plugins.json` the boot reads
     * (`ActivePlugins::wire`). A declared class whose file does not even compile would take this process down when its
     * metadata is read; that shape is `sandbox:undo`'s, which reads no app code.
     *
     * @return list<Operation>
     */
    private function operations(DIContainer $container): array
    {
        $operations = (new TrialOperations($container, null, $this->root, null))->operations();
        if (!class_exists(PluginOperations::class)) {
            return $operations;
        }
        $registry = new FilePluginRegistry($this->root . '/storage/plugins.json');
        $container->registerService(PluginRegistryInterface::class, $registry);
        // The way back boots in a copy first too, as recovery (greenhouse decisions/0515): never refused because this
        // house does not boot, only when it would break one that does.
        $witness = new HouseBootWitness($this->root);
        foreach ((new PluginOperations($registry, null, $this->declared(), null, $this->root, null, $witness))->operations() as $operation) {
            if ($operation->name === 'plugins.disable-unsafe') {
                $operations[] = $operation;
            }
        }

        return $operations;
    }

    /**
     * The plugins the house declares — and none when that very file is what broke: the door is still offered, and the
     * operation, which reads the file again, says what broke in it.
     *
     * @return list<class-string>
     */
    private function declared(): array
    {
        try {
            $read = is_file($this->root . '/config/plugins.php') ? require $this->root . '/config/plugins.php' : [];
        } catch (\Throwable) {
            return [];
        }

        /** @var list<class-string> */
        return \is_array($read) ? array_values(array_filter($read, 'is_string')) : [];
    }
}
