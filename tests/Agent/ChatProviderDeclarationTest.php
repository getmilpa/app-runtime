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
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\ChatProviderDeclaration;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Operations\Agent\ToolTable;
use Milpa\AppRuntime\Operations\ConfigOperations;
use Milpa\AppRuntime\Sequence\GovernedDoor;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @guards a permission to declare a credential in chat names an external file, including after a restart
 *
 * @refuses an inline value before a question, tool receipt or confirmation can carry it
 *
 * @subject-in milpa/app-runtime
 */
final class ChatProviderDeclarationTest extends TestCase
{
    private const KEY = 'partner.webhookSecret';

    private AgentHouse $house;
    private ToolRegistry $registry;
    private string $file;
    private string $secret;

    /** @var list<Operation> */
    private array $operations;

    protected function setUp(): void
    {
        $this->house = new AgentHouse(plugins: []);
        $this->operations = ConfigOperations::para($this->house->root)->operations();
        $registry = $this->house->parts()->table()->assemble($this->operations);
        self::assertInstanceOf(ToolRegistry::class, $registry);
        $this->registry = $registry;
        $this->house->sessions->start('s', 'Declare a webhook credential.', AutonomyMode::Ask);
        $this->secret = bin2hex(random_bytes(19));
        $file = tempnam(sys_get_temp_dir(), 'provider-input-');
        self::assertIsString($file);
        $this->file = $file;
        file_put_contents($file, $this->secret . "\nsecond line\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->file)) {
            unlink($this->file);
        }
        $this->house->demolish();
    }

    public function testDiscoveryOnlyNarrowsTheChatCopy(): void
    {
        $original = array_column($this->registry->getToolSummaries(), null, 'name');
        self::assertArrayHasKey('value', $original['provider_declare']['inputSchema']['properties']);
        foreach ([$this->door()->getToolSummaries(), ToolTable::summaries($this->registry, $this->operations)] as $offer) {
            $byName = array_column($offer, null, 'name');
            $schema = $byName['provider_declare']['inputSchema'];
            self::assertSame(['key', 'file', 'forget'], array_keys($schema['properties']));
            self::assertFalse($schema['additionalProperties']);
            self::assertStringContainsString('outside', $schema['properties']['file']['description']);
            self::assertSame($original['config_set']['inputSchema'], $byName['config_set']['inputSchema']);
        }
        self::assertSame(json_encode($original), json_encode(array_column($this->registry->getToolSummaries(), null, 'name')));
    }

    public function testAFiniteSequenceKeepsItsOwnContractAndStillAsksForConsent(): void
    {
        $root = $this->house->root;
        mkdir($root . '/config');
        file_put_contents($root . '/config/operations.php', '<?php return [' . ConfigOperations::class . '::class];');
        $kernel = $this->house->access()->kernel();
        $session = $this->house->sessions->load('s');
        self::assertNotNull($kernel);
        self::assertNotNull($session);
        $sequence = GovernedDoor::open($kernel, $root, $this->house->sessions, $session, 'Run the sequence.');
        $offer = array_column($sequence->getToolSummaries(), null, 'name');
        self::assertArrayHasKey('value', $offer['provider_declare']['inputSchema']['properties']);
        $call = ['key' => self::KEY, 'value' => $this->secret];
        try {
            $sequence->callTool('provider:declare', $call);
            self::fail('The sequence must ask first.');
        } catch (ToolCallRefused) {
            $question = $this->house->sessions->load('s')?->question;
            self::assertNotNull($question);
            self::assertSame($call, json_decode((string) $question->why, true)['arguments']);
        }
        self::assertSame([], SecretOverlay::sobre([], $root));
    }

    public function testAnotherToolThatUsesTheWordProviderKeepsItsArguments(): void
    {
        foreach (['provider_declare_status', 'otherprovider_declare', 'provider_detail'] as $name) {
            self::assertFalse(ChatProviderDeclaration::refuses($name, ['value' => 'ordinary input']));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'tool' => ['provider_declare', 'plain'];
        yield 'operation' => ['provider:declare', 'plain'];
        yield 'tool namespace' => ['functions.provider_declare', 'plain'];
        yield 'case' => ['Provider_Declare', 'plain'];
        yield 'separator' => ['provider-declare', 'plain'];
        yield 'padded' => [' provider_declare ', 'plain'];
        yield 'mixed' => ['provider_declare', 'both'];
        yield 'even when forgetting' => ['provider_declare', 'remove'];
        yield 'wrong type' => ['provider_declare', 'nested'];
        yield 'explicit null' => ['provider_declare', 'null'];
        yield 'missing reference' => ['provider_declare', 'missing'];
        yield 'relative reference' => ['provider_declare', 'relative'];
        yield 'additional input' => ['provider_declare', 'other'];
        yield 'malformed deletion' => ['provider_declare', 'forget'];
        yield 'two intents' => ['provider_declare', 'both intents'];
        yield 'invalid file name' => ['provider_declare', 'line'];
    }

    #[DataProvider('refused')]
    public function testTheRefusalPrecedesConsentAndKeepsNoInput(string $name, string $case): void
    {
        $arguments = ['key' => self::KEY] + match ($case) {
            'both' => ['value' => $this->secret, 'file' => $this->file],
            'remove' => ['value' => $this->secret, 'forget' => true],
            'nested' => ['value' => ['text' => $this->secret]],
            'null' => ['value' => null, 'file' => $this->file],
            'missing' => [],
            'relative' => ['file' => $this->secret],
            'other' => ['file' => $this->file, 'extra' => $this->secret],
            'forget' => ['file' => $this->file, 'forget' => $this->secret],
            'both intents' => ['file' => $this->file, 'forget' => true],
            'line' => ['file' => "/file\n" . $this->secret],
            default => ['value' => $this->secret],
        };
        try {
            $this->door()->callTool($name, $arguments);
            self::fail('The chat tool must stop the turn.');
        } catch (ToolCallRefused $refusal) {
            self::assertTrue($refusal->optionRemoved, 'the refusal returns to the model so it can correct the call without aborting the leg');
            self::assertStringContainsString('file', $refusal->getMessage());
            self::assertStringNotContainsString($this->secret, $refusal->getMessage());
        }
        self::assertNull($this->house->sessions->load('s')?->question);
        $receipts = [];
        foreach ($this->house->sessions->stream('s') as $event) {
            self::assertStringNotContainsString($this->secret, (string) json_encode($event->payload));
            if ($event->type === 'session.tool_called') {
                $receipts[] = $event->payload;
            }
        }
        self::assertCount(1, $receipts);
        self::assertFalse($receipts[0]['ok']);
        self::assertSame([], $receipts[0]['arguments']);
        self::assertSame([], SecretOverlay::sobre([], $this->house->root));
    }

    public function testAFileStillAsksForConsent(): void
    {
        $this->ask(['key' => self::KEY, 'file' => $this->file]);
    }

    public function testForgettingWithoutAValueStillAsksForConsent(): void
    {
        $this->ask(['key' => self::KEY, 'forget' => true]);
    }

    public function testAnUnofferedCallCannotPutItsArgumentsInTheLog(): void
    {
        $this->door()->turnedAway('provider:declare', ['key' => self::KEY, 'value' => $this->secret], 'Not offered');
        $calls = [];
        foreach ($this->house->sessions->stream('s') as $event) {
            if ($event->type === 'session.tool_called') {
                $calls[] = $event->payload;
            }
        }
        self::assertCount(1, $calls);
        self::assertSame([], $calls[0]['arguments']);
        self::assertFalse($calls[0]['ok']);
        self::assertStringNotContainsString($this->secret, (string) json_encode($calls));
    }

    public function testEvenAnOlderExactGrantCannotReplayAnInlineCredential(): void
    {
        $input = ['key' => self::KEY, 'value' => $this->secret];
        $door = $this->door($input);
        try {
            $door->callTool('provider:declare', $input);
            self::fail('An old grant cannot reintroduce a credential into chat.');
        } catch (ToolCallRefused $refusal) {
            self::assertTrue($refusal->optionRemoved);
            self::assertStringContainsString('file', $refusal->getMessage());
        }
        self::assertSame([], $door->consentChain());
        self::assertSame([], SecretOverlay::sobre([], $this->house->root));
    }

    public function testAFileGrantWritesOnlyTheFirstLineAndNeverItsMask(): void
    {
        $input = ['key' => self::KEY, 'file' => $this->file];
        $door = $this->door($input);
        $result = $door->callTool('provider_declare', $input);
        self::assertTrue($result['ok']);
        self::assertSame(['partner' => ['webhookSecret' => $this->secret]], SecretOverlay::sobre([], $this->house->root));
        self::assertStringNotContainsString($this->secret, (string) json_encode([$result, $door->consentChain()]));
        self::assertSame($input, $door->consentChain()[0]['arguments']);
    }

    public function testAnInlineCredentialRefusalReturnsToTheModelWithoutAbortingTheLeg(): void
    {
        $heard = [];
        $step = 0;
        $secret = $this->secret;
        $llm = $this->createMock(LlmService::class);
        $llm->expects(self::exactly(2))->method('generateResponse')->willReturnCallback(
            static function (string $prompt, array $tools, array $messages) use (&$step, &$heard, $secret): array {
                ++$step;
                $heard[] = $messages[array_key_last($messages)]['content'];
                if ($step === 1) {
                    return ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                        'id' => 'call-1',
                        'type' => 'function',
                        'function' => ['name' => 'provider_declare', 'arguments' => (string) json_encode(['key' => self::KEY, 'value' => $secret])],
                    ]]];
                }

                return ['role' => 'assistant', 'content' => 'Please place the credential in a file outside this app.'];
            },
        );

        $loop = new AgentOrchestrator($llm, $this->door(), maxSteps: 4);
        $answer = $loop->run('Configure the webhook secret.');

        self::assertSame(RunEnd::FinalAnswer, $loop->termination()?->reason);
        self::assertStringContainsString('file outside this app', $answer);
        self::assertSame(ChatProviderDeclaration::REFUSAL, $heard[1]);
        self::assertStringNotContainsString($this->secret, (string) json_encode($this->house->sessions->stream('s')));
    }

    /** @param array<string, mixed> $input */
    private function ask(array $input): void
    {
        try {
            $this->door()->callTool('provider_declare', $input);
            self::fail('The session is waiting for permission.');
        } catch (ToolCallRefused $refusal) {
            self::assertFalse($refusal->optionRemoved, 'control: waiting for human consent still stops the leg');
            $question = $this->house->sessions->load('s')?->question;
            self::assertNotNull($question);
            self::assertSame($input, json_decode((string) $question->why, true)['arguments']);
            self::assertStringNotContainsString($this->secret, (string) $question->why);
        }
        self::assertSame([], SecretOverlay::sobre([], $this->house->root));
    }

    /** @param array<string, mixed>|null $approved */
    private function door(?array $approved = null): ConsentBridge
    {
        $session = $this->house->sessions->load('s');
        self::assertNotNull($session);
        $gate = $approved === null ? new SessionToolGate($this->house->sessions, $session, $this->operations, houseRoot: $this->house->root) : null;
        $grants = $approved === null ? [] : [new ConsentGrant(
            operation: new OperationId('provider_declare'),
            principal: 'cli:operator@example.invalid',
            session: 's',
            grantedAt: new \DateTimeImmutable(),
            provenance: 'session.question_answered',
            arguments: $approved,
        )];

        return $this->house->parts()->door()->open($this->registry, $gate, $gate, null, $grants, null, null, null);
    }
}
