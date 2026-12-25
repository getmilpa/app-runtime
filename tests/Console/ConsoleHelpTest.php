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

use Milpa\AppRuntime\Console\ConsoleHelp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the terminal says about its commands: all of them, the ones near a name, and the one that is missing. */
final class ConsoleHelpTest extends TestCase
{
    use OpensAConsole;

    public function testTheListIsDerivedAndSaysWhatDemandsASignature(): void
    {
        $help = new ConsoleHelp($this->house($this->operation('shelf.put', lasting: true, confirmed: true), $this->operation('book_read'), $this->operation('a.b')));

        [$exit, $said] = $this->said($help->all(...));

        self::assertSame(0, $exit);
        self::assertStringContainsString("They read:\n  a:b        What a.b does.\n  book:read  What book_read does.\n\nThey change something:\n  shelf:put  What shelf.put does.  [firma]\n\n  Also:\n", $said);
        self::assertStringContainsString('    chat [<session>] The agent, in a session that outlives the process', $said);
    }

    public function testAHouseThatChangesNothingHasNoSuchHeading(): void
    {
        [, $said] = $this->said((new ConsoleHelp($this->house($this->operation('book.read'))))->all(...));

        self::assertStringNotContainsString('They change something', $said);
    }

    public function testWhatIsMissingIsSaidWithTheCommandThatSwitchesItOn(): void
    {
        [$exit, $said] = $this->said(static fn (): int => ConsoleHelp::missing('`x` needs y.', 'php bin/coa capabilities:enable y'));

        self::assertSame(1, $exit);
        self::assertSame("  `x` needs y.\n\n    php bin/coa capabilities:enable y\n\n  `php bin/coa capabilities` lists everything this app can switch on.\n", $said);
    }

    /** @param list<string> $offered */
    #[DataProvider('names')]
    public function testANameThatIsNoCommandIsAnsweredWithTheOnesNearIt(string $typed, string $heading, array $offered): void
    {
        $help = new ConsoleHelp($this->house($this->operation('shelf.put', lasting: true), $this->operation('shelf.read'), $this->operation('book.read'), $this->operation('ab')));

        [$exit, $said] = $this->said(static fn (): int => $help->unknown($typed, false));

        self::assertSame(1, $exit, 'a name that is not there leaves a failing status');
        self::assertStringStartsWith("✗ no such command «{$typed}»\n\n{$heading}:\n", $said);
        preg_match_all('/^  (\S+)  /m', $said, $rows);
        self::assertSame($offered, $rows[1]);
        self::assertStringEndsWith("  `coa` alone lists every command.\n", $said);
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function names(): iterable
    {
        yield 'a group' => ['shelf', '«shelf» is a group of commands, not one — it has', ['shelf:put', 'shelf:read']];
        yield 'a group, with its colon' => ['shelf:', '«shelf» is a group of commands, not one — it has', ['shelf:put', 'shelf:read']];
        yield 'a beginning' => ['boo', 'these begin with «boo»', ['book:read']];
        yield 'a slip in the verb' => ['shelf:raed', 'did you mean', ['shelf:read']];
        yield 'a slip in the group' => ['shef', 'did you mean', ['shelf:put', 'shelf:read']];
        yield 'what is no operation' => ['CHAT', 'did you mean', ['chat']];
        yield 'a short name reaches one letter away' => ['ax', 'did you mean', ['ab']];
    }

    public function testOfTwoGroupsNearANameTheNearestIsOffered(): void
    {
        $help = new ConsoleHelp($this->house($this->operation('workshep.read'), $this->operation('workshop.read')));

        [, $said] = $this->said(static fn (): int => $help->unknown('workshoq', false));

        self::assertStringContainsString("did you mean:\n  workshop:read  What workshop.read does.\n\n", $said);
        self::assertStringNotContainsString('workshep', $said);
    }

    public function testANameThatResemblesNothingAndAProgramGetTheWholeCatalogue(): void
    {
        $help = new ConsoleHelp($this->house($this->operation('shelf.put', lasting: true)));

        foreach ([['zzzzzzzz', false], [':', false], ['xyz', false], ['shelf', true]] as [$typed, $json]) {
            [$exit, $said] = $this->said(static fn (): int => $help->unknown($typed, $json));

            self::assertSame(1, $exit);
            self::assertStringContainsString('coa — the runtime of this app.', $said, $typed);
            self::assertStringNotContainsString('did you mean', $said);
        }
    }
}
