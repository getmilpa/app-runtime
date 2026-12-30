<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialInputAttempt;
use Milpa\AppRuntime\Agent\TrialInputObserver;
use Milpa\AppRuntime\Agent\TrialInputWitness;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\Command\Effect\{Authority, EffectProfile, Externality, Mutation, Reversibility, Subject};
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Exercise the native producer, host observation and one-use handoff together.
 * Only the process launcher is a fixture. Namespace tests run separately.
 *
 * @guards a rejected finish observes its own draft in the selected trial
 *
 * @refuses unverified edits and unrelated state changes as retry evidence
 *
 * @subject-in milpa/app-runtime
 */
final class TrialDraftRecoveryTest extends TestCase
{
    private const INPUT = ['plugin' => 'Owned', 'class' => 'CycleStore'];
    private const FILE = 'src/Plugins/Owned/CycleStore.php';
    private const BAD = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Owned;\nclass CycleStore { public function broken( }\n";
    private string $root;
    private TrialRouter $router;
    private TrialAwareRegistry $door;
    private TrialWorkspace $ws;
    private SessionStore $sessions;
    private ?ToolContext $ctx = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/draft-' . bin2hex(random_bytes(6));
        foreach (['src', 'tests'] as $tree) {
            mkdir($this->root . '/' . $tree . '/Plugins/Owned', 0o700, true);
        }
        file_put_contents($this->root . '/' . self::FILE, '<?php // scaffold');
        file_put_contents($this->root . '/launch', <<<'SH'
#!/bin/sh
while [ "$1" != "--" ] && [ $# -gt 0 ]; do shift; done
shift
exec "$@"
SH);
        chmod($this->root . '/launch', 0o700);
        $this->sessions = new SessionStore(new InMemoryEventStore());
        $this->sessions->start('s-1', 'repair', AutonomyMode::Ask);
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    private function start(bool $scoped = false, ?TrialInputObserver $observer = null, string $alter = '', string $draft = self::BAD, string $judges = ''): void
    {
        $runner = new TrialRunner(bwrap: $this->root . '/launch', inputObserver: $observer);
        $source = <<<'PHP'
<?php
require AUTOLOAD;
$input = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
$judges = [];
JUDGES
$handler = new \Milpa\DevTools\Operations\ImplementHandler(new \Milpa\DevTools\Support\RootResolver(__DIR__), ...$judges);
$output = $handler->handle($input);
ALTER
echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($output['ok'] ? 0 : 1);
PHP;
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        file_put_contents($this->root . '/fixture.php', str_replace(['AUTOLOAD', 'ALTER', 'JUDGES'], [$autoload, $alter, $judges], $source));
        $this->router = new TrialRouter($this->root, $runner, $this->root . '/fixture.php');
        $inner = new ToolRegistry(new NullLogger());
        if ($scoped) {
            $this->ctx = new ToolContext(principal: 'seat', channel: 'cli', scopes: ['plugins.Owned:write']);
            $inner->getPolicyGate()->setCallPolicy(new PluginAuthoringPolicy($this->root, $runner));
        }
        $schema = [
            'type' => 'object', 'additionalProperties' => false,
            'properties' => [
                'plugin' => ['type' => 'string'], 'class' => ['type' => 'string'],
                'mode' => ['type' => 'string'], 'content' => ['type' => 'string'],
                'expected_sha256' => ['type' => 'string'], 'edits' => ['type' => 'array'],
            ],
        ];
        $inner->register('implement', 'Implement', $schema, static fn (): never => throw new \RuntimeException('Unexpected host call'));
        $op = new Operation('implement', 'Implement', static fn (): array => [], mutating: true, effects: new EffectProfile(
            mutation: Mutation::Persistent,
            externality: Externality::None,
            reversibility: Reversibility::Compensatable,
            authority: Authority::WriteAsUser,
            subject: Subject::Executable,
        ));
        $this->door = new TrialAwareRegistry($inner, $this->router, [$op], $this->sessions, 's-1');
        $result = $this->door->call('implement', self::INPUT + ['mode' => 'start', 'content' => $draft], $this->ctx);
        self::assertTrue($result->success, (string) $result->error);
        $ws = $this->router->workspace($result->data['workspace']);
        self::assertNotNull($ws);
        self::assertSame($ws->id, $result->data['to_apply']['arguments']['workspace']);
        self::assertArrayNotHasKey('applies', $result->data);
        $this->ws = $ws;
    }

    /** @return array<string, string> */
    private function input(): array
    {
        return self::INPUT + ['workspace' => $this->ws->id, 'mode' => 'finish'];
    }

    private function reject(SterileLoopGuard $guard, string $phase = 'syntax'): ?TrialInputWitness
    {
        $args = $this->input();
        $this->router->beginInputCall('s-1', 'implement', $args);
        $result = $this->door->call('implement', $args, $this->ctx);
        self::assertFalse($result->success);
        self::assertSame($phase, $result->data['diagnostic']['phase'] ?? null, (string) $result->error);
        $payload = json_decode((string) $result->error, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($result->data['allowed_next'], $payload['summary']['allowed_next']);
        self::assertSame($payload['staging_state'], $payload['summary']['staging_state']);
        self::assertStringContainsString('mode=amend', $payload['summary']['next']);
        self::assertStringContainsString('expected_sha256=' . hash_file('sha256', $this->ws->copy . '/' . self::FILE . '.milpa-part'), $payload['summary']['next']);
        self::assertArrayNotHasKey('to_apply', $result->data);
        $observed = $this->router->takeInputCall('s-1', 'implement', $args);
        self::assertNull($this->router->takeInputCall('s-1', 'implement', $args));
        $guard->anota('implement', $args, (string) $result->error, false, $observed);
        return $observed;
    }

    private function amend(string $from, string $to): void
    {
        $hash = hash_file('sha256', $this->ws->copy . '/' . self::FILE . '.milpa-part');
        $call = $this->door->call('implement', self::INPUT + [
            'mode' => 'amend', 'workspace' => $this->ws->id, 'expected_sha256' => $hash,
            'edits' => [['find' => $from, 'replace' => $to]],
        ], $this->ctx);
        self::assertTrue($call->success, (string) $call->error);
        self::assertArrayNotHasKey('applies', $call->data);
        self::assertStringContainsString('mode=finish', $call->data['note']);
    }

    /** @return iterable<string, array{bool}> */
    public static function boundaries(): iterable
    {
        yield 'O9 whole copy' => [false];
        yield 'plugin mounts' => [true];
    }

    #[DataProvider('boundaries')]
    public function testAChangedDraftHasItsOwnHistoryAndRestoringItRecoversItsFailures(bool $scoped): void
    {
        $this->start($scoped);
        $guard = new SterileLoopGuard();
        $first = $this->reject($guard);
        self::assertNotNull($first);
        self::assertTrue($first->matchesCurrent());
        self::assertSame($this->input(), $first->attempt->arguments);
        self::assertSame([self::FILE . '.milpa-part'], array_keys($first->inputs));
        $this->amend('broken', 'stillBroken');
        self::assertFalse($first->matchesCurrent());
        $second = $this->reject($guard);
        self::assertNotNull($second);
        self::assertNotSame($first->identity(), $second->identity());
        $this->amend('stillBroken', 'third');
        self::assertNull($guard->motivoParaNoRepetir('implement', $this->input()));
        $this->reject($guard);
        $this->reject($guard);
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $this->input()));
        file_put_contents($this->ws->copy . '/unrelated.txt', 'different');
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $this->input()));
        $this->amend('third', 'fourth');
        self::assertNull($guard->motivoParaNoRepetir('implement', $this->input()));
        $this->amend('fourth', 'third');
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $this->input()));
        file_put_contents($this->ws->copy . '/' . self::FILE . '.milpa-part', 'unattributed');
        self::assertNull($first->matchesCurrent());
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $this->input()));
        $runs = array_values(array_filter(
            $this->sessions->stream('s-1'),
            static fn ($event): bool => $event->type === 'session.trial_run_recorded'
        ));
        self::assertSame($first->attempt->id, $runs[1]->payload['input_witness']['attempt']);
        self::assertSame($first->identity(), $runs[1]->payload['input_witness']['identity']);
        self::assertFileDoesNotExist($this->root . '/' . self::FILE . '.milpa-part');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function judgesOfTheInstalledFile(): iterable
    {
        foreach (['static-analysis', 'container', 'behavior'] as $phase) {
            yield $phase . ', whole copy' => [$phase, false];
            yield $phase . ', plugin mounts' => [$phase, true];
        }
    }

    /**
     * The draft of a model ends in `}` and the gate installs it with a last newline, so these judges name other bytes
     * than the parser does. Every correction is still its own work: finish, amend, finish, amend, finish.
     */
    #[DataProvider('judgesOfTheInstalledFile')]
    public function testADraftWithoutItsLastNewlineIsObservedByEveryJudge(string $phase, bool $scoped): void
    {
        $this->start(
            $scoped,
            draft: "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Owned;\nclass CycleStore { /* RED one */ }",
            judges: $this->judges($phase),
        );
        $guard = new SterileLoopGuard();
        $first = $this->reject($guard, $phase);
        self::assertSame('known', $first?->status);
        self::assertTrue($first->matchesCurrent());
        $this->amend('one', 'two');
        self::assertFalse($first->matchesCurrent());
        self::assertNull($guard->motivoParaNoRepetir('implement', $this->input()));
        $second = $this->reject($guard, $phase);
        self::assertSame('known', $second?->status);
        self::assertNotSame($first->identity(), $second->identity());

        // The same draft again is the loop this guard is for.
        $this->reject($guard, $phase);
        self::assertStringContainsString('dos veces', (string) $guard->motivoParaNoRepetir('implement', $this->input()));

        $this->amend('RED two', 'done');
        self::assertNull($guard->motivoParaNoRepetir('implement', $this->input()));
        $finish = $this->door->call('implement', $this->input(), $this->ctx);
        self::assertTrue($finish->success, (string) $finish->error);
        self::assertStringEndsWith("/* done */ }\n", (string) file_get_contents($this->ws->copy . '/' . self::FILE));
    }

    /** What gives the native handler one judge that rejects a file marked RED, in the place of `$phase`. */
    private function judges(string $phase): string
    {
        file_put_contents($this->root . '/tests/Plugins/Owned/CycleStoreTest.php', '<?php // judge');
        $judge = $this->root . '/judge';
        file_put_contents($judge, '#!' . \PHP_BINARY . "\n" . str_replace('PHASE', $phase, <<<'PHP'
<?php
$file = match ('PHASE') {
    'static-analysis' => $argv[1],
    'behavior' => dirname($argv[1], 4) . '/src/Plugins/Owned/CycleStore.php',
    'container' => $argv[2] . '/src/Plugins/Owned/CycleStore.php',
};
$red = str_contains((string) file_get_contents($file), 'RED');
echo match ('PHASE') {
    'static-analysis' => json_encode(['totals' => ['errors' => 0, 'file_errors' => (int) $red], 'errors' => [], 'files' => $red
        ? [$file => ['errors' => 1, 'messages' => [['message' => 'Unknown class.', 'line' => 4, 'ignorable' => true, 'identifier' => 'class.notFound']]]] : []]),
    'behavior' => $red ? "FAILURES!\nTests: 1, Assertions: 1, Failures: 1.\n" : "OK (1 test, 1 assertion)\n",
    'container' => json_encode(['booted' => true, 'routes' => ['GET /cycle'], 'built' => !$red, 'error' => 'Cannot resolve $clock', 'unresolvable' => []]),
};
exit('PHASE' === 'container' ? 0 : (int) $red);
PHP));
        chmod($judge, 0o700);
        $command = var_export(escapeshellarg($judge), true);

        return match ($phase) {
            'static-analysis' => "\$judges = [{$command}, null];",
            'behavior' => "\$judges = [null, {$command}];",
            // The probe judges only a house with an autoloader; `vendor/` is outside what a trial may change.
            default => '@mkdir(__DIR__ . "/vendor"); touch(__DIR__ . "/vendor/autoload.php"); '
                . '$judges = [null, null, new \Milpa\DevTools\Operations\ConstructionProbe(' . var_export($judge, true) . ')];',
        };
    }

    #[DataProvider('boundaries')]
    public function testTheQualifiedFinishAdvertisedByTheHostObservesAmendments(bool $scoped): void
    {
        $this->start($scoped);
        $state = TrialPromotionStagingGuard::state($this->ws, $this->ws->diff());
        $finish = array_values(array_filter(
            $state->feedback()['allowed_next'],
            static fn (array $row): bool => ($row['args']['mode'] ?? null) === 'finish'
        ));
        self::assertCount(1, $finish);
        $args = $finish[0]['args'];
        self::assertSame('App\\Plugins\\Owned\\CycleStore', $args['class']);
        $this->router->beginInputCall('s-1', 'implement', $args);
        $result = $this->door->call('implement', $args, $this->ctx);
        self::assertFalse($result->success);
        $seen = $this->router->takeInputCall('s-1', 'implement', $args);
        self::assertNotNull($seen, (string) $result->error);
        self::assertTrue($seen->matchesCurrent());
        $this->amend('broken', 'stillBroken');
        self::assertFalse($seen->matchesCurrent());
    }

    public function testMixedDraftNeverOffersPromotion(): void
    {
        $this->start();
        file_put_contents($this->ws->copy . '/another.php', '<?php');
        $call = $this->door->call('implement', self::INPUT + [
            'mode' => 'append', 'workspace' => $this->ws->id, 'content' => "\n",
        ]);
        self::assertTrue($call->success, (string) $call->error);
        self::assertArrayNotHasKey('to_apply', $call->data);
        self::assertArrayNotHasKey('applies', $call->data);
        self::assertStringContainsString('mode=finish', $call->data['note']);
        self::assertStringContainsString(ImplementHandler::MAX_INLINE_BYTES . ' bytes', $call->data['note']);
        self::assertStringContainsString('expected_sha256=' . $call->data['output']['sha256'], $call->data['note']);
    }

    public function testACompletedDraftCannotBeReopenedAndTheChildDoesNotRun(): void
    {
        $this->start(alter: 'if (!is_dir(__DIR__ . "/var")) { mkdir(__DIR__ . "/var"); } file_put_contents(__DIR__ . "/var/ran", "x", FILE_APPEND);');
        $this->amend('public function broken(', 'public function complete(): int { return 1; }');
        $finish = $this->door->call('implement', $this->input());
        self::assertTrue($finish->success, (string) $finish->error);
        self::assertSame($this->ws->id, $finish->data['to_apply']['arguments']['workspace']);
        $before = $this->ws->diff();
        $record = $this->ws->hostFile('staging-attribution.json')->read();
        $ran = file_get_contents($this->ws->copy . '/var/ran');
        self::assertSame('xxx', $ran);
        $blocked = $this->door->call('implement', ['mode' => 'reset'] + $this->input());
        self::assertFalse($blocked->success);
        self::assertStringContainsString('workspace=new', (string) $blocked->error);
        self::assertSame($ran, file_get_contents($this->ws->copy . '/var/ran'));
        self::assertSame($before, $this->ws->diff());
        self::assertSame($record, $this->ws->hostFile('staging-attribution.json')->read());
    }

    public function testLostAttributionRecordsTheExecutedCallWithoutRewardOrRetryEvidence(): void
    {
        $this->start(alter: 'if ($input["mode"] === "append") { $output["verified"] = true; }');
        $args = ['mode' => 'append', 'content' => '// another section'] + $this->input();
        $this->router->beginInputCall('s-1', 'implement', $args);
        $result = $this->door->call('implement', $args);
        self::assertFalse($result->success);
        self::assertSame('pending_corrupt', $result->data['staging_state']);
        self::assertSame(['sandbox:discard'], array_column($result->data['allowed_next'], 'tool'));
        self::assertArrayNotHasKey('to_apply', $result->data);
        self::assertNull($this->router->takeInputCall('s-1', 'implement', $args));
        $runs = array_values(array_filter(
            $this->sessions->stream('s-1'),
            static fn ($event): bool => $event->type === \Milpa\Agent\SessionEvent::TrialRunRecorded->value
        ));
        self::assertCount(2, $runs);
        self::assertSame($this->ws->diff(), $runs[1]->payload['report']);
        self::assertArrayNotHasKey('input_witness', $runs[1]->payload);
        self::assertFalse($this->door->call('implement', $this->input())->success);
        self::assertSame(2, array_count_values(array_column($this->sessions->stream('s-1'), 'type'))['session.trial_run_recorded']);
    }

    public function testAChangedSelectorConsumesTheWitnessWithoutDeliveringIt(): void
    {
        $this->start();
        $args = $this->input();
        $this->router->beginInputCall('s-1', 'implement', $args);
        self::assertFalse($this->door->call('implement', $args)->success);
        self::assertNull($this->router->takeInputCall('s-1', 'implement', ['workspace' => 'new'] + $args));
        self::assertNull($this->router->takeInputCall('s-1', 'implement', $args));
    }

    public function testAFalseDiagnosticCannotLendAChangedHashToTheGuard(): void
    {
        $this->start(alter: 'if (isset($output["diagnostic"])) { $output["diagnostic"]["submitted_sha256"] = str_repeat("0", 64); }');
        $guard = new SterileLoopGuard();
        self::assertNull($this->reject($guard));
        self::assertNull($this->reject($guard));
        $this->amend('broken', 'changed');
        self::assertStringContainsString('witness', (string) $guard->motivoParaNoRepetir('implement', $this->input()));
    }

    public function testAnInstalledObserverRetainsItsUnknownVerdict(): void
    {
        $this->start(observer: new class () implements TrialInputObserver {
            public function before(TrialInputAttempt $attempt): void
            {
            }

            public function after(TrialInputAttempt $attempt, int $exit): array
            {
                return [];
            }
        });
        $guard = new SterileLoopGuard();
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame('unknown', $this->reject($guard)?->status);
        }
        $this->amend('broken', 'changed');
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $this->input()));
    }
}
