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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What a stall does to a turn and to the one after it, through the real `agent` operation: its gate, its door, its
 * probe, its loop and the termination it records. Only the model is scripted (getmilpa/framework#269).
 *
 * @guards a stalled leg going on after a mistyped `agent_result`, and the next invocation starting free of the stall
 *         the one before it ended on
 *
 * @refuses a read inside the turn that stalled
 *
 * @subject-in milpa/app-runtime
 */
final class AStalledTurnThroughTheRealAgentTest extends TestCase
{
    private const SESSION = 's1';

    private string $root;
    private SessionStore $sessions;
    private InMemoryEventStore $events;
    private DIContainer $container;
    private string|false $previousKey = false;

    /** @var list<string> what the last tool answered, as the model read it at each call of the invocation in course */
    private array $heard = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-stalled-turn-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o775, true);
        file_put_contents($this->root . '/config/operations.php', "<?php\n\nreturn [\n    \\" . ShelfOperations::class . "::class,\n    \\" . SessionOperations::class . "::class,\n];\n");
        ShelfOperations::$read = [];
        $this->events = new InMemoryEventStore();
        $this->sessions = new SessionStore($this->events);
        $this->sessions->start(self::SESSION, 'Read the shelf', AutonomyMode::Auto);
        $this->container = new DIContainer();
        $this->container->registerService(SessionStore::class, $this->sessions);
        $this->container->registerService(EventStoreInterface::class, $this->events);
        $this->container->registerService(Kernel::class, Kernel::boot([
            'root' => $this->root, 'container' => $this->container, 'toolRegistry' => new ToolRegistry(new NullLogger()), 'plugins' => [],
        ]));
        $this->previousKey = getenv('OPENAI_API_KEY');
        putenv('OPENAI_API_KEY=fixture-key');
    }

    protected function tearDown(): void
    {
        $this->previousKey === false ? putenv('OPENAI_API_KEY') : putenv('OPENAI_API_KEY=' . $this->previousKey);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAMistypedReaderDoesNotEndTheLegThatStalled(): void
    {
        $result = $this->agent([
            ...$this->readsUntilItStalls(),
            ['agent_result', ['session' => self::SESSION . '-', 'seq' => 1]],
            fn (): array => ['agent_result', ['session' => self::SESSION, 'seq' => $this->firstCall()]],
            'The first page was the one I needed.',
        ]);

        self::assertSame('progress_stalled', $result['termination']['reason'] ?? null, 'it ends on its own stall, not on the typo: ' . json_encode($result));
        self::assertCount(7, $this->heard, 'the model was asked again after the typo, and again after correcting it');
        self::assertStringContainsString('Progress recovery:', $this->heard[5], 'it was told why');
        self::assertStringNotContainsString('Progress recovery:', $this->heard[6]);
        self::assertStringContainsString('what page 1 says', $this->heard[6], 'and read the bytes the session had kept');
    }

    public function testTheTurnAfterAStalledOneMayReadFromItsFirstStep(): void
    {
        $stalled = $this->agent([...$this->readsUntilItStalls(), ['shelf_read', ['page' => 5]], 'I am still thinking about it.']);

        self::assertSame('progress_stalled', $stalled['termination']['reason'] ?? null, (string) json_encode($stalled));
        self::assertSame([1, 2, 3, 4], ShelfOperations::$read, 'the control: inside the turn that stalled, no more reading');
        self::assertStringContainsString('Progress recovery:', $this->heard[5]);

        $next = $this->agent([['shelf_read', ['page' => 6]], 'The shelf is empty.']);

        self::assertSame([1, 2, 3, 4, 6], ShelfOperations::$read, 'the next turn reads at its first step');
        self::assertStringNotContainsString('Progress recovery:', $this->heard[1]);
        self::assertSame('final_answer', $next['termination']['reason'] ?? null, (string) json_encode($next));
        self::assertCount(1, array_filter($this->sessions->stream(self::SESSION), static fn (Event $event): bool => $event->type === SessionToolGate::PROGRESS_STALLED));
    }

    /** The sequence the session gave its first recorded call. */
    private function firstCall(): int
    {
        foreach ($this->sessions->stream(self::SESSION) as $event) {
            if ($event->type === 'session.tool_called') {
                return $event->seq;
            }
        }
        self::fail('No call was recorded');
    }

    /** @return list<array{string, array<string, mixed>}> */
    private function readsUntilItStalls(): array
    {
        return array_map(static fn (int $page): array => ['shelf_read', ['page' => $page]], range(1, SessionProgressProbe::STALL_AFTER_CALLS));
    }

    /**
     * One invocation of the operation, with a model that follows the script and has nothing to say past it.
     *
     * @param list<string|array{string, array<string, mixed>}|\Closure(): array{string, array<string, mixed>}> $script an answer, or the call of a tool
     *
     * @return array<string, mixed>
     */
    private function agent(array $script): array
    {
        $this->heard = [];
        $llm = $this->createMock(LlmService::class);
        $llm->method('generateResponse')->willReturnCallback(function (string $prompt, array $tools, array $messages) use (&$script): array {
            $answered = array_column(array_filter($messages, static fn (array $message): bool => $message['role'] === 'tool'), 'content');
            $this->heard[] = (string) end($answered);
            // The fact the real client's observer leaves, which is what the probe counts.
            $this->events->append(new Event(SessionStore::PREFIX . self::SESSION, 'session.model_called', [], $this->events->nextSeq()));
            $next = array_shift($script) ?? 'Nothing else.';
            $next = $next instanceof \Closure ? $next() : $next;

            return \is_string($next) ? ['role' => 'assistant', 'content' => $next] : ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                'id' => uniqid('call'), 'type' => 'function', 'function' => ['name' => $next[0], 'arguments' => json_encode($next[1])],
            ]]];
        });
        $operations = new ScriptedModelOperations($this->container);
        $operations->model = $llm;
        foreach ($operations->operations() as $operation) {
            if ($operation->name === 'agent') {
                return ($operation->handler)(['prompt' => 'Continue', 'session' => self::SESSION]);
            }
        }
        self::fail('The agent operation was not offered');
    }
}

/** A shelf whose pages can be read. */
final class ShelfOperations implements CommandProvider
{
    /** @var list<int> the pages that were read */
    public static array $read = [];

    public function __construct(DIContainerInterface $container)
    {
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        return [new Operation(
            'shelf:read',
            'Read one page of the shelf',
            static function (array $input): array {
                self::$read[] = $input['page'];

                return ['ok' => true, 'says' => 'what page ' . $input['page'] . ' says'];
            },
            inputSchema: ['type' => 'object', 'properties' => ['page' => ['type' => 'integer', 'description' => 'Which one']]],
            effects: EffectProfile::readOnly()
        )];
    }
}

/** The operation as it is, asking a scripted model through its own door, with its own probe. */
final class ScriptedModelOperations extends AgentOperations
{
    public ?LlmService $model = null;

    protected function orchestrator(LlmService $modeloRemoto, GatedToolCalls $cliente, int $pasos, ?PlanBoard $tablero, bool $lazyTools, ?SessionProgressProbe $sonda): AgentOrchestrator
    {
        \assert($this->model !== null);

        return new AgentOrchestrator($this->model, $cliente, $pasos, progressProbe: $sonda);
    }
}
