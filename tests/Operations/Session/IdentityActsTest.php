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

namespace Milpa\AppRuntime\Tests\Operations\Session;

use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\Command\InvocationContext;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\TestCase;

/** Whom the house recognizes: enrolled, revoked, minted as its root, invited and seated — each under its own signature. */
final class IdentityActsTest extends TestCase
{
    use SignedHouse;

    /** A rooted key the ledger does not know yet. */
    private const FRESH = 'EEEE5555FFFF6666AAAA7777BBBB8888CCCC9999';

    public function testARootedKeyIsRecognizedByWhoeverSigned(): void
    {
        $root = $this->rooting("['rooted' => ['" . self::FRESH . "']]");
        $input = ['fingerprint' => self::FRESH, 'scopes' => [' agent:run ', '']];

        $r = $this->call($this->signed($this->app($root), 'identity:enroll', $input), 'identity:enroll', $input);

        self::assertSame([true, self::FRESH, ['agent:run'], 'key:' . self::HUMAN, 0], [$r['ok'], $r['fingerprint'], $r['scopes'], $r['authorized_by'], $r['history_entries']]);
        self::assertSame(['agent:run'], $this->ledger($root)->scopesFor(self::FRESH));
    }

    public function testAKeyThatComesBackSaysWhoHadRevokedIt(): void
    {
        $root = $this->root();
        $this->ledger($root)->revoke(self::SEAT, 'key:' . self::HUMAN);
        $input = ['fingerprint' => self::SEAT, 'scopes' => ['agent:run']];

        $r = $this->call($this->signed($this->app($root), 'identity:enroll', $input), 'identity:enroll', $input);

        self::assertSame('key:' . self::HUMAN, $r['previously_revoked_by']);
        self::assertGreaterThan(0, $r['history_entries']);
        self::assertArrayNotHasKey('admissions_dropped', $r);
    }

    public function testAnEnrollmentThatLacksSomethingRecognizesNobody(): void
    {
        $root = $this->rooting("['rooted' => ['" . self::SEAT . "']]");
        $whole = ['fingerprint' => self::FRESH, 'scopes' => ['a']];
        $cases = [
            [['scopes' => ['a']], $root, 'which key?'],
            [['fingerprint' => self::FRESH, 'scopes' => [' ']], $root, '`scopes` is required'],
            [$whole, null, 'has no root to read its out-of-band signer declaration'],
            [$whole, $root, self::FRESH],
        ];
        foreach ($cases as [$input, $at, $why]) {
            self::assertRefused($why, $this->call($this->signed($this->app($at), 'identity:enroll', $input), 'identity:enroll', $input));
        }
        self::assertRefused('requires the signature that names WHO is recognizing it', $this->call($this->app($root), 'identity:enroll', $whole));
        self::assertRefused('does not cover enrolling THIS fingerprint', $this->call($this->signed($this->app($root), 'identity:enroll', ['fingerprint' => self::SEAT]), 'identity:enroll', $whole));
        self::assertNull($this->ledger($root)->scopesFor(self::FRESH));
    }

    public function testARevokedKeyStopsBeingRecognizedAndItsTrailStays(): void
    {
        $root = $this->root();
        $input = ['fingerprint' => self::SEAT];
        $revoke = fn (?string $at): array => $this->call($this->signed($this->app($at), 'identity:revoke', $input), 'identity:revoke', $input);

        self::assertSame(['ok' => true, 'fingerprint' => self::SEAT, 'revoked_by' => 'key:' . self::HUMAN], $revoke($root));
        self::assertNull($this->ledger($root)->scopesFor(self::SEAT));
        self::assertTrue($this->ledger($root)->contains(self::SEAT));
        self::assertRefused('did not recognize ' . self::SEAT, $revoke($root));
        self::assertRefused('nowhere to record the revocation', $revoke(null));
        self::assertRefused('which key?', $this->call($this->app($root), 'identity:revoke', []));
        self::assertRefused('requires the signature that names WHO revokes it', $this->call($this->app($root), 'identity:revoke', $input));
    }

    public function testOnlyAnEmptyHouseThatOptedInMintsItsFirstRoot(): void
    {
        $input = ['scopes' => ['*']];
        $boot = fn (?string $root): array => $this->call($this->signed($this->app($root), 'identity:bootstrap', $input), 'identity:bootstrap', $input);

        $open = $this->rooting("['bootstrap' => true]", ledger: false);
        self::assertSame(['ok' => true, 'fingerprint' => self::HUMAN, 'scopes' => ['*']], $boot($open));
        self::assertSame('bootstrap', $this->ledger($open)->authorizedBy(self::HUMAN));
        self::assertRefused('no longer a greenfield', $boot($open));
        self::assertRefused('did not opt into', $boot($this->rooting('[]', ledger: false)));
        self::assertRefused('already declared a root out of band', $boot($this->rooting("['bootstrap' => true, 'rooted' => ['" . self::SEAT . "']]", ledger: false)));
        self::assertRefused('has no root to write its first recognition to', $boot(null));
        self::assertRefused('a root that may do nothing', $this->call($this->app($open), 'identity:bootstrap', []));
        self::assertRefused('requires the signature that becomes it', $this->call($this->app($open), 'identity:bootstrap', $input));
    }

    public function testALedgerThatCannotBeWrittenIsSaidAndNeverReportedAsDone(): void
    {
        $acts = [
            'identity:enroll' => [['fingerprint' => self::FRESH, 'scopes' => ['a']], 'nothing was recognized: '],
            'identity:revoke' => [['fingerprint' => self::SEAT], 'nothing was revoked: '],
            'identity:bootstrap' => [['scopes' => ['a']], 'nothing was minted: '],
            'identity:invite' => [['scopes' => ['a']], 'nothing was minted: '],
            'identity:seat' => [['label' => 'Ana'], 'nothing was minted: '],
        ];
        foreach ($acts as $operation => [$input, $why]) {
            $root = $this->rooting($operation === 'identity:bootstrap' ? "['bootstrap' => true]" : "['rooted' => ['" . self::FRESH . "']]", ledger: false);
            rmdir($root . '/storage/identity');
            file_put_contents($root . '/storage/identity', 'a file where the ledger directory goes');

            self::assertRefused($why, $this->call($this->signed($this->app($root), $operation, $input), $operation, $input, null, null));
        }
    }

    public function testAnInvitationCarriesTheScopesThatWereSigned(): void
    {
        $root = $this->root();
        $invite = fn (array $signed, array $input, ?string $at, string $operation = 'identity:invite', ?InvocationContext $from = null): array => $this->call($this->signed($this->app($at), $operation, $signed), 'identity:invite', $input, $from);

        $r = $invite(['scopes' => ['agent:read']], ['scopes' => ['agent:read']], $root);
        self::assertSame([true, ['agent:read'], 'key:' . self::HUMAN], [$r['ok'], $r['scopes'], $r['vouched_by']]);
        self::assertNotSame([], $invite([], [], $root)['scopes'], 'without scopes it invites with the default ones');
        self::assertRefused('does not cover inviting with THESE scopes', $invite(['scopes' => ['a']], ['scopes' => ['*']], $root));
        self::assertRefused('given empty', $invite(['scopes' => []], ['scopes' => []], $root));
        self::assertRefused('no root to keep an invitation in', $invite([], [], null));
        self::assertRefused('answered for by whoever signs it', $invite([], [], $root, 'identity:enroll'));
        self::assertRefused('only at the terminal that signed it', $invite([], [], $root, from: new InvocationContext('actor:ana', true, 'web')));
        self::assertTrue($invite([], [], $root, from: new InvocationContext(channel: 'tui'))['ok']);
    }

    public function testASeatIsMintedTakenOnceAndItsNameIsNotGivenTwice(): void
    {
        $root = $this->root();
        $seat = fn (array $input, ?string $at): array => $this->call($this->signed($this->app($at), 'identity:seat', array_map('trim', $input)), 'identity:seat', $input, null, null);
        $accept = fn (string $token, ?string $at): array => $this->call($this->signed($this->app($at), 'identity:accept', ['invite' => $token], self::FRESH), 'identity:accept', ['invite' => $token]);

        $minted = $seat(['label' => ' Ana '], $root);
        self::assertTrue($minted['ok'], (string) ($minted['error'] ?? ''));
        self::assertSame(1, preg_match('/invite[= ]"?([A-Za-z0-9_-]{16,})/', (string) $minted['command'], $token));
        $taken = $accept($token[1] ?? '', $root);
        self::assertSame([true, self::FRESH, 'Ana'], [$taken['ok'], $taken['fingerprint'], $taken['label']]);
        self::assertRefused('already used', $accept($token[1] ?? '', $root));
        self::assertFalse($seat(['label' => 'Ana'], $root)['ok']);

        self::assertRefused('`label` is required', $seat(['label' => ' '], $root));
        self::assertRefused('no root to keep an invitation in', $seat(['label' => 'Eva'], null));
        self::assertRefused('`invite` is required', $accept('', $root));
        self::assertRefused('no root to seat a key in', $accept('t', null));
        self::assertRefused('the key that takes the seat is the key that signs', $this->call($this->app($root), 'identity:accept', ['invite' => 't']));
    }

    public function testASeatIsForTheKeyItNames(): void
    {
        $input = ['label' => 'Ana', 'fingerprint' => self::FRESH];
        $c = $this->app($this->root());

        self::assertSame(self::FRESH, $this->call($this->signed($c, 'identity:seat', $input), 'identity:seat', $input, null, null)['for_key']);
        self::assertRefused('does not cover THIS identity:seat', $this->call($this->signed($c, 'identity:seat', ['label' => 'Ana']), 'identity:seat', $input, null, null));
    }

    public function testWithoutASignatureOnlyAPasskeysProofDecides(): void
    {
        $c = $this->app($this->root());
        $seat = fn (?ToolContext $as, mixed $assertion = null): array => $this->call($c, 'identity:seat', ['label' => 'Ana', 'assertion' => $assertion], null, $as);

        self::assertRefused('re-run with --sign', $seat(null));
        self::assertRefused('re-run with --sign', $seat(new ToolContext('passkey:p1', 'mcp')));
        self::assertRefused('re-run with --sign', $seat(new ToolContext('actor:ana', 'web')));
        self::assertRefused('the passkey did not approve THIS identity:seat', $seat(new ToolContext('passkey:p1', 'web'), ['credentialId' => 'p1']));
    }

    public function testASessionIsOwnedByTheBytesThatWereSigned(): void
    {
        $own = fn (string $signed, string $asked, bool $store = true): array => $this->call($this->signed($store ? $this->app() : new \Milpa\Container\DIContainer(), 'session:own', ['session' => $signed]), 'session:own', ['session' => $asked]);

        self::assertSame([true, 'key:' . self::HUMAN], [$own('s1', 's1')['ok'], $own('s1', 's1')['owner']]);
        self::assertRefused('which session?', $own('s1', ' '));
        self::assertRefused('does not cover owning THIS session', $own('s1', 's2'));
        self::assertRefused('nowhere to store sessions', $own('s1', 's1', store: false));
        self::assertRefused('requires the signature that names its owner', $this->call($this->app(), 'session:own', ['session' => 's1']));
    }

    /** A root that declares this in `config/identity.php`. */
    private function rooting(string $identity, bool $ledger = true): string
    {
        $root = $this->root();
        file_put_contents($root . '/config/identity.php', "<?php return {$identity};");
        if (!$ledger) {
            array_map('unlink', glob($root . '/storage/identity/*') ?: []);
            self::assertTrue((new FileEnrollmentStore($root . '/storage/identity/enrollments.json'))->isEmpty());
        }

        return $root;
    }

    /** @param array<string, mixed> $r */
    private static function assertRefused(string $why, array $r): void
    {
        self::assertFalse($r['ok']);
        self::assertStringContainsString($why, (string) $r['error']);
    }
}
