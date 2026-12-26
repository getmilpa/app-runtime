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
use Milpa\Agent\Evidence;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\Command\Consent\OperationId;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * A verdict that does not close says, by objective, what is missing (greenhouse evidence/1324).
 *
 * Three builds ended unverified. One verdict spelled the same admission out fourteen times and counted eleven other
 * facts; another named fifteen classes and counted nine. Neither said when each thing last changed, whether that
 * change was in the house, or what a judge had said of it — so the resident could not tell what to verify again.
 */
final class TheVerdictSaysWhatEachObjectiveLacksTest extends TestCase
{
    private const SEAT = 'key:SEAT';
    private const VERIFIED = 'syntax, strict_types, class, namespace and static conformance; behavior unjudged';

    private InMemoryEventStore $events;
    private SessionStore $store;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s', 'Run an academy.', AutonomyMode::Auto);
    }

    public function testAVerbRunOutsideAnAdmissionIsOneFactHoweverManyTimesItRan(): void
    {
        $created = $registered = [];
        for ($i = 0; $i < 13; ++$i) {
            $created[] = $this->work('organization_create');
            $registered[] = $this->work('athlete_register');
        }
        $admitted = $this->work('ledger_open');

        $closure = $this->verdict();

        self::assertFalse($closure['verified']);
        self::assertSame([
            '«organization.create» ran in the house for «' . self::SEAT . '» outside any admission (seq ' . implode(', ', $created) . '): only work a person admitted closes',
            '«athlete.register» ran in the house for «' . self::SEAT . '» outside any admission (seq ' . implode(', ', $registered) . '): only work a person admitted closes',
            'no positive verification evidence recorded',
        ], $closure['reasons'], 'twenty-six acts are two facts, and none is left out');
        self::assertSame(
            ['objective' => 'organization.create', 'kind' => 'work', 'lastChange' => ['seq' => end($created), 'operation' => 'organization.create', 'ok' => true],
                'admission' => 'not_admitted', 'verification' => ['state' => 'missing'], 'missing' => [$closure['reasons'][0]]],
            $this->row($closure, 'organization.create'),
        );
        self::assertSame(
            ['objective' => 'ledger.open', 'kind' => 'work', 'lastChange' => ['seq' => $admitted, 'operation' => 'ledger.open', 'ok' => true],
                'admission' => 'admitted', 'verification' => ['state' => 'current', 'seq' => $admitted, 'operation' => 'ledger.open'], 'missing' => []],
            $this->row($closure, 'ledger.open'),
            'the control: a verb a person admitted, which the house ran, lacks nothing',
        );
    }

    /** The control of the grouping: two principals are two facts, because a person admits a seat and not a verb. */
    public function testTheSameVerbForTwoPrincipalsStaysTwoFacts(): void
    {
        $one = $this->work('athlete_register');
        $other = $this->work('athlete_register', 'key:OTHER');

        self::assertSame([
            '«athlete.register» ran in the house for «' . self::SEAT . "» outside any admission (seq {$one}): only work a person admitted closes",
            "«athlete.register» ran in the house for «key:OTHER» outside any admission (seq {$other}): only work a person admitted closes",
        ], \array_slice($this->verdict()['reasons'], 0, 2));
    }

    public function testAVerbThatRanAllDaySaysHowManyTimesAndTheLast(): void
    {
        for ($i = 0; $i < 21; ++$i) {
            $last = $this->work('athlete_register');
        }

        self::assertSame('«athlete.register» ran in the house for «' . self::SEAT . "» outside any admission (21 times, the last at seq {$last}): only work a person admitted closes", $this->verdict()['reasons'][0]);
    }

    public function testEveryArtifactWithoutAVerificationIsNamed(): void
    {
        $names = array_map(static fn (int $i): string => "Service{$i}", range(1, 24));
        foreach ($names as $name) {
            $this->implement($name);
        }

        $closure = $this->verdict();

        self::assertSame([
            '24 artifacts have no current verification: ' . implode(', ', $names),
            'no positive verification evidence recorded',
        ], $closure['reasons']);
        self::assertSame([...$names, 'session'], array_column($closure['objectives'], 'objective'));
    }

    /** The control: a verdict that already fitted says what it said. */
    public function testAFewArtifactsAreStillSaidOneByOne(): void
    {
        $this->implement('Service1');
        $this->implement('Service2');

        self::assertSame([
            'artifact Service1 has no current verification',
            'artifact Service2 has no current verification',
            'no positive verification evidence recorded',
        ], $this->verdict()['reasons']);
    }

    public function testAnArtifactSaysWhenItChangedWhetherItIsInTheHouseAndWhatTheJudgeSaid(): void
    {
        $kept = $this->implement('Kept', 'w1');
        $landed = $this->implement('Landed', 'w2');
        $this->promote('w2');
        $verified = $this->store->recordToolCall('s', 'validate', ['target' => 'Checked'], '{"ok":true,"checks":["static"]}');
        $changed = $this->implement('Checked', 'w3');
        $red = $this->store->recordToolCall('s', 'validate', ['target' => 'Red'], '{"ok":false,"checks":["static"]}', ok: false);
        $failed = $this->store->recordToolCall('s', 'make', ['name' => 'Failed'], '{"ok":false}', mutating: true, ok: false);
        $this->store->recordToolCall('s', 'validate', ['target' => 'Good'], '{"ok":true,"checks":["static"]}');

        $closure = $this->verdict();

        $rehearsed = static fn (int $seq): array => ['state' => 'in_a_trial', 'seq' => $seq, 'operation' => 'implement', 'says' => self::VERIFIED];
        self::assertSame([['seq' => $kept, 'operation' => 'implement', 'ok' => true], 'only_in_a_trial', $rehearsed($kept)], $this->state($closure, 'Kept'));
        self::assertSame([['seq' => $landed, 'operation' => 'implement', 'ok' => true], 'in_the_house', $rehearsed($landed)], $this->state($closure, 'Landed'));
        self::assertSame([['seq' => $changed, 'operation' => 'implement', 'ok' => true], 'only_in_a_trial',
            ['state' => 'superseded', 'seq' => $verified, 'operation' => 'validate']], $this->state($closure, 'Checked'), 'verified, and changed since: it has to be verified again');
        self::assertSame([null, null, ['state' => 'red', 'seq' => $red, 'operation' => 'validate']], $this->state($closure, 'Red'));
        self::assertSame([['seq' => $failed, 'operation' => 'make', 'ok' => false], null, ['state' => 'missing']], $this->state($closure, 'Failed'), 'a change that failed is in neither place');
        self::assertSame([null, null, 'current'], [...\array_slice($this->state($closure, 'Good'), 0, 2), $this->state($closure, 'Good')[2]['state']]);
        self::assertSame([], $this->row($closure, 'Good')['missing'], 'the control: what is verified lacks nothing');
        self::assertSame(['artifact Checked has no current verification'], $this->row($closure, 'Checked')['missing']);
        self::assertSame(['judge validate recorded red for Red'], $this->row($closure, 'Red')['missing']);
    }

    public function testATodoIsAnObjectiveWithTheChangesItNames(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Write the Ledger service', TodoStatus::Pending));
        $this->store->setTodo('s', new Todo('t2', 'Write the Panel', TodoStatus::Pending));
        $this->implement('Ledger', 'w1');
        $claimed = $this->last() + 1;
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'LedgerTest'));
        $closure = $this->verdict();

        $done = $this->row($closure, 'Write the Ledger service');
        self::assertSame(['todo', ['state' => 'current', 'seq' => $claimed, 'reference' => 'LedgerTest'], []], [$done['kind'], $done['verification'], $done['missing']]);
        $open = $this->row($closure, 'Write the Panel');
        self::assertSame([null, ['state' => 'missing'], ['todo t2 is open']], [$open['lastChange'], $open['verification'], $open['missing']]);

        // The control of evidence/1324 §4: a delivery already verified changes, and its evidence is no longer current.
        $changed = $this->implement('Ledger', 'w2');
        $row = $this->row($this->verdict(), 'Write the Ledger service');
        self::assertSame([$changed, 'superseded', $claimed], [$row['lastChange']['seq'], $row['verification']['state'], $row['verification']['seq']]);
    }

    /** Nothing that holds the closure is only counted: each reason is somewhere in the summary, word for word. */
    public function testWhatTheReasonsCannotHoldTheSummaryDoes(): void
    {
        for ($i = 1; $i <= 40; ++$i) {
            $this->work("verb{$i}_run");
            $this->implement("Service{$i}");
        }
        $closure = $this->verdict();

        self::assertCount(16, $closure['reasons']);
        self::assertStringEndsWith('more recorded facts', $closure['reasons'][15]);
        $said = array_merge(...array_column($closure['objectives'], 'missing'));
        for ($i = 1; $i <= 40; ++$i) {
            self::assertCount(1, preg_grep("/^«verb{$i}\\.run» ran in the house for /", $said) ?: []);
            self::assertContains("artifact Service{$i} has no current verification", $said);
        }
        self::assertContains('no positive verification evidence recorded', $said);
        self::assertCount(81, $said, 'and nothing twice');
    }

    public function testAVerifiedSessionLacksNothingAndSaysNoMore(): void
    {
        $this->work('ledger_open');

        self::assertTrue($this->verdict()['verified']);
        self::assertArrayNotHasKey('objectives', $this->verdict());
    }

    /** The resident reads it before closing, with the operation it already reads to know where its work stands. */
    public function testTheResidentReadsItBeforeClosing(): void
    {
        $seq = $this->implement('Ledger', 'w1');
        $container = new DIContainer();
        $container->registerService(SessionStore::class, $this->store);
        $operation = array_values(array_filter((new AgentOperations($container))->operations(), static fn ($one): bool => $one->name === 'work:snapshot'))[0];
        $before = $this->last();

        $said = ($operation->handler)(['session' => 's']);

        self::assertTrue($said['ok']);
        self::assertFalse($said['closure']['verified']);
        self::assertSame($seq, $said['closure']['objectives'][0]['lastChange']['seq']);
        self::assertSame($this->store->facts('s')->workState()['artifacts'][0]['artifact']['value'], $said['closure']['objectives'][0]['objective']);
        self::assertSame($before, $this->last(), 'reading it records nothing');
        self::assertArrayHasKey('closure', $operation->outputSchema['properties']);
    }

    /** @return array<string, mixed> */
    private function verdict(): array
    {
        $session = $this->store->load('s');
        self::assertNotNull($session);

        return ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), null, static fn (string $operation, ?string $principal): ?bool => match (true) {
            str_starts_with((new OperationId($operation))->canonical, 'ledger.') => $principal === null || $principal === self::SEAT,
            \in_array($operation, ['implement', 'make', 'validate', 'sandbox_promote'], true) => null,
            default => false,
        });
    }

    /**
     * @param array<string, mixed> $closure
     *
     * @return array<string, mixed>
     */
    private function row(array $closure, string $objective): array
    {
        $rows = array_values(array_filter($closure['objectives'], static fn (array $row): bool => $row['objective'] === $objective));
        self::assertCount(1, $rows, $objective);

        return $rows[0];
    }

    /**
     * @param array<string, mixed> $closure
     *
     * @return array{mixed, mixed, mixed}
     */
    private function state(array $closure, string $objective): array
    {
        $row = $this->row($closure, $objective);

        return [$row['lastChange'], $row['admission'], $row['verification']];
    }

    private function work(string $tool, string $principal = self::SEAT): int
    {
        $this->store->recordToolCall('s', $tool, [], '{"ran_in_house":true,"changed":true,"output":{"ok":true}}', mutating: true);
        $this->store->recordExecution('s', (new OperationId($tool))->canonical, new Principal($principal, true), 'signature', null, 'sha256:x', ['environment' => 'house', 'confined' => true, 'changed' => true, 'pre_image' => 'k', 'state' => []]);

        return $this->last();
    }

    /** A class a trial wrote, as the door records it: the judge's word is inside the answer of the copy. */
    private function implement(string $class, string $workspace = 'w0'): int
    {
        return $this->store->recordToolCall('s', 'implement', ['class' => $class], (string) json_encode(['ran_in_trial' => true, 'applied' => false, 'workspace' => $workspace,
            'changed' => ["src/{$class}.php" => 'added'], 'output' => ['ok' => true, 'verified' => self::VERIFIED], 'to_apply' => ['operation' => 'sandbox:promote']]), mutating: true);
    }

    private function promote(string $workspace): void
    {
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => $workspace], (string) json_encode(['ok' => true, 'promoted' => ['src/Landed.php'],
            'evidence' => ['predicate' => 'promoted', 'subject' => $workspace, 'environment' => ['kind' => 'house'], 'paths' => ['src/Landed.php']]]), mutating: true);
    }

    private function last(): int
    {
        $stream = $this->store->stream('s');

        return $stream[array_key_last($stream)]->seq;
    }
}
