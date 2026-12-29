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

use Milpa\AppRuntime\Agent\FileEffectObserver;
use Milpa\AppRuntime\Agent\TestInputWitness;
use Milpa\AppRuntime\Agent\TrialInputAttempt;
use Milpa\AppRuntime\Agent\TrialInputObserver;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Tests\Fixtures\TrialAuthoringHouse;
use Milpa\ToolRuntime\ToolResult;
use PHPUnit\Framework\TestCase;

/**
 * A test that failed twice may run again only against files that are not the ones it failed on.
 *
 * @guards the failures of a confined test belong to the bytes of its copy
 *
 * @refuses a third run over the same bytes, including bytes that came back
 *
 * @subject-in milpa/app-runtime
 */
final class TestInputWitnessTest extends TestCase
{
    private const string SERVICE = TrialAuthoringHouse::SERVICE;

    private TrialAuthoringHouse $house;
    private TrialWorkspace $ws;

    protected function setUp(): void
    {
        $this->open();
    }

    protected function tearDown(): void
    {
        $this->house->close();
    }

    private function open(string $alter = '', ?TrialInputObserver $observer = null): void
    {
        if (isset($this->house)) {
            $this->house->close();
        }
        $this->house = new TrialAuthoringHouse($alter, $observer);
        $this->ws = $this->house->scaffold();
        $this->land('return $this->broken();');
    }

    private function land(string $statement): void
    {
        $landed = $this->house->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService',
            'content' => TrialAuthoringHouse::body($statement), 'workspace' => $this->ws->id]);
        self::assertInstanceOf(ToolResult::class, $landed, \is_string($landed) ? $landed : '');
        self::assertTrue($landed->success, (string) $landed->error);
    }

    /** @return array<string, mixed> */
    private function args(): array
    {
        return ['plugin' => 'Carts', 'filter' => 'PriceServiceTest', 'workspace' => $this->ws->id];
    }

    private function fails(): void
    {
        $result = $this->house->call('test', $this->args());
        self::assertInstanceOf(ToolResult::class, $result, \is_string($result) ? $result : '');
        self::assertFalse($result->success);
        self::assertStringContainsString('the price is broken', (string) $result->error);
    }

    private function passes(): void
    {
        $result = $this->house->call('test', $this->args());
        self::assertInstanceOf(ToolResult::class, $result, \is_string($result) ? $result : '');
        self::assertTrue($result->success, (string) $result->error);
    }

    private function blocked(): void
    {
        $runs = TrialAuthoringHouse::runs($this->ws);
        $result = $this->house->call('test', $this->args());
        self::assertIsString($result, 'the same call ran again over the same bytes');
        self::assertStringContainsString('ya falló', $result);
        self::assertSame($runs, TrialAuthoringHouse::runs($this->ws), 'a refused call must not reach the copy');
    }

    /** (a) Nothing moved between the failures, so a third run has nothing new to say. */
    public function testTwoFailuresOverTheSameBytesRefuseTheThird(): void
    {
        $this->fails();
        $this->fails();
        $this->blocked();
        $this->blocked();
        self::assertSame(2, TrialAuthoringHouse::runs($this->ws));
    }

    /** (b) The sequence that trapped a real session: fail, repair, fail, repair, and the third run is the one that passes. */
    public function testARepairBetweenAndAfterTheFailuresIsJudgedAgain(): void
    {
        $this->fails();
        $this->land('return $this->broken() + 1;');
        $this->fails();
        $this->land('return 1;');
        $this->passes();
        $this->passes();
        self::assertSame(4, TrialAuthoringHouse::runs($this->ws));
    }

    /** (b) Also when both failures were over one state and only then something changed. */
    public function testARepairAfterTwoFailuresOverOneStateIsJudgedAgain(): void
    {
        $this->fails();
        $this->fails();
        $this->blocked();
        $this->land('return 1;');
        $this->passes();
    }

    /** (c) Going back to bytes that failed twice brings their refusal back, whatever passed in between. */
    public function testReturningToTheBytesThatFailedTwiceIsRefusedAgain(): void
    {
        $this->fails();
        $this->fails();
        $this->land('return 1;');
        $this->passes();
        $this->land('return $this->broken();');
        $this->blocked();
    }

    /** One failure per state adds up only when the state comes back. */
    public function testEachStateOfTheCopyKeepsItsOwnCount(): void
    {
        $this->fails();
        $this->land('return $this->broken() + 1;');
        $this->fails();
        $this->land('return $this->broken();');
        $this->fails();
        $this->blocked();
        $this->land('return $this->broken() + 1;');
        $this->fails();
        $this->blocked();
    }

    /** A draft is not a file the app loads: staging one repairs nothing until it lands. */
    public function testAStagedDraftIsNotARepair(): void
    {
        $this->house->scaffold($this->ws->id, name: 'TaxService');
        $this->fails();
        $this->fails();
        $draft = $this->house->call('implement', ['plugin' => 'Carts', 'class' => 'TaxService', 'mode' => 'start',
            'content' => "<?php\n", 'workspace' => $this->ws->id]);
        self::assertInstanceOf(ToolResult::class, $draft, \is_string($draft) ? $draft : '');
        self::assertTrue($draft->success, (string) $draft->error);
        self::assertFileExists($this->ws->copy . '/src/Plugins/Carts/Services/TaxService.php.milpa-part');
        $this->blocked();
    }

    /** A file that appears or goes away is a change too, and undoing it is the same state again. */
    public function testAddingAndRemovingAFileAreChanges(): void
    {
        $this->fails();
        $this->fails();
        file_put_contents($this->ws->copy . '/config/extra.php', '<?php return [];');
        $this->fails();
        unlink($this->ws->copy . '/config/extra.php');
        $this->blocked();
        unlink($this->ws->copy . '/config/app.php');
        $this->fails();
    }

    /** What the copy keeps for itself is not an input: a test that leaves state behind cannot buy itself another run. */
    public function testStateUnderVarIsNotAChange(): void
    {
        $this->fails();
        $this->fails();
        file_put_contents($this->ws->copy . '/var/report.json', random_bytes(8));
        $this->blocked();
    }

    /** A run that rewrites its own tree would look new every time. It proves no input, so its failures stay counted. */
    public function testATestThatChangesTheCopyHasNoKnownInput(): void
    {
        $this->open('if ($operation === "test") { file_put_contents("log.txt", random_bytes(8)); }');
        $this->fails();
        $this->fails();
        $this->blocked();
        $this->land('return 1;');
        $this->blocked();
    }

    /** When the copy cannot be read whole, nothing says it changed. */
    public function testAnUnreadableCopyKeepsTheRefusal(): void
    {
        $this->fails();
        $this->fails();
        $this->land('return 1;');
        $witness = $this->witness($this->args());
        self::assertTrue($witness?->matchesCurrent());
        $manifest = $this->ws->baseDirectory() . '/manifest.json';
        $bytes = (string) file_get_contents($manifest);
        file_put_contents($manifest, '{}broken');
        self::assertNull($witness->matchesCurrent());
        self::assertNull($this->witness($this->args()));
        file_put_contents($manifest, $bytes);
        self::assertTrue($witness->matchesCurrent());
    }

    /** A copy that is gone runs nothing, and saying so is worth more than repeating its last failure. */
    public function testAClosedCopyIsAnsweredByTheRouter(): void
    {
        $this->fails();
        $this->fails();
        $this->blocked();
        $this->ws->discard();
        $result = $this->house->call('test', $this->args());
        self::assertIsString($result);
        self::assertStringNotContainsString('ya falló', $result);
        self::assertStringContainsString($this->ws->id, $result);
    }

    /** @param array<string, mixed> $args */
    private function witness(array $args): ?TestInputWitness
    {
        $state = FileEffectObserver::trialSnapshot($this->ws);

        return TestInputWitness::finish($this->ws, $args, $state, $state);
    }

    /** The guard compares the call the model wrote, workspace included. A witness of anything else would be discarded. */
    public function testTheWitnessCarriesTheCallAsItWasMade(): void
    {
        $witness = $this->witness($this->args());
        self::assertNotNull($witness);
        self::assertSame('known', $witness->status);
        self::assertSame('test', $witness->attempt->operation);
        self::assertSame($this->args(), $witness->attempt->arguments);
        self::assertSame($this->ws->copy, $witness->attempt->copy);
        self::assertSame(
            ['facets' => ['content'], 'before' => ['kind' => 'file', 'sha256' => hash_file('sha256', $this->ws->copy . '/' . self::SERVICE)]],
            $witness->inputs[self::SERVICE],
        );
    }

    /** Without the copy named in the call, each run may get another copy: this one says nothing about the next. */
    public function testOnlyACallThatNamesThisCopyIsWitnessed(): void
    {
        $state = FileEffectObserver::trialSnapshot($this->ws);
        self::assertNotNull($state);
        foreach ([[], ['workspace' => 'new'], ['workspace' => 'w0000111122223333']] as $args) {
            self::assertNull($this->witness($args + ['plugin' => 'Carts']));
        }
        self::assertNull(TestInputWitness::finish($this->ws, $this->args(), null, $state));
        self::assertNull(TestInputWitness::finish($this->ws, $this->args(), $state, null));
        self::assertNull(TestInputWitness::finish($this->ws, $this->args(), [], []));
        self::assertNull(TestInputWitness::finish($this->ws, $this->args(), $state, ['new.php' => str_repeat('0', 64)] + $state));
    }

    /** A house that installed an observer already has a verdict, and this one never replaces it. */
    public function testAnInstalledObserverKeepsItsOwnVerdict(): void
    {
        $this->open(observer: new class () implements TrialInputObserver {
            public function before(TrialInputAttempt $attempt): void
            {
            }

            public function after(TrialInputAttempt $attempt, int $exit): array
            {
                return [];
            }
        });
        $this->fails();
        $this->fails();
        $this->land('return 1;');
        $this->blocked();
    }

    /** The journal keeps the identity of what was judged, not the list of files. */
    public function testTheRecordedRunNamesItsInputByIdentity(): void
    {
        $this->fails();
        $runs = array_values(array_filter(
            $this->house->sessions->stream('s-1'),
            static fn ($event): bool => $event->type === 'session.trial_run_recorded' && $event->payload['operation'] === 'test',
        ));
        self::assertCount(1, $runs);
        self::assertSame(['attempt', 'scope', 'status', 'identity', 'complete_execution_inputs'], array_keys($runs[0]->payload['input_witness']));
        self::assertSame('known', $runs[0]->payload['input_witness']['status']);
        self::assertSame($this->witness($this->args())?->identity(), $runs[0]->payload['input_witness']['identity']);
        self::assertFalse($runs[0]->payload['input_witness']['complete_execution_inputs']);
    }
}
