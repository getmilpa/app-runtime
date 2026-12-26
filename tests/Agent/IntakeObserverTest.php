<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\SessionObservation;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\IntakeObserver;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The wire between the channel and the stream.
 *
 * Everything either side of this is already pinned: the gateway hands over what it serialized, the
 * store records what it is handed. What was missing is that anybody connect them — and until one
 * does, a developer surface truthfully reports that nobody observed the intake, forever.
 */
final class IntakeObserverTest extends TestCase
{
    public function testWhatTravelledBecomesAnswerableFromTheSurface(): void
    {
        $eventos = new InMemoryEventStore();
        $almacen = new SessionStore($eventos);
        $almacen->start('s1', 'listar plugins');

        (new IntakeObserver($almacen, 's1'))->observe('https://model.example/v1/chat/completions', [
            'model' => 'qwen3-coder:30b',
            'messages' => [['role' => 'system', 'content' => 'eres un agente'], ['role' => 'user', 'content' => 'hola']],
            'tools' => [['name' => 'plugins_list'], ['name' => 'config_set']],
        ]);

        $o = SessionObservation::of($eventos, 's1');

        self::assertTrue($o->answers['tools_offered']['answered']);
        self::assertSame(['plugins_list', 'config_set'], $o->answers['tools_offered']['value']);
        self::assertSame('qwen3-coder:30b', $o->answers['context_received']['value']['model']);
    }

    public function testTheCostOfACallBecomesItsOwnFactBesideTheIntake(): void
    {
        $eventos = new InMemoryEventStore();
        $almacen = new SessionStore($eventos);
        $almacen->start('s1', 'listar plugins');

        // The same observer that records the request is the one the gateway reports the return to:
        // one wire, both halves. The gateway already normalized the usage across providers.
        (new IntakeObserver($almacen, 's1'))->observeReturn('https://model.example/v1/chat/completions', [
            'model' => 'qwen3-coder:30b',
            'usage' => ['prompt_tokens' => 17, 'completion_tokens' => 16, 'total_tokens' => 33],
        ]);

        $payload = null;
        foreach ($eventos->replay(SessionStore::PREFIX . 's1') as $event) {
            if ($event->type === 'session.model_returned') {
                $payload = $event->payload;
            }
        }

        self::assertNotNull($payload, 'the return reached the stream as its own event');
        self::assertSame('qwen3-coder:30b', $payload['model']);
        self::assertSame(33, $payload['usage']['total_tokens']);
    }

    public function testTheReasoningOfACallBecomesItsOwnFactBesideTheIntake(): void
    {
        $eventos = new InMemoryEventStore();
        $almacen = new SessionStore($eventos);
        $almacen->start('s1', 'listar plugins');

        // The same wire carries reasoning: the gateway reports the provider's reasoning_content and
        // this lands it on the stream as its own event, verbatim, beside the intake and the cost.
        (new IntakeObserver($almacen, 's1'))->observeReasoning(
            'https://model.example/v1/chat/completions',
            'The user asked for the plugins; I will call plugins_list.',
        );

        $payload = null;
        foreach ($eventos->replay(SessionStore::PREFIX . 's1') as $event) {
            if ($event->type === 'session.model_reasoned') {
                $payload = $event->payload;
            }
        }

        self::assertNotNull($payload, 'the reasoning reached the stream as its own event');
        self::assertSame('The user asked for the plugins; I will call plugins_list.', $payload['reasoning']);
    }

    public function testTheReasoningIsRedactedBeforeItReachesTheStream(): void
    {
        // greenhouse decisions/0608: the model's output is redacted too. A secret in the reasoning the stream
        // keeps is taken out by the same exact-value set as a tool result (0589).
        $root = sys_get_temp_dir() . '/milpa-intake-redact-' . bin2hex(random_bytes(4));
        @mkdir($root . '/.milpa', 0o700, true);
        file_put_contents($root . '/.milpa/secrets.json', json_encode(['agent' => ['apiKey' => 'canary-intake-7f3a9c2e1b8d']]));
        $eventos = new InMemoryEventStore();
        $almacen = new SessionStore($eventos);
        $almacen->start('s1', 'x');

        (new IntakeObserver($almacen, 's1', null, $root))->observeReasoning(
            'https://model.example/v1/chat/completions',
            'the key is canary-intake-7f3a9c2e1b8d and I will use it',
        );

        $payload = null;
        foreach ($eventos->replay(SessionStore::PREFIX . 's1') as $event) {
            if ($event->type === 'session.model_reasoned') {
                $payload = $event->payload;
            }
        }
        @unlink($root . '/.milpa/secrets.json');
        @rmdir($root . '/.milpa');
        @rmdir($root);

        self::assertNotNull($payload);
        self::assertStringNotContainsString('canary-intake-7f3a9c2e1b8d', $payload['reasoning'], 'the secret must not survive in the recorded reasoning');
        self::assertStringContainsString('[secret]', $payload['reasoning']);
    }

    public function testTheModelReturnIsRedactedBeforeItReachesTheStream(): void
    {
        $root = sys_get_temp_dir() . '/milpa-intake-redact-' . bin2hex(random_bytes(4));
        @mkdir($root . '/.milpa', 0o700, true);
        file_put_contents($root . '/.milpa/secrets.json', json_encode(['agent' => ['apiKey' => 'canary-intake-7f3a9c2e1b8d']]));
        $eventos = new InMemoryEventStore();
        $almacen = new SessionStore($eventos);
        $almacen->start('s1', 'x');

        (new IntakeObserver($almacen, 's1', null, $root))->observeReturn('https://model.example/v1/chat/completions', [
            'model' => 'qwen3-coder:30b',
            'content' => 'here it is: canary-intake-7f3a9c2e1b8d',
        ]);

        $payload = null;
        foreach ($eventos->replay(SessionStore::PREFIX . 's1') as $event) {
            if ($event->type === 'session.model_returned') {
                $payload = $event->payload;
            }
        }
        @unlink($root . '/.milpa/secrets.json');
        @rmdir($root . '/.milpa');
        @rmdir($root);

        self::assertNotNull($payload);
        self::assertStringNotContainsString('canary-intake-7f3a9c2e1b8d', (string) json_encode($payload), 'the secret must not survive in the recorded return');
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidWindowMessages(): iterable
    {
        yield 'unknown class' => [['role' => 'user', 'content' => 'continue', 'class' => 'unknown']];
        yield 'missing content' => [['role' => 'user', 'class' => 'turn']];
        yield 'invalid class type' => [['role' => 'user', 'content' => 'continue', 'class' => []]];
    }

    #[DataProvider('invalidWindowMessages')]
    public function testAnUnknownClassificationKeepsTheWireRecordWithoutAPartialWindow(mixed $invalid): void
    {
        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s1', 'continue the work');
        $message = ['role' => 'user', 'content' => 'continue'];
        $window = [$message + ['class' => 'turn'], $invalid];

        (new IntakeObserver($store, 's1', $window))->observe('https://model.example', ['messages' => [$message]]);

        $calls = array_values(array_filter($store->stream('s1'), static fn ($event): bool => $event->type === 'session.model_called'));
        self::assertCount(1, $calls);
        self::assertSame([$message], $calls[0]->payload['messages']);
        self::assertArrayNotHasKey('window', $calls[0]->payload);
    }

    public function testTheDeclaredWindowReachesTheStreamWithoutEnteringTheProviderPayload(): void
    {
        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s1', 'continue the work');
        $store->setPlan('s1', '1. Inspect 2. Change 3. Verify');
        $session = $store->load('s1') ?? self::fail('the session must exist');
        $declaredWindow = $session->classifiedWindow();
        $providerPayload = [
            'model' => 'qwen3-coder:30b',
            'messages' => [
                ['role' => 'system', 'content' => 'you are an agent'],
                ...$session->window(),
                ['role' => 'user', 'content' => 'continue'],
            ],
        ];

        foreach ($providerPayload['messages'] as $message) {
            self::assertArrayNotHasKey('class', $message);
        }

        (new IntakeObserver($store, 's1', $declaredWindow))->observe(
            'https://model.example/v1/chat/completions',
            $providerPayload,
        );

        $recorded = null;
        foreach ($events->replay(SessionStore::PREFIX . 's1') as $event) {
            if ($event->type === 'session.model_called') {
                $recorded = $event->payload;
            }
        }

        self::assertNotNull($recorded);
        self::assertSame($declaredWindow, $recorded['window']);
        foreach ($recorded['messages'] as $message) {
            self::assertArrayNotHasKey('class', $message);
        }
    }

    /**
     * The window is composed from the log, where a question keeps the value a person was asked about. It is recorded
     * beside a request that no longer carries it, so it does not carry it either. The request is kept as it travelled:
     * cleaned here, the log would vouch for one that was not clean.
     */
    public function testTheRecordedWindowLeavesOutWhatTheSessionProposedAsASecret(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s1', 'declare it');
        $why = (string) json_encode(['operation' => 'provider:declare', 'arguments' => ['key' => 'a.b', 'value' => 'whsec_9a8b7c6d']]);
        $store->ask('s1', new \Milpa\Agent\PendingQuestion('perm:provider:declare', 'Run it?', why: $why));
        $window = [['role' => 'user', 'content' => 'yes — ' . $why, 'class' => 'turn']];
        $wire = [['role' => 'user', 'content' => 'whsec_9a8b7c6d']];

        (new IntakeObserver($store, 's1', $window))->observe('https://model.example', ['messages' => $wire]);

        $calls = array_values(array_filter($store->stream('s1'), static fn ($event): bool => $event->type === 'session.model_called'));
        self::assertCount(1, $calls);
        self::assertSame([['role' => 'user', 'content' => 'yes — ' . str_replace('whsec_9a8b7c6d', '[secret]', $why), 'class' => 'turn']], $calls[0]->payload['window']);
        self::assertSame($wire, $calls[0]->payload['messages']);
    }

    /**
     * OBSERVING MAY NOT BREAK WHAT IT OBSERVES.
     *
     * A recorder that throws would turn a working agent into a broken one the moment somebody asked
     * to watch it — and the failure would look like the agent's, not the instrument's. So a bad write
     * loses the observation and nothing else.
     */
    public function testAFailedRecordingNeverReachesTheAgent(): void
    {
        $discoLleno = new class () implements \Milpa\EventStore\EventStoreInterface {
            public function append(\Milpa\EventStore\Event $event): void
            {
                throw new \RuntimeException('el disco se llenó');
            }

            public function replay(string $streamId): array
            {
                return [];
            }

            public function nextSeq(): int
            {
                return 1;
            }

            public function streams(): array
            {
                return [];
            }

            public function replayAll(): array
            {
                return [];
            }
        };

        (new IntakeObserver(new SessionStore($discoLleno), 's1'))->observe('https://x/y', ['model' => 'm', 'messages' => []]);

        self::assertTrue(true, 'llegar aquí es la prueba: la excepción no salió');
    }
}
