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
use Milpa\AppRuntime\Console\ChatSessions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which session a chat opens on, and the ones a person can pick. */
final class ChatSessionsTest extends TestCase
{
    use OpensAConsole;

    #[DataProvider('asks')]
    public function testAChatIsANewSessionUnlessThePersonSaysOtherwise(string $asked, ?string $last, string $opened): void
    {
        self::assertMatchesRegularExpression($opened, ChatSessions::opened($asked, static fn (): ?string => $last));
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function asks(): iterable
    {
        $new = '/\Achat-\d{4}-[0-9a-f]{4}\z/';
        yield 'nothing' => ['', 'old', $new];
        yield 'a flag it does not know' => ['--raro', 'old', $new];
        yield 'the last one' => ['--continue', 'old', '/\Aold\z/'];
        yield 'the last one, short' => ['-c', 'old', '/\Aold\z/'];
        yield 'the last one of a house with none' => ['--continue', null, $new];
        yield 'by its name' => ['shelf', 'old', '/\Ashelf\z/'];
    }

    public function testTheLastSessionIsTheOneOfTheMostRecentTurnAndNeverAChild(): void
    {
        $sessions = new ChatSessions($this->house());
        self::assertNull($sessions->last());
        self::assertSame([], $sessions->choices());

        $this->sessions?->start('older', 'fix the shelf');
        $this->sessions?->start('untouched', 'nobody spoke');
        $this->sessions?->recordTurn('older', 'user', 'go');
        $this->sessions?->start('older.sub-1', 'help', parentId: 'older');
        $this->sessions?->recordTurn('older.sub-1', 'user', 'go');

        self::assertSame('older', $sessions->last());
    }

    public function testTheChoicesSayWhereEachSessionStandsFromTheMostRecentOne(): void
    {
        $this->sessions?->start('asks', 'one');
        $this->sessions?->recordTurn('asks', 'user', 'go');
        $this->sessions?->ask('asks', new PendingQuestion('q', 'May I?', ['yes', 'no']));
        $this->sessions?->start('ended', 'two');
        $this->sessions?->end('ended', 'done');
        $this->sessions?->start('open', 'three');
        $this->sessions?->recordTurn('open', 'user', 'a');
        $this->sessions?->recordTurn('open', 'assistant', 'b');

        $choices = (new ChatSessions($this->house()))->choices();

        self::assertSame([['open', 'three', 2, 'viva'], ['asks', 'one', 1, 'espera respuesta'], ['ended', 'two', 0, 'terminada']], array_map(
            static fn (array $choice): array => [$choice['id'], $choice['goal'], $choice['turns'], $choice['state']],
            $choices,
        ));
        self::assertSame(0, $choices[2]['seq'], 'a session with no turn has none');
        self::assertGreaterThan($choices[1]['seq'], $choices[0]['seq']);
    }

    public function testWithoutTheAgentThereIsNothingToPick(): void
    {
        $this->sessions = null;

        self::assertNull((new ChatSessions($this->house()))->last());
        self::assertSame([], (new ChatSessions($this->house()))->choices());
    }
}
