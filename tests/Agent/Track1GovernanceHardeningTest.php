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
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Track 1 governance hardening in {@see SessionToolGate}:
 * 1. Unattended `auto` sessions pause before outbound third-party / durable public mutations and
 *    bind any recorded yes strictly to the exact arguments shown to the human.
 * 2. Pause questions (`session.question_asked.why` and returned text) redact house secrets before
 *    writing to the session journal.
 */
final class Track1GovernanceHardeningTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::rmrf($root);
        }
    }

    public function testAutoModePausesBeforeThirdPartyMutationAndBindsGrantToExactArguments(): void
    {
        $op = new Operation(
            name: 'stripe:charge',
            description: 'Charge a customer via Stripe.',
            handler: static fn (array $in): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::ThirdParty,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );

        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s-auto-egress', 'Charge customer cus_1', AutonomyMode::Auto);
        $session = $store->load('s-auto-egress');
        self::assertNotNull($session);

        $gate = new SessionToolGate($store, $session, [$op]);
        $paused = $gate->refuse('stripe_charge', ['customer' => 'cus_1', 'amount' => 100]);
        self::assertNotNull($paused, 'auto mode must never execute an ungranted third-party mutation unattended');

        // Human approves the exact call shown (recording both the answer fact and session permission grant).
        $store->answer('s-auto-egress', 'perm:stripe:charge', 'yes', new Principal('key:HUMAN', true));
        $store->grant('s-auto-egress', 'stripe:charge');
        $grantedSession = $store->load('s-auto-egress');
        self::assertNotNull($grantedSession);

        $gateAfterGrant = new SessionToolGate($store, $grantedSession, [$op]);
        self::assertNull(
            $gateAfterGrant->refuse('stripe_charge', ['customer' => 'cus_1', 'amount' => 100]),
            'exact granted arguments pass once approved',
        );
        self::assertNotNull(
            $gateAfterGrant->refuse('stripe_charge', ['customer' => 'cus_1', 'amount' => 999999]),
            'different arguments on a third-party mutation must pause again',
        );
    }

    public function testPauseRedactsHouseSecretsFromPersistedWhyAndReturnedMessage(): void
    {
        $root = $this->houseWithSecret('sk_live_super_secret_token_987654');

        $op = new Operation(
            name: 'webhook:send',
            description: 'Send a webhook.',
            handler: static fn (array $in): array => ['ok' => true],
            mutating: true,
            namedTarget: 'target',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::ThirdParty,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );

        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s-secret-pause', 'Send webhook to billing', AutonomyMode::Ask);
        $session = $store->load('s-secret-pause');
        self::assertNotNull($session);

        // 1. Permission pause redacts secret in arguments.
        $gate = new SessionToolGate($store, $session, [$op], petition: 'Send webhook to billing', houseRoot: $root);
        $pauseLine = $gate->refuse('webhook_send', [
            'target' => 'billing',
            'api_key' => 'sk_live_super_secret_token_987654',
            'note' => 'Bearer sk_live_super_secret_token_987654',
        ]);
        self::assertNotNull($pauseLine);
        self::assertStringNotContainsString('sk_live_super_secret_token_987654', $pauseLine);
        self::assertStringContainsString(SecretRedaction::REDACTED, $pauseLine);

        $asked = array_values(array_filter(
            $store->stream('s-secret-pause'),
            static fn ($e): bool => $e->type === SessionEvent::QuestionAsked->value,
        ));
        self::assertCount(1, $asked);
        $why = (string) ($asked[0]->payload['why'] ?? '');
        self::assertStringNotContainsString('sk_live_super_secret_token_987654', $why);
        $decoded = json_decode($why, true);
        self::assertIsArray($decoded);
        self::assertSame(SecretRedaction::REDACTED, $decoded['arguments']['api_key'] ?? null);
        self::assertSame('billing', $decoded['arguments']['target'] ?? null);

        // 2. Intent pause (`target_not_named`) redacts secret even when echoed in question text and why.
        $store->start('s-secret-intent', 'Do something unrelated', AutonomyMode::Ask);
        $intentSession = $store->load('s-secret-intent');
        self::assertNotNull($intentSession);
        $intentGate = new SessionToolGate($store, $intentSession, [$op], petition: 'Do something unrelated', houseRoot: $root);
        $intentPause = $intentGate->refuse('webhook_send', [
            'target' => 'sk_live_super_secret_token_987654',
        ]);
        self::assertNotNull($intentPause);
        self::assertStringNotContainsString('sk_live_super_secret_token_987654', $intentPause);
        $intentAsked = array_values(array_filter(
            $store->stream('s-secret-intent'),
            static fn ($e): bool => $e->type === SessionEvent::QuestionAsked->value,
        ));
        self::assertCount(1, $intentAsked);
        self::assertStringNotContainsString('sk_live_super_secret_token_987654', (string) ($intentAsked[0]->payload['question'] ?? ''));
        self::assertStringNotContainsString('sk_live_super_secret_token_987654', (string) ($intentAsked[0]->payload['why'] ?? ''));
    }

    private function houseWithSecret(string $secret): string
    {
        $root = sys_get_temp_dir() . '/milpa-track1-secret-' . bin2hex(random_bytes(6));
        mkdir($root . '/.milpa', 0o777, true);
        file_put_contents($root . '/.milpa/secrets.json', (string) json_encode(['stripe' => ['secret' => $secret]]));
        $this->roots[] = $root;

        return $root;
    }

    private static function rmrf(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($path);
    }
}
