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

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Milpa\AppRuntime\Agent\RedactedLlmService;
use PHPUnit\Framework\TestCase;

/**
 * What the client takes out of a request, and what it must leave as it was.
 *
 * @guards the messages of a request, wherever in one a secret appears
 *
 * @refuses to send when the secrets cannot be enumerated
 *
 * @subject-in milpa/app-runtime
 */
final class RedactedLlmServiceTest extends TestCase
{
    private MockHandler $wire;

    public function testEveryPlaceOfAMessageLosesTheValueAndNothingElseMoves(): void
    {
        $sent = $this->sent([
            ['role' => 'system', 'content' => 'The key is hunter-4471.'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'I typed hunter-4471']]],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$this->call('edit', '{"path":"a.php","with":"hunter-4471","all":{}}')]],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"ok":true,"was":"hunter-4471"}'],
        ], ['hunter-4471']);

        self::assertSame([
            ['role' => 'system', 'content' => 'The key is [secret].'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'I typed [secret]']]],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$this->call('edit', '{"path":"a.php","with":"[secret]","all":{}}')]],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"ok":true,"was":"[secret]"}'],
        ], $sent);
    }

    public function testASecretThatIsAWordOfTheProtocolDoesNotBreakIt(): void
    {
        $messages = [
            ['role' => 'user', 'content' => 'user function edit call_1'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$this->call('edit', '{}')]],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => 'done'],
        ];
        $sent = $this->sent($messages, ['function', 'call_1', 'user', 'edit', 'tool']);

        self::assertSame('[secret] [secret] [secret] [secret]', $sent[0]['content']);
        $messages[0]['content'] = $sent[0]['content'];
        self::assertSame($messages, $sent);
    }

    public function testArgumentsThatWouldStopBeingJsonAreWithheldWhole(): void
    {
        $sent = $this->sent([
            ['role' => 'user', 'content' => 'Go.'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$this->call('pay', '{"pin":48213377}'), $this->call('say', 'not json 48213377')]],
        ], ['48213377']);

        self::assertSame('{"withheld":"[secret]"}', $sent[1]['tool_calls'][0]['function']['arguments']);
        self::assertSame('not json [secret]', $sent[1]['tool_calls'][1]['function']['arguments']);
    }

    public function testAValueProposedInThisVeryRequestIsTakenOutOfAllOfIt(): void
    {
        $sent = $this->sent([
            ['role' => 'user', 'content' => 'Use whsec_9a8b7c6d.'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$this->call('provider_declare', '{"key":"partner.secret","value":"whsec_9a8b7c6d"}')]],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => 'No person admitted it.'],
        ], []);

        self::assertSame('Use [secret].', $sent[0]['content']);
        self::assertSame('{"key":"partner.secret","value":"[secret]"}', $sent[1]['tool_calls'][0]['function']['arguments']);
    }

    public function testAPromptSentAloneIsRedactedToo(): void
    {
        $client = $this->client(static fn (): array => ['hunter-4471']);
        $client->generateResponse('Judge hunter-4471.', maxTokens: 20);

        self::assertSame([['role' => 'user', 'content' => 'Judge [secret].']], $this->body()['messages']);
    }

    public function testWithoutSecretsTheRequestIsTheOneItWasHanded(): void
    {
        $messages = [
            ['role' => 'system', 'content' => "Read\ttwice — «así»."],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [$this->call('edit', '{"n": 1.0, "o": {}, "l": [] }')]],
        ];

        self::assertSame($messages, $this->sent($messages, []));
    }

    public function testWhatCannotBeEnumeratedIsNotSent(): void
    {
        $client = $this->client(static fn (): array => throw new \RuntimeException('Restore .milpa/secrets.json.'));
        try {
            $client->generateResponse('Go.');
            self::fail('it was sent');
        } catch (\RuntimeException $refused) {
            self::assertSame('Nothing was sent to the model: this house could not read what its secrets are. Restore .milpa/secrets.json.', $refused->getMessage());
        }
        self::assertNull($this->wire->getLastRequest());
    }

    public function testAProfileOfGenerationKeepsTheRedaction(): void
    {
        $client = $this->client(static fn (): array => ['hunter-4471'])->withOpenAiThinking(false);
        $client->generateResponse('Judge hunter-4471.');

        self::assertSame('Judge [secret].', $this->body()['messages'][0]['content']);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<string>               $secrets
     *
     * @return list<array<string, mixed>> the messages as they travelled
     */
    private function sent(array $messages, array $secrets): array
    {
        $this->client(static fn (): array => $secrets)->generateResponse('', [], $messages);

        return $this->body()['messages'];
    }

    /** @param \Closure(): list<string> $secrets */
    private function client(\Closure $secrets): RedactedLlmService
    {
        $this->wire = new MockHandler([new Response(200, [], '{"choices":[{"message":{"role":"assistant","content":"ok"},"finish_reason":"stop"}]}')]);

        return new RedactedLlmService(null, $secrets, 'key', 'model', 'openai', httpClient: new Client(['handler' => HandlerStack::create($this->wire)]), baseUrl: 'http://127.0.0.1:1');
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return json_decode((string) $this->wire->getLastRequest()?->getBody(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function call(string $tool, string $arguments): array
    {
        return ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => $arguments]];
    }
}
