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
use Milpa\Agent\Compactor;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\GrantedCall;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityEnrolled;
use Milpa\AppRuntime\Identity\ResidentSeat;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\ConfigOperations;
use Milpa\Command\CommandProvider;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A credential the agent asks to declare is written once, where the code reads it, and travels nowhere else.
 *
 * Measured in a house on the published runtime: a model proposed a credential for `provider:declare`, a person said
 * yes, and the house wrote it — and the same value then went out in 94 of the 94 requests that followed, and was kept
 * in the ledger by the refused call, by the call that asked for its confirmation and by every compaction. Each tool
 * RESULT was redacted before the model read it; the request that carried them was not.
 *
 * These run the real leg — the gate, the loop, the client — against a provider that keeps what it was sent.
 *
 * @guards what leaves for the provider, and what the session's log keeps, once a value is declared or proposed as a
 *         secret: the prompt, the history, the calls, their results, the summary of a compaction and the window
 *
 * @refuses an inline credential, including one proposed in a session before the file-only contract
 *
 * @subject-in milpa/app-runtime
 */
final class ASecretStaysOutOfTheConversationTest extends TestCase
{
    private const HUMAN = 'BBBB2222CCCC3333DDDD4444EEEE5555FFFF6666';

    private const SEAT = 'CCCC3333DDDD4444EEEE5555FFFF6666AAAA7777';

    private const KEY = 'partner.webhookSecret';

    private string $root;

    private string $value;

    private string $reference;

    /** @var array{agent: array<string, mixed>} */
    private array $config = ['agent' => ['compaction' => ['maxTurns' => 6, 'keepLast' => 2]]];

    private SessionStore $sessions;

    private AgentOperations $operations;

    /** @var resource|null */
    private $provider = null;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-conversation-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/storage/identity', 0o777, true);
        mkdir($this->root . '/provider');
        mkdir($this->root . '/config');
        file_put_contents($this->root . '/config/operations.php', '<?php return [' . DeclaresCredentialsHere::class . '::class];');
        // Synthetic, and new in every run.
        $this->value = 'whsec_' . bin2hex(random_bytes(12));
        $reference = tempnam(sys_get_temp_dir(), 'webhook-input-');
        self::assertIsString($reference);
        $this->reference = $reference;
        file_put_contents($reference, $this->value . "\n");
        (new FileEnrollmentStore($this->root . '/storage/identity/enrollments.json'))
            ->record(new IdentityEnrolled(self::SEAT, [...ResidentSeat::SCOPES, 'provider:declare'], 'key:' . self::HUMAN));

        $this->found();
        $this->serve();
    }

    /** Put the house together over its folder, with a session its seat opened. */
    private function found(): void
    {
        $events = new InMemoryEventStore();
        $this->sessions = new SessionStore($events);
        $this->sessions->start('s', 'Declare the webhook credential.', AutonomyMode::Ask, by: new Principal('key:' . self::SEAT, true));
        $container = new DIContainer();
        $container->registerService(Config::class, new Config($this->config));
        $container->registerService(SessionStore::class, $this->sessions);
        $container->registerService(EventStoreInterface::class, $events);
        $container->registerService(Kernel::class, Kernel::boot(['root' => $this->root, 'container' => $container, 'toolRegistry' => new ToolRegistry(new NullLogger()), 'plugins' => []]));
        $this->operations = new AgentOperations($container);
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->provider)) {
            proc_terminate($this->provider);
            proc_close($this->provider);
        }
        foreach ($this->environment as $name => $was) {
            putenv($was === false ? $name : $name . '=' . $was);
        }
        AgentEndpoint::useProviderFetcher(null);
        if (isset($this->reference)) {
            unlink($this->reference);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testADeclaredCredentialIsWrittenAndTravelsNowhereElse(): void
    {
        $this->script($this->proposal(), ['content' => 'Declared.']);
        $this->leg('Declare it.');
        $this->answer('yes');
        $this->leg('continue');
        $this->leg('continue');

        // THE CONTROL: the call a person said yes to ran with the value that was proposed, not with its mask.
        self::assertSame(['partner' => ['webhookSecret' => $this->value]], SecretOverlay::sobre([], $this->root));
        $requests = $this->requests();
        self::assertCount(3, $requests, 'one request proposed it, and two followed the declaration');
        foreach ($requests as $i => $request) {
            self::assertStringNotContainsString($this->value, $request, "request {$i} carries the credential");
        }
        self::assertStringContainsString(self::KEY, $requests[1], 'the model still reads which key was declared');
        self::assertStringContainsString(basename($this->reference), $requests[1]);
        self::assertSame([], $this->eventsThatHoldTheValue(), 'even the permission question keeps only a reference');
    }

    public function testACredentialAPersonRefusedDoesNotTravelEither(): void
    {
        $this->script($this->proposal(), ['content' => 'Understood.']);
        $this->leg('Declare it.');
        $this->answer('no');
        $this->leg('continue');

        self::assertSame([], SecretOverlay::sobre([], $this->root), 'nothing was declared, so no file of the house names the value');
        self::assertCount(2, $this->requests());
        self::assertStringNotContainsString($this->value, $this->requests()[1]);
        self::assertStringContainsString(self::KEY, $this->requests()[1]);
        self::assertSame([], $this->eventsThatHoldTheValue());
    }

    public function testLazyDiscoveryOffersTheSameFileOnlyContract(): void
    {
        $this->config['agent']['lazyTools'] = true;
        $this->found();
        $this->script($this->call('describe_tool', ['name' => 'provider_declare']), $this->proposal());
        $this->leg('Declare it.');
        $requests = $this->requests();
        self::assertCount(2, $requests);
        $tools = array_column(json_decode($requests[1], true)['tools'], 'function');
        $schema = array_column($tools, 'parameters', 'name')['provider_declare'];
        self::assertSame(['key', 'file', 'forget'], array_keys($schema['properties']));
        self::assertFalse($schema['additionalProperties']);
        self::assertNotNull($this->sessions->load('s')?->question);
        self::assertSame([], $this->eventsThatHoldTheValue());
    }

    public function testAChildHasTheSameDoorAsItsParent(): void
    {
        $this->script(
            $this->call('agent_spawn', ['brief' => 'Declare it.', 'done_when' => 'The key is installed.']),
            $this->call('provider_declare', ['key' => self::KEY, 'value' => $this->value]),
            ['content' => 'Stopped.'],
        );
        $this->leg('Delegate the declaration.');
        $this->answer('yes', 'agent_spawn');
        $this->leg('continue');
        $children = array_values(array_diff($this->sessions->ids(), ['s']));
        self::assertCount(1, $children);
        $events = $this->sessions->stream($children[0]);
        $attempts = array_values(array_filter($events, static fn (Event $event): bool => $event->type === 'session.tool_called'));
        self::assertCount(1, $attempts);
        self::assertSame('provider_declare', $attempts[0]->payload['tool']);
        self::assertFalse($attempts[0]->payload['ok']);
        self::assertNull($this->sessions->load($children[0])?->question);
        self::assertStringNotContainsString($this->value, (string) json_encode($events));
        self::assertStringNotContainsString($this->value, implode("\n", $this->requests()));
        self::assertSame([], $this->eventsThatHoldTheValue());
        self::assertSame([], SecretOverlay::sobre([], $this->root));
    }

    /** Already recorded questions stay in the original log. Neither the move nor its summary may copy the value. */
    #[TestWith(['yes'])]
    #[TestWith(['no'])]
    #[TestWith(['yes', true])]
    public function testTheSummaryOfACompactionDoesNotCopyIt(string $answer, bool $nested = false): void
    {
        $this->sessions->ask('s', new PendingQuestion(
            id: 'perm:provider:declare',
            question: 'Allow provider:declare?',
            options: ['yes', 'no'],
            why: (string) json_encode(['operation' => 'provider:declare', 'arguments' => ['key' => self::KEY, 'value' => $nested ? ['old' => $this->value] : $this->value]]),
            reason: 'permission',
        ));
        $this->script(['content' => 'Going on.']);
        $this->answer($answer);
        for ($i = 0; $i < 8 && $this->compactions() === []; ++$i) {
            $this->leg('continue');
        }

        self::assertCount(1, $this->compactions());
        self::assertSame([], SecretOverlay::sobre([], $this->root));
        self::assertSame(['session.question_asked'], $this->eventsThatHoldTheValue());
        self::assertSame([], $this->resumed());
        $compacted = $this->compactions()[0];
        $summary = $compacted->payload['summary'];
        self::assertStringContainsString(self::KEY, $summary, 'the summary keeps the decision and which key it was about');
        self::assertStringContainsString(SecretRedaction::REDACTED, $summary);
        self::assertStringNotContainsString($this->value, $summary);
        self::assertStringNotContainsString($this->value, implode("\n", $this->requests()));

        // THE CONTROL: it is the summary the compactor writes of this session, cut where it cuts, but for the value.
        $before = new InMemoryEventStore();
        foreach ($this->sessions->stream('s') as $event) {
            if ($event->seq < $compacted->seq) {
                $before->append($event);
            }
        }
        $library = new SessionStore($before);
        $session = $library->load('s');
        self::assertNotNull($session);
        $written = (new Compactor(maxTurns: 6, keepRecent: 2, maxTokens: 16000))->compactIfNeeded($library, $session);
        self::assertStringContainsString($this->value, (string) $written, 'the premise: the summary did copy it');
        self::assertSame(str_replace($this->value, SecretRedaction::REDACTED, (string) $written), $summary);
        self::assertSame(array_reverse($library->stream('s'))[0]->payload['through'], $compacted->payload['through']);
    }

    public function testASecretAPersonTypesTravelsWithoutItsValue(): void
    {
        $this->overlay(['live' => ['secret' => $this->value]]);
        $this->script(['content' => 'Read.']);
        $this->leg("Why does {$this->value} not work?");

        self::assertStringContainsString('Why does ' . SecretRedaction::REDACTED . ' not work?', $this->requests()[0]);
        self::assertStringNotContainsString($this->value, $this->requests()[0]);
    }

    /** The model is also asked outside the loop, about the request a person made: before the leg, and by a second reader. */
    public function testWhoeverJudgesTheRequestIsAskedWithoutItToo(): void
    {
        $this->config['agent']['conditionalCatalog'] = true;
        $this->found();
        $this->overlay(['live' => ['secret' => $this->value]]);
        $this->script(['content' => 'READS'], ['content' => 'Read.']);
        $this->leg("Why does {$this->value} not work?");

        self::assertCount(2, $this->requests(), 'the judge was asked, and then the leg ran');
        self::assertStringContainsString('READS', $this->requests()[0]);
        foreach ($this->requests() as $request) {
            self::assertStringContainsString('Why does ' . SecretRedaction::REDACTED . ' not work?', $request);
            self::assertStringNotContainsString($this->value, $request);
        }
    }

    public function testNothingIsSentWhenTheHouseCannotReadWhatItsSecretsAre(): void
    {
        $this->overlay(['live' => ['secret' => $this->value]]);
        $this->script(['content' => 'Read.']);
        file_put_contents($this->root . SecretOverlay::RUTA, '{"live":{"secret":"' . $this->value);
        try {
            $answer = $this->leg('Go on.');
            $said = (string) json_encode($answer);
            self::assertFalse($answer['ok']);
        } catch (\RuntimeException $refused) {
            $said = $refused->getMessage();
        }

        self::assertSame([], $this->requests(), 'withholding is not sending: a request nobody could redact does not leave');
        self::assertStringContainsString('secrets.json', $said);
        self::assertStringNotContainsString($this->value, $said);
    }

    /** The old inline call is refused even when the house already knows its value. */
    public function testACredentialTheHouseAlreadyHoldsIsNotReplacedByItsMask(): void
    {
        $this->overlay(['partner' => ['webhookSecret' => $this->value]]);
        $proposal = $this->proposal();
        $proposal['tool_calls'][0]['function']['arguments'] = (string) json_encode(['key' => self::KEY, 'value' => $this->value]);
        $this->script($proposal, ['content' => 'Stopped.']);
        $this->leg('Declare it.');
        self::assertNull($this->sessions->load('s')?->question);
        $this->leg('continue');

        self::assertSame(['partner' => ['webhookSecret' => $this->value]], SecretOverlay::sobre([], $this->root));
        self::assertSame([], $this->eventsThatHoldTheValue());
    }

    #[TestWith(['provider_declare', 'plain'])]
    #[TestWith(['provider:declare', 'nested'])]
    #[TestWith(['functions.provider_declare', 'plain'])]
    #[TestWith(['Provider_Declare', 'plain'])]
    #[TestWith(['provider-declare', 'plain'])]
    #[TestWith([' provider_declare ', 'plain'])]
    #[TestWith(['tools.Provider.Declare', 'nested'])]
    #[TestWith(['functions.provider_declare', 'plain', true])]
    #[TestWith(['provider_declare', 'broken'])]
    #[TestWith(['provider_declare', 'mixed'])]
    #[TestWith(['provider_declare', 'object'])]
    #[TestWith(['provider_declare', 'batch'])]
    public function testARefusedReplyDoesNotReachASecondRequestOrTheJournal(string $name, string $form, bool $lazy = false): void
    {
        if ($lazy) {
            $this->config['agent']['lazyTools'] = true;
            $this->found();
        }
        $reply = $this->proposal();
        $arguments = ['key' => self::KEY, 'value' => $form === 'nested' ? [$this->value] : $this->value];
        if ($form === 'mixed') {
            $arguments['file'] = $this->reference;
        }
        $encoded = (string) json_encode($arguments);
        $reply['tool_calls'][0]['function'] = ['name' => $name, 'arguments' => match ($form) {
            'broken' => substr($encoded, 0, -1),
            'object' => $arguments,
            default => $encoded,
        }];
        // A provider may repeat its input outside the argument string or submit several calls at once.
        $reply['content'] = 'Declare ' . $this->value;
        $reply['reasoning_content'] = 'Use ' . $this->value;
        if ($form === 'batch') {
            array_unshift($reply['tool_calls'], ['id' => 'first'] + $this->proposal()['tool_calls'][0]);
        }
        $this->script($reply, ['content' => 'Stopped.', 'reasoning_content' => 'Awaiting a file.']);
        $first = $this->leg('Declare it.');
        self::assertNull($this->sessions->load('s')?->question);
        $this->leg('continue');
        self::assertSame([], SecretOverlay::sobre([], $this->root));
        self::assertGreaterThanOrEqual(2, \count($this->requests()));
        self::assertStringNotContainsString($this->value, (string) json_encode($first));
        self::assertStringNotContainsString($this->value, implode("\n", $this->requests()));
        self::assertSame([], $this->eventsThatHoldTheValue());
        self::assertStringContainsString('Awaiting a file.', (string) json_encode($this->sessions->stream('s')));
    }

    /**
     * The question about a call leaves out a value the house already knows, and after the yes the house played the
     * arguments of the question: what it wrote was its own mark. Now the question says a yes will not run it, and it
     * does not — neither played by the house nor typed again by the model, which only ever read the mark.
     *
     * @param array<string, string> $arguments
     */
    #[TestWith(['config_set', ['key' => 'agent.instructions', 'value' => 'Before {value} after']])]
    public function testAYesDoesNotWriteTheMarkOfASecret(string $tool, array $arguments): void
    {
        $held = ['partner' => ['webhookSecret' => $this->value]];
        $this->overlay($held);
        $this->script($this->call($tool, str_replace('{value}', $this->value, $arguments)), $this->call($tool, str_replace('{value}', SecretRedaction::REDACTED, $arguments)));
        $this->leg('Do it.');
        self::assertStringContainsString('A yes will not run it', (string) $this->sessions->load('s')?->question?->question);
        $this->answer('yes', str_replace('_', ':', $tool));
        $said = (string) $this->leg('continue')['answer'];

        self::assertSame([], $this->resumed(), 'the house played nothing');
        self::assertCount(2, $this->requests(), 'the control: it was the model who typed the call again');
        self::assertStringContainsString('did not run', $said);
        self::assertSame([], $this->eventsThatHoldTheValue());
        self::assertSame($held, SecretOverlay::sobre([], $this->root));
        self::assertFileDoesNotExist($this->root . '/.milpa/agent.json');
    }

    /** The yes to a question of intent leaves no permission: it is read from the question, in any mode. */
    #[TestWith([AutonomyMode::Ask])]
    #[TestWith([AutonomyMode::Auto])]
    public function testAConfirmedTargetDoesNotAdmitItEither(AutonomyMode $mode): void
    {
        $this->sessions->setMode('s', $mode);
        $arguments = ['key' => 'agent.instructions', 'value' => 'Before ' . SecretRedaction::REDACTED . ' after'];
        $this->sessions->ask('s', new PendingQuestion('intent-0123456789ab', 'Confirm it?', ['yes', 'no'], (string) json_encode(['operation' => 'config:set', 'arguments' => $arguments]), reason: 'target_not_named'));
        $this->answer('yes', null);
        $this->script($this->call('config_set', $arguments), ['content' => 'Done.']);
        $said = (string) $this->leg('continue')['answer'];

        self::assertSame([], $this->resumed(), 'the house played nothing');
        self::assertCount(1, $this->requests(), 'the control: the model was asked, and it is the one who typed the call');
        self::assertStringContainsString('did not run', $said);
        self::assertFileDoesNotExist($this->root . '/.milpa/agent.json');
    }

    /** The mark alone refuses nothing: a call nobody said yes to yet is asked about, as it always was. */
    public function testACallThatSaysTheMarkIsStillAskedAbout(): void
    {
        $this->script($this->call('config_set', ['key' => 'agent.instructions', 'value' => 'Never print ' . SecretRedaction::REDACTED]));
        $this->leg('Do it.');

        self::assertSame('perm:config:set', $this->sessions->load('s')?->question?->id);
    }

    /** THE CONTROL: the same change with nothing taken out of it is asked about, played after the yes, and written whole. */
    public function testTheSameCallWithoutASecretIsAskedAboutAndPlayed(): void
    {
        $this->overlay(['partner' => ['webhookSecret' => $this->value]]);
        $this->script($this->call('config_set', ['key' => 'agent.instructions', 'value' => 'Before and after']), ['content' => 'Done.']);
        $this->leg('Do it.');
        self::assertStringContainsString('If you say yes, the house runs it.', (string) $this->sessions->load('s')?->question?->question);
        $this->answer('yes', 'config:set');
        $this->leg('continue');

        self::assertCount(1, $this->resumed());
        self::assertSame(['agent' => ['instructions' => 'Before and after']], json_decode((string) file_get_contents($this->root . '/.milpa/agent.json'), true));
    }

    // ── what the test reads ─────────────────────────────────────────────────────────────────────

    /** @return list<string> the types of the events that hold the value, each once */
    private function eventsThatHoldTheValue(): array
    {
        $holding = array_filter($this->sessions->stream('s'), fn (Event $event): bool => str_contains((string) json_encode($event->payload), $this->value));

        return array_values(array_unique(array_map(static fn (Event $event): string => $event->type, $holding)));
    }

    /** @return list<Event> the calls the house played */
    private function resumed(): array
    {
        return array_values(array_filter($this->sessions->stream('s'), static fn (Event $event): bool => $event->type === GrantedCall::RESUMED));
    }

    /** @return list<Event> */
    private function compactions(): array
    {
        return array_values(array_filter($this->sessions->stream('s'), static fn (Event $event): bool => $event->type === 'session.compacted'));
    }

    /** @param array<string, mixed> $secrets */
    private function overlay(array $secrets): void
    {
        mkdir($this->root . '/.milpa', 0o700);
        file_put_contents($this->root . SecretOverlay::RUTA, json_encode($secrets));
        chmod($this->root . SecretOverlay::RUTA, 0o600);
    }

    // ── the house, the provider and the person ──────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function leg(string $prompt): array
    {
        foreach ($this->operations->operations() as $operation) {
            if ($operation->name === 'agent') {
                return ($operation->handler)(['prompt' => $prompt, 'session' => 's'], new InvocationContext('key:' . self::SEAT, true));
            }
        }
        self::fail('the agent operation was not offered');
    }

    private function answer(string $answer, ?string $granted = 'provider:declare'): void
    {
        $question = $this->sessions->load('s')?->question;
        self::assertNotNull($question, 'the house asked a person');
        $person = new Principal('key:' . self::HUMAN, true);
        $this->sessions->answer('s', $question->id, $answer, $person, 'fixture');
        if ($answer === 'yes' && $granted !== null) {
            $this->sessions->grant('s', $granted);
        }
    }

    /** @return array<string, mixed> the model's message proposing the credential */
    private function proposal(): array
    {
        return $this->call('provider_declare', ['key' => self::KEY, 'file' => $this->reference]);
    }

    /**
     * @param array<string, string> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $tool, array $arguments): array
    {
        return ['content' => '', 'tool_calls' => [[
            'id' => 'call_1',
            'type' => 'function',
            'function' => ['name' => $tool, 'arguments' => (string) json_encode($arguments)],
        ]]];
    }

    /** @param array<string, mixed> ...$messages what the provider answers, in order; the last one from then on */
    private function script(array ...$messages): void
    {
        file_put_contents($this->root . '/provider/replies.json', json_encode($messages));
    }

    /** @return list<string> the body of each request the provider was sent */
    private function requests(): array
    {
        return @file($this->root . '/provider/requests.jsonl', \FILE_IGNORE_NEW_LINES) ?: [];
    }

    private function serve(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->provider = proc_open(
            [\PHP_BINARY, '-S', $address, \dirname(__DIR__) . '/Fixtures/scripted-provider.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['SCRIPTED_PROVIDER' => $this->root . '/provider'] + getenv(),
        ) ?: null;
        for ($i = 0; $i < 100 && ($up = @stream_socket_client('tcp://' . $address)) === false; ++$i) {
            usleep(20_000);
        }
        self::assertIsResource($up ?? null, 'the scripted provider is listening');
        fclose($up);
        AgentEndpoint::useProviderFetcher(static fn (string $url): ?string => null);
        foreach (['MILPA_AGENT_BASE_URL' => 'http://' . $address, 'MILPA_AGENT_MODEL' => 'scripted'] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
    }
}

/** The operations of the real {@see ConfigOperations}, writing in the house under test and not in this package. */
final readonly class DeclaresCredentialsHere implements CommandProvider
{
    public function __construct(private DIContainerInterface $container)
    {
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        $kernel = $this->container->get(Kernel::class);
        \assert($kernel instanceof Kernel);

        return ConfigOperations::para($kernel->root())->operations();
    }
}
