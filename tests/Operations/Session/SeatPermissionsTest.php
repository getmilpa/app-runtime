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

use Milpa\Agent\Principal;
use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\CapabilityAdmissions;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\TestCase;

/** What a person lets a seat do: the scope a refusal names, a scope of a built capability, and taking it back. */
final class SeatPermissionsTest extends TestCase
{
    use SignedHouse;

    private const SESSION = 'taller';

    public function testAGrantAddsTheOneScopeTheRefusalNamesAndTellsTheSession(): void
    {
        [$c, $root, $refused] = $this->taller();

        $r = $this->grant($c, ['seq' => $refused['new']]);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertSame(['plugins.Blog:write', 'key:' . self::HUMAN, true, []], [$r['granted'], $r['authorized_by'], $r['session_told'], $r['suspended']]);
        self::assertSame([...self::SEAT_SCOPES, 'plugins.Blog:write'], $this->ledger($root)->scopesFor(self::SEAT));
        $said = (string) json_encode(array_column($this->store($c)->stream(self::SESSION), 'payload'), \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('granted this seat the scope «plugins.Blog:write». Your call #' . $refused['new'] . ' (make plugin=Blog) was refused', $said);
        self::assertStringContainsString('granted', implode(' ', array_column($this->store($c)->stream(self::SESSION), 'type')), 'the house keeps WHICH call it was, as a fact');
    }

    public function testWriteOverExistingWorkIsApprovedByRepeatingItsName(): void
    {
        [$c, $root, $refused] = $this->taller();

        self::assertRefused('opens write over the existing plugin «Prestamos» — all of its work', $this->grant($c, ['seq' => $refused['built']]));
        self::assertRefused('opens write over the existing plugin', $this->grant($c, ['seq' => $refused['built'], 'existing' => 'Otro']));
        self::assertRefused('is not a plugin this refusal would open existing work in', $this->grant($c, ['seq' => $refused['new'], 'existing' => 'Prestamos']));
        self::assertRefused('`admits` admits nothing about that', $this->grant($c, ['seq' => $refused['new'], 'admits' => 'sha256:x']));
        self::assertSame(self::SEAT_SCOPES, $this->ledger($root)->scopesFor(self::SEAT));
        self::assertSame('plugins.Prestamos:write', $this->grant($c, ['seq' => $refused['built'], 'existing' => 'Prestamos'])['granted'] ?? null);
    }

    public function testAnInformedGrantSaysHowManySeatsItSuspends(): void
    {
        [$c, $root, $refused] = $this->taller();
        $this->admitted($c, $root, self::OTHER_SEAT);

        self::assertRefused('«Prestamos» is admitted to 1 seat: what was admitted is suspended', $this->grant($c, ['seq' => $refused['built']]));
        $this->admitted($c, $root, self::SEAT);
        self::assertRefused('is admitted to 2 seats', $this->grant($c, ['seq' => $refused['built']]));
        self::assertCount(2, $this->grant($c, ['seq' => $refused['built'], 'existing' => 'Prestamos'])['suspended']);
    }

    public function testAGrantOfAnotherScopeKeepsWhatWasAdmitted(): void
    {
        [$c, $root, $refused] = $this->taller();
        $this->admitted($c, $root, self::SEAT);
        $admitted = $this->ledger($root)->admissionsFor(self::SEAT);

        self::assertTrue($this->grant($c, ['seq' => $refused['new']])['ok']);

        self::assertNotSame([], $admitted);
        self::assertSame($admitted, $this->ledger($root)->admissionsFor(self::SEAT));
    }

    public function testARequestThatNamesNoRefusalGrantsNothing(): void
    {
        [$c, , $refused] = $this->taller();
        $ask = fn (array $input): array => $this->call($c, 'identity:grant', $input, null, null);

        self::assertRefused('which refusal?', $ask(['session' => self::SESSION, 'seq' => '3']));
        self::assertRefused('`existing` names one plugin', $ask(['session' => self::SESSION, 'seq' => 3, 'existing' => '']));
        self::assertRefused('`admits` is the digest of one contract', $ask(['session' => self::SESSION, 'seq' => 3, 'admits' => 7]));
        self::assertRefused('requires the signature that names WHO decides', $ask(['session' => self::SESSION, 'seq' => 3]));
        self::assertRefused('is not an open refusal', $this->grant($c, ['seq' => 999]));
        self::assertRefused('you do not answer for this session\'s seat', $this->grant($c, ['seq' => $refused['new']], self::STRANGER));
        self::assertRefused('no ledger or session store', $this->grant($this->app(), ['seq' => 3]));
        $signed = $this->signed($c, 'identity:grant', ['session' => self::SESSION, 'seq' => 4]);
        self::assertRefused('does not cover granting THIS refusal', $this->call($signed, 'identity:grant', ['session' => self::SESSION, 'seq' => 3], null, null));
    }

    public function testASessionWithoutASeatHasNothingToGrant(): void
    {
        [$c, , $refused] = $this->taller(by: 'actor:passkey:p1');
        self::assertRefused('has no seat — a person opened it, with a passkey', $this->grant($c, ['seq' => $refused['new']]));
        [$c, , $refused] = $this->taller(by: null);
        self::assertRefused('has no seat — no verified key of an enrolled seat opened it', $this->grant($c, ['seq' => $refused['new']]));
    }

    public function testAGrantTheLedgerDoesNotTakeIsNotReportedAsGiven(): void
    {
        [$c, $root, $refused] = $this->taller();
        file_put_contents($root . '/config/identity.php', '<?php return [];');
        self::assertRefused(self::SEAT, $this->grant($c, ['seq' => $refused['new']]));

        [$c, $root, $refused] = $this->taller();
        $this->unwritable($root, fn () => self::assertRefused('nothing was granted: ', $this->grant($c, ['seq' => $refused['new']])));
        self::assertSame(self::SEAT_SCOPES, $this->ledger($root)->scopesFor(self::SEAT));
    }

    public function testABuiltVerbIsAdmittedByTheContractThatWasShown(): void
    {
        [$c, $root, $refused] = $this->taller();
        $contract = $this->contract($c, $root, 'herramientas:write');

        self::assertRefused('approve it knowingly with admits=' . $contract, $this->grant($c, ['seq' => $refused['write']]));
        self::assertRefused('it moved since it was shown', $this->grant($c, ['seq' => $refused['write'], 'admits' => 'sha256:old']));
        self::assertRefused('`existing` approves write over a plugin', $this->grant($c, ['seq' => $refused['write'], 'existing' => 'Prestamos']));
        $r = $this->grant($c, ['seq' => $refused['write'], 'admits' => $contract]);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertSame(['Prestamos', $contract, self::SEAT_SCOPES, []], [$r['capability'], $r['contract'], $r['scopes'], $r['closed']]);
        self::assertEqualsCanonicalizing(['herramientas.agregar', 'herramientas.prestar', 'herramientas.devolver'], $r['admitted']);
        self::assertStringNotContainsString('It also closed this seat', (string) json_encode(array_column($this->store($c)->stream(self::SESSION), 'payload')));
    }

    public function testAdmittingClosesTheBuildingPermitOfWhoHeldIt(): void
    {
        [$c, $root, $refused] = $this->taller();
        self::assertTrue($this->grant($c, ['seq' => $refused['built'], 'existing' => 'Prestamos'])['ok']);

        $r = $this->grant($c, ['seq' => $refused['write'], 'admits' => $this->contract($c, $root, 'herramientas:write')]);

        self::assertSame([self::SEAT], $r['closed'] ?? $r);
        self::assertStringContainsString('It also closed this seat\'s building permit of «Prestamos»', (string) json_encode(array_column($this->store($c)->stream(self::SESSION), 'payload'), \JSON_UNESCAPED_UNICODE));
    }

    public function testAScopeWithAVerbThatSaysNothingOfItselfIsAdmittedByNoDoor(): void
    {
        [$c, $root, $refused] = $this->taller(verbs: [$this->verb('herramientas.agregar', ['herramientas:write'], mutating: true, classified: false), $this->verb('herramientas.prestar', ['herramientas:write'], mutating: true)]);
        $contract = $this->contract($c, $root, 'herramientas:write');

        self::assertRefused('a scope of a capability is admitted whole', $this->grant($c, ['seq' => $refused['write'], 'admits' => $contract]));
        self::assertRefused('a scope of a capability is admitted whole', $this->act($c, 'identity:admit', ['seat' => self::SEAT, 'admits' => $contract]));
    }

    public function testAnAdmissionTheLedgerDoesNotTakeIsNotReportedAsGiven(): void
    {
        [$c, $root, $refused] = $this->taller();
        $contract = $this->contract($c, $root, 'herramientas:write');
        $this->unwritable($root, function () use ($c, $refused, $contract): void {
            self::assertRefused('nothing was admitted: ', $this->grant($c, ['seq' => $refused['write'], 'admits' => $contract]));
            self::assertRefused('nothing was admitted: ', $this->act($c, 'identity:admit', ['seat' => self::SEAT, 'admits' => $contract]));
        });
        $this->admitted($c, $root, self::SEAT);
        $this->unwritable($root, fn () => self::assertRefused('nothing was withdrawn: ', $this->act($c, 'identity:withdraw', ['seat' => self::SEAT, 'capability' => 'Prestamos', 'scope' => 'herramientas:write'])));
    }

    public function testAnAdmissionIsGivenAndTakenBackWithoutARefusal(): void
    {
        [$c, $root] = $this->taller();
        $contract = $this->contract($c, $root, 'herramientas:write');
        $holding = ['seat' => self::SEAT, 'capability' => 'Prestamos', 'scope' => 'herramientas:write'];

        $given = $this->act($c, 'identity:admit', ['seat' => self::SEAT, 'admits' => $contract]);
        self::assertSame([true, 'herramientas:write', 'key:' . self::HUMAN, $contract], [$given['ok'], $given['granted'], $given['authorized_by'], $given['contract']]);
        $taken = $this->act($c, 'identity:withdraw', $holding);
        self::assertSame([true, 'herramientas:write', $given['admitted']], [$taken['ok'], $taken['withdrawn'], $taken['verbs']]);
        self::assertRefused('is not admitted to that seat', $this->act($c, 'identity:withdraw', $holding));
    }

    public function testAVerbThatAsksForNoScopeIsTakenBackAsItIsListed(): void
    {
        [$c, $root] = $this->taller(verbs: [$this->verb('herramientas.listar', [])]);
        $listed = (string) ($this->call($c, 'identity:seats', [], null, null)['seats'][0]['unadmitted'][0]['scope'] ?? '');
        self::assertStringStartsWith('(no scope) ', $listed);
        $kernel = $c->get(Kernel::class);
        self::assertInstanceOf(Kernel::class, $kernel);
        $this->admitted($c, $root, self::SEAT, \Milpa\AppRuntime\Agent\BuiltVerb::ITSELF . 'herramientas.listar');

        $taken = $this->act($c, 'identity:withdraw', ['seat' => self::SEAT, 'capability' => 'Prestamos', 'scope' => $listed]);

        self::assertSame([true, $listed], [$taken['ok'], $taken['withdrawn'] ?? $taken]);
    }

    public function testNobodyDecidesAboutASeatThatIsNotTheirs(): void
    {
        [$c, $root] = $this->taller();
        $contract = $this->contract($c, $root, 'herramientas:write');
        $admit = fn (string $seat, string $who): array => $this->act($c, 'identity:admit', ['seat' => $seat, 'admits' => $contract], $who);
        $withdraw = fn (string $seat, string $who): array => $this->act($c, 'identity:withdraw', ['seat' => $seat, 'capability' => 'Prestamos', 'scope' => 'x'], $who);

        foreach (['junk', self::STRANGER] as $noSeat) {
            self::assertRefused('is no seat of this house', $admit($noSeat, self::HUMAN));
            self::assertRefused('nothing was withdrawn', $withdraw($noSeat, self::HUMAN));
        }
        foreach ([self::STRANGER, self::SEAT] as $who) {
            self::assertRefused('a seat does not admit itself', $admit(self::SEAT, $who));
            self::assertRefused('a seat does not decide it for itself', $withdraw(self::SEAT, $who));
        }
        self::assertRefused('is the digest of no scope', $this->act($c, 'identity:admit', ['seat' => self::SEAT, 'admits' => 'sha256:old']));
        self::assertRefused('which seat, and the digest of which contract?', $this->act($c, 'identity:admit', ['seat' => self::SEAT]));
        self::assertRefused('which admission?', $this->act($c, 'identity:withdraw', ['seat' => self::SEAT, 'capability' => 'Prestamos']));
        self::assertRefused('re-run with --sign', $this->call($this->app($root), 'identity:admit', ['seat' => self::SEAT, 'admits' => $contract], null, null));
        self::assertRefused('re-run with --sign', $this->call($this->app($root), 'identity:withdraw', ['seat' => self::SEAT, 'capability' => 'P', 'scope' => 'x'], null, null));
        self::assertRefused('no ledger to admit anything in', $this->act($this->app(), 'identity:admit', ['seat' => self::SEAT, 'admits' => 'd']));
        self::assertRefused('no ledger to withdraw anything from', $this->act($this->app(), 'identity:withdraw', ['seat' => self::SEAT, 'capability' => 'P', 'scope' => 'x']));
    }

    public function testEachPersonReadsTheSeatsOfTheirLine(): void
    {
        [$c] = $this->taller();
        $seats = fn (?ToolContext $as): array => array_column($this->call($c, 'identity:seats', [], null, $as)['seats'], 'fingerprint');

        self::assertSame($seats(null), $seats(ToolContext::cli()), 'the terminal\'s operator reads them all');
        self::assertEqualsCanonicalizing([self::SEAT, self::OTHER_SEAT], $seats(new ToolContext('key:' . self::HUMAN, 'cli', ['identity:read'])));
        self::assertSame([], $seats(new ToolContext('key:' . self::STRANGER, 'cli', ['identity:read'])));
        self::assertRefused('no kernel', $this->call($this->app(), 'identity:seats', [], null, null));
    }

    /**
     * A house with a built capability, where the seat's session recorded what it was refused.
     *
     * @param list<Operation>|null $verbs
     *
     * @return array{0: DIContainer, 1: string, 2: array<string, int>}
     */
    private function taller(?string $by = 'key:' . self::SEAT, ?array $verbs = null): array
    {
        $root = $this->root();
        $c = $this->app(kernel: $this->kernel($root, [$this->capability($root, 'Prestamos', $verbs ?? $this->prestamos())]));
        $store = $this->store($c);
        $store->start(self::SESSION, 'Build the Blog', by: $by === null ? null : new Principal($by, true));
        $authoring = static fn (string $plugin): int => $store->recordToolCall(self::SESSION, 'make', ['what' => 'plugin', 'plugin' => $plugin, 'name' => 'X'], "Missing required permission 'plugins.{$plugin}:write' for plugin '{$plugin}'.", false, true);

        return [$c, $root, [
            'write' => $store->recordToolCall(self::SESSION, 'herramientas_agregar', ['nombre' => 'Taladro'], 'Missing required scope', false, true),
            'new' => $authoring('Blog'),
            'built' => $authoring('Prestamos'),
        ]];
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function grant(DIContainer $c, array $more, string $who = self::HUMAN): array
    {
        return $this->act($c, 'identity:grant', ['session' => self::SESSION] + $more, $who);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed> the answer to a call signed exactly as it is made
     */
    private function act(DIContainer $c, string $operation, array $input, string $who = self::HUMAN): array
    {
        return $this->call($this->signed($c, $operation, $input, $who), $operation, $input, null, null);
    }

    private function admissions(DIContainer $c, string $root): CapabilityAdmissions
    {
        $kernel = $c->get(Kernel::class);
        self::assertInstanceOf(Kernel::class, $kernel);

        return new CapabilityAdmissions($this->ledger($root), BuiltCapabilities::of($kernel));
    }

    private function contract(DIContainer $c, string $root, string $scope): string
    {
        return $this->admissions($c, $root)->card(self::SEAT, 'Prestamos', $scope)['contract'] ?? self::fail('no such scope');
    }

    private function admitted(DIContainer $c, string $root, string $seat, string $scope = 'herramientas:write'): void
    {
        $card = $this->admissions($c, $root)->card($seat, 'Prestamos', $scope) ?? self::fail('no such scope');
        self::assertTrue($this->ledger($root)->admit($seat, 'Prestamos', $scope, array_column($card['opens'], 'digest', 'verb'), 'key:' . self::HUMAN));
    }

    /** Run something while the ledger's directory takes no write. */
    private function unwritable(string $root, \Closure $then): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes everywhere');
        }
        $files = glob($root . '/storage/identity/*') ?: [];
        array_map(static fn (string $file): bool => chmod($file, 0o444), $files);
        chmod($root . '/storage/identity', 0o555);
        try {
            $then();
        } finally {
            chmod($root . '/storage/identity', 0o777);
            array_map(static fn (string $file): bool => chmod($file, 0o644), $files);
        }
    }

    /** @param array<string, mixed> $r */
    private static function assertRefused(string $why, array $r): void
    {
        self::assertFalse($r['ok'], (string) json_encode($r));
        self::assertStringContainsString($why, (string) $r['error']);
    }
}
