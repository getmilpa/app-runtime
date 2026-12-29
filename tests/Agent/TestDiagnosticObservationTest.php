<?php

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\FileEffectObserver;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A native red assertion is diagnostic novelty, never positive verification (greenhouse0751).
 * Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency
 */
final class TestDiagnosticObservationTest extends TestCase
{
    public function testRepeatedInputIgnoresTransportNoiseAndPathAliases(): void
    {
        $state = ['tests/XTest.php' => hash('sha256', 'test'), 'src/X.php' => hash('sha256', 'subject')];
        $args = ['path' => 'tests/XTest.php'];
        $output = self::failure();
        $observed = FileEffectObserver::testDiagnostics('test', $args, $state, $output);
        self::assertCount(1, $observed);
        self::assertSame([], FileEffectObserver::testEvidence('test', $args, $state, $output));
        foreach ([' ./tests//XTest.php ', 'tests/unused/../XTest.php'] as $path) {
            self::assertSame($observed, FileEffectObserver::testDiagnostics(
                'test',
                ['path' => $path, 'filter' => ' ', 'timeout' => 10],
                array_reverse($state, true),
                $output + ['workspace' => 'different', 'output' => 'another elapsed time']
            ));
        }
        self::assertNotSame($observed, FileEffectObserver::testDiagnostics(
            'test',
            $args,
            array_replace($state, ['src/X.php' => hash('sha256', 'changed')]),
            $output
        ));
        self::assertNotSame($observed, FileEffectObserver::testDiagnostics('test', $args + ['filter' => 'Other'], $state, $output));
    }

    #[DataProvider('invalidOutputs')]
    public function testOnlyExecutedAssertionFailuresProduceDiagnostics(array $patch): void
    {
        self::assertSame([], FileEffectObserver::testDiagnostics(
            'test',
            ['path' => 'tests'],
            ['src/X.php' => hash('sha256', 'subject')],
            array_replace(self::failure(), $patch)
        ));
    }

    /** @return list<array{array<string,mixed>}> */
    public static function invalidOutputs(): array
    {
        return [[['ok' => true]], [['ok' => 0]], [['ran' => false]], [['ran' => 1]], [['tests' => 0]],
            [['tests' => '1']], [['assertions' => 0]], [['assertions' => '1']], [['errors' => 1]],
            [['errors' => '0']], [['failures' => 0]], [['failures' => '1']], [['failures' => 3]]];
    }

    public function testMissingInputsOrUnsupportedScopeCannotInventObservation(): void
    {
        $state = ['src/X.php' => hash('sha256', 'subject')];
        foreach ([null, [], ['src/X.php' => 'invalid']] as $bad) {
            self::assertSame([], FileEffectObserver::testDiagnostics('test', ['path' => 'tests'], $bad, self::failure()));
        }
        foreach ([[], ['path' => ''], ['path' => '/tmp/tests'], ['path' => '../tests'], ['path' => ['tests']], ['path' => 'tests', 'filter' => []]] as $args) {
            self::assertSame([], FileEffectObserver::testDiagnostics('test', $args, $state, self::failure()));
        }
        self::assertSame([], FileEffectObserver::testDiagnostics('edit', ['path' => 'tests'], $state, self::failure()));
        self::assertSame([], FileEffectObserver::testDiagnostics('test', ['path' => 'tests'], $state, null));
        $diagnostics = FileEffectObserver::testDiagnostics('test', ['path' => 'tests'], $state, self::failure());
        $witness = FileEffectObserver::compare($state, $state, 'proposal', diagnostics: $diagnostics);
        self::assertSame($diagnostics, $witness->diagnostics);
        self::assertSame([], $witness->evidence);
        self::assertFalse(FileEffectObserver::compare(null, $state, 'proposal', diagnostics: $diagnostics)->known);
    }

    public function testFilterAndPluginSelectorsProduceStableDeduplicatedDiagnostics(): void
    {
        $state = ['tests/Plugins/Atletas/AcademiasTest.php' => hash('sha256', 'test'), 'src/Plugins/Atletas/A.php' => hash('sha256', 'subject')];
        $changedState = array_replace($state, ['src/Plugins/Atletas/A.php' => hash('sha256', 'edited')]);
        $output = self::failure();

        // Filter-only selector emits a stable diagnostic identity and never positive evidence.
        $byFilter = FileEffectObserver::testDiagnostics('test', ['filter' => 'AcademiasTest'], $state, $output);
        self::assertCount(1, $byFilter);
        self::assertSame([], FileEffectObserver::testEvidence('test', ['filter' => 'AcademiasTest'], $state, $output));
        self::assertSame(
            $byFilter,
            FileEffectObserver::testDiagnostics(
                'test',
                ['filter' => ' AcademiasTest ', 'path' => '', 'timeout' => 30],
                array_reverse($state, true),
                $output + ['workspace' => 'wother', 'output' => 'different timing'],
            ),
            'repeated filter-only failures on the same bytes must deduplicate identically',
        );
        self::assertNotSame($byFilter, FileEffectObserver::testDiagnostics('test', ['filter' => 'AtletasTest'], $state, $output));
        self::assertNotSame($byFilter, FileEffectObserver::testDiagnostics('test', ['filter' => 'AcademiasTest'], $changedState, $output));

        // Plugin-only selector normalizes canonically to tests/Plugins/<Plugin>.
        $byPlugin = FileEffectObserver::testDiagnostics('test', ['plugin' => 'Atletas'], $state, $output);
        self::assertCount(1, $byPlugin);
        self::assertSame([], FileEffectObserver::testEvidence('test', ['plugin' => 'Atletas'], $state, $output));
        self::assertSame(
            $byPlugin,
            FileEffectObserver::testDiagnostics('test', ['plugin' => ' Atletas ', 'workspace' => 'w1234567890ab'], array_reverse($state, true), $output),
            'repeated plugin-only failures on the same bytes must deduplicate identically',
        );
        self::assertSame(
            $byPlugin,
            FileEffectObserver::testDiagnostics('test', ['path' => 'tests/Plugins/Atletas'], $state, $output),
            'plugin selector must share canonical scope identity with tests/Plugins/<Plugin>',
        );
        self::assertSame(
            $byPlugin,
            FileEffectObserver::testDiagnostics('test', ['path' => 'tests/Plugins/Atletas', 'plugin' => 'Atletas'], $state, $output),
        );
        self::assertNotSame($byPlugin, FileEffectObserver::testDiagnostics('test', ['plugin' => 'Academias'], $state, $output));
        self::assertNotSame($byPlugin, FileEffectObserver::testDiagnostics('test', ['plugin' => 'Atletas'], $changedState, $output));

        // Plugin + filter is distinct from plugin-only and filter-only.
        $byPluginAndFilter = FileEffectObserver::testDiagnostics('test', ['plugin' => 'Atletas', 'filter' => 'AcademiasTest'], $state, $output);
        self::assertCount(1, $byPluginAndFilter);
        self::assertNotSame($byPlugin, $byPluginAndFilter);
        self::assertNotSame($byFilter, $byPluginAndFilter);
        self::assertNotSame($byPluginAndFilter, FileEffectObserver::testDiagnostics('test', ['plugin' => 'Atletas', 'filter' => 'OtherTest'], $state, $output));
    }

    public function testInvalidSelectorCombinationsFailClosed(): void
    {
        $state = ['src/X.php' => hash('sha256', 'subject')];
        $invalid = [
            [],
            ['path' => ''],
            ['path' => '   '],
            ['plugin' => ''],
            ['plugin' => '   '],
            ['filter' => ''],
            ['filter' => '   '],
            // Invalid path must NEVER be ignored even alongside valid filter or plugin.
            ['path' => '/tmp/tests', 'filter' => 'AcademiasTest'],
            ['path' => '../tests', 'plugin' => 'Atletas'],
            ['path' => 'tests/../../etc', 'filter' => 'AcademiasTest'],
            ['path' => '.', 'filter' => 'AcademiasTest'],
            ['path' => './', 'plugin' => 'Atletas'],
            ['path' => ['tests'], 'filter' => 'AcademiasTest'],
            ['path' => 123, 'filter' => 'AcademiasTest'],
            // Invalid plugin (not bare PHP identifier or non-string) must fail closed alone or with other selectors.
            ['plugin' => '../Atletas'],
            ['plugin' => 'Atletas/Sub'],
            ['plugin' => 'Atletas\\Sub'],
            ['plugin' => '123Bad'],
            ['plugin' => 'Atletas Test'],
            ['plugin' => ['Atletas']],
            ['plugin' => 42],
            ['path' => 'tests/Plugins/Atletas', 'plugin' => '../Bad'],
            ['path' => 'tests/Plugins/Atletas', 'plugin' => ['Atletas']],
            ['path' => 'tests/Plugins/Atletas', 'plugin' => 'Otros'],
            ['filter' => 'AcademiasTest', 'plugin' => '../Bad'],
            // Non-string filter must fail closed alongside valid plugin.
            ['plugin' => 'Atletas', 'filter' => []],
            ['plugin' => 'Atletas', 'filter' => 99],
        ];
        foreach ($invalid as $args) {
            self::assertSame([], FileEffectObserver::testDiagnostics('test', $args, $state, self::failure()), json_encode($args, \JSON_THROW_ON_ERROR));
        }
    }

    public function testProgressReceiptAdvancesOncePerFilterOrPluginFailureAndDeduplicatesRetries(): void
    {
        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s-diag', 'Debug failing plugin tests', AutonomyMode::Auto);
        $state = ['tests/Plugins/Atletas/AcademiasTest.php' => hash('sha256', 'v1')];

        $recordFailure = static function (array $args) use ($store, $state): ProgressReceipt {
            $streamBefore = $store->stream('s-diag');
            $checkpoint = $streamBefore === [] ? 0 : $streamBefore[array_key_last($streamBefore)]->seq;
            $diagnostics = FileEffectObserver::testDiagnostics('test', $args, $state, self::failure());
            $obsSeq = $store->recordEffectObservation(
                's-diag',
                'test',
                $args,
                FileEffectObserver::compare($state, $state, 'proposal', diagnostics: $diagnostics),
            );
            $store->recordToolCall('s-diag', 'test', $args, '{"ok":false}', ok: false, mutating: true, effectObservationSeq: $obsSeq);
            $streamAfter = $store->stream('s-diag');

            return ProgressReceipt::of($streamAfter, $checkpoint, $streamAfter[array_key_last($streamAfter)]->seq);
        };

        // 1. Filter-only failure advances once, without crediting positive evidence.
        $firstFilter = $recordFailure(['filter' => 'AcademiasTest']);
        self::assertSame(ProgressReceipt::ADVANCING, $firstFilter->progress);
        self::assertSame(1, $firstFilter->newDiagnostics);
        self::assertSame(0, $firstFilter->newEvidence);

        // 2. Repeating the identical filter-only failure on unchanged bytes is deduplicated (stalled).
        $repeatFilter = $recordFailure(['filter' => ' AcademiasTest ']);
        self::assertSame(ProgressReceipt::STALLED, $repeatFilter->progress);
        self::assertSame(0, $repeatFilter->newDiagnostics);

        // 3. Plugin-only failure advances once, without crediting positive evidence.
        $firstPlugin = $recordFailure(['plugin' => 'Atletas']);
        self::assertSame(ProgressReceipt::ADVANCING, $firstPlugin->progress);
        self::assertSame(1, $firstPlugin->newDiagnostics);
        self::assertSame(0, $firstPlugin->newEvidence);

        // 4. Re-spelling the same plugin as tests/Plugins/Atletas on unchanged bytes deduplicates identically.
        $canonicalAlias = $recordFailure(['path' => 'tests/Plugins/Atletas']);
        self::assertSame(ProgressReceipt::STALLED, $canonicalAlias->progress);
        self::assertSame(0, $canonicalAlias->newDiagnostics);

        // 5. Negative control: completely unscoped failure produces zero diagnostics and stays stalled.
        $unscoped = $recordFailure([]);
        self::assertSame(ProgressReceipt::STALLED, $unscoped->progress);
        self::assertSame(0, $unscoped->newDiagnostics);
    }

    /** @return array<string,mixed> */
    private static function failure(): array
    {
        return ['ok' => false, 'ran' => true, 'tests' => 2, 'assertions' => 3, 'errors' => 0, 'failures' => 1];
    }
}
