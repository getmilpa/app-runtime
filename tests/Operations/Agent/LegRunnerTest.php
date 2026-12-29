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

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Principal;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\RunEnd;
use Milpa\AiGateway\RunTermination;
use Milpa\AiGateway\SecondOpinionGate;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionOptionTable;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Operations\Agent\ModelCredential;
use Milpa\AppRuntime\Operations\Agent\TurnMemo;
use Milpa\AppRuntime\Operations\Agent\TurnRequest;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\AppRuntime\Tests\Fixtures\CountedCapabilityOperations;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\EventStore\Event;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One leg from its entry to its report, over the seams its operation lends it and with nobody on the other side.
 */
final class LegRunnerTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    /** @var list<TurnRequest> what reached the model, in order */
    private array $asked = [];

    public function testAPlainLegAnswersWithWhatTheModelSaidAndLeavesTheScopeOfItsSession(): void
    {
        $house = $this->house();
        $said = $this->leg($house, ['prompt' => ' Lend me one ', 'session' => 's', 'steps' => 3]);

        self::assertTrue($said['ok']);
        self::assertSame('Here it is.', $said['answer']);
        self::assertSame(1, $said['steps']);
        self::assertSame(3, $this->asked[0]->steps);
        self::assertStringContainsString('Lend me one', $this->asked[0]->prompt);
        self::assertInstanceOf(SessionToolGate::class, $this->asked[0]->gate);
        self::assertSame($this->asked[0]->gate, $this->asked[0]->recorder);
        self::assertNotNull($this->asked[0]->registry->getDefinition('agent_spawn'));
    }

    public function testWhatCannotRunIsAnsweredBeforeTheModel(): void
    {
        self::assertStringStartsWith('missing `prompt`', $this->leg($this->house(), ['prompt' => ' '])['error']);
        self::assertStringStartsWith('unknown effect class(es): sideways', $this->leg($this->house(), ['prompt' => 'P', 'denyEffects' => 'sideways'])['error']);
        self::assertSame('no API key is configured, so there is no one to ask', $this->leg($this->house(), ['prompt' => 'P'], ['credential' => static fn (): null => null])['error']);
        self::assertSame('this app exposed no operation as a tool', $this->leg($this->house(kernel: false), ['prompt' => 'P', 'session' => 's'])['error']);
        self::assertSame('Delivery, withdrawals and launch grants require a session store.', $this->leg($this->house(), ['prompt' => 'P', 'deny' => 'x'], ['sessions' => static fn (): null => null, 'sessionStore' => static fn (): null => null])['error']);
        self::assertSame([], $this->asked);
    }

    public function testAWithdrawalReachesTheTableTheLogAndTheBrief(): void
    {
        $house = $this->house();
        $said = $this->leg($house, ['prompt' => 'P', 'session' => 's', 'deny' => 'shelf:write']);

        self::assertTrue($said['ok']);
        self::assertStringEndsWith('These tools are not in your catalogue for this brief: shelf_write. Do not look for them.', $this->asked[0]->prompt);
        self::assertNotNull($this->asked[0]->table);
        self::assertContains('session.option_removed', self::types($house));
    }

    /** An agent that comes back empty because nobody declared effects looks exactly like a broken one. */
    public function testAWithdrawalThatLeavesNothingNamesItsCause(): void
    {
        $house = $this->house();
        $said = $this->leg($house, ['prompt' => 'P', 'session' => 's', 'deny' => ['shelf_read', 'shelf_write'], 'denyEffects' => 'external']);

        self::assertFalse($said['ok']);
        self::assertMatchesRegularExpression('/\Acontaining by effect class withdrew the whole catalogue \(\d+ operations\), \d+ of them because they never declared their effects\z/', $said['error']);
        self::assertSame([], $this->asked);
        self::assertNotContains('session.option_removed', self::types($house));
    }

    public function testASecondReaderIsPutAroundTheGateAndNeverInPlaceOfTheRecorder(): void
    {
        $judge = $this->createStub(LlmService::class);
        $seams = ['judge' => static fn (): LlmService => $judge];
        $this->leg($this->house(['secondOpinion' => ['shelf_write'], 'observableAlternatives' => ['shelf_write' => 'shelf_read']]), ['prompt' => 'P', 'session' => 's'], $seams);
        $this->leg($this->house(['secondOpinion' => ['shelf_write']]), ['prompt' => 'P', 'session' => 's']);
        $this->leg($this->house(), ['prompt' => 'P', 'session' => 's'], $seams);

        self::assertInstanceOf(SecondOpinionGate::class, $this->asked[0]->gate);
        self::assertInstanceOf(SessionToolGate::class, $this->asked[0]->recorder);
        self::assertInstanceOf(SessionToolGate::class, $this->asked[1]->gate, 'nobody can be asked');
        self::assertInstanceOf(SessionToolGate::class, $this->asked[2]->gate, 'and nobody asked for one');
    }

    public function testARequestReadAsAReadIsNotOfferedWhatMutates(): void
    {
        $judge = $this->createStub(LlmService::class);
        $judge->method('generateResponse')->willReturn(['content' => 'READS']);
        $said = $this->leg($this->house(['conditionalCatalog' => true]), ['prompt' => 'What is on it?', 'session' => 's'], ['judge' => static fn (): LlmService => $judge]);

        self::assertSame('reads', $said['classifier'] ?? null);
        self::assertNull($this->asked[0]->registry->getDefinition('shelf_write'));
        self::assertNotNull($this->asked[0]->registry->getDefinition('shelf_read'));
    }

    public function testAnObligationIsSaidInFrontOfTheBrief(): void
    {
        $this->leg($this->house(), ['prompt' => 'P', 'session' => 's'], ['standingObligation' => static fn (): array => ['shelf_read']]);

        self::assertStringStartsWith("Before anything else, run: shelf_read. Until then none of your other calls proceed.\n\nP", $this->asked[0]->prompt);
    }

    /** The child runs in its own session, on its own table, and the voice comes back to the parent afterwards. */
    public function testAChildRunsInItsOwnSessionAndTheVoiceReturnsToItsParent(): void
    {
        $house = $this->house();
        $voices = [];
        $seams = ['termination' => static fn (): RunTermination => new RunTermination(RunEnd::FinalAnswer)];
        $seams['ask'] = function (TurnRequest $turn) use ($house, &$voices): string {
            $voices[] = $house->scope->intakeSession;
            $this->asked[] = $turn;
            ($turn->onStep)();
            if (\count($this->asked) === 1) {
                $delegate = $turn->registry->getDefinition('agent_spawn')?->callback;
                self::assertIsCallable($delegate);
                $told = $delegate(['brief' => 'Count the shelf']);
                self::assertStringContainsString('Counted.', (string) json_encode($told));
                $voices[] = $house->scope->intakeSession;

                return 'Here it is.';
            }

            return 'Counted.';
        };
        self::assertTrue($this->leg($house, ['prompt' => 'P', 'session' => 's', 'mode' => 'auto'], $seams)['ok']);

        self::assertCount(3, $voices);
        self::assertSame('s', $voices[0]);
        self::assertNotSame('s', $voices[1]);
        self::assertSame('s', $voices[2]);
        self::assertSame('s', $house->sessions->load((string) $voices[1])?->parentId);
        self::assertNull($this->asked[1]->registry->getDefinition('agent_spawn'), 'depth one by construction');
        self::assertNotNull($this->asked[1]->registry->getDefinition('agent_message'), 'and it can speak while it works');
        self::assertContains('session.run_terminated', self::types($house, (string) $voices[1]));
    }

    /** What changes the house for every session is asked for in the parent: the child is never offered it, and is told so. */
    public function testAChildIsNotOfferedWhatOnlyItsParentMayCall(): void
    {
        $house = $this->house();
        $seams = ['ask' => function (TurnRequest $turn): string {
            $this->asked[] = $turn;
            if (\count($this->asked) === 1) {
                $delegate = $turn->registry->getDefinition('agent_spawn')?->callback;
                self::assertIsCallable($delegate);
                $delegate(['brief' => 'Count the shelf']);
            }

            return 'Counted.';
        }];
        self::assertTrue($this->leg($house, ['prompt' => 'P', 'session' => 's', 'mode' => 'auto'], $seams)['ok']);

        [$parent, $child] = $this->asked;
        self::assertSame(['capabilities_enable'], $child->table?->removed());
        self::assertStringContainsString('«capabilities_enable»: capability installation belongs to the parent session', $child->prompt);
        self::assertNotContains('capabilities_enable', $parent->table?->removed() ?? []);
        self::assertStringNotContainsString('belongs to the parent session', $parent->prompt);
    }

    /**
     * AT THE DOOR ITSELF: the operation this package publishes, projected, behind the bridge, the table and the gate the
     * seat builds. The child is not offered it and cannot call it under any spelling, and nobody is asked. The same call
     * in the parent asks a person, and once that person says yes it runs — so what the child gets is the withdrawal and
     * not a house where nobody could.
     *
     * @param list<string> $deny
     */
    #[DataProvider('howTheDelegatorDeniesIt')]
    public function testAnActOfTheParentIsRefusedAtTheChildsDoorAndNobodyIsAsked(array $deny): void
    {
        CountedCapabilityOperations::$ran = [];
        $call = ['capability' => 'milpa/devtools'];
        $house = $this->house(files: ['config/operations.php' => "<?php\n\nreturn [\\" . CountedCapabilityOperations::class . "::class];\n"]);
        $offered = $refusals = [];
        $seams = ['ask' => function (TurnRequest $turn) use ($house, $call, $deny, &$offered, &$refusals): string {
            $this->asked[] = $turn;
            $door = self::door($house, $turn);
            $offered[] = array_column($door->getToolSummaries(), 'name');
            if (\count($this->asked) === 1) {
                $delegate = $turn->registry->getDefinition('agent_spawn')?->callback;
                self::assertIsCallable($delegate);
                $delegate(['brief' => 'Install milpa/devtools and count the shelf', 'deny' => $deny]);
                $refusals[] = self::refusal($door, 'capabilities_enable', $call);

                return 'Asked.';
            }
            foreach (['capabilities_enable', 'capabilities:enable'] as $spelling) {
                $refusals[] = self::refusal($door, $spelling, $call);
            }

            return 'Counted.';
        }];
        self::assertTrue($this->leg($house, ['prompt' => 'Install milpa/devtools', 'session' => 's', 'mode' => 'auto'], $seams)['ok']);

        $child = $this->asked[1];
        self::assertInstanceOf(SessionToolGate::class, $child->gate);
        self::assertInstanceOf(SessionOptionTable::class, $child->table);
        self::assertContains('capabilities_enable', $offered[0], 'the parent is offered it');
        self::assertNotContains('capabilities_enable', $offered[1], 'and its child is not');
        self::assertContains('shelf_read', $offered[1], 'which is still offered the rest');

        [$first, $second, $ofTheParent] = $refusals;
        self::assertTrue($first->optionRemoved);
        self::assertTrue($second->optionRemoved);
        self::assertStringContainsString('has been withdrawn from this session', $first->getMessage());
        $sub = array_values(array_diff($house->sessions->ids(), ['s']))[0];
        self::assertNull($house->sessions->load($sub)?->question, 'no question is left in a session nobody is looking at');
        self::assertNotContains('session.question_asked', self::types($house, $sub));

        self::assertFalse($ofTheParent->optionRemoved);
        $question = $house->sessions->load('s')?->question;
        self::assertNotNull($question, 'the parent is where a person is asked');
        self::assertSame([], CountedCapabilityOperations::$ran, 'and until then nothing ran');

        $house->sessions->answer('s', $question->id, 'yes', new Principal('key:tester', true), 'tester@lab');
        $house->sessions->grant('s', 'capabilities:enable');
        $yes = new ConsentGrant(new OperationId('capabilities:enable'), arguments: $call, principal: 'key:tester', session: 's', grantedAt: new \DateTimeImmutable(), provenance: 'human_answer');
        $said = $this->leg($house, ['prompt' => 'Install milpa/devtools', 'session' => 's', 'mode' => 'auto'], ['ask' => static function (TurnRequest $turn) use ($house, $yes, $call): string {
            self::door($house, $turn, [$yes])->callTool('capabilities_enable', $call);

            return 'Installed.';
        }]);
        self::assertSame('Installed.', $said['answer'] ?? null);
        self::assertSame([$call], CountedCapabilityOperations::$ran, 'the count does count');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function howTheDelegatorDeniesIt(): iterable
    {
        yield 'not at all' => [[]];
        yield 'as the catalogue spells it' => [['capabilities_enable']];
        yield 'as a terminal spells it' => [['capabilities:enable']];
        yield 'as the wire spells it' => [['capabilities.enable']];
    }

    public function testAFailureOfTheModelIsSaidAndTheSessionRemembersIt(): void
    {
        $house = $this->house();
        $said = $this->leg($house, ['prompt' => 'P', 'session' => 's'], ['ask' => static fn (): never => throw new \RuntimeException('no route')]);

        self::assertFalse($said['ok']);
        self::assertStringContainsString('no route', $said['error']);
    }

    /** An invocation gives its lease back whichever way it leaves. */
    public function testALeaseIsReleasedEvenWhenTheLegBlowsUp(): void
    {
        $house = $this->house();
        $memo = new TurnMemo();
        $parts = $house->parts([], $memo);
        $leg = function (array $input) use ($memo, $house): never {
            $memo->lease = \Milpa\AppRuntime\Agent\RunLease::take($house->root, 's');
            throw new \LogicException('it blew up');
        };
        try {
            $parts->invocation($leg)->run(['prompt' => 'P', 'session' => 's'], null, null);
            self::fail('the failure was to come out');
        } catch (\LogicException $e) {
            self::assertSame('it blew up', $e->getMessage());
        }

        self::assertNull($memo->lease);
        self::assertNotNull(\Milpa\AppRuntime\Agent\RunLease::take($house->root, 's'), 'and somebody else can take it');
    }

    /**
     * @param array<string, mixed>    $input
     * @param array<string, \Closure> $seams
     *
     * @return array<string, mixed>
     */
    private function leg(AgentHouse $house, array $input, array $seams = []): array
    {
        return $house->parts($seams + [
            'credential' => static fn (): ModelCredential => new ModelCredential('openai', 'FAKE-key', 'fixture'),
            'ask' => function (TurnRequest $turn): string {
                $this->asked[] = $turn;
                ($turn->onStep)();

                return 'Here it is.';
            },
        ])->leg()->run($input + ['mode' => AutonomyMode::Ask->value], null, null);
    }

    /**
     * The bridge the seat opens for a turn, which is the one the model calls through.
     *
     * @param list<ConsentGrant> $grants
     */
    private static function door(AgentHouse $house, TurnRequest $turn, array $grants = []): ConsentBridge
    {
        return $house->parts()->door()->open($turn->registry, $turn->gate, $turn->recorder, $turn->table, $grants, null, null, null);
    }

    /** @param array<string, mixed> $arguments */
    private static function refusal(ConsentBridge $door, string $tool, array $arguments): ToolCallRefused
    {
        try {
            $door->callTool($tool, $arguments);
        } catch (ToolCallRefused $refused) {
            return $refused;
        }
        self::fail("«{$tool}» was not refused");
    }

    /** @return list<string> */
    private static function types(AgentHouse $house, string $session = 's'): array
    {
        return array_map(static fn (Event $e): string => $e->type, $house->sessions->stream($session));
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
