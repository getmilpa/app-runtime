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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\KernelSupervisor;
use Milpa\AppRuntime\Console\ScreenHost;
use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\AppRuntime\Support\StderrLogger;
use Milpa\AppRuntime\Tui\AgentScreen;
use Milpa\Console\State\InspectableSections;
use Milpa\Console\Tui\ConsoleScreen;
use Milpa\Console\Tui\OperationsScreen;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\TestCase;

/** A screen on a terminal: one frame when there is none, the loop when a person is there, and what a stale one leaves. */
final class ScreenHostTest extends TestCase
{
    use OpensAConsole;

    /** The panel with its two sections, on its first one or on the one named. */
    private function panel(?string $section = null): ConsoleScreen
    {
        return new ConsoleScreen(new InspectableSections([new AShelf(new DIContainer())]), 90, 20, initialSection: $section);
    }

    private function chat(): AgentScreen
    {
        return new AgentScreen(static fn (string $prompt): array => ['ok' => true, 'answer' => $prompt]);
    }

    private function host(TypedTerminal $terminal, bool $interactive = true): ScreenHost
    {
        return new ScreenHost($this->house(), static fn (): TypedTerminal => $terminal, $interactive, $this->root . '/var/handoff');
    }

    public function testWithoutATerminalItPaintsOneFrameAndLeaves(): void
    {
        $terminal = new TypedTerminal();
        [$exit, $said] = $this->said(fn (): int => $this->host($terminal, false)->show($this->panel()));

        self::assertSame(0, $exit);
        self::assertStringContainsString('books', $said);
        self::assertSame('', $terminal->painted, 'nothing is painted on a terminal nobody is at');
        self::assertFalse($this->host($terminal, false)->interactive());
    }

    public function testTheSizeIsTheOneOfTheTerminal(): void
    {
        self::assertSame([90, 20], $this->host(new TypedTerminal())->size());
        [$width, $height] = (new ScreenHost($this->house()))->size();
        self::assertGreaterThan(0, $width);
        self::assertGreaterThan(0, $height);
    }

    public function testOnATerminalTheLoopRunsUntilThePersonLeavesAndTheNoticesGoToTheLogOfTheApp(): void
    {
        $before = [\ini_get('display_errors'), \ini_get('error_log')];
        $during = [];
        $taken = null;
        $terminal = new TypedTerminal([function () use (&$during, &$taken): void {
            $during = [\ini_get('display_errors'), \ini_get('error_log')];
            $taken = (new \ReflectionProperty(StderrLogger::class, 'pantallaTomada'))->getValue();
        }]);

        [$exit, $said] = $this->said(fn (): int => $this->host($terminal)->show($this->panel()));

        self::assertSame(0, $exit);
        self::assertSame('', $said, 'the screen is painted on its terminal and nowhere else');
        self::assertStringContainsString('books', $terminal->painted);
        self::assertSame(['0', $this->root . '/var/coa-tui.log'], $during);
        self::assertTrue($taken, 'whoever writes on purpose is told the screen is taken');
        self::assertSame($before, [\ini_get('display_errors'), \ini_get('error_log')], 'and everything is put back');
        self::assertFalse((new \ReflectionProperty(StderrLogger::class, 'pantallaTomada'))->getValue());
        self::assertFileDoesNotExist($this->root . '/var/handoff');
    }

    public function testTheNoticesArePutBackWhenTheScreenBreaks(): void
    {
        $before = [\ini_get('display_errors'), \ini_get('error_log')];
        try {
            $this->host(new TypedTerminal([static fn (): never => throw new \RuntimeException('the screen broke')]))->show($this->panel());
            self::fail('the screen was expected to break');
        } catch (\RuntimeException $e) {
            self::assertSame('the screen broke', $e->getMessage());
        }

        self::assertSame($before, [\ini_get('display_errors'), \ini_get('error_log')]);
        self::assertFalse((new \ReflectionProperty(StderrLogger::class, 'pantallaTomada'))->getValue());
    }

    /** Another process disables a plugin once the house was seen current; the screen has to notice by itself. */
    private function changedMeanwhile(): TypedTerminal
    {
        $quiet = static function (): void {
            usleep(30_000);
        };

        return new TypedTerminal([
            ...array_fill(0, 8, $quiet),
            fn () => file_put_contents($this->root . '/storage/plugins.json', '{"disabled": ["AShelf"]}'),
            ...array_fill(0, 60, $quiet),
        ], '');
    }

    public function testAStalePanelLeavesTheSectionItWasOn(): void
    {
        $definition = KernelDefinition::before($this->root);
        $exit = $this->host($this->changedMeanwhile())->show($this->panel('tools'), $definition);

        self::assertSame(KernelSupervisor::STALE, $exit);
        self::assertSame("tools\n" . KernelSupervisor::SETTLED, file_get_contents($this->root . '/var/handoff'));
    }

    public function testAStaleShellLeavesTheOperationThatHadTheFocus(): void
    {
        $shell = new OperationsScreen([$this->operation('a.read'), $this->operation('b.read')], new DIContainer(), 90, 20);
        $shell->loop()->focus('op:b.read');

        $exit = $this->host($this->changedMeanwhile())->show($shell, KernelDefinition::before($this->root));

        self::assertSame(KernelSupervisor::STALE, $exit);
        self::assertStringStartsWith("op:b.read\n", (string) file_get_contents($this->root . '/var/handoff'));
    }

    public function testAStaleChatLeavesWhatItSaysItWasShowing(): void
    {
        $host = $this->host($this->changedMeanwhile());
        $exit = $host->show($this->chat(), KernelDefinition::before($this->root), static fn (): string => 'the session and the draft');

        self::assertSame(KernelSupervisor::STALE, $exit);
        self::assertSame("the session and the draft\n" . KernelSupervisor::SETTLED, file_get_contents($this->root . '/var/handoff'));
        self::assertFalse($host->current(), 'and the kernel behind it is no longer the one the house would boot');
    }

    public function testAKernelNobodyWatchesIsTheCurrentOne(): void
    {
        self::assertTrue($this->host(new TypedTerminal())->current());
    }

    public function testASupervisedSurfaceStartsTheConsoleOfTheHouseWithoutAKernel(): void
    {
        $this->child('$n = count(file(__DIR__ . "/../var/argv.log")); if ($n < 2) { file_put_contents("php://fd/3", "tools\nsettled"); exit(75); } exit(0);');

        $exit = $this->host(new TypedTerminal())->supervise('panel', static fn (?string $shown): array => ['panel', (string) $shown], 'books');

        self::assertSame(0, $exit);
        self::assertSame([['panel', 'books', '--child'], ['panel', 'tools', '--child']], $this->started());
        self::assertNull($this->kernel, 'the process the person sees boots nothing');
    }
}
