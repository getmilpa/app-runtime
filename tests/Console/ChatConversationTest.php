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
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Console\ChatConversation;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/** What the chat's screen asks of the house: always one of its operations, by the name of the chat's session. */
final class ChatConversationTest extends TestCase
{
    use OpensAConsole;

    /** @var list<array{string, array<string, mixed>}> */
    private array $ran = [];

    /** @param array<string, mixed>|null $answers what every operation answers; null when the app declares none */
    private function conversation(?array $answers = ['ok' => true]): ChatConversation
    {
        return new ChatConversation($this->house(), 'shelf', function (string $operation, array $input) use ($answers): ?array {
            $this->ran[] = [$operation, $input];

            return $answers;
        });
    }

    public function testATurnIsACallOfTheAgentOnTheSessionOfTheChat(): void
    {
        $chat = $this->conversation(['ok' => true, 'answer' => 'done']);

        self::assertSame(['ok' => true, 'answer' => 'done'], $chat->ask('go'));
        $chat->continue('other');
        $chat->ask('again');

        self::assertSame([['agent', ['prompt' => 'go', 'session' => 'shelf']], ['agent', ['prompt' => 'again', 'session' => 'other']]], $this->ran);
    }

    public function testAnAnswerCarriesTheQuestionThePersonSawAndNothingElse(): void
    {
        $chat = $this->conversation();
        $seen = ['question' => 'q-1', 'digest' => 'abc', 'why' => 'no', 'n' => 3];

        $chat->answer('yes', $seen);
        $chat->answerChild('shelf.sub-1', 'no', ['question' => '', 'digest' => 7]);
        $chat->counter('only one', ['question' => 'q-1']);
        $chat->tighten(['mutation' => 'none']);

        self::assertSame([
            ['agent:answer', ['session' => 'shelf', 'answer' => 'yes', 'question' => 'q-1', 'digest' => 'abc']],
            ['agent:answer', ['session' => 'shelf.sub-1', 'answer' => 'no']],
            ['agent:answer', ['session' => 'shelf', 'counter' => 'only one', 'question' => 'q-1']],
            ['agent:answer', ['session' => 'shelf', 'envelope' => ['mutation' => 'none']]],
        ], $this->ran);
    }

    public function testAnAppWithoutTheOperationSaysSo(): void
    {
        $chat = $this->conversation(null);

        self::assertSame(['ok' => false, 'error' => 'esta app no declara la operación `agent`'], $chat->ask('go'));
        self::assertSame(['ok' => false, 'error' => 'esta app no declara la operación `agent:answer`'], $chat->answer('yes'));
    }

    public function testTheSessionsAreListedWithoutAskingTheAgent(): void
    {
        $chat = $this->conversation(['ok' => true, 'sessions' => [
            ['session' => 'shelf', 'state' => 'open', 'pending' => 2, 'unexplained' => 1],
            ['session' => 'other'],
            [],
        ]]);

        self::assertSame(implode("\n", [
            'sesiones — escribe `/sessions <id>` para cambiarte:',
            '  shelf              open                 2 pendiente(s) · 1 cambio(s) sin explicar   ← estás aquí',
            '  other              ?                    0 pendiente(s)',
            '  ?                  ?                    0 pendiente(s)',
        ]), $chat->ask('/sessions')['answer'] ?? null);
        self::assertSame([['agent:sessions', []]], $this->ran);
    }

    public function testMovingToASessionChangesTheSubjectAndOneThatIsNotThereIsSaid(): void
    {
        $chat = $this->conversation(['ok' => true, 'sessions' => [['session' => 'other']]]);

        self::assertSame(['ok' => false, 'error' => 'no existe la sesión «nobody» — `/sessions` te las lista'], $chat->ask('/sessions nobody'));
        self::assertSame('shelf', $chat->session);
        self::assertSame(['ok' => true, 'answer' => 'ahora estás en «other». Su plan y sus pendientes ya están aquí.'], $chat->ask('/sessions  other '));
        self::assertSame('other', $chat->session);
    }

    public function testAHouseWithNoSessionSaysHowOneOpens(): void
    {
        foreach ([['ok' => true, 'sessions' => []], ['ok' => false], null] as $answers) {
            self::assertSame(['ok' => true, 'answer' => 'no hay sesiones todavía. Escribe algo y ésta se abre sola.'], $this->conversation($answers)->ask('/sessions'));
        }
    }

    public function testTheSessionIsReadAgainEachTime(): void
    {
        $chat = $this->conversation();
        self::assertNull($chat->session());

        $this->sessions?->start('shelf', 'fix it');
        self::assertSame('fix it', $chat->session()?->goal);
        $this->sessions?->recordTurn('shelf', 'user', 'go');
        self::assertCount(1, $chat->session()->turns);
    }

    public function testTheOpenQuestionOfADirectChildAppearsAndNobodyElses(): void
    {
        $chat = $this->conversation();
        self::assertNull($chat->childQuestion());

        $question = new PendingQuestion('q-2', 'May I?', ['yes', 'no'], 'because');
        foreach (['shelf' => null, 'other' => null, 'shelf.sub-quiet' => 'shelf', 'shelf.sub-foreign' => 'other', 'other.sub-1' => 'other'] as $id => $parent) {
            $this->sessions?->start($id, 'g', parentId: $parent);
            if ($id !== 'shelf.sub-quiet') {
                $this->sessions?->ask($id, $question);
            }
        }
        self::assertNull($chat->childQuestion(), 'a name that looks like a child is not one: the parentage recorded decides');

        $this->sessions?->start('shelf.sub-1', 'g', parentId: 'shelf');
        $this->sessions?->ask('shelf.sub-1', $question);
        self::assertSame(['session' => 'shelf.sub-1', 'question' => 'May I?', 'options' => ['yes', 'no'], 'id' => 'q-2', 'why' => 'because'], $chat->childQuestion());

        $this->sessions = null;
        self::assertNull($chat->childQuestion());
    }

    public function testTheBoardIsTheOneOfTheSessionOfTheChat(): void
    {
        $events = new InMemoryEventStore();
        $container = $this->house()->container();
        $container->registerService(EventStoreInterface::class, $events);
        $container->registerService(SessionStore::class, new SessionStore($events));
        (new SessionStore($events))->start('shelf', 'fix the shelf');

        $board = $this->conversation()->board();

        self::assertSame('shelf', $board['session'] ?? null);
        self::assertTrue($board['ok'] ?? null);
    }
}
