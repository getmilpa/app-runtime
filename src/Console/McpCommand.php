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
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\AppRuntime\Readiness\ReadinessState;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\AppOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Support\PhpBinary;
use Milpa\Auth\AuthContext;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\McpServer\JsonRpcService;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * `coa mcp`: the house's operations over MCP on stdio — a supervisor that holds the pipe, and a child with the kernel.
 *
 * The standard output is the protocol, one JSON-RPC message per line; everything a person reads goes to the standard
 * error. The process the client started never boots a kernel ({@see KernelSupervisor}): `--child` is the one that does,
 * and it leaves with {@see KernelSupervisor::STALE} when what it read changed (greenhouse decisions/0507). It is a
 * command of the runtime and not a file the skeleton copied: a copied file never receives a fix.
 */
final class McpCommand
{
    /** @var array<string, true>|null the only tools this server lists and runs, or null when it offers every one */
    private ?array $offered = null;

    /**
     * Hold the house, the door of a call and the three streams of the protocol.
     *
     * @param string                                                                                $name   how this server signs what it says to a person
     * @param \Closure(array<string, mixed>, array<string, Operation>): (array<string, mixed>|null) $door   the answer of a `tools/call` the house answers itself, or null
     * @param resource                                                                              $in     what the client writes
     * @param resource                                                                              $out    the protocol
     * @param resource                                                                              $errors what a person reads
     */
    public function __construct(
        private readonly ConsoleHouse $house,
        private readonly string $name,
        private readonly \Closure $door,
        private $in = \STDIN,
        private $out = \STDOUT,
        private $errors = \STDERR,
    ) {
    }

    /**
     * Serve until the client closes.
     *
     * The MCP surface is opt-in: `milpa/mcp-server` does not ship with the app, and an app without it is whole. Asking
     * for its server is what fails: whoever started this reads the exit, and 0 would say that it served and finished.
     * The line it offers is the governed door — `composer require` lands the package and wires nothing (0241).
     *
     * Which operations it offers can be chosen ({@see McpSelection}). A choice that cannot be read is refused here,
     * before any child is started.
     *
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        if (!Capabilities::installed('mcp') || !class_exists(JsonRpcService::class)) {
            $this->say('MCP surface not enabled. Run: ' . Capabilities::enableCommand() . 'milpa/mcp-server --sign');

            return 1;
        }
        try {
            $selection = McpSelection::of(\array_slice($argv, 2), $this->house->root);
        } catch (\InvalidArgumentException $unreadable) {
            return $this->nothingServed($unreadable);
        }
        if (!\in_array('--child', $argv, true)) {
            $child = [PhpBinary::path(), $this->house->script(), 'mcp', '--child', ...$selection->flags];
            $this->say($this->name . 'MCP stdio server ready (close stdin to stop)');

            return (new KernelSupervisor(static fn (): array => $child, $this->house->root, $this->in, $this->out, $this->errors))->relay();
        }

        // A kernel that refuses to boot must not say so on the standard output, where the protocol is. It goes to the
        // standard error, where the supervisor reads the last line to tell the client why.
        try {
            return $this->child($selection);
        } catch (\Throwable $e) {
            $this->say('✗ ' . $e->getMessage());

            return 1;
        }
    }

    /** Boot the SAME kernel as `coa` and serve until the client closes or the house changes. */
    private function child(McpSelection $selection): int
    {
        $definition = KernelDefinition::before($this->house->root);
        $kernel = $this->house->kernel();
        $registry = $kernel->toolRegistry();
        if (!$registry instanceof ToolRegistry) {
            $this->say($this->name . 'no tool registry wired, exiting.');

            return 1;
        }
        // Everything the app declares, not only what the plugins booted.
        $all = Operations::all($kernel, $this->house->root);
        $registered = array_column($registry->getToolSummaries(), 'name');
        try {
            [$operations, $apart] = $selection->among($all, fn (): array => AppOperations::names($kernel, $this->house->root), $registered);
        } catch (\InvalidArgumentException $unoffered) {
            return $this->nothingServed($unoffered);
        }
        $dispatcher = AppKernel::dispatcherOf($kernel);
        (new McpProjector($dispatcher))->projectAll($operations, $registry, $kernel->container());
        $byTool = [];
        foreach ($operations as $operation) {
            $byTool[McpProjector::toolName($operation->name)] = $operation;
        }
        $identity = $this->house->identity();
        if (PresentedToken::declaresNoScopes($identity)) {
            // The client reads the judge's sentence call by call; whoever launched the server reads why, once, here.
            $this->say(PresentedToken::refusal($identity, $this->name . 'the token in ' . PresentedToken::ENV . ' verifies: every call that asks for a scope is refused.'));
        }
        if ($selection->narrows()) {
            $offered = array_diff(array_column($registry->getToolSummaries(), 'name'), array_diff($registered, $apart));
            $this->offered = array_fill_keys($offered, true);
            $everything = array_filter($all, static fn (Operation $operation): bool => $operation->supportsSurface('mcp'));
            $this->say($this->name . $selection->sentence(\count($offered), \count($everything) + \count($registered)));
        }
        $definition->takeInIncluded();

        return $this->serve($definition, new JsonRpcService($registry, $dispatcher), $byTool, $operations, $identity);
    }

    /**
     * Answer one line at a time, asking {@see KernelDefinition} twice per request.
     *
     * BEFORE: if another process changed the house, this child does not run the request — it leaves, and the supervisor
     * hands the same line to a clean child. AFTER: if the request itself changed the house (a promotion, a plugin
     * enabled, a config written), it has already answered; it leaves so the next request meets the kernel of now.
     *
     * @param array<string, Operation> $byTool
     * @param list<Operation>          $operations
     */
    private function serve(KernelDefinition $definition, JsonRpcService $service, array $byTool, array $operations, ?AuthContext $identity): int
    {
        while (($line = fgets($this->in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (($why = $definition->staleBecause()) !== null) {
                return $this->leave($definition, $why, 'before running a request');
            }

            $request = json_decode($line, true);
            if (!\is_array($request)) {
                $this->write(['jsonrpc' => '2.0', 'error' => ['code' => -32700, 'message' => 'Parse error'], 'id' => null]);
                continue;
            }
            /** @var array<string, mixed> $request */
            $answer = $this->answer($request, $service, $byTool, $operations, $identity);
            if ($answer !== null) {
                $this->write($answer);
            }

            if (($why = $definition->staleBecause()) !== null) {
                return $this->leave($definition, $why, 'after the request that changed it');
            }
        }

        return 0;
    }

    /**
     * The answer to one request, or null when it asks for none.
     *
     * @param array<string, mixed>     $request
     * @param array<string, Operation> $byTool
     * @param list<Operation>          $operations
     *
     * @return array<string, mixed>|null
     */
    private function answer(array $request, JsonRpcService $service, array $byTool, array $operations, ?AuthContext $identity): ?array
    {
        $method = $request['method'] ?? null;
        if ($method === 'ping') {
            // MCP's liveness check — and the supervisor's way to ask, in silence, whether this kernel is current.
            return \array_key_exists('id', $request) ? ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => new \stdClass()] : null;
        }

        $tool = $method === 'tools/call' ? $request['params']['name'] ?? null : null;
        if ($this->offered !== null && \is_string($tool) && !isset($this->offered[$tool])) {
            return \array_key_exists('id', $request) ? ['jsonrpc' => '2.0', 'id' => $request['id'], 'error' => ['code' => -32602, 'message' => 'Unknown tool: ' . $tool]] : null;
        }
        $answer = ($method === 'tools/call' ? ($this->door)($request, $byTool) : null)
            ?? $service->handle($request, self::caller((string) ($request['id'] ?? uniqid('mcp-', true)), $identity));
        if ($method === 'tools/list' && isset($answer['result']['tools'])) {
            $answer['result']['tools'] = $this->listed($answer['result']['tools'], $operations);
        }

        return $answer;
    }

    /**
     * The tools a client is listed: the ones chosen, each with whether it can work in this house now (greenhouse
     * decisions/0674).
     *
     * It travels in `_meta`, the place MCP leaves for what it does not define. And because most clients hand their model
     * the description and nothing else, one that is known not to work says why there too.
     *
     * @param list<array<string, mixed>> $tools
     * @param list<Operation>            $operations
     *
     * @return list<array<string, mixed>>
     */
    private function listed(array $tools, array $operations): array
    {
        $readiness = ReadinessChecks::in($this->house->container())->of($operations, $this->house->root)->named(McpProjector::toolName(...));
        $listed = [];
        foreach ($tools as $tool) {
            $name = (string) $tool['name'];
            if ($this->offered !== null && !isset($this->offered[$name])) {
                continue;
            }
            $of = $readiness->of($name);
            if ($of !== null) {
                $existingMeta = \is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
                $tool['_meta'] = array_merge(
                    $existingMeta,
                    ['milpa/availability' => $of->state->value] + ($of->missing === [] ? [] : ['milpa/missing' => $of->missing]),
                );
            }
            if ($of?->state === ReadinessState::Inoperative) {
                $tool['description'] .= \sprintf(' [%s: %s]', $of->state->value, implode('; ', array_column($of->missing, 'reason')));
            }
            $listed[] = $tool;
        }

        return $listed;
    }

    /** A choice of operations nobody can obey: said where a person reads, and no server. */
    private function nothingServed(\InvalidArgumentException $why): int
    {
        $this->say('✗ ' . $why->getMessage() . ' Nothing was served.');

        return 1;
    }

    /**
     * WHO CALLS OVER THIS PIPE (greenhouse decisions/0526): a token the house minted, presented in the environment the
     * client launched this server with, is its actor and its scopes — the channel's policy judges them. Without one,
     * `stdio` keeps its `*` for what changes nothing; what lasts is refused at the door.
     */
    private static function caller(string $id, ?AuthContext $identity): ToolContext
    {
        return $identity !== null
            ? ToolContext::stdio($id, $identity->actor->id ?? 'stdio', PresentedToken::scopes($identity, ['*']))
            : ToolContext::stdio($id);
    }

    /** A stale child leaves: it says why and lets the next process compile what changed. */
    private function leave(KernelDefinition $definition, string $why, string $when): int
    {
        $definition->forgetCompiled();
        $this->say($this->name . "the house changed ({$why}), {$when}: a clean process takes over");

        return KernelSupervisor::STALE;
    }

    /** @param array<string, mixed> $message */
    private function write(array $message): void
    {
        fwrite($this->out, json_encode($message, \JSON_UNESCAPED_SLASHES) . "\n");
        fflush($this->out);
    }

    private function say(string $line): void
    {
        fwrite($this->errors, $line . \PHP_EOL);
    }
}
