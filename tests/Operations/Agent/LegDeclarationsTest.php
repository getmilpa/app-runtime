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

namespace Milpa\AppRuntime\Tests\Operations\Agent;

use Milpa\AppRuntime\Agent\CallerReportTask;
use Milpa\AppRuntime\Operations\Agent\GatewayFeature;
use Milpa\AppRuntime\Operations\Agent\LegDeclarations;
use Milpa\AppRuntime\Operations\Agent\ModelCredential;
use Milpa\AppRuntime\Tests\Agent\DeliveryExpectationTest;
use Milpa\AppRuntime\Tests\Agent\DeliveryScopeTest;
use Milpa\AppRuntime\Tests\Agent\DiagnosticJudgeTest;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\Command\InvocationContext;
use Milpa\EventStore\Event;
use PHPUnit\Framework\TestCase;

/**
 * What a leg declares is judged whole, before anything is written, and recorded with who called.
 */
final class LegDeclarationsTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    public function testEachDeclarationIsWrittenOnceWithWhoCalled(): void
    {
        $caller = new InvocationContext(actor: 'actor:member:42', verified: true, channel: 'cli');
        foreach (['diagnostic' => DiagnosticJudgeTest::criterion(), 'expectation' => DeliveryExpectationTest::target(), 'delivery' => DeliveryScopeTest::scope()] as $what => $value) {
            $house = $this->opened();
            $before = \count($house->sessions->stream('s'));
            $judged = $this->judge($house, [$what => $value]);
            self::assertCount($before, $house->sessions->stream('s'), 'judging writes nothing');

            $judged->record($house->host(), $caller);
            $written = \array_slice($house->sessions->stream('s'), $before);
            self::assertCount(1, $written, $what);
            self::assertStringContainsString('actor:member:42', (string) json_encode($written[0]->payload));
        }
    }

    public function testALegThatDeclaresNothingRecordsNothing(): void
    {
        $house = $this->opened();
        $before = $house->sessions->stream('s');
        $this->judge($house, [])->record($house->host(), null);

        self::assertEquals($before, $house->sessions->stream('s'));
    }

    public function testTheSameStandingDeliveryIsAcceptedAndAnotherIsNot(): void
    {
        $house = $this->opened();
        $this->judge($house, ['delivery' => DeliveryScopeTest::scope()])->record($house->host(), null);
        $standing = $house->sessions->stream('s');
        $this->judge($house, ['delivery' => DeliveryScopeTest::scope()])->record($house->host(), null);
        self::assertEquals($standing, $house->sessions->stream('s'), 'the same scope is not written twice');

        $this->refuses('The delivery scope is immutable', $house, ['delivery' => ['artifactPath' => 'src/Other.php'] + DeliveryScopeTest::scope()]);
    }

    public function testDeclarationsThatCannotStandTogetherAreRefused(): void
    {
        $this->refuses('do not mix them', $this->opened(), ['delivery' => DeliveryScopeTest::scope(), 'expectation' => DeliveryExpectationTest::target()]);
        $this->refuses('separate session for diagnosis', $this->opened(), ['delivery' => DeliveryScopeTest::scope(), 'diagnostic' => DiagnosticJudgeTest::criterion()]);
        foreach (['nope', 5, "wabcdefabcdef\n", 'wABCDEFABCDEF'] as $candidate) {
            $this->refuses('requires a native workspace identifier', $this->opened(), ['deliveryCandidate' => $candidate]);
        }
        $this->refuses('', $this->opened(), ['deliveryCandidate' => 'wabcdefabcdef']);
    }

    public function testWithoutALogNoDeclarationHasWhereToBeWritten(): void
    {
        $noLog = ['events' => static fn (): null => null];

        $this->refuses('requires a durable session event store', $this->opened(), ['expectation' => DeliveryExpectationTest::target()], $noLog);
        $this->refuses('requires a durable session event store', $this->opened(), ['delivery' => DeliveryScopeTest::scope()], $noLog);
        $this->refuses('requires a durable event store and an answer-judge', $this->opened(), ['diagnostic' => DiagnosticJudgeTest::criterion()], $noLog);
    }

    public function testADiagnosticAsksOnlyForWhatItsGatewayCanCarry(): void
    {
        $without = static fn (GatewayFeature $missing): array => ['admits' => static fn (GatewayFeature $asked): bool => $asked !== $missing];
        $structured = ['diagnostic' => DiagnosticJudgeTest::criterion() + ['output' => 'json_schema']];

        $this->refuses('answer-judge capable gateway', $this->opened(), $structured, $without(GatewayFeature::AnswerJudge));
        $this->refuses('requires a structured-output gateway', $this->opened(), $structured, $without(GatewayFeature::StructuredOutput));
        $this->judge($this->opened(), $structured);
        $this->addToAssertionCount(1);
    }

    /** A session opened as a report task continues only through its trusted host, and mixes with nothing else. */
    public function testAReportTaskIsKeptToItsHostAndToItself(): void
    {
        $task = CallerReportTask::failedReadOnlyAttempt('s', 'task', 'shelf_read');
        $running = ['reportTask' => static fn (): CallerReportTask => $task];

        $this->refuses('report_task_requires_store_and_judge', $this->opened(), [], $running + ['events' => static fn (): null => null]);
        $this->refuses('report_task_requires_store_and_judge', $this->opened(), [], $running + ['admits' => static fn (): bool => false]);
        $this->refuses('report_task_mixed_contract', $this->opened(), ['delivery' => DeliveryScopeTest::scope()], $running);
        $this->refuses('report_task_foreign_session', $this->opened(), [], ['reportTask' => static fn (): CallerReportTask => CallerReportTask::failedReadOnlyAttempt('other', 'task', 'shelf_read')]);

        $house = $this->opened();
        $this->judge($house, [], $running)->record($house->host($running), null);
        self::assertContains('session.report_task_declared', array_map(static fn (Event $e): string => $e->type, $house->sessions->stream('s')));
        $this->refuses('report_task_requires_host_entry', $house, []);
    }

    private function opened(): AgentHouse
    {
        $house = $this->house();
        $house->sessions->start('s', 'Lend');

        return $house;
    }

    /**
     * @param array<string, mixed>    $input
     * @param array<string, \Closure> $seams
     */
    private function judge(AgentHouse $house, array $input, array $seams = []): LegDeclarations
    {
        return LegDeclarations::judge($input, 's', $house->sessions, $house->host($seams), $house->access(), new ModelCredential('openai', 'FAKE-key', 'fixture'));
    }

    /**
     * @param array<string, mixed>    $input
     * @param array<string, \Closure> $seams
     */
    private function refuses(string $why, AgentHouse $house, array $input, array $seams = []): void
    {
        $before = $house->sessions->stream('s');
        try {
            $this->judge($house, $input, $seams);
        } catch (\InvalidArgumentException|\RuntimeException $refused) {
            self::assertStringContainsString($why, $refused->getMessage());
            self::assertEquals($before, $house->sessions->stream('s'), 'a refused declaration leaves no trace');

            return;
        }
        self::fail('this declaration was to be refused: ' . $why);
    }

    /**
     * @param array<string, mixed>  $agent
     * @param array<string, string> $files
     * @param list<class-string>    $plugins
     */
    private function house(array $agent = [], array $files = [], array $plugins = [AgentToolsPlugin::class], bool $kernel = true): AgentHouse
    {
        return $this->houses[] = new AgentHouse($agent, $plugins, $files, $kernel);
    }
}
