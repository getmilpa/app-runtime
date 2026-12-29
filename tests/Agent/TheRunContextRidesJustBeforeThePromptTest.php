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
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\RunContext;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Interfaces\EventStore\EventStoreInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The start-of-invocation snapshot travels right before the prompt of the leg, not at the end of the system prompt.
 *
 * It names the previous termination and the recovery state, so it changes on every resumed leg. Inside the system prompt
 * it changed the text that comes before the tool schemas and the history, and a model server that reuses a prompt by its
 * prefix read all of it again: five resumed legs of one session sent five different system prompts that were the same
 * bytes without this block.
 *
 * @guards the system prompt of two resumed legs with the same catalogue is the same bytes; the snapshot is the user
 *         message before the prompt, with the facts RunContext states; it stays still during the leg; it never becomes
 *         part of the conversation the session keeps; without a session nothing is added
 *
 * @refuses the snapshot in the system prompt; two snapshots in one request; one that a later leg inherits
 *
 * @subject-in milpa/app-runtime
 */
final class TheRunContextRidesJustBeforeThePromptTest extends TestCase
{
    private const STEPS = 7;

    private InMemoryEventStore $events;
    private SessionStore $sessions;
    private AgentOperations $agent;
    private DIContainer $container;
    private LlmService $model;

    /** @var \ArrayObject<int, list<array<string, mixed>>> the messages of each request, in order */
    private \ArrayObject $sent;

    /** @var \ArrayObject<int, list<string>> the tools each request offered, in order */
    private \ArrayObject $offered;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->sessions = new SessionStore($this->events);
        $this->sent = new \ArrayObject();
        $this->offered = new \ArrayObject();
        $this->container = new DIContainer();
        $this->container->registerService(SessionStore::class, $this->sessions);
        $this->container->registerService(EventStoreInterface::class, $this->events);
        $this->container->registerService(Kernel::class, Kernel::boot([
            'root' => \dirname(__DIR__, 2), 'container' => $this->container, 'toolRegistry' => new ToolRegistry(new NullLogger()), 'plugins' => [],
        ]));
        $this->model = $this->createMock(LlmService::class);
        $this->model->method('generateResponse')->willReturnCallback(function (string $prompt, array $tools, array $messages): array {
            $this->sent->append(array_values($messages));
            $this->offered->append(array_column($tools, 'name'));

            // Every leg takes two requests: a call the loop turns away, then the answer.
            return \count($this->sent) % 2 === 1
                ? ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                    ['id' => 'c' . \count($this->sent), 'type' => 'function', 'function' => ['name' => 'describe_tool', 'arguments' => '{}']],
                ]]
                : ['role' => 'assistant', 'content' => 'Answer of this leg.'];
        });
        $this->agent = $this->agent(store: true);
    }

    public function testTwoResumedLegsSendTheSameSystemPromptWhileTheirRunStateDiffers(): void
    {
        $this->sessions->start('s', 'Review the fixture', AutonomyMode::Auto);
        $this->leg('Begin', 's');
        $this->leg('Continue', 's');
        $this->events->append(new Event(SessionStore::PREFIX . 's', SessionToolGate::PROGRESS_STALLED, [], $this->events->nextSeq()));
        $this->leg('Continue', 's');

        [$second, $third] = [$this->facts($this->sent[2]), $this->facts($this->sent[4])];
        self::assertSame($second['catalogue_at_start'], $third['catalogue_at_start'], 'the control: the offer did not change');
        self::assertNotSame($second['previous_run']['seq'], $third['previous_run']['seq'], 'the control: the run state did');
        self::assertSame([false, true], [$second['progress_recovery'], $third['progress_recovery']]);

        self::assertStringNotContainsString('run-context', $this->sent[2][0]['content']);
        self::assertSame('system', $this->sent[2][0]['role']);
        self::assertSame($this->sent[2][0], $this->sent[4][0], 'the system prompt is the same bytes');
    }

    public function testTheSnapshotIsTheUserMessageBeforeThePromptAndStaysStillDuringTheLeg(): void
    {
        $this->sessions->start('s', 'Review the fixture', AutonomyMode::Auto);
        $this->leg('Begin', 's');
        $before = $this->sessions->stream('s');
        $this->leg('Continue', 's');

        $first = $this->sent[2];
        $snapshot = \count($first) - 2;
        self::assertSame(['role' => 'user', 'content' => 'Continue'], $first[$snapshot + 1]);
        self::assertSame('user', $first[$snapshot]['role']);
        self::assertSame(1, $this->snapshotsIn($first));
        $facts = $this->facts($first);
        self::assertSame('milpa.run-context/v1', $facts['schema']);
        self::assertSame($this->offered[2], $facts['catalogue_at_start'], 'the catalogue is the one the request offers');
        self::assertSame(self::STEPS, $facts['step_limit']);
        // The same bytes RunContext writes for the state of the session when the leg began.
        self::assertSame(
            RunContext::section($before, 's', $facts['step_limit'], $facts['catalogue_at_start'], [
                'active' => $facts['progress_recovery'],
                'result_readers' => $facts['recorded_result_readers'],
                'argument_readers' => $facts['recorded_argument_readers'],
            ]),
            $first[$snapshot]['content'],
        );
        // The next request of the leg extends this one: nothing before its new messages moved.
        self::assertGreaterThan(\count($first), \count($this->sent[3]));
        self::assertSame($first, \array_slice($this->sent[3], 0, \count($first)));
    }

    public function testTheSnapshotNeverBecomesPartOfTheConversationTheSessionKeeps(): void
    {
        $this->sessions->start('s', 'Review the fixture', AutonomyMode::Auto);
        foreach (['Begin', 'Continue', 'Finish'] as $prompt) {
            $this->leg($prompt, 's');
        }

        self::assertStringNotContainsString('run-context', json_encode($this->sessions->stream('s'), \JSON_THROW_ON_ERROR));
        // What the last leg inherited is what was said, and only its own snapshot rides with it.
        self::assertSame(1, $this->snapshotsIn($this->sent[4]));
        self::assertSame(['role' => 'user', 'content' => 'Begin'], $this->sent[4][1]);
        self::assertStringStartsWith('Runtime state at the start of this invocation.', $this->sent[4][\count($this->sent[4]) - 2]['content']);
    }

    public function testWithoutASessionNothingIsAdded(): void
    {
        $this->agent = $this->agent(store: false);
        $this->leg('Just answer');

        self::assertSame(['system', 'user'], array_column($this->sent[0], 'role'));
        self::assertSame('Just answer', $this->sent[0][1]['content']);
        self::assertSame(0, $this->snapshotsIn($this->sent[0]));
    }

    /** The operation of the package with its real loop, and a model that only records what it is sent. */
    private function agent(bool $store): AgentOperations
    {
        return new class ($this->container, $this->model, $store) extends AgentOperations {
            public function __construct(DIContainer $container, private readonly LlmService $model, private readonly bool $store)
            {
                parent::__construct($container);
            }

            protected function sessions(): ?SessionStore
            {
                return $this->store ? parent::sessions() : null;
            }

            protected function orchestrator(LlmService $modeloRemoto, GatedToolCalls $cliente, int $pasos, ?PlanBoard $tablero, bool $lazyTools, ?SessionProgressProbe $sonda): AgentOrchestrator
            {
                return new AgentOrchestrator($this->model, $cliente, $pasos);
            }
        };
    }

    private function leg(string $prompt, ?string $session = null): void
    {
        $sent = \count($this->sent);
        $previous = getenv('OPENAI_API_KEY');
        putenv('OPENAI_API_KEY=fixture-key');
        try {
            foreach ($this->agent->operations() as $operation) {
                if ($operation->name === 'agent') {
                    $result = ($operation->handler)(['prompt' => $prompt, 'steps' => self::STEPS] + ($session === null ? [] : ['session' => $session]));
                }
            }
        } finally {
            $previous === false ? putenv('OPENAI_API_KEY') : putenv('OPENAI_API_KEY=' . $previous);
        }
        self::assertTrue($result['ok'] ?? false, json_encode($result ?? null, \JSON_THROW_ON_ERROR));
        self::assertCount($sent + 2, $this->sent, 'each leg makes its two requests');
    }

    /** @param list<array<string, mixed>> $messages */
    private function snapshotsIn(array $messages): int
    {
        return substr_count(json_encode(array_column($messages, 'content'), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), '<run-context>');
    }

    /**
     * The facts of the one snapshot of a request, wherever it rides.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return array<string, mixed>
     */
    private function facts(array $messages): array
    {
        self::assertSame(1, preg_match('~<run-context>\n(.*?)\n</run-context>~s', implode("\n", array_column($messages, 'content')), $match));

        return json_decode($match[1], true, flags: \JSON_THROW_ON_ERROR);
    }
}
