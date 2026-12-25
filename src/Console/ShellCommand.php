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

use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\Command\Operation;
use Milpa\Console\Tui\OperationsScreen;
use Milpa\Interfaces\Di\DIContainerInterface;

/** `coa shell`: every operation of the app on one screen, each behind the door of a surface that cannot sign. */
final readonly class ShellCommand
{
    /** Hold the house whose catalogue is shown and the screen's host. */
    public function __construct(private ConsoleHouse $house, private ScreenHost $host)
    {
    }

    /**
     * Open the shell: supervised when a person is at the terminal, on this process's own kernel when it is the child.
     *
     * @param list<string>                 $argv
     * @param \Closure(): OperationsScreen $screen the screen, built once the definition of its kernel was read
     */
    public function run(array $argv, \Closure $screen): int
    {
        $child = \in_array('--child', $argv, true);
        if (!$child && $this->host->interactive()) {
            return $this->host->supervise('shell', static fn (): array => ['shell']);
        }

        $definition = $child ? KernelDefinition::before($this->house->root) : null;
        $focus = $definition !== null ? KernelSupervisor::handedOver() : null;
        $shell = $screen();
        $definition?->takeInIncluded();
        // Only an operation this kernel still offers: one that left with its plugin is not a place to reopen on.
        foreach ($shell->operations() as $operation) {
            if ('op:' . $operation->name === $focus) {
                $shell->loop()->focus($focus);
            }
        }

        return $this->host->show($shell, $definition);
    }

    /**
     * The screen over a catalogue.
     *
     * The form runs with the session's presented-token context, exactly as the terminal builds it, so the authoring
     * policy confines a FINITE principal instead of falling to the local wildcard and running `test`/`make` IN THE
     * HOUSE (greenhouse CH, hueco C). With no token this is the local wildcard; with one, its actor and scopes.
     *
     * @param list<Operation> $operations
     */
    public function screen(array $operations): OperationsScreen
    {
        return new OperationsScreen(
            $operations,
            $this->house->container(),
            ...$this->host->size(),
            dispatcher: $this->house->kernel()->dispatcher(),
            authority: CallAdmission::caller($this->house->identity()),
        );
    }

    /**
     * A catalogue with a door in front of every handler (greenhouse decisions/0526).
     *
     * The shell's form calls the handler itself ({@see \Milpa\Console\Tui\OperationScreen}), so the door stands in
     * front of the handler: the same operation, the same declaration, a handler that asks first. What the form already
     * refuses — a call that demands consent — never reaches it.
     *
     * @param list<Operation>                                                                         $operations
     * @param \Closure(Operation, array<string, mixed>, \Closure(array<string, mixed>): mixed): mixed $door
     *
     * @return list<Operation>
     */
    public static function behind(array $operations, DIContainerInterface $container, \Closure $door): array
    {
        return array_map(static function (Operation $operation) use ($container, $door): Operation {
            $inner = self::callable($operation, $container);

            return UnsignedTerminal::withHandler(
                $operation,
                static fn (array $input, mixed ...$rest): mixed => $door($operation, $input, static fn (array $e): mixed => $inner($e, ...$rest)),
            );
        }, $operations);
    }

    /** A handler is a callable or a [service, method] pair the container resolves — the two shapes the runner invokes. */
    private static function callable(Operation $operation, DIContainerInterface $container): callable
    {
        $handler = $operation->handler;

        return \is_callable($handler) ? $handler : static function (mixed ...$arguments) use ($handler, $container, $operation): mixed {
            [$class, $method] = $handler;
            $instance = $container->get($class);
            if (!\is_object($instance)) {
                throw new \RuntimeException("operation '{$operation->name}': its handler did not resolve to an object.");
            }

            return $instance->{$method}(...$arguments);
        };
    }
}
