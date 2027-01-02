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
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * Schema-aware {@see CapabilityExercise::inputFor()}, {@see CapabilityExercise::extractSlug()}, and
 * sibling-plugin prerequisite priming in {@see CapabilityExercise::of()} (getmilpa/framework#308).
 */
final class SchemaAwareAndSiblingPrimedExerciseTest extends TestCase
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

    public function testExtractSlugReadsTopLevelNestedListAndSuffixedKeys(): void
    {
        self::assertSame('acme-1', CapabilityExercise::extractSlug(['ok' => true, 'slug' => 'acme-1']));
        self::assertSame('club-7', CapabilityExercise::extractSlug(['ok' => true, 'academy' => ['slug' => 'club-7']]));
        self::assertSame('first-slug', CapabilityExercise::extractSlug(['items' => [['slug' => 'first-slug']]]));
        self::assertSame('org-9', CapabilityExercise::extractSlug(['ok' => true, 'org_slug' => 'org-9']));
        self::assertSame('team-4', CapabilityExercise::extractSlug(['ok' => true, 'academySlug' => 'team-4']));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'slug' => '']));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'slug' => '   ']));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'slug' => 123]));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'id' => 1]));
        self::assertNull(CapabilityExercise::extractSlug('not-an-array'));
    }

    public function testInputForHonorsJsonSchemaFormatsLengthBoundsNumericBoundsAndObservedValues(): void
    {
        $op = new Operation(
            name: 'members:register',
            description: 'Registers a member',
            handler: static fn (): array => ['ok' => true],
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'email' => ['type' => 'string', 'format' => 'email'],
                    'idnEmail' => ['type' => 'string', 'format' => 'IDN-EMAIL'],
                    'createdAt' => ['type' => 'string', 'format' => 'Date-Time'],
                    'birthDate' => ['type' => 'string', 'format' => 'date'],
                    'startsAt' => ['type' => 'string', 'format' => 'time'],
                    'website' => ['type' => 'string', 'format' => 'uri'],
                    'callback' => ['type' => 'string', 'format' => 'url'],
                    'iriLink' => ['type' => 'string', 'format' => 'iri'],
                    'token' => ['type' => 'string', 'format' => 'uuid'],
                    'ipv4' => ['type' => 'string', 'format' => 'ipv4'],
                    'ipv6' => ['type' => 'string', 'format' => 'ipv6'],
                    'plain' => ['type' => 'string'],
                    'padded' => ['type' => 'string', 'minLength' => 5],
                    'bounded' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 5],
                    'emptyMax' => ['type' => 'string', 'maxLength' => 0],
                    'badStrBounds' => ['type' => 'string', 'minLength' => 10, 'maxLength' => 2],
                    'defaultInt' => ['type' => 'integer'],
                    'inRangeInt' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'minInt' => ['type' => 'integer', 'minimum' => 10],
                    'exMinInt' => ['type' => 'integer', 'exclusiveMinimum' => 10],
                    'maxInt' => ['type' => 'integer', 'maximum' => 5],
                    'exMaxInt' => ['type' => 'integer', 'exclusiveMaximum' => 5],
                    'narrowInt' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 4],
                    'badIntBounds' => ['type' => 'integer', 'minimum' => 10, 'maximum' => 5],
                    'minFloat' => ['type' => 'number', 'minimum' => 10.5],
                    'maxFloat' => ['type' => 'number', 'maximum' => 2.5],
                    'openUnitFloat' => ['type' => 'number', 'exclusiveMinimum' => 0, 'exclusiveMaximum' => 1],
                    'badFloatBounds' => ['type' => 'number', 'exclusiveMinimum' => 5, 'maximum' => 5],
                    'org_slug' => ['type' => 'string'],
                    'academySlug' => ['type' => 'string'],
                    'slug' => ['type' => 'string'],
                    'enum_slug' => ['type' => 'string', 'enum' => ['fixed-slug']],
                    'uri_slug' => ['type' => 'string', 'format' => 'uri'],
                    'id' => ['type' => 'string'],
                    'org_id' => ['type' => 'integer'],
                ],
                'required' => [
                    'email', 'idnEmail', 'createdAt', 'birthDate', 'startsAt', 'website', 'callback', 'iriLink',
                    'token', 'ipv4', 'ipv6', 'plain', 'padded', 'bounded', 'emptyMax', 'badStrBounds',
                    'defaultInt', 'inRangeInt', 'minInt', 'exMinInt', 'maxInt', 'exMaxInt', 'narrowInt', 'badIntBounds',
                    'minFloat', 'maxFloat', 'openUnitFloat', 'badFloatBounds',
                    'org_slug', 'academySlug', 'slug', 'enum_slug', 'uri_slug', 'id', 'org_id',
                ],
            ],
        );

        $input = CapabilityExercise::inputFor($op, observedId: 42, observedValues: ['slug' => 'acme-1']);

        // Formats (case-insensitive).
        self::assertSame('exercise@example.test', $input['email']);
        self::assertSame('exercise@example.test', $input['idnEmail']);
        self::assertSame('2026-01-01T00:00:00+00:00', $input['createdAt']);
        self::assertSame('2026-01-01', $input['birthDate']);
        self::assertSame('00:00:00', $input['startsAt']);
        self::assertSame('https://example.test', $input['website']);
        self::assertSame('https://example.test', $input['callback']);
        self::assertSame('https://example.test', $input['iriLink']);
        self::assertSame('00000000-0000-4000-8000-000000000001', $input['token']);
        self::assertSame('192.0.2.1', $input['ipv4']);
        self::assertSame('2001:db8::1', $input['ipv6']);

        // String length bounds (unconstrained stays '7'; contradictory fails safe to '7').
        self::assertSame('7', $input['plain']);
        self::assertSame(5, \strlen((string) $input['padded']));
        self::assertGreaterThanOrEqual(3, \strlen((string) $input['bounded']));
        self::assertLessThanOrEqual(5, \strlen((string) $input['bounded']));
        self::assertSame('', $input['emptyMax']);
        self::assertSame('7', $input['badStrBounds']);

        // Numeric bounds (in-range stays 7; contradictory fails safe to 7).
        self::assertSame(7, $input['defaultInt']);
        self::assertSame(7, $input['inRangeInt']);
        self::assertSame(10, $input['minInt']);
        self::assertSame(11, $input['exMinInt']);
        self::assertSame(5, $input['maxInt']);
        self::assertSame(4, $input['exMaxInt']);
        self::assertSame(2, $input['narrowInt']);
        self::assertSame(7, $input['badIntBounds']);
        self::assertSame(10.5, $input['minFloat']);
        self::assertSame(2.5, $input['maxFloat']);
        self::assertSame(0.5, $input['openUnitFloat']);
        self::assertSame(7, $input['badFloatBounds']);

        // Observed values vs enum/format/observedId precedence.
        self::assertSame('acme-1', $input['org_slug']);
        self::assertSame('acme-1', $input['academySlug']);
        self::assertSame('acme-1', $input['slug']);
        self::assertSame('fixed-slug', $input['enum_slug'], 'enum takes precedence over observedValues');
        self::assertSame('https://example.test', $input['uri_slug'], 'format takes precedence over observedValues');
        self::assertSame('42', $input['id'], 'observedId takes precedence on id fields');
        self::assertSame(42, $input['org_id'], 'observedId takes precedence on *_id integer fields');
    }

    public function testExerciseRunScriptForwardsObservedSlugAndSchemaFormatsToOperation(): void
    {
        $root = $this->tempRoot('milpa-exrun-slug-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        file_put_contents($root . '/vendor/autoload.php', "<?php\nrequire " . var_export($autoload, true) . ";\nrequire __DIR__ . '/../SlugProbeProvider.php';\n");
        file_put_contents($root . '/SlugProbeProvider.php', <<<'PHP'
<?php
declare(strict_types=1);
final class SlugProbeProvider implements \Milpa\Command\CommandProvider
{
    public function operations(): array
    {
        return [
            new \Milpa\Command\Operation(
                name: 'atletas:create',
                description: 'Creates an athlete',
                handler: static fn (array $input): array => ['ok' => true, 'received' => $input],
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'org_slug' => ['type' => 'string'],
                        'email' => ['type' => 'string', 'format' => 'email'],
                        'age' => ['type' => 'integer', 'minimum' => 12],
                    ],
                    'required' => ['org_slug', 'email', 'age'],
                ],
                mutating: true,
            ),
        ];
    }
}
PHP);
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");
        file_put_contents($root . '/config/operations.php', "<?php\nreturn [\\SlugProbeProvider::class];\n");
        copy(\dirname(__DIR__, 2) . '/resources/exercise-run.php', $root . '/trial-run.php');

        $hint = json_encode(['observed_id' => 9, 'observed_slug' => 'club-norte'], \JSON_THROW_ON_ERROR);
        $process = proc_open([\PHP_BINARY, $root . '/trial-run.php', 'atletas:create', $hint], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $answer = json_decode($out, true);

        self::assertSame(0, $code, $out . "\n" . $err);
        self::assertSame([
            'ok' => true,
            'received' => [
                'org_slug' => 'club-norte',
                'email' => 'exercise@example.test',
                'age' => 12,
            ],
        ], $answer);
    }

    public function testSiblingPrimingUnblocksChildCapabilityWhilePreservingRefusedAllAndThrewControls(): void
    {
        $bwrap = $this->fakeBwrap();

        // 1) Positive case: sibling `academias:create` populates parent org (slug: 'acme-7'); destructive
        //    `academias:delete` is skipped so the primed org survives; child `atletas:create` answers on pass 3.
        $root1 = $this->tempRoot('milpa-sibling-ok-');
        $stub1 = $this->stubRunner($this->multiPluginRunnerScript(childMode: 'answer'));
        $ran = CapabilityExercise::of(
            $root1,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:update'],
            new TrialRunner(bwrap: $bwrap),
            $stub1,
            mutating: ['atletas:create', 'atletas:update'],
            siblingMutating: ['academias:delete', 'academias:create', 'academias:broken_primer'],
        );

        self::assertSame('ran', $ran['exercised']);
        self::assertSame(
            [
                'atletas:create' => ['refused', 'refused', 'answered'],
                'atletas:list' => ['answered', 'answered'],
                'atletas:update' => ['refused', 'refused', 'answered'],
            ],
            $ran['answers'],
            'passes 1-2 refused on empty store; sibling priming created parent org; pass 3 answered',
        );
        self::assertSame(8, $ran['calls']);
        self::assertSame(1, $ran['answered']);
        self::assertSame(2, $ran['refused']);
        self::assertSame(0, $ran['threw']);

        // 2) Single-fault negative control A: same child WITHOUT siblingMutating -> STILL refused_all!
        $root2 = $this->tempRoot('milpa-sibling-none-');
        $standalone = CapabilityExercise::of(
            $root2,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:update'],
            new TrialRunner(bwrap: $bwrap),
            $stub1,
            mutating: ['atletas:create', 'atletas:update'],
            siblingMutating: [],
        );
        self::assertSame('refused_all', $standalone['exercised']);
        self::assertSame(6, $standalone['calls']);

        // 3) Single-fault negative control B: sibling succeeds, but child is STILL broken and refuses -> STILL refused_all!
        $root3 = $this->tempRoot('milpa-sibling-still-refused-');
        $stub3 = $this->stubRunner($this->multiPluginRunnerScript(childMode: 'still_refuse'));
        $stillRefused = CapabilityExercise::of(
            $root3,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:update'],
            new TrialRunner(bwrap: $bwrap),
            $stub3,
            mutating: ['atletas:create', 'atletas:update'],
            siblingMutating: ['academias:create'],
        );
        self::assertSame('refused_all', $stillRefused['exercised']);
        self::assertSame(
            [
                'atletas:create' => ['refused', 'refused', 'refused'],
                'atletas:list' => ['answered', 'answered'],
                'atletas:update' => ['refused', 'refused', 'refused'],
            ],
            $stillRefused['answers'],
        );

        // 4) Single-fault negative control C: sibling priming unlocks a branch in child that throws Error -> threw!
        $root4 = $this->tempRoot('milpa-sibling-throws-');
        $stub4 = $this->stubRunner($this->multiPluginRunnerScript(childMode: 'throw'));
        $threw = CapabilityExercise::of(
            $root4,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:update'],
            new TrialRunner(bwrap: $bwrap),
            $stub4,
            mutating: ['atletas:create', 'atletas:update'],
            siblingMutating: ['academias:create'],
        );
        self::assertSame('threw', $threw['exercised']);
        self::assertSame(
            [['operation' => 'atletas:create', 'class' => 'Error', 'kind' => 'engine', 'line' => 'Call to undefined method AthleteRepo::save()', 'pass' => 3]],
            $threw['thrown'],
        );
    }

    public function testSiblingPrimingCapsCallsAtMaxSiblingPrimersAndPrioritizesCreators(): void
    {
        $root = $this->tempRoot('milpa-sibling-cap-');
        $bwrap = $this->fakeBwrap();
        $logFile = $root . '-primers.log';
        $this->stubs[] = $logFile;

        $stub = $this->stubRunner(str_replace('__LOG__', var_export($logFile, true), <<<'PHP'
<?php
declare(strict_types=1);
$op = $argv[1] ?? '';
if (str_starts_with($op, 'sib')) {
    file_put_contents(__LOG__, $op . "\n", FILE_APPEND);
    echo json_encode(['ok' => true, 'slug' => 'seeded']), "\n";
    exit(0);
}
echo json_encode(['ok' => false, 'error' => 'still refused']), "\n";
exit(1);
PHP));

        $siblings = [
            'sib01:update', 'sib02:update', 'sib03:update', 'sib04:update', 'sib05:update',
            'sib06:update', 'sib07:update', 'sib08:update', 'sib09:delete', 'sib10:create', 'sib11:register',
        ];
        CapabilityExercise::of(
            $root,
            'Child',
            ['child:create', 'child:update'],
            new TrialRunner(bwrap: $bwrap),
            $stub,
            mutating: ['child:create', 'child:update'],
            siblingMutating: $siblings,
        );

        $called = array_values(array_filter(explode("\n", trim((string) file_get_contents($logFile)))));
        self::assertCount(CapabilityExercise::MAX_SIBLING_PRIMERS, $called);
        self::assertSame(['sib10:create', 'sib11:register'], \array_slice($called, 0, 2), 'creators run first');
        self::assertNotContains('sib09:delete', $called, 'destructive sibling ops are skipped');
    }

    public function testSiblingMutatingInReadsLatestPromotionPerOtherCapabilityOnly(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build multi-plugin app', AutonomyMode::Auto);

        // First promotion of Academias declares old op.
        $this->recordPromote($store, 'Academias', [
            ['name' => 'academias:old_create', 'mutating' => true],
            ['name' => 'academias:list', 'mutating' => false],
        ]);
        // Second promotion of Academias replaces its mutating ops.
        $this->recordPromote($store, 'Academias', [
            ['name' => 'academias:create', 'mutating' => true],
            ['name' => 'academias:update', 'mutating' => true],
            ['name' => 'academias:list', 'mutating' => false],
        ]);
        // Promotion of target capability Atletas must be excluded.
        $this->recordPromote($store, 'Atletas', [
            ['name' => 'atletas:create', 'mutating' => true],
            ['name' => 'atletas:update', 'mutating' => true],
        ]);

        self::assertSame(
            ['academias:create', 'academias:update'],
            CapabilityExercise::siblingMutatingIn($store->stream('s'), 'Atletas'),
        );
    }

    private function multiPluginRunnerScript(string $childMode): string
    {
        return str_replace('__MODE__', var_export($childMode, true), <<<'PHP'
<?php
declare(strict_types=1);
chdir(__DIR__);
$op = $argv[1] ?? '';
$hint = json_decode($argv[2] ?? '{}', true) ?: [];
$store = __DIR__ . '/var/multi-store.json';
$data = is_file($store) ? (json_decode((string) file_get_contents($store), true) ?: ['orgs' => [], 'athletes' => []]) : ['orgs' => [], 'athletes' => []];

if ($op === 'academias:broken_primer') {
    echo json_encode(['ok' => false, 'error' => 'RuntimeException: primer failed', 'thrown' => ['class' => 'RuntimeException', 'engine' => false]]), "\n";
    exit(1);
}
if ($op === 'academias:delete') {
    $data['orgs'] = [];
    file_put_contents($store, json_encode($data));
    echo json_encode(['ok' => true]), "\n";
    exit(0);
}
if ($op === 'academias:create') {
    $data['orgs']['acme-7'] = ['id' => 1, 'slug' => 'acme-7'];
    file_put_contents($store, json_encode($data));
    echo json_encode(['ok' => true, 'academy' => ['id' => 1, 'slug' => 'acme-7']]), "\n";
    exit(0);
}
if ($op === 'atletas:list') {
    echo json_encode(['ok' => true, 'items' => $data['athletes']]), "\n";
    exit(0);
}
if ($op === 'atletas:create' || $op === 'atletas:update') {
    $slug = (string) ($hint['observed_slug'] ?? '7');
    if (!isset($data['orgs'][$slug])) {
        echo json_encode(['ok' => false, 'error' => "parent org «{$slug}» not found"]), "\n";
        exit(1);
    }
    $mode = __MODE__;
    if ($mode === 'still_refuse') {
        echo json_encode(['ok' => false, 'error' => 'child validation still fails']), "\n";
        exit(1);
    }
    if ($mode === 'throw' && $op === 'atletas:create') {
        echo json_encode([
            'ok' => false,
            'error' => 'Error: Call to undefined method AthleteRepo::save()',
            'thrown' => ['class' => 'Error', 'engine' => true],
        ]), "\n";
        exit(1);
    }
    $data['athletes'][] = ['org_slug' => $slug];
    file_put_contents($store, json_encode($data));
    echo json_encode(['ok' => true, 'id' => count($data['athletes'])]), "\n";
    exit(0);
}
echo json_encode(['ok' => false, 'missing' => true]), "\n";
exit(1);
PHP);
    }

    /** @param list<array{name: string, mutating: bool}> $operations */
    private function recordPromote(SessionStore $store, string $subject, array $operations): void
    {
        $payload = json_encode([
            'ok' => true,
            'workspace' => 'w' . bin2hex(random_bytes(8)),
            'promoted' => ["src/Plugins/{$subject}/{$subject}.php"],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => $subject,
                'environment' => ['kind' => 'house'],
                'operations' => $operations,
            ]],
        ], \JSON_THROW_ON_ERROR);
        $store->recordToolCall('s', 'sandbox_promote', [], $payload, true, true, \strlen($payload), false);
    }

    private function tempRoot(string $prefix): string
    {
        $root = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        $this->roots[] = $root;

        return $root;
    }

    private function stubRunner(string $phpSource): string
    {
        $stub = sys_get_temp_dir() . '/exercise-stub-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($stub, $phpSource);
        $this->stubs[] = $stub;

        return $stub;
    }

    private function fakeBwrap(): string
    {
        $bwrap = sys_get_temp_dir() . '/fake-bwrap-308-' . bin2hex(random_bytes(4));
        file_put_contents($bwrap, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($bwrap, 0o755);
        $this->stubs[] = $bwrap;

        return $bwrap;
    }
}
