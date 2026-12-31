<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\RecordedCallPage;
use Milpa\AppRuntime\Agent\SessionTextPager;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ResultBudget;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * THE PAGE SAYS WHERE IT ENDED, AND THAT IS ENOUGH TO GO ON (getmilpa/framework#270).
 *
 * A real leg read the first page of a recorded result, retyped the opaque `next_cursor` wrong, and was told only that
 * the cursor was invalid; `next_offset`, a plain number beside it, was accepted nowhere. It is accepted now as
 * `offset`, held to what a cursor is held to: inside the text, and never through the middle of a character.
 */
#[CoversClass(SessionTextPager::class)]
#[CoversClass(RecordedCallPage::class)]
final class AnOffsetContinuesARecordedReadTest extends TestCase
{
    private const int BUDGET = 1400;

    private SessionStore $store;
    private string $text;
    private int $seq;
    /** @var array<string, Operation> */
    private array $operations = [];

    protected function setUp(): void
    {
        $this->store = new SessionStore(new InMemoryEventStore());
        $this->store->start('s-1', 'Read what was recorded');
        $this->text = str_repeat("é🌽\"\\\n", 500);
        $this->seq = $this->store->recordToolCall('s-1', 'implement', ['content' => $this->text], $this->text, false, true, mb_strlen($this->text));
        $container = new DIContainer();
        $container->registerService(SessionStore::class, $this->store);
        foreach ((new SessionOperations($container))->operations() as $operation) {
            $this->operations[$operation->name] = $operation;
        }
    }

    /** @return iterable<string, array{string, string, string}> the operation, what it calls its text, and where that text is */
    public static function readers(): iterable
    {
        yield 'a result' => ['agent:result', 'result', 'stored result'];
        yield 'an argument' => ['agent:argument', 'argument', 'argument'];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function read(string $operation, array $input = []): array
    {
        return ($this->operations[$operation]->handler)(
            ['session' => 's-1', 'seq' => $this->seq, ...($operation === 'agent:argument' ? ['argument' => 'content'] : []), ...$input],
            null,
            new ToolContext(scopes: ['agent:read'], resultBudget: ResultBudget::json(self::BUDGET)),
        );
    }

    #[DataProvider('readers')]
    public function testTheNextOffsetOfAPageReadsTheSamePageItsCursorDoes(string $operation): void
    {
        $page = $this->read($operation);
        self::assertSame($page, $this->read($operation, ['offset' => 0]), 'zero is where a read starts');

        $content = $page['content'];
        $pages = 1;
        while ($page['next_cursor'] !== null) {
            $byOffset = $this->read($operation, ['offset' => $page['next_offset']]);
            self::assertSame($this->read($operation, ['cursor' => $page['next_cursor']]), $byOffset, 'the two ways on are one page');
            $page = $byOffset;
            $content .= $page['content'];
            self::assertLessThan(100, ++$pages);
        }

        self::assertGreaterThan(2, $pages);
        self::assertSame($this->text, $content);
        $end = $this->read($operation, ['offset' => $page['next_offset']]);
        self::assertSame([true, '', null], [$end['ok'], $end['content'], $end['next_cursor']], 'past the last page there is nothing, and no error');
    }

    /** @return iterable<string, array{mixed}> */
    public static function offsetsThatAreNone(): iterable
    {
        yield 'negative' => [-1];
        yield 'past the end' => [500 * 9 + 1];
        yield 'inside a character of two bytes' => [1];
        yield 'inside a character of four bytes' => [5];
        yield 'the digits as text' => ['9'];
        yield 'a float' => [9.0];
        yield 'true' => [true];
        yield 'null' => [null];
        yield 'a list' => [[9]];
    }

    #[DataProvider('offsetsThatAreNone')]
    public function testAnOffsetThatIsNoBoundaryOfTheTextIsRefused(mixed $offset): void
    {
        self::assertSame(500 * 9, \strlen($this->text));
        foreach (self::readers() as [$operation, $label, $where]) {
            $before = $this->store->stream('s-1');

            self::assertSame(
                ['ok' => false, 'error' => "{$label} offset must be an integer from 0 to 4500, at a UTF-8 byte boundary of the {$where}: pass the next_offset of the page before"],
                $this->read($operation, ['offset' => $offset]),
            );
            self::assertSame($before, $this->store->stream('s-1'));
        }
        self::assertTrue($this->read('agent:result', ['offset' => 9])['ok'], 'the control: this one is a boundary');
    }

    /** Two ways to say where to start is no way: which one was meant is not guessed, not even when they agree. */
    #[DataProvider('readers')]
    public function testACursorAndAnOffsetTogetherAreRefused(string $operation): void
    {
        $page = $this->read($operation);

        foreach ([['cursor' => $page['next_cursor'], 'offset' => $page['next_offset']], ['cursor' => $page['next_cursor'], 'offset' => null], ['cursor' => '', 'offset' => 0]] as $both) {
            self::assertSame(['ok' => false, 'error' => 'pass either cursor or offset, not both'], $this->read($operation, $both));
        }
    }

    #[DataProvider('readers')]
    public function testACursorThatWasRetypedWrongIsToldTheWayOn(string $operation, string $label): void
    {
        $cursor = (string) $this->read($operation)['next_cursor'];

        foreach ([substr($cursor, 0, -6), '', '?', 9] as $wrong) {
            self::assertSame(
                ['ok' => false, 'error' => "invalid {$label} cursor — pass next_offset as integer offset instead, or omit cursor to start from 0"],
                $this->read($operation, ['cursor' => $wrong]),
            );
        }
    }

    /** An offset says where in a text, and never which text: the call it reads is still named and still judged. */
    public function testAnOffsetReachesNothingACallWithoutItDoesNot(): void
    {
        self::assertSame($this->read('agent:result', ['seq' => 900]), $this->read('agent:result', ['seq' => 900, 'offset' => 0]));
        self::assertSame($this->read('agent:argument', ['argument' => 'absent']), $this->read('agent:argument', ['argument' => 'absent', 'offset' => 0]));
        self::assertFalse($this->read('agent:result', ['session' => 'another', 'offset' => 0])['ok']);
    }

    #[DataProvider('readers')]
    public function testTheContractDeclaresItBesideTheCursor(string $operation): void
    {
        $properties = $this->operations[$operation]->inputSchema['properties'];

        self::assertSame(['integer', 0], [$properties['offset']['type'], $properties['offset']['minimum']]);
        self::assertStringContainsString('the next_offset of the page before', $properties['offset']['description']);
        self::assertStringContainsString('not with cursor', $properties['offset']['description']);
        self::assertSame('string', $properties['cursor']['type']);
        self::assertStringContainsString('next_cursor, unchanged', $properties['cursor']['description']);
        self::assertStringContainsString('Grants no permission', $properties['cursor']['description']);
        $order = array_flip(array_keys($properties));
        self::assertLessThan($order['cursor'], $order['offset'], 'the number a model copies right is read before the token it retypes wrong');
        self::assertStringContainsString('Go on by passing next_offset as the integer offset', $this->operations[$operation]->description);
        self::assertNotContains('offset', $this->operations[$operation]->inputSchema['required']);
        $keys = ['cursor' => 1, 'offset' => 1];
        self::assertSame(array_intersect_key($this->operations['agent:result']->inputSchema['properties'], $keys), array_intersect_key($properties, $keys), 'both readers go on in the same way');
    }
}
