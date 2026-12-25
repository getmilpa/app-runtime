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
use Milpa\AppRuntime\Support\PhpBinary;
use Milpa\AppRuntime\Support\StderrLogger;
use Milpa\AppRuntime\Tui\AgentScreen;
use Milpa\Console\Tui\ConsoleScreen;
use Milpa\Console\Tui\OperationsScreen;
use Milpa\Live\Contracts\Tui\TerminalInterface;
use Milpa\Live\Tui\StreamTerminal;

/**
 * Runs a screen on the terminal — or paints one frame and leaves, when there is no terminal.
 *
 * When the destination is not a terminal — a pipe, a redirect, CI — there is nothing to be interactive with. That is a
 * fact of the DESTINATION and whoever holds the stream knows it (ADR-0025): the screen does not find out, and that is
 * why it can be tested without one.
 */
final class ScreenHost
{
    /** The watch of the screen running now, when a supervisor started it — what a chat asks before it sends (0519). */
    private ?StaleWatchTerminal $watch = null;

    /** @var \Closure(): TerminalInterface */
    private readonly \Closure $terminal;

    /**
     * Hold the house and the terminal a screen runs on.
     *
     * @param \Closure(): TerminalInterface|null $terminal    how the terminal is opened; null is this process's own
     * @param bool|null                          $interactive whether a person is at it; null asks the standard input
     * @param string                             $handoff     where a stale child leaves what it was showing
     */
    public function __construct(
        private readonly ConsoleHouse $house,
        ?\Closure $terminal = null,
        private readonly ?bool $interactive = null,
        private readonly string $handoff = 'php://fd/3',
    ) {
        $this->terminal = $terminal ?? static fn (): TerminalInterface => new StreamTerminal('coa');
    }

    /** Whether a person is at the terminal. */
    public function interactive(): bool
    {
        return $this->interactive ?? (\function_exists('stream_isatty') && @stream_isatty(\STDIN));
    }

    /**
     * Hold the terminal while children with a kernel come and go behind it (greenhouse decisions/0507, 0519).
     *
     * A person keeps a screen open while a plugin is installed, disabled or promoted and a config is written, and the
     * kernel it booted saw none of it. So the process the person sees holds no kernel: a child does, and when it finds
     * itself stale a clean one opens where it was.
     *
     * @param \Closure(?string): list<string> $command the child's command, given what the last one was showing
     * @param \Closure(string): ?string|null  $held    what would be lost when the next child cannot boot
     */
    public function supervise(string $surface, \Closure $command, ?string $showing = null, ?\Closure $held = null): int
    {
        return KernelSupervisor::terminal(
            fn (?string $shown): array => [PhpBinary::path(), $this->house->script(), ...$command($shown), '--child'],
            $this->house->root,
            $showing,
            $surface,
            $held,
        );
    }

    /**
     * The width and the height of the terminal, or a reasonable size when there is none.
     *
     * @return array{0: int, 1: int}
     */
    public function size(): array
    {
        $terminal = ($this->terminal)();

        return [$terminal->columns(), $terminal->rows()];
    }

    /** Whether the kernel behind the running screen is still the one the house would boot now. */
    public function current(): bool
    {
        return $this->watch?->staleNow() === null;
    }

    /**
     * Show a screen until the person leaves it, or until its kernel goes stale.
     *
     * THE SCREEN BELONGS TO THE SCREEN, AND NOBODY ELSE WRITES ON IT. A TUI paints over the whole terminal, so ANY
     * foreign write destroys it: a warning of an operation, an `echo` a plugin forgot. It happened — a version mismatch
     * spat a stack trace over the conversation while the agent worked perfectly behind it. The notices are NOT lost:
     * they go to the app's log. What is turned off is the channel, not the fact, and only while the TUI runs.
     *
     * @param \Closure(): string|null $showing what a chat was showing, for the next process of it; null for the other screens
     */
    public function show(OperationsScreen|AgentScreen|ConsoleScreen $screen, ?KernelDefinition $definition = null, ?\Closure $showing = null): int
    {
        if (!$this->interactive()) {
            ConsoleOutput::line($screen->render());

            return 0;
        }

        $displayed = \ini_get('display_errors');
        \ini_set('display_errors', '0');
        $log = \ini_get('error_log');
        $own = $this->house->root . '/var/coa-tui.log';
        if (@is_dir(\dirname($own)) || @mkdir(\dirname($own), 0o775, true)) {
            \ini_set('error_log', $own);
        }
        // AND WHOEVER WRITES ON PURPOSE IS TOLD: `display_errors` governs only the notices PHP emits, and an explicit
        // `fwrite(STDERR)` goes over it. The logger of this app is exactly that.
        StderrLogger::pantallaTomada(true);

        try {
            return $this->loop($screen, $definition, $showing);
        } finally {
            StderrLogger::pantallaTomada(false);
            // Restored WHATEVER HAPPENS: notices left off after the TUI would turn a fix of a surface into a blindness
            // of the whole process.
            \ini_set('display_errors', $displayed === false ? '1' : $displayed);
            if ($log !== false) {
                \ini_set('error_log', $log);
            }
        }
    }

    /** The loop itself, so that the restorer above has a `finally` around it. */
    private function loop(OperationsScreen|AgentScreen|ConsoleScreen $screen, ?KernelDefinition $definition, ?\Closure $showing): int
    {
        $terminal = ($this->terminal)();
        $this->watch = $definition !== null ? new StaleWatchTerminal($terminal, $definition) : null;
        // WHAT TO PAINT WITH WITHOUT LEAVING THE LOOP: the agent's screen is synchronous, and while the agent works the
        // loop does not come round. Left identical for the seconds a turn takes, it cannot be told from a hung one.
        if ($screen instanceof AgentScreen) {
            $screen->paintOn($terminal);
        }
        $screen->loop()->runOn($this->watch ?? $terminal);
        if ($definition === null || $this->watch?->staleBecause() === null) {
            return 0;
        }

        // A stale child leaves with what it was showing, so its supervisor opens the next one there: the section of
        // the panel, the operation the shell had the focus on, the chat's session and what the person had typed —
        // and whether it was already sent and held (greenhouse decisions/0507, 0519).
        $definition->forgetCompiled();
        $shown = match (true) {
            $screen instanceof ConsoleScreen => $screen->currentSectionId(),
            $screen instanceof OperationsScreen => $screen->loop()->focusedId(),
            default => $showing === null ? '' : $showing(),
        };
        $delivery = @fopen($this->handoff, 'w');
        if (\is_resource($delivery)) {
            fwrite($delivery, $shown . "\n" . ($this->watch->settled() ? KernelSupervisor::SETTLED : ''));
            fclose($delivery);
        }

        return KernelSupervisor::STALE;
    }
}
