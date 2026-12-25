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

namespace Milpa\AppRuntime\Tests\Tui;

use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Session;
use Milpa\AppRuntime\Tui\AgentConversation;
use Milpa\AppRuntime\Tui\AgentDialogue;
use PHPUnit\Framework\TestCase;

/**
 * Exercise conversation history and answer routing without a terminal or a model.
 */
final class AgentDialogueTest extends TestCase
{
    public function testRestorationUsesTheLastSixMessagesAndResetsOnlyOnSessionChange(): void
    {
        $turns = [];
        foreach (range(1, 8) as $number) {
            $turns[] = ['role' => $number % 2 ? 'user' : 'assistant', 'content' => "turn {$number}", 'seq' => $number];
        }
        $turns[] = ['role' => 'assistant', 'content' => '  ', 'seq' => 9];
        $turns[] = ['role' => 'tool', 'content' => 'private', 'seq' => 10];
        $history = new AgentConversation();
        $history->restore(new Session('a', 'chat', turns: $turns));
        $history->restore(new Session('b', 'next'));
        self::assertCount(6, $history->turns());
        self::assertSame(['quien' => 'tú', 'texto' => 'turn 3'], $history->turns()[0]);
        self::assertSame(['quien' => 'agente', 'texto' => 'turn 8'], $history->turns()[5]);

        $history->ask('hola');
        $history->answer('hola', ['ok' => true, 'answer' => 'sí', 'steps' => 2, 'tools' => 1, 'compacted' => true]);
        self::assertSame(2, $history->tokens());
        self::assertStringContainsString('se compactó', $history->lastCost());
        $history->answer('falló', ['ok' => false, 'error' => 'A_B', 'hint' => 'C_D']);
        self::assertSame(2, $history->tokens());
        self::assertSame('sistema', $history->turns()[8]['voz']);
        self::assertStringContainsString('C_D', $history->turns()[8]['texto']);

        $history->switchSession();
        self::assertSame([], $history->turns());
        self::assertSame(0, $history->tokens());
        $history->restore(new Session('b', 'next', turns: [$turns[0]]));
        self::assertCount(1, $history->turns());
    }

    public function testAnAnswerNamesWhatWasShownAndResumesTheMostRecentUserRequestOnlyOnAGrant(): void
    {
        $session = new Session('own', 'initial', turns: [
            ['role' => 'user', 'content' => 'pending request', 'seq' => 1],
            ['role' => 'assistant', 'content' => 'waiting', 'seq' => 2],
        ], question: new PendingQuestion('perm:save', 'Save?', ['yes', 'no']));
        $claim = ['question' => 'perm:save', 'digest' => 'diff:abcd1234'];
        $history = new AgentConversation();
        $dialogue = new AgentDialogue(
            $history,
            static fn (): Session => $session,
            static function (string $text, array $seen) use ($claim): array {
                self::assertSame($claim, $seen);

                return ['ok' => true, 'granted' => $text === 'yes' ? 'save' : null];
            },
            static fn (): never => self::fail('The parent has priority.'),
            null,
            null,
            null,
        );
        self::assertSame(['yes', 'no'], $dialogue->options());
        self::assertNull($dialogue->pendingChild());
        self::assertSame(['repaint' => true], $dialogue->submit($session, 'no', false, $claim));
        self::assertSame(['resume' => 'pending request'], $dialogue->submit($session, 'yes', false, $claim));
        self::assertCount(3, $history->turns());
    }

    public function testStructuredAndFreeFormCountersFollowDifferentRoutesWithoutGrantingOnError(): void
    {
        $session = new Session('s', 'goal', question: new PendingQuestion('perm:save', 'Save?'));
        $claim = ['question' => 'perm:save'];
        $history = new AgentConversation();
        $dialogue = new AgentDialogue(
            $history,
            static fn (): Session => $session,
            static fn (): never => self::fail('A counter must not be treated as approval.'),
            null,
            null,
            static function (string $text, array $seen) use ($claim): array {
                self::assertSame($claim, $seen);
                self::assertSame('only locally', $text);

                return ['ok' => false, 'error' => 'stale'];
            },
            static function (array $axes, array $seen) use ($claim): array {
                self::assertSame(['authority' => 'read'], $axes);
                self::assertSame($claim, $seen);

                return ['ok' => true, 'tightened' => ['authority'], 'granted' => 'save'];
            },
        );
        self::assertSame(['resume' => 'continúa'], $dialogue->submit($session, 'authority=read', true, $claim));
        self::assertStringContainsString('authority', $history->turns()[0]['texto']);
        self::assertSame([], $dialogue->submit($session, 'only locally', true, $claim));
        self::assertSame('✗ stale', $history->turns()[1]['texto']);
    }

    public function testAChildCanProposeButCannotStartAnotherTurn(): void
    {
        $history = new AgentConversation();
        $child = ['session' => 'sub', 'question' => 'Which?', 'options' => [null, 'a', 1, 'b']];
        $dialogue = new AgentDialogue(
            $history,
            null,
            null,
            static fn (): array => $child,
            static function (string $id, string $answer, array $seen): array {
                self::assertSame(['sub', ['question' => 'child']], [$id, $seen]);

                return ['ok' => $answer === 'a', 'error' => 'retry'];
            },
            null,
            null,
        );
        self::assertFalse($dialogue->isBlank());
        self::assertSame(['a', 'b'], $dialogue->options());
        self::assertSame([], $dialogue->submit(null, 'b', false, ['question' => 'child']));
        self::assertSame('✗ retry', $history->turns()[0]['texto']);
        self::assertSame(['draft' => 'Retoma al sub-agente sub con agent_resume.'], $dialogue->submit(null, 'a', false, ['question' => 'child']));
    }

    public function testFailedAnswersAndTighteningLeaveThePendingDecisionInViewWithoutResuming(): void
    {
        $session = new Session('s', 'save', question: new PendingQuestion('perm:save', 'Save?', ['yes', 'no']));
        $history = new AgentConversation();
        $dialogue = new AgentDialogue(
            $history,
            static fn (): Session => $session,
            static fn (): array => ['ok' => false, 'error' => 'expired'],
            null,
            null,
            static fn (): never => self::fail('A failed structured counter must not be retried as free text.'),
            static fn (): array => ['ok' => false, 'error' => 'invalid envelope'],
        );
        $claim = ['question' => 'perm:save'];
        self::assertSame([], $dialogue->submit($session, 'yes', false, $claim));
        self::assertSame([], $dialogue->submit($session, 'authority=read', true, $claim));
        self::assertSame(['✗ expired', '✗ invalid envelope'], array_column($history->turns(), 'texto'));
        self::assertSame(['sistema', 'sistema'], array_column($history->turns(), 'voz'));
        self::assertSame(['yes', 'no'], $dialogue->options());
    }
}
