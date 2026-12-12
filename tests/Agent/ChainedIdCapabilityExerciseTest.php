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
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\CapabilityExercise;
use Milpa\AppRuntime\Agent\HouseObservedClosure;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * Chained-ID {@see CapabilityExercise} (greenhouse evidence/1285): pass 1 captures any scalar entity
 * identifier returned by an answering operation and passes it as `observed_id` into pass 2, so mutating
 * operations target the live stored row instead of stopping at dummy-id "not found" refusals.
 */
final class ChainedIdCapabilityExerciseTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    /** @var list<string> */
    private array $stubs = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            exec('rm -rf ' . escapeshellarg($root));
        }
        foreach ($this->stubs as $stub) {
            @unlink($stub);
        }
    }

    public function testExtractIdReadsTopLevelNestedListAndSuffixedKeys(): void
    {
        self::assertSame(1, CapabilityExercise::extractId(['ok' => true, 'id' => 1]));
        self::assertSame('code-7', CapabilityExercise::extractId(['id' => 'code-7']));
        self::assertSame(42, CapabilityExercise::extractId(['ok' => true, 'item' => ['id' => 42]]));
        self::assertSame('k-9', CapabilityExercise::extractId(['items' => [['id' => 'k-9']]]));
        self::assertSame(13, CapabilityExercise::extractId(['ok' => true, 'record_id' => 13]));
        self::assertSame('r-5', CapabilityExercise::extractId(['ok' => true, 'recordId' => 'r-5']));
        self::assertNull(CapabilityExercise::extractId(['ok' => true, 'id' => '']));
        self::assertNull(CapabilityExercise::extractId(['ok' => true, 'count' => 3]));
        self::assertNull(CapabilityExercise::extractId('not-an-array'));
    }

    public function testInputForSubstitutesObservedIdOnlyIntoMatchingIdentifierFields(): void
    {
        $op = new Operation(
            name: 'items:update',
            description: 'Updates one item',
            handler: static fn (): array => ['ok' => true],
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'item_id' => ['type' => 'string'],
                    'otherId' => ['type' => 'integer'],
                    'label' => ['type' => 'string'],
                    'status' => ['type' => 'string', 'enum' => ['open', 'closed']],
                    'flag' => ['type' => 'boolean'],
                ],
                'required' => ['id', 'item_id', 'otherId', 'label', 'status', 'flag'],
            ],
        );

        self::assertSame(
            ['id' => 1, 'item_id' => '1', 'otherId' => 1, 'label' => '7', 'status' => 'open', 'flag' => true],
            CapabilityExercise::inputFor($op, 1),
        );
        self::assertSame(
            ['id' => 7, 'item_id' => 'KEY-1', 'otherId' => 7, 'label' => '7', 'status' => 'open', 'flag' => true],
            CapabilityExercise::inputFor($op, 'KEY-1'),
            'a non-numeric string observed id is substituted into string id fields and falls back to 7 for integer id fields',
        );
        self::assertSame(
            ['id' => 42, 'item_id' => '42', 'otherId' => 42, 'label' => '7', 'status' => 'open', 'flag' => true],
            CapabilityExercise::inputFor($op, '42'),
            'a numeric string observed id coerces to integer for integer id fields',
        );
    }

    public function testPassTwoReceivesObservedIdFromPassOneAndCatchesDefectHiddenBehindNotFound(): void
    {
        $root = sys_get_temp_dir() . '/milpa-chained-exercise-' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        $this->roots[] = $root;

        $stub = sys_get_temp_dir() . '/chained-exercise-runner-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($stub, <<<'PHP'
<?php
declare(strict_types=1);
chdir(__DIR__);
$op = $argv[1] ?? '';
$hint = json_decode($argv[2] ?? '{}', true) ?: [];
$store = __DIR__ . '/var/store.json';
$rows = is_file($store) ? (json_decode((string) file_get_contents($store), true) ?: []) : [];

if ($op === 'stub:create') {
    $id = count($rows) + 1;
    $rows[(string) $id] = ['id' => $id];
    file_put_contents($store, json_encode($rows));
    echo json_encode(['ok' => true, 'item' => ['id' => $id]]), "\n";
    exit(0);
}
if ($op === 'stub:mutate') {
    $id = (string) ($hint['observed_id'] ?? 7);
    if (! isset($rows[$id])) {
        echo json_encode(['ok' => false, 'error' => "item {$id} not found"]), "\n";
        exit(1);
    }
    // Defect inside the found-row branch: dummy id 7 never reached this line, chained id 1 catches it!
    echo json_encode([
        'ok' => false,
        'error' => 'Error: Call to undefined method Broken::apply()',
        'thrown' => ['class' => 'Error', 'engine' => true],
    ]), "\n";
    exit(1);
}
echo json_encode(['ok' => false, 'missing' => true]), "\n";
exit(1);
PHP);
        $this->stubs[] = $stub;

        $bwrap = sys_get_temp_dir() . '/fake-bwrap-chained-' . bin2hex(random_bytes(4));
        file_put_contents($bwrap, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($bwrap, 0o755);
        $this->stubs[] = $bwrap;

        // Note alphabetical order: `stub:create` runs before `stub:mutate`, and even in reverse order
        // pass 2 receives observed_id=1 produced in pass 1.
        $exercise = CapabilityExercise::of(
            $root,
            'Demo',
            ['stub:mutate', 'stub:create'],
            new TrialRunner(bwrap: $bwrap),
            $stub,
        );

        self::assertSame('threw', $exercise['exercised']);
        self::assertSame(
            ['stub:create' => ['answered', 'answered'], 'stub:mutate' => ['refused', 'threw']],
            $exercise['answers'],
            'pass 1 bounced off dummy id 7 ("refused"), pass 2 received observed_id=1 from stub:create and hit the defect',
        );
        self::assertSame(
            [['operation' => 'stub:mutate', 'class' => 'Error', 'kind' => 'engine', 'line' => 'Call to undefined method Broken::apply()', 'pass' => 2]],
            $exercise['thrown'],
        );
    }

    public function testAllMutatingOperationsRefusingOnEmptyStoreReportsRefusedAllAndStopsClosure(): void
    {
        $root = sys_get_temp_dir() . '/milpa-dead-exercise-' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        $this->roots[] = $root;

        $stub = sys_get_temp_dir() . '/dead-exercise-runner-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($stub, <<<'PHP'
<?php
declare(strict_types=1);
$op = $argv[1] ?? '';
if ($op === 'stub:list') {
    echo json_encode(['ok' => true, 'items' => []]), "\n";
    exit(0);
}
echo json_encode(['ok' => false, 'error' => "no item exists for {$op}"]), "\n";
exit(1);
PHP);
        $this->stubs[] = $stub;

        $bwrap = sys_get_temp_dir() . '/fake-bwrap-dead-' . bin2hex(random_bytes(4));
        file_put_contents($bwrap, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($bwrap, 0o755);
        $this->stubs[] = $bwrap;

        // Multi-verb mutating capability where BOTH mutating verbs refuse on an empty store -> refused_all!
        $exercise = CapabilityExercise::of(
            $root,
            'Demo',
            ['stub:list', 'stub:create', 'stub:update'],
            new TrialRunner(bwrap: $bwrap),
            $stub,
            mutating: ['stub:create', 'stub:update'],
        );
        self::assertSame('refused_all', $exercise['exercised']);
        self::assertCount(2, $exercise['refusals'] ?? []);

        // Single-verb mutating capability is NOT falsely blocked (may require formatted scalar input).
        $single = CapabilityExercise::of(
            $root,
            'Demo',
            ['stub:list', 'stub:create'],
            new TrialRunner(bwrap: $bwrap),
            $stub,
            mutating: ['stub:create'],
        );
        self::assertSame('ran', $single['exercised']);

        // Verify mutatingAt() reads mutating flags from the promotion receipt and HouseObservedClosure stops on refused_all.
        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('s-dead', 'build Demo', AutonomyMode::Auto);
        $promote = [
            'ok' => true,
            'workspace' => 'wdead1234567890ab',
            'promoted' => ['src/Plugins/Demo/Demo.php'],
            'evidence' => ['predicate' => 'promoted', 'from' => ['workspace' => 'wdead1234567890ab']],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'Demo',
                'environment' => ['kind' => 'house'],
                'operations' => [
                    ['name' => 'stub:list', 'file' => 'src/Plugins/Demo/Operations/List.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                    ['name' => 'stub:create', 'file' => 'src/Plugins/Demo/Operations/Create.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
                    ['name' => 'stub:update', 'file' => 'src/Plugins/Demo/Operations/Update.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
                ],
            ]],
        ];
        $raw = json_encode($promote, \JSON_THROW_ON_ERROR);
        $seq = $sessions->recordToolCall('s-dead', 'sandbox_promote', ['workspace' => 'wdead1234567890ab'], $raw, true, true, \strlen($raw), false);
        self::assertSame(['stub:create', 'stub:update'], CapabilityExercise::mutatingAt($sessions->stream('s-dead'), 'Demo', $seq));

        CapabilityExercise::record($events, 's-dead', ['subject' => 'Demo', 'seq' => $seq, 'lastChangeSeq' => $seq], $exercise);
        $closure = HouseObservedClosure::of($sessions->stream('s-dead'), $sessions->facts('s-dead'));
        self::assertFalse($closure['derived'], 'dead-on-arrival multi-verb capability must not silently close verified');
        self::assertStringContainsString('all 2 mutating operations refused on both passes', (string) $closure['reason']);
        self::assertStringContainsString('stub:create', (string) $closure['reason']);
    }

    public function testHealthyStateMachineWhereCreateRefusesDuplicateOnPassTwoStillReportsRan(): void
    {
        $root = sys_get_temp_dir() . '/milpa-healthy-sm-' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        $this->roots[] = $root;

        $stub = sys_get_temp_dir() . '/healthy-sm-runner-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($stub, <<<'PHP'
<?php
declare(strict_types=1);
chdir(__DIR__);
$op = $argv[1] ?? '';
$hint = json_decode($argv[2] ?? '{}', true) ?: [];
$store = __DIR__ . '/var/store.json';
$rows = is_file($store) ? (json_decode((string) file_get_contents($store), true) ?: []) : [];

if ($op === 'stub:create') {
    if (isset($rows['7'])) {
        echo json_encode(['ok' => false, 'error' => 'already exists']), "\n";
        exit(1);
    }
    $rows['7'] = ['id' => 7, 'state' => 'new'];
    file_put_contents($store, json_encode($rows));
    echo json_encode(['ok' => true, 'id' => 7]), "\n";
    exit(0);
}
if ($op === 'stub:advance') {
    $id = (string) ($hint['observed_id'] ?? 7);
    if (! isset($rows[$id])) {
        echo json_encode(['ok' => false, 'error' => 'not found']), "\n";
        exit(1);
    }
    $rows[$id]['state'] = 'done';
    file_put_contents($store, json_encode($rows));
    echo json_encode(['ok' => true, 'id' => (int) $id]), "\n";
    exit(0);
}
echo json_encode(['ok' => true, 'items' => array_values($rows)]), "\n";
PHP);
        $this->stubs[] = $stub;

        $bwrap = sys_get_temp_dir() . '/fake-bwrap-sm-' . bin2hex(random_bytes(4));
        file_put_contents($bwrap, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($bwrap, 0o755);
        $this->stubs[] = $bwrap;

        // Alphabetical order: stub:advance runs before stub:create.
        // Pass 1: stub:advance refuses (empty store), stub:create answers (inserts id=7).
        // Pass 2: stub:advance answers (transitions id=7), stub:create refuses (duplicate id=7).
        // Every mutating op has a refusal in one pass, yet the capability is completely healthy -> 'ran'!
        $exercise = CapabilityExercise::of(
            $root,
            'Demo',
            ['stub:advance', 'stub:create', 'stub:list'],
            new TrialRunner(bwrap: $bwrap),
            $stub,
            mutating: ['stub:advance', 'stub:create'],
        );

        self::assertSame('ran', $exercise['exercised']);
        self::assertSame(
            [
                'stub:advance' => ['refused', 'answered'],
                'stub:create' => ['answered', 'refused'],
                'stub:list' => ['answered', 'answered'],
            ],
            $exercise['answers'],
        );
    }
}
