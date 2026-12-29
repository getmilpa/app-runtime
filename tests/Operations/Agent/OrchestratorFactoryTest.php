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

use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\CallerReportTask;
use Milpa\AppRuntime\Agent\DiagnosticContract;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\ReportTaskContract;
use Milpa\AppRuntime\Agent\SessionDiagnosticJudge;
use Milpa\AppRuntime\Agent\SessionReportTaskJudge;
use Milpa\AppRuntime\Operations\Agent\GatewayFeature;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\Agent\OrchestratorFactory;
use Milpa\AppRuntime\Tests\Agent\DiagnosticJudgeTest;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The one construction of the loop: what an app declared travels or is refused by name, never dropped in silence.
 */
final class OrchestratorFactoryTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    /** @return iterable<string, array{array<string, mixed>, GatewayFeature, string}> */
    public static function profiles(): iterable
    {
        yield 'MiniMax' => [['minimaxThinking' => 'adaptive'], GatewayFeature::MiniMaxThinking, 'Explicit MiniMax thinking requires'];
        yield 'Ollama' => [['ollamaReasoningEffort' => 'high'], GatewayFeature::OllamaReasoningEffort, 'Explicit Ollama reasoning effort requires'];
        yield 'OpenAI' => [['openAiThinking' => false], GatewayFeature::OpenAiThinking, 'Explicit OpenAI chat-template thinking requires'];
        yield 'output' => [['outputTokens' => 900], GatewayFeature::OutputTokens, 'Explicit output requires'];
        yield 'output nobody would record' => [['outputTokens' => 900], GatewayFeature::OutputBudgetRecord, 'Explicit output requires'];
    }

    /** @param array<string, mixed> $agent */
    #[DataProvider('profiles')]
    public function testADeclaredProfileItsGatewayCannotCarryIsRefusedByName(array $agent, GatewayFeature $missing, string $why): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($why);

        $this->build($this->house($agent), ['admits' => static fn (GatewayFeature $asked): bool => $asked !== $missing]);
    }

    public function testWithoutADeclaredWindowOnlyWhatWasAskedForTravels(): void
    {
        $house = $this->house();
        $board = new class () implements PlanBoard {
            public function current(): string
            {
                return 'the plan';
            }
        };

        self::assertNull(self::held($this->build($house), 'planBoard'));
        self::assertFalse(self::held($this->build($house), 'lazyTools'));
        self::assertSame($board, self::held($this->build($house, board: $board), 'planBoard'));
        self::assertTrue(self::held($this->build($house, lazy: true), 'lazyTools'));
        self::assertNull(self::held($this->build($house, lazy: true), 'outputTokens'));
    }

    /** The output budget is derived from the window where it can be carried and recorded; a declared one wins. */
    public function testTheOutputBudgetComesFromTheWindowUnlessItIsDeclared(): void
    {
        $derived = self::held($this->build($this->house(['contextTokens' => 32768])), 'outputTokens');
        self::assertIsInt($derived);
        self::assertGreaterThan(0, $derived);

        self::assertSame(900, self::held($this->build($this->house(['contextTokens' => 32768, 'outputTokens' => 900])), 'outputTokens'));
        self::assertNull(self::held($this->build($this->house(['contextTokens' => 32768]), ['admits' => static fn (GatewayFeature $f): bool => $f !== GatewayFeature::OutputTokens]), 'outputTokens'));
    }

    public function testADeclaredDiagnosticPutsItsJudgeInTheLoop(): void
    {
        $house = $this->diagnosing();

        self::assertInstanceOf(SessionDiagnosticJudge::class, self::held($this->build($house), 'answerJudge'));

        $house->scope = new LegScope();
        self::assertNull(self::held($this->build($house), 'answerJudge'), 'no session speaks, so there is none to read a criterion from');
    }

    public function testADiagnosticWhoseJudgeCannotExistStopsTheRun(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The diagnostic answer judge is unavailable.');

        $this->build($this->diagnosing(), ['admits' => static fn (GatewayFeature $f): bool => $f !== GatewayFeature::AnswerJudge]);
    }

    public function testAReportTaskIsJudgedOnlyInTheSessionThatDeclaresExactlyIt(): void
    {
        $house = $this->house();
        $house->sessions->start('s', 'Report');
        $house->scope = new LegScope(promptSession: $house->sessions->load('s'));
        $task = CallerReportTask::failedReadOnlyAttempt('s', 'task', 'shelf_read');
        $running = ['reportTask' => static fn (): CallerReportTask => $task];

        self::assertSame('report_task_factory_declaration', $this->refusal($house, $running), 'nobody declared it');
        ReportTaskContract::record($house->events, $task, ObservedExecutor::unknown());
        self::assertInstanceOf(SessionReportTaskJudge::class, self::held($this->build($house, $running), 'answerJudge'));

        $another = CallerReportTask::failedReadOnlyAttempt('s', 'another-task', 'shelf_read');
        self::assertSame('report_task_factory_declaration', $this->refusal($house, ['reportTask' => static fn (): CallerReportTask => $another]), 'the session declares a different one');
        self::assertSame('report_task_factory_binding', $this->refusal($house, $running + ['events' => static fn (): null => null]));
        $house->scope = new LegScope();
        self::assertSame('report_task_factory_binding', $this->refusal($house, $running), 'another session is speaking');
    }

    private function diagnosing(): AgentHouse
    {
        $house = $this->house();
        $house->sessions->start('s', 'Diagnose');
        DiagnosticContract::record($house->events, 's', DiagnosticJudgeTest::criterion() + ['output' => 'json_schema'], ObservedExecutor::unknown());
        $house->scope = new LegScope(promptSession: $house->sessions->load('s'));

        return $house;
    }

    /** @param array<string, \Closure> $seams */
    private function build(AgentHouse $house, array $seams = [], ?PlanBoard $board = null, bool $lazy = false): AgentOrchestrator
    {
        return (new OrchestratorFactory($house->access(), $house->host($seams)))
            ->build(new LlmService('FAKE-key', 'MiniMax-M3', 'openai'), new GatedToolCalls(new ToolRegistry(new NullLogger())), 5, $board, $lazy, null);
    }

    /** @param array<string, \Closure> $seams */
    private function refusal(AgentHouse $house, array $seams): string
    {
        try {
            $this->build($house, $seams);
        } catch (\RuntimeException $refused) {
            return $refused->getMessage();
        }

        return 'it was built';
    }

    /**
     * What the loop was built with. Gateways up to 0.42.4 hold the output limit themselves; later ones hand it to the
     * budget they hold. Any other property that is not there still fails by its name.
     */
    private static function held(AgentOrchestrator $loop, string $property): mixed
    {
        if ($property === 'outputTokens' && !property_exists(AgentOrchestrator::class, $property)) {
            return self::held($loop, 'budget')->declaredOutputTokens();
        }

        return (new \ReflectionProperty(AgentOrchestrator::class, $property))->getValue($loop);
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
