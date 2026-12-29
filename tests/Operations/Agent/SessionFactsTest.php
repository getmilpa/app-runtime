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

use Milpa\AppRuntime\Agent\SessionIdentity;
use Milpa\AppRuntime\Operations\Agent\SeatRefusals;
use Milpa\AppRuntime\Operations\Agent\SessionFacts;
use Milpa\AppRuntime\Policy\PolicyProvider;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\Command\Effect\AuthorityPolicy;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Identity\SignatureVerifier;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use PHPUnit\Framework\TestCase;

/**
 * The facts of a session a surface asks for, and the refusals of its seat: read live, and never guessed.
 */
final class SessionFactsTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    private const string KEY = 'ABCD1234ABCD1234ABCD1234ABCD1234ABCD1234';

    /** The verdict is produced at each call by verifying the stored assertion again, never read from a flag. */
    public function testAnOwnerIsRecognizedOnlyWhileItsAssertionVerifiesLive(): void
    {
        $house = $this->house();
        $house->sessions->start('s', 'Lend');
        self::assertStringContainsString('the system user', $this->facts($house, self::KEY)->ownerOf(['session' => 's'])['note'] ?? '');

        $signed = new OperationAuthorization(operation: 'session:own', arguments: ['session' => 's'], host: 'host', issuedAt: '2026-08-18T00:00:00+00:00', nonce: 'n-1');
        $house->sessions->assertOwnership('s', ['payload' => $signed->canonical(), 'signature' => 'bytes', 'fingerprint' => self::KEY, 'uid' => 'Somebody <somebody@example.test>']);

        self::assertSame(
            ['ok' => true, 'session' => 's', 'verified' => true, 'owner' => 'key:' . self::KEY, 'scopes' => ['shelf:lend']],
            $this->facts($house, self::KEY)->ownerOf(['session' => ' s ']),
        );
        $revoked = $this->facts($house, null)->ownerOf(['session' => 's']);
        self::assertFalse($revoked['verified'] ?? null);
        self::assertStringContainsString('no principal is admitted', $revoked['note'] ?? '');
    }

    public function testASessionThatIsNotNamedOrDoesNotExistIsSaid(): void
    {
        $facts = $this->facts($this->house(), null);

        foreach ([$facts->ownerOf([]), $facts->workSnapshot([]), $facts->workSnapshot(['session' => 5])] as $unnamed) {
            self::assertStringStartsWith('which session?', $unnamed['error'] ?? '');
        }
        self::assertSame('the session «nope» does not exist here', $facts->ownerOf(['session' => 'nope'])['error'] ?? null);
        self::assertSame('the session «nope» does not exist here', $facts->workSnapshot(['session' => 'nope'])['error'] ?? null);
    }

    public function testAnEntityNobodyCanLoadIsNotVouchedFor(): void
    {
        $facts = $this->facts($this->house(), null);

        self::assertStringStartsWith('which entity?', $facts->entityContract([])['error'] ?? '');
        $missing = $facts->entityContract(['class' => 'NobodyWroteThis']);
        self::assertFalse($missing['ok']);
        $error = (string) ($missing['error'] ?? '');
        self::assertStringStartsWith('cannot vouch for «NobodyWroteThis»: it is not loadable here, or has no instance property to probe — the house does not guess a semantics it did not prove', $error);
        self::assertStringContainsString('sandbox:list', $error);
        self::assertStringContainsString('var/trials/<workspace>/copy/', $error);
        self::assertStringContainsString('source:read', $error);
        self::assertStringContainsString('source:page', $error);
    }

    /** A failure to ask reads as «nothing offered». */
    public function testRefusalsAreAskedOfTheFrontierAndAFailureOffersNothing(): void
    {
        $house = $this->house();
        $house->sessions->start('s', 'Lend');
        $refusals = new SeatRefusals($house->access(), fn (): mixed => $house->sessions);
        self::assertSame([], $refusals->grantable('s'));
        self::assertSame([], $refusals->grantable(''));
        self::assertSame([], $refusals->toAPersonInThisTurn('s'));

        $broken = new SeatRefusals($house->access(), static fn (): never => throw new \RuntimeException('the store is gone'));
        self::assertSame([], $broken->grantable('s'));
        self::assertSame([], $broken->toAPersonInThisTurn('s'));
    }

    private function facts(AgentHouse $house, ?string $signer): SessionFacts
    {
        $verifier = new class ($signer) implements SignatureVerifier {
            public function __construct(private readonly ?string $signer)
            {
            }

            public function verify(string $payload, string $signature): ?VerifiedSigner
            {
                return $this->signer === null ? null : new VerifiedSigner($this->signer, 'Somebody <somebody@example.test>');
            }
        };
        $policy = new class () implements PolicyProvider {
            public function scopesForSigner(string $fingerprint): array
            {
                return ['shelf:lend'];
            }

            public function authorityPolicy(): ?AuthorityPolicy
            {
                return null;
            }
        };

        return new SessionFacts($house->access(), fn (): mixed => $house->sessions, static fn (string $root): array => [$policy, new SessionIdentity($verifier, $policy)]);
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
