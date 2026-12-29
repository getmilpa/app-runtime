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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\Role\AgentRole;
use Milpa\AppRuntime\Agent\Role\RoleRegistry;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A child that stopped to ask a person is waiting, not failing.
 *
 * Measured on a real run: every child asked for `capabilities_enable`, was told to fix the format of the artifact it
 * had not been able to write, asked again, and came back as a child that could not produce its shape. The parent read
 * nothing about a person, so it delegated again and resumed again for the length of the run.
 */
final class APausedChildIsNotHeldToItsArtifactTest extends TestCase
{
    private const QUESTION = 'The request does not name «milpa/devtools». Confirm that package?';
    private const FINDINGS = '{"findings":[{"what":"x","where":"a.php:1","why_it_matters":"y"}],"searched":["a.php"]}';

    private SessionStore $store;

    /** @var list<string> the brief of every run a child was given */
    private array $runs = [];

    protected function setUp(): void
    {
        $this->store = new SessionStore(new InMemoryEventStore());
        $this->store->start('parent', 'the big task', AutonomyMode::Auto);
    }

    public function testAChildThatAskedAPersonIsNotSentBackToFixItsFormat(): void
    {
        $report = $this->delegate($this->spawner(asksOnRun: 1), ['produces' => 'findings']);

        self::assertCount(1, $this->runs, 'nobody can fix a format while a person is being waited for');
        self::assertFalse($report['ok'], 'the artifact that was asked for did not arrive');
        self::assertTrue($report['paused']);
        self::assertSame(self::QUESTION, $report['question']);
        self::assertSame(1, $report['steps']);
        self::assertStringContainsString('«findings»', $report['error']);
        self::assertStringContainsString(self::QUESTION, $report['error']);
        self::assertArrayNotHasKey('artifact_retried', $report);
        self::assertArrayNotHasKey('artifact_failed', $report, 'it was not measured against the shape, so it did not fail it');

        $child = $this->store->load($report['sub_session']);
        self::assertSame(self::QUESTION, $child?->question?->question, 'the question is still open for whoever can answer it');
        self::assertSame(['user', 'user', 'assistant'], array_column($child->window(), 'role'), 'its goal, its brief and its answer: no correction was written into its window');
    }

    /** The control: with the same answer and no question, the child does get its one correction. */
    public function testAChildThatAskedNobodyStillGetsItsCorrection(): void
    {
        $report = $this->delegate($this->spawner(asksOnRun: 0), ['produces' => 'findings']);

        self::assertCount(2, $this->runs);
        self::assertTrue($report['artifact_retried']);
        self::assertSame('findings', $report['artifact_failed']);
        self::assertArrayNotHasKey('paused', $report);
        self::assertArrayNotHasKey('next', $report);
    }

    public function testAChildThatAsksWhileCorrectingIsReportedAsWaiting(): void
    {
        $report = $this->delegate($this->spawner(asksOnRun: 2), ['produces' => 'findings']);

        self::assertCount(2, $this->runs);
        self::assertFalse($report['ok']);
        self::assertTrue($report['paused']);
        self::assertTrue($report['artifact_retried'], 'it was asked once more, and that is still said');
        self::assertArrayNotHasKey('artifact_failed', $report);
        self::assertStringContainsString(self::QUESTION, $report['error']);
        self::assertSame(2, $report['steps']);
    }

    /** An answer in the right shape beside an open question is work that is not finished. */
    public function testAnOpenQuestionIsNotCoveredByAnAnswerInTheRightShape(): void
    {
        $report = $this->delegate($this->spawner(asksOnRun: 1, says: self::FINDINGS), ['produces' => 'findings']);

        self::assertFalse($report['ok']);
        self::assertTrue($report['paused']);
        self::assertArrayNotHasKey('artifact', $report);
        self::assertSame(self::FINDINGS, $report['report'], 'and nothing the child said is lost');
    }

    /** Without an artifact there is no broken promise: a pause is said beside a delegation that went well. */
    public function testWithoutAnArtifactThePauseKeepsItsShapeAndSaysWhatToDo(): void
    {
        $report = $this->delegate($this->spawner(asksOnRun: 1));

        self::assertTrue($report['ok']);
        self::assertTrue($report['paused']);
        self::assertSame(self::QUESTION, $report['question']);
        self::assertArrayNotHasKey('error', $report);
        $this->assertSaysWhatToDo($report);
    }

    /** What the parent can do about it comes before the child's own text, which can be long enough to be cut. */
    public function testWhatToDoIsSaidBeforeTheReport(): void
    {
        $report = $this->delegate($this->spawner(asksOnRun: 1), ['produces' => 'findings']);

        $this->assertSaysWhatToDo($report);
        self::assertSame(
            ['ok', 'error', 'paused', 'question', 'next', 'report', 'sub_session', 'steps'],
            array_keys($report),
        );
    }

    public function testResumingAChildThatStillWaitsSaysWhatToDoInsteadOfTryingAgain(): void
    {
        $spawner = $this->spawner(asksOnRun: 1);
        $child = $this->delegate($spawner, ['produces' => 'findings'])['sub_session'];

        $report = $spawner->resume(['sub_session' => $child]);

        self::assertCount(1, $this->runs, 'a refused resume runs nothing');
        self::assertFalse($report['ok']);
        self::assertStringContainsString(self::QUESTION, $report['error']);
        self::assertSame($child, $report['sub_session']);
        $this->assertSaysWhatToDo($report);
    }

    public function testOnceItIsAnsweredTheChildGoesOnAndNothingIsLeftToDoAboutIt(): void
    {
        $spawner = $this->spawner(asksOnRun: 1);
        $child = $this->delegate($spawner, ['produces' => 'findings'])['sub_session'];
        $this->store->answer($child, 'perm:ask', 'yes');

        $report = $spawner->resume(['sub_session' => $child]);

        self::assertCount(2, $this->runs);
        self::assertTrue($report['ok']);
        self::assertArrayNotHasKey('paused', $report);
        self::assertArrayNotHasKey('next', $report);
    }

    public function testAnActOfTheParentLeavesTheChildsTableAndTheChildIsToldWhose(): void
    {
        $spawner = $this->spawner(asksOnRun: 0, parentActs: SubAgentSpawner::PARENT_ACTS);

        $report = $this->delegate($spawner, ['deny' => ['plugins_lock']]);

        $child = $this->store->load($report['sub_session']);
        self::assertSame(['plugins_lock', 'capabilities_enable'], $child?->removedOptions);
        self::assertSame(
            ['plugins_lock' => 'denied-by-delegation', 'capabilities_enable' => 'belongs-to-parent'],
            $this->withdrawals($report['sub_session'], 'code'),
        );
        $why = $this->withdrawals($report['sub_session'], 'message')['capabilities_enable'];
        self::assertStringContainsString('belongs to the parent session', $why);
        self::assertStringContainsString("«capabilities_enable»: {$why}", $this->runs[0], 'the child reads the reason that was recorded');
        self::assertStringContainsString('plugins_lock, capabilities_enable', $this->runs[0]);
        self::assertSame([], $this->store->load('parent')?->removedOptions, 'the parent keeps it');
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('alreadyWithdrawn')]
    public function testAnActAlreadyWithdrawnIsNotWithdrawnTwice(array $input, ?string $byAnAncestor, string $code, string $spelling = 'capabilities_enable'): void
    {
        if ($byAnAncestor !== null) {
            $this->store->removeOption('parent', $byAnAncestor, 'denied-by-operator', 'the brief');
        }

        $report = $this->delegate($this->spawner(asksOnRun: 0, parentActs: SubAgentSpawner::PARENT_ACTS), $input);

        self::assertCount(1, array_filter(
            $this->store->stream($report['sub_session']),
            static fn (object $event): bool => $event->type === 'session.option_removed',
        ));
        self::assertSame([$spelling => $code], $this->withdrawals($report['sub_session'], 'code'));
        self::assertSame([$spelling], $this->store->load($report['sub_session'])?->removedOptions);
        self::assertSame(1, substr_count($this->runs[0], "para este encargo: {$spelling}. "), 'and the brief names it once');
    }

    /**
     * The fact keeps the words of whoever withdrew it first, and the same act in other words is not a second one.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: string|null, 2: string, 3?: string}>
     */
    public static function alreadyWithdrawn(): iterable
    {
        yield 'by whoever delegates' => [['deny' => ['capabilities_enable']], null, 'denied-by-delegation'];
        yield 'by whoever delegates, as a terminal spells it' => [['deny' => ['capabilities:enable']], null, 'denied-by-delegation', 'capabilities:enable'];
        yield 'by whoever delegates, as the wire spells it' => [['deny' => ['capabilities.enable']], null, 'denied-by-delegation', 'capabilities.enable'];
        yield 'by the role' => [['role' => 'reader'], null, 'denied-by-delegation', 'capabilities:enable'];
        yield 'in an ancestor' => [[], 'capabilities_enable', 'inherited-from-parent'];
        yield 'in an ancestor, as a terminal spells it' => [[], 'capabilities:enable', 'inherited-from-parent', 'capabilities:enable'];
    }

    /** `first` holds every other call until its tools have run: one the child cannot call would hold them for good. */
    #[DataProvider('spellings')]
    public function testAnActOfTheParentCannotBeWhatTheChildRunsFirst(string $spelling): void
    {
        $before = $this->store->ids();

        $report = $this->delegate($this->spawner(asksOnRun: 0, parentActs: SubAgentSpawner::PARENT_ACTS), ['first' => ['plan', $spelling]]);

        self::assertFalse($report['ok']);
        self::assertStringContainsString("«{$spelling}»", $report['error']);
        self::assertStringContainsString('belongs to the parent session', $report['error']);
        self::assertSame([], $this->runs);
        self::assertSame($before, $this->store->ids(), 'and no child session was opened');
    }

    /** @return iterable<string, array{string}> */
    public static function spellings(): iterable
    {
        yield 'as the catalogue spells it' => ['capabilities_enable'];
        yield 'as an operator types it' => ['capabilities:enable'];
    }

    /** @param array<string, mixed> $report */
    private function assertSaysWhatToDo(array $report): void
    {
        self::assertIsString($report['next']);
        foreach (['A person has to answer', 'agent_resume', 'agent_message', 'capabilities_enable', 'in this session'] as $said) {
            self::assertStringContainsString($said, $report['next']);
        }
    }

    /** @return array<string, string> what each `session.option_removed` of a child says of itself, by tool */
    private function withdrawals(string $child, string $part): array
    {
        $said = [];
        foreach ($this->store->stream($child) as $event) {
            if ($event->type === 'session.option_removed') {
                $said[$event->payload['option']] = $event->payload['reason'][$part];
            }
        }

        return $said;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function delegate(SubAgentSpawner $spawner, array $input = []): array
    {
        return $spawner->spawn(['brief' => 'go and look'] + $input);
    }

    /**
     * A child that looks before it answers, and asks a person on the run it is told to.
     *
     * @param array<string, string> $parentActs
     */
    private function spawner(int $asksOnRun, string $says = 'I stopped to ask.', array $parentActs = []): SubAgentSpawner
    {
        return new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $child) use ($asksOnRun, $says): array {
                $this->runs[] = $brief;
                $this->store->recordToolCall($child, 'plugins_list', [], 'ok', true, false);
                if (\count($this->runs) === $asksOnRun) {
                    $this->store->ask($child, new PendingQuestion('perm:ask', self::QUESTION, ['yes', 'no'], '{}'));
                }

                return ['answer' => $says, 'steps' => 1];
            },
            roles: new RoleRegistry([new AgentRole(name: 'reader', prompt: 'You read.', deny: ['capabilities:enable'])]),
            parentActs: $parentActs,
        );
    }
}
