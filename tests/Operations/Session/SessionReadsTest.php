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

namespace Milpa\AppRuntime\Tests\Operations\Session;

use Milpa\Agent\Evidence;
use Milpa\Agent\EvidenceKind;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Principal;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Operations\Session\AskedQuestion;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\TestCase;

/** What a session says of itself through the listing, the card, the timeline, the observation and the board. */
final class SessionReadsTest extends TestCase
{
    use SignedHouse;

    public function testTheListingSaysWhereEachSessionStandsAndHowMuchWasNotExplained(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('alive', 'a');
        $store->setTodo('alive', new Todo('t1', 'One', TodoStatus::InProgress));
        $store->recordToolCall('alive', 'make', [], 'ok', true, true);
        $store->recordToolCall('alive', 'make', [], 'ok', true, true);
        $store->start('asking', 'b');
        $this->asks($c, 'asking', 'q-1');
        $store->start('over', 'c');
        $store->end('over', 'done');

        $rows = array_column($this->call($c, 'agent:sessions', [])['sessions'], null, 'session');

        self::assertSame(['viva', 1, 2], [$rows['alive']['state'], $rows['alive']['pending'], $rows['alive']['unexplained']]);
        self::assertSame(['esperando respuesta', 0], [$rows['asking']['state'], $rows['asking']['unexplained']]);
        self::assertSame('terminada', $rows['over']['state']);
    }

    public function testWhatIsDoneNoLongerCountsAsUnexplained(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('s1', 'a');
        $store->setTodo('s1', new Todo('t1', 'One'));
        $store->completeTodo('s1', 't1', new Evidence('e1', EvidenceKind::OperationOk, 'make', 't1'));
        $store->recordToolCall('s1', 'make', [], 'ok', true, true);

        self::assertSame(0, $this->call($c, 'agent:sessions', [])['sessions'][0]['unexplained']);
        self::assertSame([], $this->call($c, 'agent:show', ['session' => 's1'])['openWork']);
    }

    public function testASessionShownWholeSaysWhoDecidedAndWhatWasLeftOpen(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('s1', 'a');
        $store->setTodo('s1', new Todo('t1', 'One', TodoStatus::Blocked));
        $store->recordToolCall('s1', 'make', [], 'ok', true, true);
        $this->asks($c, 's1', 'q-1');
        $store->answer('s1', 'q-1', 'yes', new Principal('actor:ana', true), 'php-fpm@lab');

        $shown = $this->call($c, 'agent:show', ['session' => 's1']);

        self::assertSame(['actor:ana', true], [$shown['decisions'][0]['by']['id'], $shown['decisions'][0]['by']['verified']]);
        self::assertSame(['t1', 'blocked', 1], [$shown['openWork'][0]['id'], $shown['openWork'][0]['status'], $shown['openWork'][0]['mutationsSince']]);
        self::assertNull($shown['question']);
    }

    public function testTheTimelineAnswersFromWhereToAskAgain(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('s1', 'a');
        $store->recordTurn('s1', 'user', 'hello');

        $all = $this->call($c, 'agent:timeline', ['session' => 's1']);
        $rest = $this->call($c, 'agent:timeline', ['session' => 's1', 'since' => $all['since']]);

        self::assertNotSame([], $all['events']);
        self::assertGreaterThan(0, $all['since']);
        self::assertSame([[], $all['since']], [$rest['events'], $rest['since']]);
        self::assertSame($all, $this->call($c, 'agent:timeline', ['session' => 's1', 'since' => -4]), 'a cursor that makes no sense starts at the beginning');
    }

    public function testASessionThatDoesNotExistIsNotShownEmpty(): void
    {
        $c = $this->app();
        foreach (['agent:show', 'agent:timeline', 'agent:observe', 'agent:board'] as $read) {
            self::assertSame(['ok' => false, 'error' => 'no existe la sesión «nope»'], $this->call($c, $read, ['session' => 'nope']), $read);
        }
        $this->store($c)->start('s1', 'a');
        self::assertTrue($this->call($c, 'agent:observe', ['session' => 's1'])['ok']);
        foreach (['agent:sessions', 'agent:argument', 'agent:result'] as $read) {
            self::assertSame('this app has nowhere to store sessions', $this->call(new DIContainer(), $read, ['session' => 's1'], null, null)['error'], $read);
        }
    }

    public function testTheBoardHoldsWorkInFlightWhileAQuestionWaits(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('s1', 'a');
        $store->setTodo('s1', new Todo('t1', 'One', TodoStatus::InProgress));
        $store->recordTurn('s1', 'user', 'go');
        $store->recordToolCall('s1', 'make', [], 'ok', true, true);
        $before = $this->call($c, 'agent:board', ['session' => 's1']);
        self::assertSame(['pending', 'in_progress', 'done', 'blocked'], array_keys($before['columns']));
        self::assertArrayNotHasKey('held_by', $before['columns']['in_progress'][0]);
        self::assertSame(1, $before['columns']['in_progress'][0]['unexplained']);

        $this->asks($c, 's1', 'perm:make', 'prose');
        $held = $this->call($c, 'agent:board', ['session' => 's1']);

        self::assertSame([], $held['columns']['in_progress']);
        self::assertSame(['t1', 'question'], [$held['columns']['blocked'][0]['id'], $held['columns']['blocked'][0]['held_by']]);
        self::assertSame(['May I?', 'perm:make'], [$held['pending_question'], $held['pending_question_id']]);
        self::assertArrayNotHasKey('pending_promotion', $held);
    }

    public function testACardThatWasSaidAgainReplacedOrPlannedOverStepsAside(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('s1', 'a');
        $store->setTodo('s1', new Todo('t1', 'Write the MODEL!'));
        $store->setTodo('s1', new Todo('t2', 'write the model'));
        $store->setTodo('s1', new Todo('t3', 'Third'));
        $store->setTodo('s1', new Todo('t4', 'Fourth', replaces: 't3'));
        self::assertSame(['t2', 't4'], $this->cards($c));

        $store->setPlan('s1', 'one');
        $store->setTodo('s1', new Todo('t5', 'Fifth'));
        $store->setPlan('s1', 'two');
        $store->setTodo('s1', new Todo('t6', 'Sixth'));

        self::assertSame(['t2', 't4', 't6'], $this->cards($c), 'a card of an older plan steps aside; one from before any plan does not');
    }

    public function testATurnIsACardThatFollowsTheSession(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('s1', 'a');
        $store->recordTurn('s1', 'user', 'go');
        $store->recordToolCall('s1', 'read_file', [], 'ok', true, false);
        $store->recordTurn('s1', 'user', 'and now write');
        $store->recordToolCall('s1', 'make', [], 'ok', true, true);
        $where = function () use ($c): array {
            $turns = [];
            foreach ($this->call($c, 'agent:board', ['session' => 's1'])['columns'] as $column => $cards) {
                foreach ($cards as $card) {
                    self::assertSame(['turn', 1, 0], [$card['origin'], $card['version'], $card['unexplained']]);
                    $turns[$card['text']] = [$column, $card['mutated']];
                }
            }

            return $turns;
        };

        self::assertEquals(['read_file' => ['done', false], 'make' => ['in_progress', true]], $where());
        $this->asks($c, 's1', 'q-1');
        self::assertEquals(['read_file' => ['done', false], 'make' => ['blocked', true]], $where());
        $store->end('s1', 'enough');
        self::assertEquals(['read_file' => ['done', false], 'make' => ['done', true]], $where());
    }

    public function testAQuestionSaysWhatAYesWouldCover(): void
    {
        $asked = static fn (?string $why, string $id = 'perm:x'): AskedQuestion => new AskedQuestion(new PendingQuestion($id, 'May I?', [], $why));

        self::assertSame('x', $asked(null)->coveredByAYes('x'));
        self::assertSame('x', $asked('{"digest":"sha256:a"}')->coveredByAYes('x'), 'without its trial the digest names nothing');
        self::assertSame(
            'x of trial «w-1», exactly sha256:a (only these changes; a changed trial is asked again)',
            $asked('{"digest":"sha256:a","arguments":{"workspace":"w-1"}}')->coveredByAYes('x'),
        );
        self::assertSame([null, null], [$asked('{"digest":7,"arguments":{"workspace":7}}')->digest(), $asked('"text"')->workspace()]);
        self::assertSame([true, false], [$asked(null)->asksForLeave(), $asked(null, 'q-1')->asksForLeave()]);
        self::assertTrue($asked('{"operation":"sandbox:promote"}')->onABoard()['pending_promotion'] ?? false);
        self::assertTrue($asked('{"lands":["a"]}')->onABoard()['pending_promotion'] ?? false);
        self::assertArrayNotHasKey('pending_promotion', $asked('{"operation":"make"}')->onABoard());
    }

    /** @return list<string> the ids of the cards on the board */
    private function cards(DIContainer $c): array
    {
        return array_column(array_merge(...array_values($this->call($c, 'agent:board', ['session' => 's1'])['columns'])), 'id');
    }
}
