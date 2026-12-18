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

use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AnsweredCall;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionGrants;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Operations\DryRunOperation;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CapabilityConsentTest extends TestCase
{
    private const NAME = 'capabilities:enable';
    private const INSTALL = ['capability' => 'milpa/sql'];
    private const PREVIEW = self::INSTALL + ['dry_run' => true];

    private SessionStore $store;
    private Operation $enable;

    protected function setUp(): void
    {
        $this->store = new SessionStore(new InMemoryEventStore());
        $this->store->start('s1', 'Add persistence.');
        foreach ((new CapabilityOperations())->operations() as $operation) {
            if ($operation->name === self::NAME) {
                $this->enable = $operation;
            }
        }
    }

    private function gate(string $petition = 'Add persistence.', ?Operation $op = null): SessionToolGate
    {
        return new SessionToolGate(
            $this->store,
            $this->store->load('s1'),
            [$op ?? $this->enable],
            permissionWindow: new \DateInterval('PT5M'),
            petition: $petition,
        );
    }

    /** @param array<string, mixed> $arguments */
    private function ask(array $arguments): PendingQuestion
    {
        self::assertNotNull($this->gate()->refuse('capabilities_enable', $arguments));
        $question = $this->store->load('s1')->question;
        self::assertNotNull($question);
        self::assertSame('perm:' . self::NAME, $question->id);
        self::assertSame('permission', $question->reason);
        self::assertSame(['yes', 'no'], $question->options);
        self::assertNotNull($question->expiresAt);
        self::assertStringContainsString('does not name «milpa/sql»', $question->question);
        self::assertStringContainsString(self::NAME, $question->question);
        $fact = json_decode($question->why, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(self::NAME, $fact['operation']);
        self::assertSame($arguments, $fact['arguments']);
        self::assertSame(['field' => 'capability', 'permission' => 'exact_call'], $fact['target_not_named']);
        self::assertSame($this->enable->effectCeiling()->toArray(), $fact['base']);
        self::assertSame($fact['base'], $fact['composed']);

        return $question;
    }

    private function approve(): void
    {
        $container = new DIContainer();
        $container->registerService(SessionStore::class, $this->store);
        foreach ((new SessionOperations($container))->operations() as $operation) {
            if ($operation->name === 'agent:answer') {
                $result = ($operation->handler)(['session' => 's1', 'question' => 'perm:' . self::NAME, 'answer' => 'yes'], InvocationContext::web('owner', 'auth'));
                self::assertTrue($result['ok'], $result['error'] ?? '');
                self::assertSame(self::NAME, $result['granted']);

                return;
            }
        }
        self::fail('Missing agent:answer');
    }

    /** @return list<ConsentGrant> */
    private function grants(): array
    {
        $session = $this->store->load('s1');

        return SessionGrants::of($session->decisions, 's1', new \DateTimeImmutable(), [$this->enable], $session);
    }

    public function testOneVerifiedAnswerBothConfirmsAndAuthorizesTheExactInstallation(): void
    {
        $question = $this->ask(self::INSTALL);
        self::assertStringContainsString('installation', $question->question);
        $this->approve();

        $call = AnsweredCall::toResume($this->store->stream('s1'), new \DateTimeImmutable());
        self::assertNotNull($call);
        self::assertSame('capabilities_enable', $call['tool']);
        self::assertSame(self::INSTALL, $call['arguments']);
        self::assertNull($this->gate()->refuse($call['tool'], $call['arguments']));
        self::assertNull($this->store->load('s1')->question);
        $grants = $this->grants();
        self::assertCount(1, $grants);
        self::assertSame('owner', $grants[0]->principal);
        self::assertNull($grants[0]->admission);
        self::assertNotNull($this->gate()->refuse('capabilities_enable', ['capability' => 'milpa/data']));
    }

    public function testAPreviewCannotInstallOrCoverAnyExtraArgumentEvenWhenTheTargetIsNowNamed(): void
    {
        $question = $this->ask(self::PREVIEW);
        self::assertStringContainsString('preview only', $question->question);
        $this->approve();
        self::assertNull($this->gate()->refuse('capabilities_enable', array_reverse(self::PREVIEW)));

        foreach ([self::INSTALL, self::INSTALL + ['dry_run' => false], self::PREVIEW + ['extra' => 1]] as $changed) {
            self::assertNotNull($this->gate('Use milpa/sql.')->refuse('capabilities_enable', $changed));
            self::assertSame('perm:' . self::NAME, $this->store->load('s1')->question->id);
            $this->store->answer('s1', 'perm:' . self::NAME, 'no');
        }
        self::assertNotNull($this->gate()->refuse('capabilities_enable', self::INSTALL));
        self::assertStringContainsString('installation', $this->store->load('s1')->question->question);
    }

    public function testAnUnverifiedYesCannotTurnIntoAnIntentOrANameOnlyPermission(): void
    {
        $question = $this->ask(self::INSTALL);
        $this->store->answer('s1', $question->id, 'yes', new Principal('local'));
        $this->store->grant('s1', self::NAME);

        self::assertSame([], $this->grants());
        self::assertNotNull($this->gate('Use milpa/sql.')->refuse('capabilities_enable', self::INSTALL));
        $this->store->answer('s1', $question->id, 'no');
        $this->ask(self::INSTALL);
    }

    public function testNeitherAVerifiedAnswerWithoutPermissionNorATighterEnvelopeAdmits(): void
    {
        $question = $this->ask(self::INSTALL);
        $this->store->answer('s1', $question->id, 'yes', new Principal('owner', true));
        self::assertSame([], $this->grants());
        $this->store->grant('s1', self::NAME, \Milpa\Command\Effect\EffectProfile::readOnly()->toArray());
        self::assertSame([], $this->grants());
        $this->ask(self::INSTALL);
    }

    public function testALegacyIntentAloneStillNeedsPermission(): void
    {
        $why = json_encode(['operation' => self::NAME, 'arguments' => self::INSTALL], \JSON_THROW_ON_ERROR);
        $this->store->ask('s1', new PendingQuestion('intent-old', 'Confirm?', why: $why, reason: 'target_not_named'));
        $this->store->answer('s1', 'intent-old', 'yes', new Principal('owner', true));
        self::assertSame([], $this->grants());
        self::assertNotNull($this->gate()->refuse('capabilities_enable', self::INSTALL));
        self::assertSame('perm:' . self::NAME, $this->store->load('s1')->question->id);
    }

    public function testANamesakeOutsideTheNativeProviderKeepsTheIntentQuestion(): void
    {
        $other = new DryRunOperation(
            self::NAME,
            'A plugin operation',
            static fn (): array => [],
            mutating: true,
            effects: $this->enable->effects,
            namedTarget: 'capability',
        );
        self::assertNotNull($this->gate(op: $other)->refuse('capabilities_enable', self::INSTALL));
        self::assertSame('target_not_named', $this->store->load('s1')->question->reason);
    }

    public function testPolicyGateOnlySeesTheExactCallEvenWhenTheGrantWouldMatchASubset(): void
    {
        $this->ask(self::INSTALL);
        $this->approve();
        $calls = [];
        $registry = new ToolRegistry(new NullLogger());
        $registry->register(
            'capabilities_enable',
            'Record the call without installing a package',
            $this->enable->inputSchema,
            static function (array $input) use (&$calls): array {
                unset($input['_ctx']);
                $calls[] = $input;

                return ['ok' => true];
            },
            new ToolOptions(mutating: true, requiresConfirmation: true),
        );

        $bridge = new ConsentBridge($registry, $this->grants());
        self::assertTrue($bridge->callTool(self::NAME, self::INSTALL)['ok']);
        self::assertSame([self::INSTALL], $calls);
        self::assertCount(1, $bridge->consentChain());
        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/needs explicit consent/');
        try {
            $bridge->callTool(self::NAME, self::INSTALL + ['dry_run' => false]);
        } finally {
            self::assertSame([self::INSTALL], $calls);
            self::assertCount(1, $bridge->consentChain());
        }
    }

    public function testAChangedPayloadCannotConsumeAConfirmationTokenOnAnotherChannel(): void
    {
        $this->ask(self::INSTALL);
        $this->approve();
        $registry = new ToolRegistry(new NullLogger());
        $registry->getPolicyGate()->setChannelPolicy('fixture', ['allow_all' => true]);
        $registry->register(
            'capabilities_enable',
            'A channel with confirmation tokens',
            $this->enable->inputSchema,
            static fn (): array => self::fail('A changed payload consumed the token.'),
            new ToolOptions(mutating: true, requiresConfirmation: true),
        );
        $bridge = new ConsentBridge($registry, $this->grants(), channel: 'fixture');
        self::assertTrue($bridge->callTool(self::NAME, self::PREVIEW)['requires_confirmation']);
        self::assertSame([], $bridge->consentChain());
    }

    public function testOrdinaryPermissionsAndNamedRequestsRetainTheirExistingRules(): void
    {
        self::assertNotNull($this->gate('Install milpa/sql.')->refuse('capabilities_enable', self::INSTALL));
        $question = $this->store->load('s1')->question;
        self::assertSame('perm:' . self::NAME, $question->id);
        self::assertArrayNotHasKey('target_not_named', json_decode($question->why, true, 512, \JSON_THROW_ON_ERROR));
        $this->store->answer('s1', $question->id, 'yes', new Principal('terminal'));
        $this->store->grant('s1', self::NAME);
        self::assertSame('session.question_answered', $this->grants()[0]->provenance);
        self::assertNull($this->gate('Install milpa/sql.')->refuse('capabilities_enable', self::INSTALL));
        $this->ask(self::INSTALL);
    }

    public function testOnlyTheStrictBooleanTrueIsAPreview(): void
    {
        $question = $this->ask(self::INSTALL + ['dry_run' => 'true']);
        self::assertStringContainsString('installation', $question->question);
        self::assertStringNotContainsString('preview only', $question->question);
    }

    public function testACombinedGrantRequiresTheWholeFactAndItsOwnSessionAndProvider(): void
    {
        $this->ask(self::PREVIEW);
        $this->approve();
        $session = $this->store->load('s1');
        $now = new \DateTimeImmutable();
        self::assertSame([], SessionGrants::of($session->decisions, 's1', $now, [$this->enable]));
        self::assertSame([], SessionGrants::of($session->decisions, 's2', $now, [$this->enable], $session));
        self::assertSame([], SessionGrants::of($session->decisions, 's1', $now, [], $session));

        $decision = $session->decisions[0];
        $fact = json_decode($decision['why'], true, 512, \JSON_THROW_ON_ERROR);
        foreach ([
            ['target_not_named' => null],
            ['target_not_named' => ['field' => 'capability']],
            ['operation' => 'capabilities_enable'],
            ['operation' => 'sandbox:promote'],
            ['arguments' => []],
            ['arguments' => ['capability' => ' ']],
            ['arguments' => ['confirm_token' => 'caller-supplied'] + self::PREVIEW],
        ] as $invalid) {
            $decision['why'] = json_encode($invalid + $fact, \JSON_THROW_ON_ERROR);
            self::assertSame([], SessionGrants::of([$decision], 's1', $now, [$this->enable], $session));
        }
    }

    public function testRefusalCreatesNoGrantAndLeavesTheTargetUnconfirmed(): void
    {
        $question = $this->ask(self::INSTALL);
        $this->store->answer('s1', $question->id, 'no', new Principal('owner', true));
        self::assertSame([], $this->grants());
        $this->ask(self::INSTALL);
    }

    /** @return iterable<string, array{bool}> */
    public static function grantHistories(): iterable
    {
        yield 'only the combined answer' => [false];
        yield 'an ordinary permission already covers a subset' => [true];
    }

    #[DataProvider('grantHistories')]
    public function testTheTwoGatesHonorOnlyTheBridgesOwnConfirmationRetry(bool $prior): void
    {
        if ($prior) {
            self::assertNotNull($this->gate('Use milpa/sql.')->refuse('capabilities_enable', self::INSTALL));
            $this->store->answer('s1', 'perm:' . self::NAME, 'yes', new Principal('earlier-owner', true));
            $this->store->grant('s1', self::NAME);
        }
        $this->ask(self::PREVIEW);
        $this->approve();
        $calls = 0;
        $registry = new ToolRegistry(new NullLogger());
        $registry->register(
            'capabilities_enable',
            'Preview without running the installer',
            $this->enable->inputSchema,
            static function (array $input) use (&$calls): array {
                ++$calls;
                self::assertTrue($input['dry_run']);
                self::assertArrayNotHasKey('confirm_token', $input);

                return ['preview' => true];
            },
            new ToolOptions(mutating: true, requiresConfirmation: true),
        );
        $gate = $this->gate();
        $bridge = new ConsentBridge($registry, $this->grants(), gate: $gate, recorder: $gate);
        self::assertTrue($bridge->callTool(self::NAME, self::PREVIEW)['preview']);
        self::assertNull($this->store->load('s1')->question);
        self::assertCount(1, $bridge->consentChain());
        self::assertSame('owner', $bridge->consentChain()[0]['principal']);
        $token = $bridge->consentChain()[0]['confirm_token'];
        self::assertNotEmpty($token);

        try {
            $bridge->callTool(self::NAME, ['confirm_token' => $token] + self::PREVIEW);
            self::fail('A caller cannot replay the bridge token.');
        } catch (ToolCallRefused) {
            self::assertSame(1, $calls);
            self::assertCount(1, $bridge->consentChain());
            self::assertNotNull($this->store->load('s1')->question);
        }
    }

    public function testAConfirmationCannotBeBorrowedByADifferentOrNestedAttempt(): void
    {
        $this->ask(self::PREVIEW);
        $this->approve();
        $gate = $this->gate();
        $payload = ['confirm_token' => 'issued'] + self::PREVIEW;
        $outer = $gate->beginCallReceipt('capabilities_enable', $payload, confirmation: $this->grants()[0]);
        try {
            self::assertNotNull($gate->refuse('capabilities_enable', ['confirm_token' => 'other'] + self::PREVIEW));
            $this->store->answer('s1', 'perm:' . self::NAME, 'no');
            $nested = $gate->beginCallReceipt('capabilities_enable', $payload);
            try {
                self::assertNotNull($gate->refuse('capabilities_enable', $payload));
                $this->store->answer('s1', 'perm:' . self::NAME, 'no');
            } finally {
                $gate->finishCallReceipt($nested);
            }
            self::assertNull($gate->refuse('capabilities_enable', $payload));
        } finally {
            $gate->finishCallReceipt($outer);
        }
        self::assertNotNull($gate->refuse('capabilities_enable', $payload));
    }
}
