<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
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
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AffirmativeAnswer;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityEnrolled;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\FileEventStore;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use PHPUnit\Framework\TestCase;

/**
 * One writer per door for `session.trial_promoted` (greenhouse decisions/0640, A2 + C; evidence/1268).
 *
 * - R1 (chat, own `session` passed): gate records 1 `trial_promoted` with `by: agent` and `diff:…`; handler does not double-record.
 * - R2 (chat, foreign `session` passed): gate refuses before anything lands and names the gate's own session; host is untouched.
 * - R3 (chat, without `session`): gate records 1 `trial_promoted` with `by: agent` and `diff:…`.
 * - R4 (direct terminal door, person-signed, with `session` and no container store): handler resolves `var/agent-sessions.jsonl`, records 1 `trial_promoted` with `by: cli` and `diff:…`, and reports `recorded: true`.
 * - R4b (direct door without `session`): handler explicitly reports `recorded: false` with a reason (F14).
 * - R5 (direct door, seated key): still refused by 0634; host is untouched.
 */
final class PromotionRecordsInTheConsentingSessionTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-0640-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/config', 0o775, true);
        mkdir($this->root . '/storage/identity', 0o775, true);
        file_put_contents($this->root . '/config/note.txt', "before\n");
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $this->removeTree($this->root);
        }
    }

    public function testR1ChatOwnSessionRecordsOnceByAgentWithApprovedDigest(): void
    {
        $trial = $this->trialWithEdit('after-r1');
        $digest = WhatAPromotionLands::digest($trial);

        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $gate = $this->approvedGate($store, 's-own', $trial->id, $digest);

        $args = ['workspace' => $trial->id, 'session' => 's-own'];
        self::assertNull($gate->refuse('sandbox_promote', $args));
        self::assertSame($digest, $gate->approvedPromotion($trial->id));

        $result = $this->runPromote($store, $args, new ToolContext(
            principal: 'agent',
            channel: 'cli',
            scopes: ['*'],
            extra: [TrialOperations::APPROVED_PROMOTION => $gate->approvedPromotion(...)],
        ));
        self::assertTrue($result['ok']);
        $gate->recorded('sandbox_promote', $args, (string) json_encode($result), true);

        self::assertSame("after-r1\n", file_get_contents($this->root . '/config/note.txt'));
        $promotions = $this->promotions($events, 's-own');
        self::assertCount(1, $promotions, 'gate records once and handler does not double-record');
        self::assertSame('agent', $promotions[0]['by']);
        self::assertSame($digest, $promotions[0]['diff_digest']);
        self::assertSame(['config/note.txt'], $promotions[0]['paths']);
    }

    public function testR2ChatForeignSessionIsRefusedBeforeAnythingLands(): void
    {
        $trial = $this->trialWithEdit('after-r2');
        $digest = WhatAPromotionLands::digest($trial);

        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $gate = $this->approvedGate($store, 's-own', $trial->id, $digest);

        $refusal = $gate->refuse('sandbox_promote', ['workspace' => $trial->id, 'session' => 's-foreign']);

        self::assertNotNull($refusal);
        self::assertStringContainsString('s-foreign', $refusal);
        self::assertStringContainsString('s-own', $refusal);
        self::assertStringContainsString('nothing was promoted', $refusal);
        self::assertNull($gate->approvedPromotion($trial->id), 'a foreign session must not leave the digest approved');
        self::assertSame("before\n", file_get_contents($this->root . '/config/note.txt'));
        self::assertSame([], $this->promotions($events, 's-own'));
        self::assertSame([], $this->promotions($events, 's-foreign'));
    }

    public function testR3ChatWithoutSessionRecordsOnceByAgentWithApprovedDigest(): void
    {
        $trial = $this->trialWithEdit('after-r3');
        $digest = WhatAPromotionLands::digest($trial);

        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $gate = $this->approvedGate($store, 's-own', $trial->id, $digest);

        $args = ['workspace' => $trial->id];
        self::assertNull($gate->refuse('sandbox_promote', $args));

        $result = $this->runPromote($store, $args, new ToolContext(
            principal: 'agent',
            channel: 'cli',
            scopes: ['*'],
            extra: [TrialOperations::APPROVED_PROMOTION => $gate->approvedPromotion(...)],
        ));
        self::assertTrue($result['ok']);
        $gate->recorded('sandbox_promote', $args, (string) json_encode($result), true);

        $promotions = $this->promotions($events, 's-own');
        self::assertCount(1, $promotions);
        self::assertSame('agent', $promotions[0]['by']);
        self::assertSame($digest, $promotions[0]['diff_digest']);
    }

    public function testR4DirectTerminalPromotionWithPersonSignatureResolvesFileStoreAndRecordsWithDiffPrefix(): void
    {
        $trial = $this->trialWithEdit('after-r4');
        $digest = WhatAPromotionLands::digest($trial);
        $args = ['workspace' => $trial->id, 'session' => 's-cli'];

        $container = $this->containerWithSignedPromotion('PERSONFP0001', $args);
        // No SessionStore and no EventStoreInterface registered in the container — the default house shape (evidence/1268).
        $promote = $this->promoteOperation($container, null);

        $result = ($promote->handler)($args, null, ToolContext::cli());

        self::assertTrue($result['ok']);
        self::assertTrue($result['recorded'] ?? null);
        self::assertSame("after-r4\n", file_get_contents($this->root . '/config/note.txt'));

        $fileStore = new FileEventStore($this->root . '/var/agent-sessions.jsonl');
        $promotions = $this->promotions($fileStore, 's-cli');
        self::assertCount(1, $promotions);
        self::assertSame('cli', $promotions[0]['by']);
        self::assertSame($digest, $promotions[0]['diff_digest']);
        self::assertSame(['config/note.txt'], $promotions[0]['paths']);
    }

    public function testR4bDirectPromotionWithoutSessionReportsRecordedFalseExplicitly(): void
    {
        $trial = $this->trialWithEdit('after-r4b');
        $args = ['workspace' => $trial->id];

        $container = $this->containerWithSignedPromotion('PERSONFP0001', $args);
        $promote = $this->promoteOperation($container, null);

        $result = ($promote->handler)($args, null, ToolContext::cli());

        self::assertTrue($result['ok']);
        self::assertFalse($result['recorded'] ?? null);
        self::assertSame('no session named', $result['record_reason'] ?? null);
        self::assertFileDoesNotExist($this->root . '/var/agent-sessions.jsonl');
    }

    public function testR5DirectPromotionSignedBySeatedKeyIsStillRefused(): void
    {
        $trial = $this->trialWithEdit('after-r5');
        $args = ['workspace' => $trial->id, 'session' => 's-seat'];

        (new FileEnrollmentStore($this->root . '/storage/identity/enrollments.json'))->record(new IdentityEnrolled('SEATFP0001', ['*'], 'key:person'));
        $container = $this->containerWithSignedPromotion('SEATFP0001', $args);
        $promote = $this->promoteOperation($container, null);

        $result = ($promote->handler)($args, null, ToolContext::cli());

        self::assertFalse($result['ok']);
        self::assertSame("before\n", file_get_contents($this->root . '/config/note.txt'));
    }

    private function trialWithEdit(string $content): TrialWorkspace
    {
        $runner = $this->root . '/trial-runner.php';
        if (! is_file($runner)) {
            file_put_contents($runner, "<?php\n");
        }
        $trial = TrialWorkspace::materialize($this->root, 'w' . substr(hash('sha256', $content), 0, 16), $runner);
        file_put_contents($trial->copy . '/config/note.txt', $content . "\n");

        return $trial;
    }

    private function approvedGate(SessionStore $store, string $sessionId, string $workspace, string $digest): SessionToolGate
    {
        $store->start($sessionId, 'goal', AutonomyMode::Ask);
        $ops = (new TrialOperations(new DIContainer(), $store, $this->root, bootProbe: null, routes: null, observer: null))->operations();
        $first = $store->load($sessionId);
        self::assertNotNull($first);
        $asking = new SessionToolGate($store, $first, $ops, houseRoot: $this->root);
        $asking->refuse('sandbox_promote', ['workspace' => $workspace]);
        $store->answer($sessionId, 'perm:sandbox:promote', AffirmativeAnswer::YES, new Principal('passkey:person', verified: true), 'test');

        $session = $store->load($sessionId);
        self::assertNotNull($session);

        return new SessionToolGate($store, $session, $ops, houseRoot: $this->root);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function runPromote(?SessionStore $store, array $args, ToolContext $authority): array
    {
        $promote = $this->promoteOperation(new DIContainer(), $store);

        /** @var array<string, mixed> */
        return ($promote->handler)($args, null, $authority);
    }

    private function promoteOperation(DIContainer $container, ?SessionStore $store): Operation
    {
        foreach ((new TrialOperations($container, $store, $this->root, bootProbe: null, routes: null, observer: null))->operations() as $op) {
            if ($op->name === 'sandbox:promote') {
                return $op;
            }
        }
        self::fail('sandbox:promote operation not found');
    }

    /** @param array<string, mixed> $args */
    private function containerWithSignedPromotion(string $fingerprint, array $args): DIContainer
    {
        $container = new DIContainer();
        $container->registerService(GrantedAuthorization::class, new GrantedAuthorization(
            new OperationAuthorization('sandbox:promote', $args, 'lab', '2026-12-05T00:00:00Z', 'nonce-' . $fingerprint),
            new VerifiedSigner($fingerprint),
            'verified in the test fixture',
            'fixture signature',
        ));

        return $container;
    }

    /** @return list<array<string, mixed>> */
    private function promotions(InMemoryEventStore|FileEventStore $events, string $sessionId): array
    {
        return array_map(
            static fn (Event $e): array => $e->payload,
            array_values(array_filter(
                $events->replay('agent-session:' . $sessionId),
                static fn (Event $e): bool => $e->type === 'session.trial_promoted',
            )),
        );
    }

    private function removeTree(string $dir): void
    {
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
