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

use Milpa\Agent\PendingQuestion;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\AppRuntime\Console\ChatCommand;
use Milpa\AppRuntime\Console\ChatHandoff;
use Milpa\AppRuntime\Console\KernelSupervisor;
use Milpa\AppRuntime\Console\PanelCommand;
use Milpa\AppRuntime\Console\ScreenHost;
use Milpa\AppRuntime\Console\ShellCommand;
use Milpa\Command\Operation;
use Milpa\Console\Tui\OperationsScreen;
use PHPUnit\Framework\TestCase;

/** `coa panel`, `coa shell` and `coa chat`: what each one opens, on a terminal and without one. */
final class TheScreensOpenOnThisHouseTest extends TestCase
{
    use OpensAConsole;

    /** @var list<array{string, array<string, mixed>}> */
    private array $ran = [];

    private function host(?TypedTerminal $terminal, Operation ...$operations): ScreenHost
    {
        return new ScreenHost($this->house(...$operations), static fn (): TypedTerminal => $terminal ?? new TypedTerminal(), $terminal !== null, $this->root . '/var/handoff');
    }

    // ── coa panel ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function testThePanelIsOneDocumentForAProgram(): void
    {
        $this->boots(AShelf::class);

        [$exit, $said] = $this->said(fn (): int => (new PanelCommand($this->house(), $this->host(new TypedTerminal())))->run(['coa', 'panel', '--json']));

        self::assertSame(0, $exit);
        self::assertSame('{"sections":[{"id":"books","title":"books","state":{"lent":3,"path":"a/ñ"}},{"id":"tools","title":"tools","state":{"broken":1}}]}' . "\n", $said);
        self::assertSame([], $this->started(), 'a program starts no child');
    }

    public function testThePanelOpensOnTheSectionNamed(): void
    {
        $this->boots(AShelf::class);
        $panel = new PanelCommand($this->house(), $this->host(null));

        [, $first] = $this->said(static fn (): int => $panel->run(['coa', 'panel']));
        [$exit, $named] = $this->said(static fn (): int => $panel->run(['coa', 'panel', 'tools']));

        self::assertSame(0, $exit);
        self::assertStringContainsString('lent', $first);
        self::assertStringContainsString('broken', $named);
        self::assertStringNotContainsString('lent', $named);
    }

    public function testOnATerminalThePanelIsHeldByASupervisorOnTheSectionAsked(): void
    {
        $this->child();
        $panel = new PanelCommand($this->house(), $this->host(new TypedTerminal()));

        self::assertSame(0, $panel->run(['coa', 'panel', 'tools']));
        self::assertSame(0, $panel->run(['coa', 'panel']));
        self::assertSame(0, $panel->run(['coa', 'panel', '--raro']));

        self::assertSame([['panel', 'tools', '--child'], ['panel', '--child'], ['panel', '--child']], $this->started());
        self::assertNull($this->kernel);
    }

    public function testTheChildOfThePanelRunsTheScreenItself(): void
    {
        $this->boots(AShelf::class);
        $terminal = new TypedTerminal();

        self::assertSame(0, (new PanelCommand($this->house(), $this->host($terminal)))->run(['coa', 'panel', 'tools', '--child']));

        self::assertStringContainsString('broken', $terminal->painted);
        self::assertSame([], $this->started());
    }

    // ── coa shell ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function testOnATerminalTheShellIsHeldByASupervisor(): void
    {
        $this->child();

        $exit = (new ShellCommand($this->house(), $this->host(new TypedTerminal())))->run(['coa', 'shell'], static fn (): never => throw new \LogicException('the supervisor builds no screen'));

        self::assertSame(0, $exit);
        self::assertSame([['shell', '--child']], $this->started());
    }

    public function testTheChildOfTheShellReopensOnTheOperationThatHadTheFocusWhenItIsStillOffered(): void
    {
        $operations = [$this->operation('a.read'), $this->operation('b.read')];
        $shell = new ShellCommand($this->house(...$operations), $this->host(new TypedTerminal(), ...$operations));
        foreach (['op:b.read' => 'op:b.read', 'op:gone' => 'op:a.read'] as $left => $focused) {
            $screen = $shell->screen($operations);
            putenv(KernelSupervisor::HANDOFF . '=' . $left);

            self::assertSame(0, $shell->run(['coa', 'shell', '--child'], static fn (): OperationsScreen => $screen));
            self::assertSame($focused, $screen->loop()->focusedId());
            self::assertFalse(getenv(KernelSupervisor::HANDOFF), 'what was handed over is read once');
        }
    }

    public function testWithoutATerminalTheShellPaintsItsOperations(): void
    {
        $operations = [$this->operation('a.read')];
        $shell = new ShellCommand($this->house(...$operations), $this->host(null, ...$operations));

        [$exit, $said] = $this->said(static fn (): int => $shell->run(['coa', 'shell'], static fn (): OperationsScreen => $shell->screen($operations)));

        self::assertSame(0, $exit);
        self::assertStringContainsString('a.read', $said);
    }

    public function testWhatTheScreenRunsPassesTheDoorWithItsInput(): void
    {
        $asked = [];
        [$behind] = ShellCommand::behind([$this->operation('shelf.read')], $this->house()->container(), static function (Operation $operation, array $input, \Closure $run) use (&$asked): mixed {
            $asked[] = [$operation->name, $input];

            return $run($input + ['seen' => true]);
        });
        self::assertIsCallable($behind->handler);

        self::assertSame(['ok' => true, 'ran' => 'shelf.read', 'in' => ['a' => 1, 'seen' => true]], ($behind->handler)(['a' => 1]));
        self::assertSame([['shelf.read', ['a' => 1]]], $asked);
    }

    public function testAHandlerThatDoesNotResolveToAnObjectIsSaidByTheNameOfItsOperation(): void
    {
        $container = $this->createMock(\Milpa\Interfaces\Di\DIContainerInterface::class);
        $container->method('get')->willReturn('not an object');
        $operation = new Operation(name: 'shelf.read', description: 'd', handler: [AShelf::class, 'install']);
        [$behind] = ShellCommand::behind([$operation], $container, static fn (Operation $o, array $input, \Closure $run): mixed => $run($input));

        $this->expectExceptionMessage("operation 'shelf.read': its handler did not resolve to an object.");
        self::assertIsCallable($behind->handler);
        ($behind->handler)([]);
    }

    // ── coa chat ─────────────────────────────────────────────────────────────────────────────────────────────────────

    private function chat(ScreenHost $host, ?string $last = null): ChatCommand
    {
        return new ChatCommand($this->house($this->operation('a.read')), $host, static fn (): ?string => $last, static fn (): array => [], function (string $operation, array $input): array {
            $this->ran[] = [$operation, $input];

            return ['ok' => true, 'answer' => 'the shelf is fixed', 'steps' => 1, 'tools' => 0];
        });
    }

    public function testWithoutATerminalTheChatPaintsTheSessionNamed(): void
    {
        $this->sessions?->start('shelf', 'fix the shelf');
        $this->sessions?->recordTurn('shelf', 'user', 'is it level?');

        [$exit, $said] = $this->said(fn (): int => $this->chat($this->host(null))->run(['coa', 'chat', 'shelf']));

        self::assertSame(0, $exit);
        self::assertStringContainsString('fix the shelf', $said);
        self::assertStringContainsString('is it level?', $said);
        self::assertSame([90], array_values(array_unique(array_map(static fn (string $line): int => mb_strlen((string) preg_replace('/\e\[[0-9;]*m/', '', $line)), explode("\n", rtrim($said, "\n"))))), 'and it fills the width of its terminal');
        self::assertTrue($this->house()->container()->has(SurfaceBroadcaster::class), 'and the screen hears what the agent does while it does it');
    }

    public function testTheChatContinuesTheLastSessionOnlyWhenAsked(): void
    {
        $this->sessions?->start('older', 'the older goal');

        [, $continued] = $this->said(fn (): int => $this->chat($this->host(null), 'older')->run(['coa', 'chat', '--continue']));
        $this->kernel = null;
        [, $fresh] = $this->said(fn (): int => $this->chat($this->host(null), 'older')->run(['coa', 'chat']));

        self::assertMatchesRegularExpression('/older +\(retomada\)/', $continued);
        self::assertStringNotContainsString('older', $fresh);
        self::assertMatchesRegularExpression('/chat-\d{4}-[0-9a-f]{4}/', $fresh);
    }

    public function testOnATerminalTheChatIsHeldByASupervisorThatReopensItsSession(): void
    {
        $handed = (new ChatHandoff('shelf', 'half a sentence'))->encode();
        $this->child('$n = count(file(__DIR__ . "/../var/argv.log")); if ($n < 2) { file_put_contents("php://fd/3", ' . var_export($handed . "\nsettled", true) . '); exit(75); } exit(0);');

        self::assertSame(0, $this->chat($this->host(new TypedTerminal()))->run(['coa', 'chat', '--continue']));

        self::assertSame([['chat', '--continue', '--child'], ['chat', 'shelf', '--child']], $this->started());
        self::assertNull($this->kernel);
    }

    public function testTheChildOfTheChatSendsWhatTheLastProcessHeld(): void
    {
        $this->sessions?->start('shelf', 'fix the shelf');
        putenv(KernelSupervisor::HANDOFF . '=' . (new ChatHandoff('shelf', 'level it', true))->encode());
        $terminal = new TypedTerminal(['', '', '']);

        self::assertSame(0, $this->chat($this->host($terminal))->run(['coa', 'chat', 'shelf', '--child']));

        self::assertSame([['agent', ['prompt' => 'level it', 'session' => 'shelf']]], $this->ran);
        self::assertStringContainsString('the shelf is fixed', $terminal->painted);
    }

    public function testAStaleChatLeavesItsSessionAndTheDraft(): void
    {
        $this->sessions?->start('shelf', 'fix the shelf');
        $quiet = static function (): void {
            usleep(30_000);
        };
        $terminal = new TypedTerminal(['h', 'i', $quiet, fn () => file_put_contents($this->root . '/storage/plugins.json', '{"disabled": ["AShelf"]}'), ...array_fill(0, 60, $quiet)], '');

        self::assertSame(KernelSupervisor::STALE, $this->chat($this->host($terminal))->run(['coa', 'chat', 'shelf', '--child']));

        $handed = ChatHandoff::decode(explode("\n", (string) file_get_contents($this->root . '/var/handoff'))[0]);
        self::assertSame(['shelf', 'hi', false, false], [$handed?->session, $handed?->draft, $handed?->send, $handed?->counter]);
        self::assertSame([], $this->ran);
    }

    /** The clock asks every half second; what the person sends inside it is asked about at that moment. */
    public function testWhatIsSentOnAHouseThatJustChangedIsHeldForTheNextProcess(): void
    {
        $this->sessions?->start('shelf', 'fix the shelf');
        $terminal = new TypedTerminal(['h', 'i', fn () => file_put_contents($this->root . '/storage/plugins.json', '{"disabled": ["AShelf"]}'), "\r"], '');

        self::assertSame(KernelSupervisor::STALE, $this->chat($this->host($terminal))->run(['coa', 'chat', 'shelf', '--child']));

        self::assertSame([], $this->ran, 'it never ran on the kernel that is no longer the one of the house');
        $handed = ChatHandoff::decode(explode("\n", (string) file_get_contents($this->root . '/var/handoff'))[0]);
        self::assertSame(['hi', true], [$handed?->draft, $handed?->send]);
    }

    /** In a process of its own: the supervisor speaks on the standard error. */
    public function testAChatWhoseHouseNoLongerStartsSaysWhatItWasHolding(): void
    {
        $handed = (new ChatHandoff('shelf', 'level the third one', true))->encode();
        $this->child('$n = count(file(__DIR__ . "/../var/argv.log")); if ($n < 2) { file_put_contents("php://fd/3", ' . var_export($handed . "\nsettled", true) . '); exit(75); } exit(1);');
        file_put_contents($this->root . '/var/chat.php', '<?php require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
$never = static fn (): never => throw new \LogicException("the supervisor asks the house nothing");
$house = new \Milpa\AppRuntime\Console\ConsoleHouse(' . var_export($this->root, true) . ', $never, $never, $never);
exit((new \Milpa\AppRuntime\Console\ChatCommand($house, new \Milpa\AppRuntime\Console\ScreenHost($house, interactive: true), $never, $never, $never))->run(["coa", "chat"]));');

        exec(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg($this->root . '/var/chat.php') . ' 2>&1 < /dev/null', $said, $exit);

        self::assertSame(1, $exit);
        self::assertStringContainsString('✗ the house did not start (exit 1); the chat closed.', implode("\n", $said));
        self::assertContains('Not sent — it never ran: level the third one', $said);
    }

    public function testTheChatAnswersTheOpenQuestionOfItsSession(): void
    {
        $this->sessions?->start('shelf', 'fix the shelf');
        $this->sessions?->ask('shelf', new PendingQuestion('q-1', 'May I?', ['yes', 'no']));

        self::assertSame(0, $this->chat($this->host(new TypedTerminal(['', "\r"])))->run(['coa', 'chat', 'shelf', '--child']));

        self::assertSame([['agent:answer', ['session' => 'shelf', 'answer' => 'yes', 'question' => 'q-1']]], $this->ran);
    }
}
