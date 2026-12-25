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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Console\ConsoleHouse;
use Milpa\AppRuntime\Console\ConsoleSigner;
use Milpa\AppRuntime\Console\RemoteOperationSigner;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityEnrolled;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\AppRuntime\Tests\Fixtures\LabSigner;
use Milpa\AppRuntime\Tests\Standing\LabHouse;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use PHPUnit\Framework\TestCase;

/** Who signs at the terminal, and what that signer may do in this house for exactly one call. */
final class ConsoleSignerTest extends TestCase
{
    use OpensAConsole;

    private const KEY = 'AAAA1111BBBB2222CCCC3333DDDD4444EEEE5555';

    private function authority(ConsoleHouse $house, string $token = '', string $operation = ''): ?ToolContext
    {
        putenv($token === '' ? 'MILPA_TOKEN' : 'MILPA_TOKEN=' . $token);

        return (new ConsoleSigner($house, null, null))->authority(
            new VerifiedSigner(self::KEY, 'lab key <lab@example.invalid>'),
            $house->identity(),
            $operation === '' ? null : $this->operation($operation),
            $operation === '' ? [] : ['--name=x'],
        );
    }

    /** @param list<string> $scopes */
    private function enroll(string $key, array $scopes): void
    {
        (new FileEnrollmentStore($this->root . '/storage/identity/enrollments.json'))->record(new IdentityEnrolled($key, $scopes, 'key:0000'));
    }

    // ── who signs ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function testTheSignerOfTheHostStandsThenTheSocketAndOtherwiseGpg(): void
    {
        $given = new LabSigner();
        $before = getenv(RemoteOperationSigner::SIGN_SOCKET_ENV);
        try {
            putenv(RemoteOperationSigner::SIGN_SOCKET_ENV . '=' . $this->root . '/var/sign.sock');
            self::assertSame($given, (new ConsoleSigner($this->house(), $given, $given))->signer());
            self::assertInstanceOf(RemoteOperationSigner::class, (new ConsoleSigner($this->house(), null, null))->signer());
            putenv(RemoteOperationSigner::SIGN_SOCKET_ENV . '=');
            self::assertNull((new ConsoleSigner($this->house(), null, null))->signer(), 'an empty socket is no socket');
        } finally {
            putenv($before === false ? RemoteOperationSigner::SIGN_SOCKET_ENV : RemoteOperationSigner::SIGN_SOCKET_ENV . '=' . $before);
        }
    }

    // ── what the signer may do ───────────────────────────────────────────────────────────────────────────────────────

    public function testAHouseThatEnrolledNobodyJudgesTheSignerItselfUnlessATokenIsPresented(): void
    {
        self::assertNull($this->authority($this->house()), 'the runner decides what a first key may do');

        $context = $this->authority($this->house(), 'tk-write');
        self::assertSame(['shelf:write'], $context?->scopes, 'a key the ledger does not name holds no more than the token');
        self::assertSame(['key:' . self::KEY, 'cli', ['signer.fingerprint' => self::KEY]], [$context->principal, $context->channel, $context->extra]);
    }

    public function testASignatureNeverWidensAPresentedToken(): void
    {
        $this->enroll(self::KEY, ['shelf:write', 'shelf:read']);

        self::assertSame(['shelf:write', 'shelf:read'], $this->authority($this->house())?->scopes);
        self::assertSame(['shelf:write'], $this->authority($this->house(), 'tk-write')?->scopes);
        self::assertSame([], $this->authority($this->house(), 'tk-none')?->scopes);
    }

    // ── for exactly one call ─────────────────────────────────────────────────────────────────────────────────────────

    /** The console of a house of the standing-grants lab: its policy, its ledger and its keys. */
    private function lends(LabHouse $lab, ?DIContainer $container = null): ConsoleSigner
    {
        $kernel = (new \ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Kernel::class, 'container'))->setValue($kernel, $container ?? $lab->container);

        return new ConsoleSigner(new ConsoleHouse($lab->root, static fn (): Kernel => $kernel, static fn (): array => [], static fn (): null => null), null, null);
    }

    public function testAGrantLendsItsWordToTheCallItNamesAndNothingOnceItIsStopped(): void
    {
        $lab = new LabHouse();
        try {
            $lab->granted();
            $candidate = $lab->candidate('a.tar', 'candidate a');
            $lab->as(LabHouse::SEAT, 'lab:scan', ['path' => $candidate]);
            $lab->container->registerService(CallPolicy::class, $lab->policy);
            $signer = $this->lends($lab);
            $seat = new VerifiedSigner(LabHouse::SEAT, 'seat <seat@example.invalid>');
            $merge = $lab->operation('lab:merge');

            self::assertContains('lab:merge', $signer->authority($seat, null, $merge, ['--path=' . $candidate])->scopes ?? []);
            self::assertNotContains('lab:merge', $signer->authority($seat, null)->scopes ?? [], 'with no call named nothing is lent');

            $lab->as(LabHouse::OTHER_SEAT, 'standing:suspend', ['grant' => 'release-line', 'reason' => 'stopped']);
            $before = \count($lab->lines(StandingLedger::REFUSED));
            try {
                $signer->authority($seat, null, $merge, ['--path=' . $candidate]);
                self::fail('a stopped grant lends nothing');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Missing required scope', $e->getMessage());
                self::assertStringContainsString('Standing grant «release-line» is suspended', $e->getMessage());
            }
            self::assertCount($before + 1, $lab->lines(StandingLedger::REFUSED), 'and the refusal is written down');
        } finally {
            $lab->destroy();
        }
    }

    public function testAHouseThatKeepsABookAndDoesNotJudgeItLetsNoSeatAct(): void
    {
        $lab = new LabHouse();
        try {
            $lab->granted();
            $signer = $this->lends($lab, new DIContainer());

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('This house keeps a book of standing grants and does not judge them');
            $signer->authority(new VerifiedSigner(LabHouse::SEAT, 'seat <seat@example.invalid>'), null, $lab->operation('lab:merge'), []);
        } finally {
            $lab->destroy();
        }
    }

    public function testAPolicyThatIsNotTheOneOfThisRuntimeHandsNothing(): void
    {
        $this->enroll(self::KEY, ['shelf:read']);
        $this->house()->container()->registerService(CallPolicy::class, $this->createStub(CallPolicy::class));

        self::assertSame(['shelf:read'], $this->authority($this->house(), operation: 'shelf.read')?->scopes);
    }

    public function testACallWhoseInputCannotBeReadIsStillJudgedAndLentNothing(): void
    {
        $this->enroll(self::KEY, ['shelf:read']);
        $this->house()->container()->registerService(CallPolicy::class, new PluginAuthoringPolicy($this->root));
        $typed = new \Milpa\Command\Operation(name: 'shelf.count', description: 'd', handler: static fn (): array => [], inputSchema: ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']], 'required' => ['n']]);

        $context = (new ConsoleSigner($this->house(), null, null))->authority(new VerifiedSigner(self::KEY, 'lab key <lab@example.invalid>'), null, $typed, ['--n=many']);

        self::assertSame(['shelf:read'], $context?->scopes);
    }
}
