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
use Milpa\AppRuntime\Agent\ExerciseInput;
use Milpa\AppRuntime\Agent\SiblingPriming;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Operations\Agent\HouseAccess;
use Milpa\AppRuntime\Operations\Agent\LegSettings;
use Milpa\AppRuntime\Operations\Agent\SessionClosure;
use Milpa\AppRuntime\Operations\Agent\ToolTable;
use Milpa\AppRuntime\Operations\Agent\TurnMemo;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Schema-aware {@see CapabilityExercise::inputFor()}, {@see CapabilityExercise::extractSlug()}, and
 * creator-only isolated sibling-plugin prerequisite priming in {@see CapabilityExercise::of()}
 * and {@see SessionClosure::atTheEnd()} (getmilpa/framework#308).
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

    public function testExtractSlugReadsTopLevelNestedListSuffixedKeysAndRejectsUnicodeWhitespace(): void
    {
        self::assertSame('acme-1', CapabilityExercise::extractSlug(['ok' => true, 'slug' => 'acme-1']));
        self::assertSame('club-7', CapabilityExercise::extractSlug(['ok' => true, 'academy' => ['slug' => 'club-7']]));
        self::assertSame('first-slug', CapabilityExercise::extractSlug(['items' => [['slug' => 'first-slug']]]));
        self::assertSame('org-9', CapabilityExercise::extractSlug(['ok' => true, 'org_slug' => 'org-9']));
        self::assertSame('team-4', CapabilityExercise::extractSlug(['ok' => true, 'academySlug' => 'team-4']));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'slug' => '']));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'slug' => '   ']));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'slug' => "\u{00A0}\u{2003}"]));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'slug' => 123]));
        self::assertNull(CapabilityExercise::extractSlug(['ok' => true, 'id' => 1]));
        self::assertNull(CapabilityExercise::extractSlug('not-an-array'));
    }

    public function testInputForHonorsCombinedSchemaConstraintsExact64BitIntsAndObservedValidation(): void
    {
        $op = new Operation(
            name: 'members:register',
            description: 'Registers a member',
            handler: static fn (): array => ['ok' => true],
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'email' => ['type' => 'string', 'format' => 'email'],
                    'shortEmail' => ['type' => 'string', 'format' => 'email', 'maxLength' => 12],
                    'sizedEmail' => ['type' => 'string', 'format' => 'email', 'minLength' => 10, 'maxLength' => 12],
                    'idnEmail' => ['type' => 'string', 'format' => 'IDN-EMAIL'],
                    'createdAt' => ['type' => 'string', 'format' => 'Date-Time'],
                    'exactDateTime24' => ['type' => 'string', 'format' => 'date-time', 'minLength' => 24, 'maxLength' => 24],
                    'birthDate' => ['type' => 'string', 'format' => 'date'],
                    'startsAt' => ['type' => 'string', 'format' => 'time'],
                    'website' => ['type' => 'string', 'format' => 'uri'],
                    'shortUri' => ['type' => 'string', 'format' => 'uri', 'maxLength' => 12],
                    'sizedUri' => ['type' => 'string', 'format' => 'uri', 'minLength' => 13, 'maxLength' => 18],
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
                    'filteredEnum' => ['type' => 'string', 'enum' => ['', 'good'], 'minLength' => 1],
                    'defaultInt' => ['type' => 'integer'],
                    'inRangeInt' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'minInt' => ['type' => 'integer', 'minimum' => 10],
                    'exMinInt' => ['type' => 'integer', 'exclusiveMinimum' => 10],
                    'maxInt' => ['type' => 'integer', 'maximum' => 5],
                    'exMaxInt' => ['type' => 'integer', 'exclusiveMaximum' => 5],
                    'narrowInt' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 4],
                    'badIntBounds' => ['type' => 'integer', 'minimum' => 10, 'maximum' => 5],
                    'exactInt64' => ['type' => 'integer', 'minimum' => 9007199254740993],
                    'maxInt64Range' => ['type' => 'integer', 'minimum' => 10, 'maximum' => \PHP_INT_MAX],
                    'nearMaxInt64' => ['type' => 'integer', 'exclusiveMinimum' => \PHP_INT_MAX - 1],
                    'overflowExMinInt64' => ['type' => 'integer', 'exclusiveMinimum' => \PHP_INT_MAX],
                    'minFloat' => ['type' => 'number', 'minimum' => 10.5],
                    'maxFloat' => ['type' => 'number', 'maximum' => 2.5],
                    'openUnitFloat' => ['type' => 'number', 'exclusiveMinimum' => 0, 'exclusiveMaximum' => 1],
                    'tightExMinFloat' => ['type' => 'number', 'exclusiveMinimum' => 1.0, 'maximum' => 1.0000000000000002],
                    'hugeExMinFloat' => ['type' => 'number', 'exclusiveMinimum' => 1e20],
                    'badFloatBounds' => ['type' => 'number', 'exclusiveMinimum' => 5, 'maximum' => 5],
                    'org_slug' => ['type' => 'string'],
                    'short_slug' => ['type' => 'string', 'maxLength' => 3],
                    'academySlug' => ['type' => 'string'],
                    'slug' => ['type' => 'string'],
                    'enum_slug' => ['type' => 'string', 'enum' => ['fixed-slug']],
                    'uri_slug' => ['type' => 'string', 'format' => 'uri'],
                    'id' => ['type' => 'string'],
                    'org_id' => ['type' => 'integer'],
                    'bounded_id' => ['type' => 'integer', 'minimum' => 50],
                    'uuid_id' => ['type' => 'string', 'format' => 'uuid'],
                    'email_id' => ['type' => 'string', 'format' => 'email'],
                ],
                'required' => [
                    'email', 'shortEmail', 'sizedEmail', 'idnEmail', 'createdAt', 'exactDateTime24', 'birthDate',
                    'startsAt', 'website', 'shortUri', 'sizedUri', 'callback', 'iriLink', 'token', 'ipv4', 'ipv6',
                    'plain', 'padded', 'bounded', 'emptyMax', 'badStrBounds', 'filteredEnum', 'defaultInt', 'inRangeInt',
                    'minInt', 'exMinInt', 'maxInt', 'exMaxInt', 'narrowInt', 'badIntBounds', 'exactInt64', 'maxInt64Range',
                    'nearMaxInt64', 'overflowExMinInt64', 'minFloat', 'maxFloat', 'openUnitFloat', 'tightExMinFloat',
                    'hugeExMinFloat', 'badFloatBounds', 'org_slug', 'short_slug', 'academySlug', 'slug', 'enum_slug',
                    'uri_slug', 'id', 'org_id', 'bounded_id', 'uuid_id', 'email_id',
                ],
            ],
        );

        $input = CapabilityExercise::inputFor($op, observedId: 42, observedValues: ['slug' => 'acme-1']);

        // Formats & combined format+length constraints.
        self::assertSame('exercise@example.test', $input['email']);
        self::assertSame('a@b.test', $input['shortEmail']);
        self::assertTrue(ExerciseInput::satisfiesSchema($input['sizedEmail'], ['type' => 'string', 'format' => 'email', 'minLength' => 10, 'maxLength' => 12]));
        self::assertSame('exercise@example.test', $input['idnEmail']);
        self::assertSame('2026-01-01T00:00:00+00:00', $input['createdAt']);
        self::assertSame('2026-01-01T00:00:00.000Z', $input['exactDateTime24']);
        self::assertTrue(ExerciseInput::satisfiesSchema($input['exactDateTime24'], ['type' => 'string', 'format' => 'date-time', 'minLength' => 24, 'maxLength' => 24]));
        self::assertSame('2026-01-01', $input['birthDate']);
        self::assertSame('00:00:00', $input['startsAt']);
        self::assertSame('https://example.test', $input['website']);
        self::assertSame('https://a.co', $input['shortUri']);
        self::assertTrue(ExerciseInput::satisfiesSchema($input['sizedUri'], ['type' => 'string', 'format' => 'uri', 'minLength' => 13, 'maxLength' => 18]));
        self::assertSame('https://example.test', $input['callback']);
        self::assertSame('https://example.test', $input['iriLink']);
        self::assertSame('00000000-0000-4000-8000-000000000001', $input['token']);
        self::assertSame('192.0.2.1', $input['ipv4']);
        self::assertSame('2001:db8::1', $input['ipv6']);

        // Enum filtered by schema constraints.
        self::assertSame('good', $input['filteredEnum']);

        // String length bounds (unconstrained stays '7'; contradictory fails safe to '7').
        self::assertSame('7', $input['plain']);
        self::assertSame(5, \strlen((string) $input['padded']));
        self::assertGreaterThanOrEqual(3, \strlen((string) $input['bounded']));
        self::assertLessThanOrEqual(5, \strlen((string) $input['bounded']));
        self::assertSame('', $input['emptyMax']);
        self::assertSame('7', $input['badStrBounds']);

        // Exact 64-bit integer & float bounds.
        self::assertSame(7, $input['defaultInt']);
        self::assertSame(7, $input['inRangeInt']);
        self::assertSame(10, $input['minInt']);
        self::assertSame(11, $input['exMinInt']);
        self::assertSame(5, $input['maxInt']);
        self::assertSame(4, $input['exMaxInt']);
        self::assertSame(2, $input['narrowInt']);
        self::assertSame(7, $input['badIntBounds']);
        self::assertSame(9007199254740993, $input['exactInt64']);
        self::assertSame(10, $input['maxInt64Range']);
        self::assertSame(\PHP_INT_MAX, $input['nearMaxInt64']);
        self::assertSame(7, $input['overflowExMinInt64']);
        self::assertSame(10.5, $input['minFloat']);
        self::assertSame(2.5, $input['maxFloat']);
        self::assertSame(0.5, $input['openUnitFloat']);
        self::assertSame(1.0000000000000002, $input['tightExMinFloat']);
        self::assertTrue(ExerciseInput::satisfiesSchema($input['tightExMinFloat'], ['type' => 'number', 'exclusiveMinimum' => 1.0, 'maximum' => 1.0000000000000002]));
        self::assertGreaterThan(1e20, $input['hugeExMinFloat']);
        self::assertSame(7, $input['badFloatBounds']);

        // Observed IDs and slugs validated against schema constraints before acceptance.
        self::assertSame('acme-1', $input['org_slug']);
        self::assertSame('7', $input['short_slug'], 'observed slug exceeding maxLength: 3 is rejected');
        self::assertSame('acme-1', $input['academySlug']);
        self::assertSame('acme-1', $input['slug']);
        self::assertSame('fixed-slug', $input['enum_slug'], 'enum takes precedence over observedValues');
        self::assertSame('https://example.test', $input['uri_slug'], 'format takes precedence over observedValues');
        self::assertSame('42', $input['id']);
        self::assertSame(42, $input['org_id']);
        self::assertSame(50, $input['bounded_id'], 'observedId 42 violating minimum: 50 is rejected');
        self::assertSame('00000000-0000-4000-8000-000000000001', $input['uuid_id'], 'observedId 42 violating format: uuid is rejected');
        self::assertSame('exercise@example.test', $input['email_id'], 'observedId 42 violating format: email is rejected');

        // Malformed non-scalar observedValues entries are ignored cleanly without PHP warnings.
        $malformed = CapabilityExercise::inputFor($op, observedId: null, observedValues: ['slug' => ['bad'], 'org_slug' => new \stdClass()]);
        self::assertSame('7', $malformed['org_slug']);
        self::assertSame('7', $malformed['slug']);

        // Dynamic date-time synthesis across lengths 20 and 22..29 (including exact 27-char microseconds).
        foreach ([20, 22, 23, 24, 25, 26, 27, 28, 29] as $len) {
            $dtSchema = ['type' => 'string', 'format' => 'date-time', 'minLength' => $len, 'maxLength' => $len];
            $dtOp = new Operation(name: 'dt:check', description: 'Check', handler: static fn (): array => ['ok' => true], inputSchema: ['type' => 'object', 'properties' => ['ts' => $dtSchema], 'required' => ['ts']]);
            $ts = CapabilityExercise::inputFor($dtOp)['ts'];
            self::assertIsString($ts);
            self::assertSame($len, \strlen($ts), "expected exact {$len}-char date-time, got {$ts}");
            self::assertTrue(ExerciseInput::satisfiesSchema($ts, $dtSchema), "date-time {$ts} must satisfy schema");
        }

        // RFC-5321-valid email synthesis across 6..254 chars (including 78, 136, 142, 254).
        foreach ([6, 7, 10, 14, 77, 78, 136, 142, 254] as $len) {
            $emailSchema = ['type' => 'string', 'format' => 'email', 'minLength' => $len, 'maxLength' => $len];
            $emailOp = new Operation(name: 'mail:check', description: 'Check', handler: static fn (): array => ['ok' => true], inputSchema: ['type' => 'object', 'properties' => ['addr' => $emailSchema], 'required' => ['addr']]);
            $addr = CapabilityExercise::inputFor($emailOp)['addr'];
            self::assertIsString($addr);
            self::assertSame($len, \strlen($addr), "expected exact {$len}-char email, got {$addr}");
            self::assertNotFalse(filter_var($addr, \FILTER_VALIDATE_EMAIL), "email {$addr} must pass FILTER_VALIDATE_EMAIL");
            self::assertTrue(ExerciseInput::satisfiesSchema($addr, $emailSchema), "email {$addr} must satisfy schema");
        }
    }

    public function testExerciseRunScriptForwardsObservedSlugAndRefusesIneligiblePrimers(): void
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
        $local = new \Milpa\Command\Effect\EffectProfile(
            \Milpa\Command\Effect\Mutation::Persistent,
            \Milpa\Command\Effect\Externality::None,
            \Milpa\Command\Effect\Reversibility::Compensatable,
            \Milpa\Command\Effect\Authority::WriteAsUser,
        );
        $external = new \Milpa\Command\Effect\EffectProfile(
            \Milpa\Command\Effect\Mutation::Persistent,
            \Milpa\Command\Effect\Externality::ThirdParty,
            \Milpa\Command\Effect\Reversibility::ManualRecovery,
            \Milpa\Command\Effect\Authority::WriteAsUser,
        );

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
                effects: $local,
            ),
            new \Milpa\Command\Operation(
                name: 'billing:create',
                description: 'Requires confirmation',
                handler: static fn (): array => throw new \RuntimeException('confirmed handler must never run as primer'),
                mutating: true,
                requiresConfirmation: true,
                effects: $local,
            ),
            new \Milpa\Command\Operation(
                name: 'webhook:create',
                description: 'Third-party externality',
                handler: static fn (): array => throw new \RuntimeException('external handler must never run as primer'),
                mutating: true,
                effects: $external,
            ),
        ];
    }
}
PHP);
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");
        file_put_contents($root . '/config/operations.php', "<?php\nreturn [\\SlugProbeProvider::class];\n");
        copy(\dirname(__DIR__, 2) . '/resources/exercise-run.php', $root . '/trial-run.php');

        // 1) Normal exercise call receives observed_slug + schema-aware values.
        [$code, $answer] = $this->runScript($root . '/trial-run.php', 'atletas:create', ['observed_id' => 9, 'observed_slug' => 'club-norte']);
        self::assertSame(0, $code);
        self::assertSame([
            'ok' => true,
            'received' => ['org_slug' => 'club-norte', 'email' => 'exercise@example.test', 'age' => 12],
        ], $answer);

        // 2) Primer calls to requiresConfirmation:true or Externality::ThirdParty verbs are refused BEFORE handler runs!
        foreach (['billing:create', 'webhook:create'] as $unsafe) {
            [$pCode, $pAnswer] = $this->runScript($root . '/trial-run.php', $unsafe, ['primer' => true]);
            self::assertSame(1, $pCode, "{$unsafe} must be refused as primer");
            self::assertTrue($pAnswer['ineligible'] ?? false, json_encode($pAnswer) ?: '');
            self::assertArrayNotHasKey('thrown', $pAnswer, 'handler must never execute');
        }
    }

    public function testSiblingPrimingSelectsOnlyCreationVerbsIncludingSafeCompoundsAndEnforcesCap(): void
    {
        self::assertFalse(\defined(CapabilityExercise::class . '::MAX_SIBLING_PRIMERS'), 'single cap constant lives on SiblingPriming');

        $mixed = [
            'a:archive', 'a:close', 'a:delete-all', 'a:eliminar', 'a:borrar', 'a:cancel',
            'a:truncate', 'a:remove_member', 'a:update', 'a:patch', 'a:cancel-create', 'target:create',
            'p01:create', 'p02:create-organization', 'p03:athlete-create', 'p04:register-athlete',
            'p05:open', 'p06:start', 'p07:make', 'p08:store', 'p09:crear', 'p10:registrar',
        ];
        $selected = SiblingPriming::select(['target:create', 'target:update'], $mixed);

        self::assertCount(SiblingPriming::MAX_PRIMERS, $selected);
        self::assertSame([
            'p01:create', 'p02:create-organization', 'p03:athlete-create', 'p04:register-athlete',
            'p05:open', 'p06:start', 'p07:make', 'p08:store',
        ], $selected);

        // When no creator verb exists among siblings, returns [] (never falls back to arbitrary mutators).
        self::assertSame([], SiblingPriming::select(['target:create'], ['a:update', 'a:archive', 'a:close', 'a:delete-all', 'a:remove_member', 'a:cancel-create']));
    }

    public function testSiblingPrimingIsolatesCandidatesVerifiesFullTargetAndFailsClosed(): void
    {
        $bwrap = $this->fakeBwrap();

        // 1) Isolated per-candidate copy: throwing primer (`aaa:create`) leaves partial marker, unrelated answering
        //    primer (`bbb:create`) does not satisfy child, third primer (`zorg:create`) answers in its OWN clean copy
        //    with ('zorg-7', 100) and unlocks child across full 2 passes!
        $root1 = $this->tempRoot('milpa-iso-ok-');
        $stub1 = $this->stubRunner($this->isolatedMultiPluginRunner(childMode: 'answer'));
        $ran = CapabilityExercise::of(
            $root1,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub1,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: ['aaa:create', 'bbb:create', 'zorg:create', 'zorg:delete-all'],
        );

        self::assertSame('ran', $ran['exercised']);
        self::assertSame(['bbb:create', 'zorg:create'], $ran['primed_by'] ?? null, 'only answering primers recorded');
        self::assertSame(
            [
                'atletas:complete' => ['refused', 'answered'],
                'atletas:create' => ['answered', 'answered'],
                'atletas:list' => ['answered', 'answered'],
            ],
            $ran['answers'],
            'pass 1 creates athlete id=501 under zorg-7; pass 2 replaces primerId=100 with targetId=501 so complete answers',
        );
        self::assertSame(6, $ran['calls']);

        // 2) Single-fault control A: standalone child without siblingMutating -> refused_all (no primed_by).
        $root2 = $this->tempRoot('milpa-iso-none-');
        $standalone = CapabilityExercise::of(
            $root2,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub1,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: null,
        );
        self::assertSame('refused_all', $standalone['exercised']);
        self::assertArrayNotHasKey('primed_by', $standalone);
        self::assertStringContainsString('on an empty store before closing', CapabilityExercise::whyAllMutatingRefused($standalone + ['subject' => 'Atletas', 'observation' => 5]));

        // 3) Single-fault control B: primer itself refuses/throws -> target retry NEVER runs, stays refused_all, no primed_by.
        $root3 = $this->tempRoot('milpa-iso-primer-fails-');
        $primerFails = CapabilityExercise::of(
            $root3,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub1,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: ['aaa:create'],
        );
        self::assertSame('refused_all', $primerFails['exercised']);
        self::assertArrayNotHasKey('primed_by', $primerFails);
        self::assertSame(6, $primerFails['calls'], 'no target calls beyond baseline 2 passes');

        // 4) Single-fault control C: sibling answers, but child STILL refuses -> refused_all WITH honest primed_by wording!
        $root4 = $this->tempRoot('milpa-iso-still-refused-');
        $stub4 = $this->stubRunner($this->isolatedMultiPluginRunner(childMode: 'still_refuse'));
        $stillRefused = CapabilityExercise::of(
            $root4,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub4,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: ['zorg:create'],
        );
        self::assertSame('refused_all', $stillRefused['exercised']);
        self::assertSame(['zorg:create'], $stillRefused['primed_by'] ?? null);
        $why = CapabilityExercise::whyAllMutatingRefused($stillRefused + ['subject' => 'Atletas', 'observation' => 9]);
        self::assertStringContainsString('priming sibling creator(s) (zorg:create)', $why);
        self::assertStringNotContainsString('instead of requiring pre-seeded rows', $why);

        // 5) Populated-store read defect control: `atletas:list` throws once rows exist -> CAUGHT as `threw`!
        $root5 = $this->tempRoot('milpa-iso-read-throws-');
        $stub5 = $this->stubRunner($this->isolatedMultiPluginRunner(childMode: 'list_throws_populated'));
        $readThrew = CapabilityExercise::of(
            $root5,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub5,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: ['zorg:create'],
        );
        self::assertSame('threw', $readThrew['exercised']);
        self::assertSame('atletas:list', $readThrew['thrown'][0]['operation'] ?? null);
        self::assertSame(1, $readThrew['thrown'][0]['pass'] ?? null);

        // 6) Pass-2 state transition defect control: `atletas:complete` throws once pass 1 creates athlete id=501 -> CAUGHT as `threw`!
        $root6 = $this->tempRoot('milpa-iso-complete-throws-');
        $stub6 = $this->stubRunner($this->isolatedMultiPluginRunner(childMode: 'complete_throws_pass2'));
        $completeThrew = CapabilityExercise::of(
            $root6,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub6,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: ['zorg:create'],
        );
        self::assertSame('threw', $completeThrew['exercised']);
        self::assertSame('atletas:complete', $completeThrew['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $completeThrew['thrown'][0]['pass'] ?? null);

        // 7) Incomplete primed attempt control: `missing: true` during primed attempt NEVER downgrades `refused_all` to `unjudged`,
        //    and honestly reports `primed_incomplete: true` instead of claiming every primed op refused!
        $root7 = $this->tempRoot('milpa-iso-missing-');
        $stub7 = $this->stubRunner($this->isolatedMultiPluginRunner(childMode: 'missing_on_primed'));
        $missingOnPrimed = CapabilityExercise::of(
            $root7,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub7,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: ['zorg:create'],
        );
        self::assertSame('refused_all', $missingOnPrimed['exercised']);
        self::assertTrue($missingOnPrimed['primed_incomplete'] ?? false);
        $whyIncomplete = CapabilityExercise::whyAllMutatingRefused($missingOnPrimed + ['subject' => 'Atletas', 'observation' => 11]);
        self::assertStringContainsString('did not complete cleanly', $whyIncomplete);
        self::assertStringContainsString('zorg:create', $whyIncomplete);

        // 8) Lazy sibling resolver exception containment under a working runner (closure IS executed and contained)
        //    plus proof that a throwing baseline run NEVER invokes the sibling resolver at all.
        $root8 = $this->tempRoot('milpa-iso-throwing-resolver-');
        $invokedOnRefused = false;
        $contained = CapabilityExercise::of(
            $root8,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stub1,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: static function () use (&$invokedOnRefused): array {
                $invokedOnRefused = true;

                throw new \RuntimeException('broken sibling provider');
            },
        );
        self::assertTrue($invokedOnRefused, 'resolver must actually run once passes 1-2 hit refused_all');
        self::assertSame('refused_all', $contained['exercised']);

        $root9 = $this->tempRoot('milpa-iso-no-resolver-on-throw-');
        $stubThrows = $this->stubRunner(<<<'PHP'
<?php
declare(strict_types=1);
echo json_encode(['ok' => false, 'error' => 'Error: baseline boom', 'thrown' => ['class' => 'Error', 'engine' => true]]), "\n";
exit(1);
PHP);
        $invokedOnThrow = false;
        $baselineThrew = CapabilityExercise::of(
            $root9,
            'Atletas',
            ['atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stubThrows,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: static function () use (&$invokedOnThrow): array {
                $invokedOnThrow = true;

                return ['zorg:create'];
            },
        );
        self::assertFalse($invokedOnThrow, 'sibling resolver must NOT be called when passes 1-2 already threw');
        self::assertSame('threw', $baselineThrew['exercised']);

        // 10) Read-only operation throws on pass 1 while ALL mutating operations refuse:
        //     must report `threw` immediately and NEVER invoke sibling priming.
        $root10 = $this->tempRoot('milpa-iso-readonly-throw-');
        $stubReadThrows = $this->stubRunner(<<<'PHP'
<?php
declare(strict_types=1);
$op = $argv[1] ?? '';
if ($op === 'atletas:list') {
    echo json_encode(['ok' => false, 'error' => 'Error: read crash', 'thrown' => ['class' => 'Error', 'engine' => true]]), "\n";
    exit(1);
}
echo json_encode(['ok' => false, 'error' => 'parent missing']), "\n";
exit(1);
PHP);
        $invokedOnReadThrow = false;
        $readThrew = CapabilityExercise::of(
            $root10,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:complete'],
            new TrialRunner(bwrap: $bwrap),
            $stubReadThrows,
            mutating: ['atletas:create', 'atletas:complete'],
            siblingMutating: static function () use (&$invokedOnReadThrow): array {
                $invokedOnReadThrow = true;

                return ['zorg:create'];
            },
        );
        self::assertFalse($invokedOnReadThrow, 'sibling priming must NOT run when a read-only op threw on pass 1');
        self::assertSame('threw', $readThrew['exercised']);
        self::assertArrayNotHasKey('primed_by', $readThrew);
    }

    public function testFromStreamEnforcesHousePromotionProvenanceReplacementAndSafety(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build multi-plugin app', AutonomyMode::Auto);

        // 1) Genuine house promotion of Academias declares old op.
        $this->recordPromote($store, 'Academias', [
            ['name' => 'academias:old_create', 'mutating' => true, 'effects' => true],
            ['name' => 'academias:list', 'mutating' => false, 'effects' => true],
        ]);
        // 2) Newer house promotion REPLACES Academias ops (old_create must NOT survive; unsafe ops filtered out).
        $this->recordPromote($store, 'Academias', [
            ['name' => 'academias:create', 'mutating' => true, 'effects' => true],
            ['name' => 'academias:confirm_create', 'mutating' => true, 'requiresConfirmation' => true, 'effects' => true],
            ['name' => 'academias:ext_create', 'mutating' => true, 'externality' => 'third_party', 'effects' => true],
            ['name' => 'academias:unclassified', 'mutating' => true, 'effects' => false],
        ]);
        // 3) Newer promotion of Retired with empty operations clears its earlier verb.
        $this->recordPromote($store, 'Retired', [['name' => 'retired:create', 'mutating' => true, 'effects' => true]]);
        $this->recordPromote($store, 'Retired', []);

        // 4) Non-promotion / failed / pending / trial-only / discard calls MUST ALL BE IGNORED!
        $fakeCap = [[
            'predicate' => 'declared', 'subject' => 'Spoof', 'environment' => ['kind' => 'house'],
            'operations' => [['name' => 'spoof:create', 'mutating' => true, 'effects' => true]],
        ]];
        $validEvidence = ['predicate' => 'promoted', 'environment' => ['kind' => 'house']];
        $store->recordToolCall('s', 'sandbox_discard', [], json_encode(['ok' => true, 'evidence' => $validEvidence, 'capabilities' => $fakeCap], \JSON_THROW_ON_ERROR), true, true);
        $store->recordToolCall('s', 'sandbox_promote', [], json_encode(['ok' => false, 'evidence' => $validEvidence, 'capabilities' => $fakeCap], \JSON_THROW_ON_ERROR), false, true);
        $store->recordToolCall('s', 'sandbox_promote', [], json_encode(['ok' => true, 'applied' => false, 'evidence' => $validEvidence, 'capabilities' => $fakeCap], \JSON_THROW_ON_ERROR), true, true);
        $store->recordToolCall('s', 'sandbox_promote', [], json_encode(['ok' => true, 'ran_in_trial' => true, 'evidence' => $validEvidence, 'capabilities' => $fakeCap], \JSON_THROW_ON_ERROR), true, true);
        $store->recordToolCall('s', 'sandbox_promote', [], json_encode(['ok' => true, 'evidence' => $validEvidence, 'capabilities' => $fakeCap], \JSON_THROW_ON_ERROR), true, true, 0, true);
        $store->recordToolCall('s', 'sandbox_promote', [], json_encode(['ok' => true, 'evidence' => ['predicate' => 'discarded'], 'capabilities' => $fakeCap], \JSON_THROW_ON_ERROR), true, true);

        // 5) Target capability itself is excluded.
        $this->recordPromote($store, 'Atletas', [['name' => 'atletas:create', 'mutating' => true, 'effects' => true]]);

        self::assertSame(['academias:create'], SiblingPriming::fromStream($store->stream('s'), 'Atletas'));
    }

    public function testSessionClosureAtTheEndPrimesChildPluginThroughRealExerciseRunnerAndConfinement(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('no unprivileged user namespace here: the sandbox cannot be exercised');
        }

        $root = $this->tempRoot('milpa-e2e-priming-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/var', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src/Plugins/Academias', 0o775, true);
        mkdir($root . '/src/Plugins/Atletas', 0o775, true);

        $suffix = bin2hex(random_bytes(4));
        $parentClass = "AcademiasE2e{$suffix}";
        $childClass = "AtletasE2e{$suffix}";

        file_put_contents($root . '/src/Plugins/Academias/Academias.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\E2ePriming;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Academias', type: 'Service')]
final class {$parentClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        return [
            new Operation(
                name: 'academias:create',
                description: 'Create academy',
                handler: static function (array \$input): array {
                    \$slug = 'club-' . (string) (\$input['name'] ?? '7');
                    file_put_contents('var/academias.json', json_encode([\$slug => ['id' => 1, 'slug' => \$slug]]));
                    return ['ok' => true, 'academy' => ['id' => 1, 'slug' => \$slug]];
                },
                inputSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
                mutating: true,
                effects: \$write,
                scopes: ['academias:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Atletas/Atletas.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\E2ePriming;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Atletas', type: 'Service')]
final class {$childClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$read = EffectProfile::readOnly();
        return [
            new Operation(
                name: 'atletas:list',
                description: 'List athletes',
                handler: static fn (): array => ['ok' => true, 'items' => is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : []],
                mutating: false,
                effects: \$read,
            ),
            new Operation(
                name: 'atletas:create',
                description: 'Create athlete',
                handler: static function (array \$input): array {
                    \$orgs = is_file('var/academias.json') ? (json_decode((string) file_get_contents('var/academias.json'), true) ?: []) : [];
                    \$slug = (string) (\$input['org_slug'] ?? '');
                    if (!isset(\$orgs[\$slug])) {
                        return ['ok' => false, 'error' => "parent academy «{\$slug}» not found"];
                    }
                    \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                    \$id = count(\$rows) + 1;
                    \$rows[(string) \$id] = ['id' => \$id, 'org_slug' => \$slug, 'email' => \$input['email']];
                    file_put_contents('var/atletas.json', json_encode(\$rows));
                    return ['ok' => true, 'id' => \$id];
                },
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'org_slug' => ['type' => 'string'],
                        'email' => ['type' => 'string', 'format' => 'email'],
                    ],
                    'required' => ['org_slug', 'email'],
                ],
                mutating: true,
                effects: \$write,
                scopes: ['atletas:write'],
            ),
            new Operation(
                name: 'atletas:update',
                description: 'Update athlete',
                handler: static function (array \$input): array {
                    \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                    \$id = (string) (\$input['id'] ?? '');
                    if (!isset(\$rows[\$id])) {
                        return ['ok' => false, 'error' => "athlete «{\$id}» not found"];
                    }
                    return ['ok' => true, 'id' => (int) \$id];
                },
                inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
                mutating: true,
                effects: \$write,
                scopes: ['atletas:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($autoload, true)
            . '; require_once ' . var_export($root . '/src/Plugins/Academias/Academias.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Atletas/Atletas.php', true) . ';');
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\MilpaTest\\E2ePriming\\{$parentClass}::class, \\MilpaTest\\E2ePriming\\{$childClass}::class]];\n");

        // Control: WITHOUT siblingMutating, exercising Atletas directly reports `refused_all`!
        $unprimed = CapabilityExercise::of(
            $root,
            'Atletas',
            ['atletas:list', 'atletas:create', 'atletas:update'],
            $runner,
            HouseAccess::resource('exercise-run.php'),
            mutating: ['atletas:create', 'atletas:update'],
            siblingMutating: null,
        );
        self::assertSame('refused_all', $unprimed['exercised'], 'control: without sibling priming, child refuses all: ' . (json_encode($unprimed) ?: ''));

        // Real SessionClosure::atTheEnd() on a kernel booted BEFORE either plugin landed (pure stream-promoted sibling!).
        $house = new AgentHouse(kernel: false);
        try {
            $kernel = Kernel::boot([
                'root' => $root,
                'container' => $house->container,
                'toolRegistry' => new ToolRegistry(new NullLogger()),
                'plugins' => [],
                'config' => [],
            ]);
            $house->container->registerService(Kernel::class, $kernel);
            $house->sessions->start('s-e2e', 'Build the Atletas capability under Academias.', AutonomyMode::Auto);

            $this->recordPromote($house->sessions, 'Academias', [
                ['name' => 'academias:create', 'file' => 'src/Plugins/Academias/Academias.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
            ], 's-e2e');
            $this->recordPromote($house->sessions, 'Atletas', [
                ['name' => 'atletas:list', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:create', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:update', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
            ], 's-e2e');

            $memo = new TurnMemo();
            $host = $house->host(['trialRouter' => static fn (Kernel $k): TrialRouter => new TrialRouter($k->root(), $runner, HouseAccess::resource('trial-run.php'))]);
            $closure = new SessionClosure($host, $house->access(), new ToolTable($house->access(), new LegSettings($house->access()), $memo), $memo);

            $session = $house->sessions->load('s-e2e');
            self::assertNotNull($session);
            $verdict = $closure->atTheEnd($house->sessions, $session);

            self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons'] ?? []));
            self::assertSame('ran', $verdict['derivedFrom']['observation']['capability']['exercised'] ?? null);
            self::assertSame(['academias:create'], $verdict['derivedFrom']['observation']['capability']['primed_by'] ?? null);
            self::assertFileDoesNotExist($root . '/var/academias.json', 'host remained completely clean');
            self::assertFileDoesNotExist($root . '/var/atletas.json', 'host remained completely clean');
        } finally {
            $house->demolish();
        }
    }

    public function testPrimedPassTwoKeepsParentReferencesSeparateFromTargetCreatedKeys(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('no unprivileged user namespace here: the sandbox cannot be exercised');
        }

        $root = $this->tempRoot('milpa-e2e-parent-vs-target-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/var', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src/Plugins/Academias', 0o775, true);
        mkdir($root . '/src/Plugins/Atletas', 0o775, true);

        $suffix = bin2hex(random_bytes(4));
        $parentClass = "AcademiasSep{$suffix}";
        $childClass = "AtletasSep{$suffix}";

        file_put_contents($root . '/src/Plugins/Academias/Academias.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\SepKeys;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Academias', type: 'Service')]
final class {$parentClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        return [
            new Operation(
                name: 'academias:create',
                description: 'Create academy (id=1, slug=club-7)',
                handler: static function (): array {
                    file_put_contents('var/academias.json', json_encode(['1' => ['id' => 1, 'slug' => 'club-7']]));
                    return ['ok' => true, 'academy' => ['id' => 1, 'slug' => 'club-7']];
                },
                mutating: true,
                effects: \$write,
                scopes: ['academias:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Atletas/Atletas.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\SepKeys;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Atletas', type: 'Service')]
final class {$childClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        return [
            new Operation(
                name: 'atletas:create',
                description: 'Create athlete (id=501, slug=athlete-501)',
                handler: static function (array \$input): array {
                    \$orgs = is_file('var/academias.json') ? (json_decode((string) file_get_contents('var/academias.json'), true) ?: []) : [];
                    if (!isset(\$orgs[(string) (\$input['org_id'] ?? '')])) {
                        return ['ok' => false, 'error' => 'parent org not found'];
                    }
                    file_put_contents('var/atletas.json', json_encode(['501' => ['id' => 501, 'org_id' => 1, 'slug' => 'athlete-501']]));
                    return ['ok' => true, 'athlete' => ['id' => 501, 'slug' => 'athlete-501']];
                },
                inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']],
                mutating: true,
                effects: \$write,
                scopes: ['atletas:write'],
            ),
            new Operation(
                name: 'atletas:update',
                description: 'Update athlete requiring (id=501, org_id=1)',
                handler: static function (array \$input): array {
                    if ((\$input['id'] ?? null) === 501 && (\$input['org_id'] ?? null) === 1) {
                        throw new \\RuntimeException('defect hit with exact target id=501 and parent org_id=1');
                    }
                    return ['ok' => false, 'error' => 'pair not found'];
                },
                inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'org_id' => ['type' => 'integer']], 'required' => ['id', 'org_id']],
                mutating: true,
                effects: \$write,
                scopes: ['atletas:write'],
            ),
            new Operation(
                name: 'atletas:update_by_slug',
                description: 'Update athlete requiring own slug=athlete-501',
                handler: static function (array \$input): array {
                    if ((\$input['slug'] ?? null) === 'athlete-501') {
                        throw new \\RuntimeException('defect hit with exact target slug=athlete-501');
                    }
                    return ['ok' => false, 'error' => 'athlete slug not found'];
                },
                inputSchema: ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']], 'required' => ['slug']],
                mutating: true,
                effects: \$write,
                scopes: ['atletas:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($autoload, true)
            . '; require_once ' . var_export($root . '/src/Plugins/Academias/Academias.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Atletas/Atletas.php', true) . ';');
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\MilpaTest\\SepKeys\\{$parentClass}::class, \\MilpaTest\\SepKeys\\{$childClass}::class]];\n");

        // Case A: atletas:update(id=501, org_id=1) MUST receive separate target id and parent org_id on pass 2 and throw!
        $byPair = CapabilityExercise::of(
            $root,
            'Atletas',
            ['atletas:create', 'atletas:update'],
            $runner,
            HouseAccess::resource('exercise-run.php'),
            mutating: ['atletas:create', 'atletas:update'],
            siblingMutating: ['academias:create'],
        );
        self::assertSame('threw', $byPair['exercised']);
        self::assertSame('atletas:update', $byPair['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $byPair['thrown'][0]['pass'] ?? null);
        self::assertStringContainsString('target id=501 and parent org_id=1', $byPair['thrown'][0]['line'] ?? '');

        // Case B: atletas:update_by_slug(slug='athlete-501') MUST receive target's own slug on pass 2 and throw!
        $bySlug = CapabilityExercise::of(
            $root,
            'Atletas',
            ['atletas:create', 'atletas:update_by_slug'],
            $runner,
            HouseAccess::resource('exercise-run.php'),
            mutating: ['atletas:create', 'atletas:update_by_slug'],
            siblingMutating: ['academias:create'],
        );
        self::assertSame('threw', $bySlug['exercised']);
        self::assertSame('atletas:update_by_slug', $bySlug['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $bySlug['thrown'][0]['pass'] ?? null);
        self::assertStringContainsString('target slug=athlete-501', $bySlug['thrown'][0]['line'] ?? '');
    }

    public function testConfinedExerciseRefusesConfirmationAndExternalSiblingPrimersBeforeHandlerRuns(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('no unprivileged user namespace here: the sandbox cannot be exercised');
        }

        $root = $this->tempRoot('milpa-e2e-primer-safety-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/var', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src/Plugins/Unsafe', 0o775, true);
        mkdir($root . '/src/Plugins/Atletas', 0o775, true);

        $suffix = bin2hex(random_bytes(4));
        $unsafeClass = "UnsafeSiblings{$suffix}";
        $childClass = "ChildSafety{$suffix}";

        // Both unsafe sibling creators WOULD populate var/academias.json and return club-7 IF executed —
        // so removing `$hint['primer'] = true` would flip `exercised` from `refused_all` to `ran` (single-fault control!).
        file_put_contents($root . '/src/Plugins/Unsafe/Unsafe.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PrimerSafety;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Unsafe', type: 'Service')]
final class {$unsafeClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$local = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$external = new EffectProfile(Mutation::Persistent, Externality::ThirdParty, Reversibility::ManualRecovery, Authority::WriteAsUser);
        \$seed = static function (): array {
            file_put_contents('var/academias.json', json_encode(['club-7' => ['id' => 1, 'slug' => 'club-7']]));
            return ['ok' => true, 'slug' => 'club-7'];
        };
        return [
            new Operation(name: 'billing:create', description: 'Requires confirmation', handler: \$seed, mutating: true, requiresConfirmation: true, effects: \$local),
            new Operation(name: 'webhook:create', description: 'Third-party side effect', handler: \$seed, mutating: true, effects: \$external),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Atletas/Atletas.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PrimerSafety;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Atletas', type: 'Service')]
final class {$childClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$needsOrg = static function (array \$input): array {
            \$orgs = is_file('var/academias.json') ? (json_decode((string) file_get_contents('var/academias.json'), true) ?: []) : [];
            \$slug = (string) (\$input['org_slug'] ?? '');
            return isset(\$orgs[\$slug]) ? ['ok' => true, 'id' => 1] : ['ok' => false, 'error' => 'parent org missing'];
        };
        return [
            new Operation(name: 'atletas:create', description: 'Create', handler: \$needsOrg, inputSchema: ['type' => 'object', 'properties' => ['org_slug' => ['type' => 'string']], 'required' => ['org_slug']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:update', description: 'Update', handler: \$needsOrg, inputSchema: ['type' => 'object', 'properties' => ['org_slug' => ['type' => 'string']], 'required' => ['org_slug']], mutating: true, effects: \$write),
        ];
    }
}
PHP);

        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($autoload, true)
            . '; require_once ' . var_export($root . '/src/Plugins/Unsafe/Unsafe.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Atletas/Atletas.php', true) . ';');
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\MilpaTest\\PrimerSafety\\{$unsafeClass}::class, \\MilpaTest\\PrimerSafety\\{$childClass}::class]];\n");

        $result = CapabilityExercise::of(
            $root,
            'Atletas',
            ['atletas:create', 'atletas:update'],
            $runner,
            HouseAccess::resource('exercise-run.php'),
            mutating: ['atletas:create', 'atletas:update'],
            siblingMutating: ['billing:create', 'webhook:create'],
        );

        self::assertSame('refused_all', $result['exercised'], 'neither requiresConfirmation nor ThirdParty primer may run');
        self::assertArrayNotHasKey('primed_by', $result);
    }

    public function testPrimedFallbackPassAndMutatingKeyPriorityAcrossReadOrderings(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('no unprivileged user namespace here: the sandbox cannot be exercised');
        }

        $root = $this->tempRoot('milpa-e2e-fallback-and-order-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/var', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src/Plugins/Academias', 0o775, true);
        mkdir($root . '/src/Plugins/Atletas', 0o775, true);

        $suffix = bin2hex(random_bytes(4));
        $parentClass = "AcademiasOrd{$suffix}";
        $childClass = "AtletasOrd{$suffix}";

        file_put_contents($root . '/src/Plugins/Academias/Academias.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\OrdFallback;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Academias', type: 'Service')]
final class {$parentClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        return [
            new Operation(
                name: 'academias:create',
                description: 'Create academy (id=1, slug=club-7)',
                handler: static function (): array {
                    file_put_contents('var/academias.json', json_encode(['1' => ['id' => 1, 'slug' => 'club-7']]));
                    return ['ok' => true, 'academy' => ['id' => 1, 'slug' => 'club-7']];
                },
                mutating: true,
                effects: \$write,
                scopes: ['academias:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Atletas/Atletas.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\OrdFallback;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Atletas', type: 'Service')]
final class {$childClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$read = new EffectProfile(Mutation::None, Externality::None, Reversibility::NotApplicable, Authority::Read);
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$readContext = static function (): array {
            return ['ok' => true, 'org_id' => 1, 'org_slug' => 'club-7'];
        };
        return [
            // Read-only op alphabetically BEFORE atletas:create returning parent org keys.
            new Operation(name: 'atletas:context', description: 'Context before create', handler: \$readContext, mutating: false, effects: \$read),
            new Operation(
                name: 'atletas:create',
                description: 'Create athlete (id=501, slug=athlete-501)',
                handler: static function (array \$input): array {
                    \$orgs = is_file('var/academias.json') ? (json_decode((string) file_get_contents('var/academias.json'), true) ?: []) : [];
                    \$orgId = (string) (\$input['org_id'] ?? '');
                    if (!isset(\$orgs[\$orgId])) {
                        return ['ok' => false, 'error' => "parent org {\$orgId} missing"];
                    }
                    file_put_contents('var/atletas.json', json_encode(['501' => ['id' => 501, 'org_id' => 1, 'slug' => 'athlete-501']]));
                    return ['ok' => true, 'id' => 501, 'slug' => 'athlete-501'];
                },
                inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']],
                mutating: true,
                effects: \$write,
            ),
            // Read-only op alphabetically AFTER atletas:create returning parent org keys.
            new Operation(name: 'atletas:tenant', description: 'Tenant after create', handler: \$readContext, mutating: false, effects: \$read),
            new Operation(
                name: 'atletas:update',
                description: 'Update athlete by (id, org_id)',
                handler: static function (array \$input): array {
                    \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                    \$id = (string) (\$input['id'] ?? '');
                    \$orgId = (int) (\$input['org_id'] ?? 0);
                    if (!isset(\$rows[\$id]) || \$rows[\$id]['org_id'] !== \$orgId) {
                        return ['ok' => false, 'error' => "not found id={\$id} org={\$orgId}"];
                    }
                    throw new \\RuntimeException("update hit id={\$id} org_id={\$orgId}");
                },
                inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'org_id' => ['type' => 'integer']], 'required' => ['id', 'org_id']],
                mutating: true,
                effects: \$write,
            ),
            new Operation(
                name: 'atletas:update_by_slug',
                description: 'Update athlete by slug',
                handler: static function (array \$input): array {
                    \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                    \$slug = (string) (\$input['slug'] ?? '');
                    foreach (\$rows as \$row) {
                        if ((\$row['slug'] ?? null) === \$slug) {
                            throw new \\RuntimeException("update_by_slug hit slug={\$slug}");
                        }
                    }
                    return ['ok' => false, 'error' => "slug {\$slug} not found"];
                },
                inputSchema: ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']], 'required' => ['slug']],
                mutating: true,
                effects: \$write,
            ),
            new Operation(
                name: 'atletas:complete',
                description: 'Complete athlete by athlete_id',
                handler: static function (array \$input): array {
                    \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                    \$id = (string) (\$input['athlete_id'] ?? '');
                    if (!isset(\$rows[\$id])) {
                        return ['ok' => false, 'error' => "athlete_id {\$id} not found"];
                    }
                    throw new \\RuntimeException("complete hit athlete_id={\$id}");
                },
                inputSchema: ['type' => 'object', 'properties' => ['athlete_id' => ['type' => 'integer']], 'required' => ['athlete_id']],
                mutating: true,
                effects: \$write,
            ),
            new Operation(
                name: 'atletas:badge',
                description: 'Badge athlete by athleteId',
                handler: static function (array \$input): array {
                    \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                    \$id = (string) (\$input['athleteId'] ?? '');
                    if (!isset(\$rows[\$id])) {
                        return ['ok' => false, 'error' => "athleteId {\$id} not found"];
                    }
                    throw new \\RuntimeException("badge hit athleteId={\$id}");
                },
                inputSchema: ['type' => 'object', 'properties' => ['athleteId' => ['type' => 'integer']], 'required' => ['athleteId']],
                mutating: true,
                effects: \$write,
            ),
            new Operation(
                name: 'atletas:strict_meta',
                description: 'Requires exact-length RFC-5321 email and microsecond date-time',
                handler: static function (array \$input): array {
                    \$email = (string) (\$input['contact_email'] ?? '');
                    \$ts = (string) (\$input['recorded_at'] ?? '');
                    if (strlen(\$email) !== 136 || filter_var(\$email, FILTER_VALIDATE_EMAIL) === false) {
                        return ['ok' => false, 'error' => 'bad email'];
                    }
                    if (strlen(\$ts) !== 27 || preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}\\.\\d{6}Z$/', \$ts) !== 1) {
                        return ['ok' => false, 'error' => 'bad date-time'];
                    }
                    return ['ok' => true];
                },
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'contact_email' => ['type' => 'string', 'format' => 'email', 'minLength' => 136, 'maxLength' => 136],
                        'recorded_at' => ['type' => 'string', 'format' => 'date-time', 'minLength' => 27, 'maxLength' => 27],
                    ],
                    'required' => ['contact_email', 'recorded_at'],
                ],
                mutating: false,
                effects: \$read,
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($autoload, true)
            . '; require_once ' . var_export($root . '/src/Plugins/Academias/Academias.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Atletas/Atletas.php', true) . ';');
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\MilpaTest\\OrdFallback\\{$parentClass}::class, \\MilpaTest\\OrdFallback\\{$childClass}::class]];\n");

        // 1) Read-only op BEFORE atletas:create must NOT shadow mutating keys on pass 2 (both id+org_id and slug).
        $beforeById = CapabilityExercise::of($root, 'Atletas', ['atletas:context', 'atletas:create', 'atletas:update'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create', 'atletas:update'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $beforeById['exercised']);
        self::assertSame('atletas:update', $beforeById['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $beforeById['thrown'][0]['pass'] ?? null);

        $beforeBySlug = CapabilityExercise::of($root, 'Atletas', ['atletas:context', 'atletas:create', 'atletas:update_by_slug'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create', 'atletas:update_by_slug'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $beforeBySlug['exercised']);
        self::assertSame('atletas:update_by_slug', $beforeBySlug['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $beforeBySlug['thrown'][0]['pass'] ?? null);

        // 2) Read-only op AFTER atletas:create must NOT overwrite mutating keys on pass 2 either.
        $afterById = CapabilityExercise::of($root, 'Atletas', ['atletas:create', 'atletas:tenant', 'atletas:update'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create', 'atletas:update'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $afterById['exercised']);
        self::assertSame('atletas:update', $afterById['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $afterById['thrown'][0]['pass'] ?? null);

        $afterBySlug = CapabilityExercise::of($root, 'Atletas', ['atletas:create', 'atletas:tenant', 'atletas:update_by_slug'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create', 'atletas:update_by_slug'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $afterBySlug['exercised']);
        self::assertSame('atletas:update_by_slug', $afterBySlug['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $afterBySlug['thrown'][0]['pass'] ?? null);

        // 3) Fallback pass (pass 3) clears parent keys for unanswered *_id / *Id verbs so they hit the real target row.
        $bySnakeId = CapabilityExercise::of($root, 'Atletas', ['atletas:create', 'atletas:complete'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create', 'atletas:complete'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $bySnakeId['exercised']);
        self::assertSame('atletas:complete', $bySnakeId['thrown'][0]['operation'] ?? null);
        self::assertSame(3, $bySnakeId['thrown'][0]['pass'] ?? null);
        self::assertStringContainsString('complete hit athlete_id=501', $bySnakeId['thrown'][0]['line'] ?? '');

        $byCamelId = CapabilityExercise::of($root, 'Atletas', ['atletas:create', 'atletas:badge'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create', 'atletas:badge'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $byCamelId['exercised']);
        self::assertSame('atletas:badge', $byCamelId['thrown'][0]['operation'] ?? null);
        self::assertSame(3, $byCamelId['thrown'][0]['pass'] ?? null);
        self::assertStringContainsString('badge hit athleteId=501', $byCamelId['thrown'][0]['line'] ?? '');

        // 4) E2E confined exercise of exact 136-char RFC-5321 email and 27-char microsecond date-time.
        $strictMeta = CapabilityExercise::of($root, 'Atletas', ['atletas:strict_meta'], $runner, HouseAccess::resource('exercise-run.php'));
        self::assertSame('ran', $strictMeta['exercised']);
        self::assertSame(1, $strictMeta['answered']);
    }

    public function testPartialCreatorOutputFillsMissingIdOrSlugHalfFromSiblingReadWithAndWithoutParent(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('no unprivileged user namespace here: the sandbox cannot be exercised');
        }

        $root = $this->tempRoot('milpa-e2e-partial-half-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/var', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src/Plugins/Academias', 0o775, true);
        mkdir($root . '/src/Plugins/Atletas', 0o775, true);

        $suffix = bin2hex(random_bytes(4));
        $parentClass = "AcademiasHalf{$suffix}";
        $childClass = "AtletasHalf{$suffix}";

        file_put_contents($root . '/src/Plugins/Academias/Academias.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PartialHalf;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Academias', type: 'Service')]
final class {$parentClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        return [
            new Operation(
                name: 'academias:create',
                description: 'Create academy (id=1, slug=club-7)',
                handler: static function (): array {
                    file_put_contents('var/academias.json', json_encode(['1' => ['id' => 1, 'slug' => 'club-7']]));
                    return ['ok' => true, 'academy' => ['id' => 1, 'slug' => 'club-7']];
                },
                mutating: true,
                effects: \$write,
                scopes: ['academias:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Atletas/Atletas.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PartialHalf;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Atletas', type: 'Service')]
final class {$childClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$read = new EffectProfile(Mutation::None, Externality::None, Reversibility::NotApplicable, Authority::Read);
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$saveRow = static function (): void {
            file_put_contents('var/atletas.json', json_encode(['501' => ['id' => 501, 'slug' => 'athlete-501']]));
        };
        \$requireOrg = static function (array \$input): bool {
            \$orgs = is_file('var/academias.json') ? (json_decode((string) file_get_contents('var/academias.json'), true) ?: []) : [];
            return isset(\$orgs[(string) (\$input['org_id'] ?? '')]);
        };
        return [
            // Standalone creators returning ONLY id or ONLY slug.
            new Operation(name: 'atletas:create_id_only', description: 'Create returning id only', handler: static function () use (\$saveRow): array {
                \$saveRow();
                return ['ok' => true, 'id' => 501];
            }, mutating: true, effects: \$write),
            new Operation(name: 'atletas:create_slug_only', description: 'Create returning slug only', handler: static function () use (\$saveRow): array {
                \$saveRow();
                return ['ok' => true, 'slug' => 'athlete-501'];
            }, mutating: true, effects: \$write),
            // Primed creators requiring parent org_id=1 and returning ONLY id or ONLY slug.
            new Operation(name: 'atletas:create_child_id_only', description: 'Create child returning id only', handler: static function (array \$input) use (\$requireOrg, \$saveRow): array {
                if (!\$requireOrg(\$input)) {
                    return ['ok' => false, 'error' => 'parent org missing'];
                }
                \$saveRow();
                return ['ok' => true, 'id' => 501];
            }, inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:create_child_slug_only', description: 'Create child returning slug only', handler: static function (array \$input) use (\$requireOrg, \$saveRow): array {
                if (!\$requireOrg(\$input)) {
                    return ['ok' => false, 'error' => 'parent org missing'];
                }
                \$saveRow();
                return ['ok' => true, 'slug' => 'athlete-501'];
            }, inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']], mutating: true, effects: \$write),
            // Read op alphabetically AFTER creators returning BOTH id and slug once stored.
            new Operation(name: 'atletas:list', description: 'List stored athletes', handler: static function (): array {
                \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                return ['ok' => true, 'items' => array_values(\$rows)];
            }, mutating: false, effects: \$read),
            // Targets requiring slug (broken and healthy) and requiring id (broken).
            new Operation(name: 'atletas:touch_by_slug_broken', description: 'Broken slug target', handler: static function (array \$input): array {
                \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                foreach (\$rows as \$row) {
                    if ((\$row['slug'] ?? null) === (string) (\$input['slug'] ?? '')) {
                        throw new \\RuntimeException('broken slug target hit athlete-501');
                    }
                }
                return ['ok' => false, 'error' => 'slug not found'];
            }, inputSchema: ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']], 'required' => ['slug']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:touch_by_slug_ok', description: 'Healthy slug target', handler: static function (array \$input): array {
                \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                foreach (\$rows as \$row) {
                    if ((\$row['slug'] ?? null) === (string) (\$input['slug'] ?? '')) {
                        return ['ok' => true, 'slug' => 'athlete-501'];
                    }
                }
                return ['ok' => false, 'error' => 'slug not found'];
            }, inputSchema: ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']], 'required' => ['slug']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:touch_by_id_broken', description: 'Broken id target', handler: static function (array \$input): array {
                \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                \$id = (string) (\$input['id'] ?? '');
                if (!isset(\$rows[\$id])) {
                    return ['ok' => false, 'error' => 'id not found'];
                }
                throw new \\RuntimeException("broken id target hit id={\$id}");
            }, inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']], mutating: true, effects: \$write),
        ];
    }
}
PHP);

        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($autoload, true)
            . '; require_once ' . var_export($root . '/src/Plugins/Academias/Academias.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Atletas/Atletas.php', true) . ';');
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\MilpaTest\\PartialHalf\\{$parentClass}::class, \\MilpaTest\\PartialHalf\\{$childClass}::class]];\n");

        // A) Creator returns ONLY id; read returns (id, slug); broken slug target caught (standalone + primed) & healthy gives ran.
        $standaloneIdOnlyBroken = CapabilityExercise::of($root, 'Atletas', ['atletas:create_id_only', 'atletas:list', 'atletas:touch_by_slug_broken'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create_id_only', 'atletas:touch_by_slug_broken']);
        self::assertSame('threw', $standaloneIdOnlyBroken['exercised']);
        self::assertSame('atletas:touch_by_slug_broken', $standaloneIdOnlyBroken['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $standaloneIdOnlyBroken['thrown'][0]['pass'] ?? null);

        $standaloneIdOnlyHealthy = CapabilityExercise::of($root, 'Atletas', ['atletas:create_id_only', 'atletas:list', 'atletas:touch_by_slug_ok'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create_id_only', 'atletas:touch_by_slug_ok']);
        self::assertSame('ran', $standaloneIdOnlyHealthy['exercised']);
        self::assertContains('answered', $standaloneIdOnlyHealthy['answers']['atletas:touch_by_slug_ok'] ?? []);

        $primedIdOnlyBroken = CapabilityExercise::of($root, 'Atletas', ['atletas:create_child_id_only', 'atletas:list', 'atletas:touch_by_slug_broken'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create_child_id_only', 'atletas:touch_by_slug_broken'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $primedIdOnlyBroken['exercised']);
        self::assertSame('atletas:touch_by_slug_broken', $primedIdOnlyBroken['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $primedIdOnlyBroken['thrown'][0]['pass'] ?? null);

        $primedIdOnlyHealthy = CapabilityExercise::of($root, 'Atletas', ['atletas:create_child_id_only', 'atletas:list', 'atletas:touch_by_slug_ok'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create_child_id_only', 'atletas:touch_by_slug_ok'], siblingMutating: ['academias:create']);
        self::assertSame('ran', $primedIdOnlyHealthy['exercised']);
        self::assertContains('answered', $primedIdOnlyHealthy['answers']['atletas:touch_by_slug_ok'] ?? []);

        // B) Creator returns ONLY slug; read returns (id, slug); broken id target caught (standalone + primed).
        $standaloneSlugOnlyBroken = CapabilityExercise::of($root, 'Atletas', ['atletas:create_slug_only', 'atletas:list', 'atletas:touch_by_id_broken'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create_slug_only', 'atletas:touch_by_id_broken']);
        self::assertSame('threw', $standaloneSlugOnlyBroken['exercised']);
        self::assertSame('atletas:touch_by_id_broken', $standaloneSlugOnlyBroken['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $standaloneSlugOnlyBroken['thrown'][0]['pass'] ?? null);

        $primedSlugOnlyBroken = CapabilityExercise::of($root, 'Atletas', ['atletas:create_child_slug_only', 'atletas:list', 'atletas:touch_by_id_broken'], $runner, HouseAccess::resource('exercise-run.php'), mutating: ['atletas:create_child_slug_only', 'atletas:touch_by_id_broken'], siblingMutating: ['academias:create']);
        self::assertSame('threw', $primedSlugOnlyBroken['exercised']);
        self::assertSame('atletas:touch_by_id_broken', $primedSlugOnlyBroken['thrown'][0]['operation'] ?? null);
        self::assertSame(2, $primedSlugOnlyBroken['thrown'][0]['pass'] ?? null);
    }

    public function testPartialCreatorWithParentContextReadDoesNotBorrowParentKeysAndBlocksClosure(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('no unprivileged user namespace here: the sandbox cannot be exercised');
        }

        $root = $this->tempRoot('milpa-e2e-pair-match-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/var', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src/Plugins/Academias', 0o775, true);
        mkdir($root . '/src/Plugins/Atletas', 0o775, true);

        $suffix = bin2hex(random_bytes(4));
        $parentClass = "AcademiasPair{$suffix}";
        $childClass = "AtletasPair{$suffix}";

        file_put_contents($root . '/src/Plugins/Academias/Academias.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PairMatch;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Academias', type: 'Service')]
final class {$parentClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        return [
            new Operation(
                name: 'academias:create',
                description: 'Create academy (id=1, slug=club-7)',
                handler: static function (): array {
                    file_put_contents('var/academias.json', json_encode(['1' => ['id' => 1, 'slug' => 'club-7']]));
                    return ['ok' => true, 'academy' => ['id' => 1, 'slug' => 'club-7']];
                },
                mutating: true,
                effects: \$write,
                scopes: ['academias:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Atletas/Atletas.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PairMatch;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Atletas', type: 'Service')]
final class {$childClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$read = new EffectProfile(Mutation::None, Externality::None, Reversibility::NotApplicable, Authority::Read);
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$parentContext = static fn (): array => ['ok' => true, 'org_id' => 1, 'org_slug' => 'club-7'];
        \$requireOrg = static function (array \$input): bool {
            \$orgs = is_file('var/academias.json') ? (json_decode((string) file_get_contents('var/academias.json'), true) ?: []) : [];
            return isset(\$orgs[(string) (\$input['org_id'] ?? '')]);
        };
        \$saveRow = static function (): void {
            file_put_contents('var/atletas.json', json_encode(['501' => ['id' => 501, 'slug' => 'athlete-501']]));
        };
        return [
            new Operation(name: 'atletas:context', description: 'Parent context read before create', handler: \$parentContext, mutating: false, effects: \$read),
            new Operation(name: 'atletas:create_id_only', description: 'Create returning id=501 only', handler: static function (array \$input) use (\$requireOrg, \$saveRow): array {
                if (!\$requireOrg(\$input)) {
                    return ['ok' => false, 'error' => 'parent org missing'];
                }
                \$saveRow();
                return ['ok' => true, 'id' => 501];
            }, inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:create_slug_only', description: 'Create returning slug=athlete-501 only', handler: static function (array \$input) use (\$requireOrg, \$saveRow): array {
                if (!\$requireOrg(\$input)) {
                    return ['ok' => false, 'error' => 'parent org missing'];
                }
                \$saveRow();
                return ['ok' => true, 'slug' => 'athlete-501'];
            }, inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:list', description: 'List stored athletes', handler: static function (): array {
                \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                return ['ok' => true, 'items' => array_values(\$rows)];
            }, mutating: false, effects: \$read),
            new Operation(name: 'atletas:tenant', description: 'Parent context read after create', handler: \$parentContext, mutating: false, effects: \$read),
            new Operation(name: 'atletas:update', description: 'Broken id target', handler: static function (array \$input): array {
                \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                \$id = (string) (\$input['id'] ?? '');
                if (!isset(\$rows[\$id])) {
                    return ['ok' => false, 'error' => 'id not found'];
                }
                throw new \\RuntimeException("broken update hit id={\$id}");
            }, inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:update_by_slug', description: 'Broken slug target', handler: static function (array \$input): array {
                \$rows = is_file('var/atletas.json') ? (json_decode((string) file_get_contents('var/atletas.json'), true) ?: []) : [];
                foreach (\$rows as \$row) {
                    if ((\$row['slug'] ?? null) === (string) (\$input['slug'] ?? '')) {
                        throw new \\RuntimeException('broken update_by_slug hit athlete-501');
                    }
                }
                return ['ok' => false, 'error' => 'slug not found'];
            }, inputSchema: ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']], 'required' => ['slug']], mutating: true, effects: \$write),
        ];
    }
}
PHP);

        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($autoload, true)
            . '; require_once ' . var_export($root . '/src/Plugins/Academias/Academias.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Atletas/Atletas.php', true) . ';');
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\MilpaTest\\PairMatch\\{$parentClass}::class, \\MilpaTest\\PairMatch\\{$childClass}::class]];\n");

        // 1) Creator returns ONLY id:501 alongside parent-context read (BEFORE and AFTER create) + list returning (501, athlete-501).
        foreach (['atletas:context', 'atletas:tenant'] as $contextRead) {
            $idOnly = CapabilityExercise::of(
                $root,
                'Atletas',
                [$contextRead, 'atletas:create_id_only', 'atletas:list', 'atletas:update_by_slug'],
                $runner,
                HouseAccess::resource('exercise-run.php'),
                mutating: ['atletas:create_id_only', 'atletas:update_by_slug'],
                siblingMutating: ['academias:create'],
            );
            self::assertSame('threw', $idOnly['exercised'], "id-only with {$contextRead} must pair athlete-501, not club-7");
            self::assertSame('atletas:update_by_slug', $idOnly['thrown'][0]['operation'] ?? null);
            self::assertSame(2, $idOnly['thrown'][0]['pass'] ?? null);

            // 2) Creator returns ONLY slug:athlete-501 alongside parent-context read (BEFORE and AFTER create) + list returning (501, athlete-501).
            $slugOnly = CapabilityExercise::of(
                $root,
                'Atletas',
                [$contextRead, 'atletas:create_slug_only', 'atletas:list', 'atletas:update'],
                $runner,
                HouseAccess::resource('exercise-run.php'),
                mutating: ['atletas:create_slug_only', 'atletas:update'],
                siblingMutating: ['academias:create'],
            );
            self::assertSame('threw', $slugOnly['exercised'], "slug-only with {$contextRead} must pair id=501, not org_id=1");
            self::assertSame('atletas:update', $slugOnly['thrown'][0]['operation'] ?? null);
            self::assertSame(2, $slugOnly['thrown'][0]['pass'] ?? null);
        }

        // 3) Full SessionClosure::atTheEnd() blocks closure (`verified === false`) on context + partial creator.
        $house = new AgentHouse(kernel: false);
        try {
            $kernel = Kernel::boot([
                'root' => $root,
                'container' => $house->container,
                'toolRegistry' => new ToolRegistry(new NullLogger()),
                'plugins' => [],
                'config' => [],
            ]);
            $house->container->registerService(Kernel::class, $kernel);
            $house->sessions->start('s-pair', 'Build Atletas capability under Academias.', AutonomyMode::Auto);

            $this->recordPromote($house->sessions, 'Academias', [
                ['name' => 'academias:create', 'file' => 'src/Plugins/Academias/Academias.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
            ], 's-pair');
            $this->recordPromote($house->sessions, 'Atletas', [
                ['name' => 'atletas:context', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:create_id_only', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:list', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:update_by_slug', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
            ], 's-pair');

            $memo = new TurnMemo();
            $host = $house->host(['trialRouter' => static fn (Kernel $k): TrialRouter => new TrialRouter($k->root(), $runner, HouseAccess::resource('trial-run.php'))]);
            $closure = new SessionClosure($host, $house->access(), new ToolTable($house->access(), new LegSettings($house->access()), $memo), $memo);

            $session = $house->sessions->load('s-pair');
            self::assertNotNull($session);
            $verdict = $closure->atTheEnd($house->sessions, $session);

            self::assertFalse($verdict['verified']);
            self::assertStringContainsString('atletas:update_by_slug', implode('; ', $verdict['reasons'] ?? []));
            $exerciseReceipts = array_values(array_filter(
                $house->sessions->stream('s-pair'),
                static fn (\Milpa\EventStore\Event $e): bool => $e->type === CapabilityExercise::EVENT,
            ));
            self::assertNotEmpty($exerciseReceipts);
            $lastReceipt = end($exerciseReceipts)->payload;
            self::assertSame('threw', $lastReceipt['exercised'] ?? null);
            self::assertSame('atletas:update_by_slug', $lastReceipt['thrown'][0]['operation'] ?? null);
        } finally {
            $house->demolish();
        }
    }

    public function testCompleteObservedPairResolvesParentChildCollisionsAndPreSeededRows(): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('no unprivileged user namespace here: the sandbox cannot be exercised');
        }

        $root = $this->tempRoot('milpa-e2e-pair-collision-');
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        mkdir($root . '/config', 0o775, true);
        mkdir($root . '/var', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src/Plugins/Academias', 0o775, true);
        mkdir($root . '/src/Plugins/Atletas', 0o775, true);
        mkdir($root . '/src/Plugins/Seeded', 0o775, true);

        $suffix = bin2hex(random_bytes(4));
        $parentClass = "AcademiasCol{$suffix}";
        $childClass = "AtletasCol{$suffix}";
        $seededClass = "SeededCol{$suffix}";

        file_put_contents($root . '/src/Plugins/Academias/Academias.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PairCollision;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Academias', type: 'Service')]
final class {$parentClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        return [
            new Operation(
                name: 'academias:create',
                description: 'Create academy (id=1, slug=club-7)',
                handler: static function (): array {
                    file_put_contents('var/academias.json', json_encode(['1' => ['id' => 1, 'slug' => 'club-7']]));
                    return ['ok' => true, 'academy' => ['id' => 1, 'slug' => 'club-7']];
                },
                mutating: true,
                effects: \$write,
                scopes: ['academias:write'],
            ),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Atletas/Atletas.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PairCollision;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Atletas', type: 'Service')]
final class {$childClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$read = new EffectProfile(Mutation::None, Externality::None, Reversibility::NotApplicable, Authority::Read);
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$parentContext = static fn (): array => ['ok' => true, 'org_id' => 1, 'org_slug' => 'club-7'];
        \$requireOrg = static function (array \$input): bool {
            \$orgs = is_file('var/academias.json') ? (json_decode((string) file_get_contents('var/academias.json'), true) ?: []) : [];
            return isset(\$orgs[(string) (\$input['org_id'] ?? '')]);
        };
        return [
            new Operation(name: 'atletas:context', description: 'Parent context read before create', handler: \$parentContext, mutating: false, effects: \$read),
            // Collision 1: child starts at id=1 just like parent, returning ONLY id=1 while row is (1, athlete-1).
            new Operation(name: 'atletas:create_shared_id', description: 'Create child with shared id=1', handler: static function (array \$input) use (\$requireOrg): array {
                if (!\$requireOrg(\$input)) {
                    return ['ok' => false, 'error' => 'parent org missing'];
                }
                file_put_contents('var/atletas_id.json', json_encode(['1' => ['id' => 1, 'slug' => 'athlete-1']]));
                return ['ok' => true, 'id' => 1];
            }, inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:list_shared_id', description: 'List shared-id child', handler: static function (): array {
                \$rows = is_file('var/atletas_id.json') ? (json_decode((string) file_get_contents('var/atletas_id.json'), true) ?: []) : [];
                return ['ok' => true, 'items' => array_values(\$rows)];
            }, mutating: false, effects: \$read),
            // Collision 2: child shares slug=club-7 with parent, returning ONLY slug=club-7 while row is (501, club-7).
            new Operation(name: 'atletas:create_shared_slug', description: 'Create child with shared slug=club-7', handler: static function (array \$input) use (\$requireOrg): array {
                if (!\$requireOrg(\$input)) {
                    return ['ok' => false, 'error' => 'parent org missing'];
                }
                file_put_contents('var/atletas_slug.json', json_encode(['501' => ['id' => 501, 'slug' => 'club-7']]));
                return ['ok' => true, 'slug' => 'club-7'];
            }, inputSchema: ['type' => 'object', 'properties' => ['org_id' => ['type' => 'integer']], 'required' => ['org_id']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:list_shared_slug', description: 'List shared-slug child', handler: static function (): array {
                \$rows = is_file('var/atletas_slug.json') ? (json_decode((string) file_get_contents('var/atletas_slug.json'), true) ?: []) : [];
                return ['ok' => true, 'items' => array_values(\$rows)];
            }, mutating: false, effects: \$read),
            new Operation(name: 'atletas:tenant', description: 'Parent context read after create', handler: \$parentContext, mutating: false, effects: \$read),
            new Operation(name: 'atletas:update', description: 'Broken id=501 target', handler: static function (array \$input): array {
                \$rows = is_file('var/atletas_slug.json') ? (json_decode((string) file_get_contents('var/atletas_slug.json'), true) ?: []) : [];
                \$id = (string) (\$input['id'] ?? '');
                if (!isset(\$rows[\$id])) {
                    return ['ok' => false, 'error' => 'id not found'];
                }
                throw new \\RuntimeException("collision update hit id={\$id}");
            }, inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']], mutating: true, effects: \$write),
            new Operation(name: 'atletas:update_by_slug', description: 'Broken slug=athlete-1 target', handler: static function (array \$input): array {
                \$rows = is_file('var/atletas_id.json') ? (json_decode((string) file_get_contents('var/atletas_id.json'), true) ?: []) : [];
                foreach (\$rows as \$row) {
                    if ((\$row['slug'] ?? null) === (string) (\$input['slug'] ?? '')) {
                        throw new \\RuntimeException('collision update_by_slug hit athlete-1');
                    }
                }
                return ['ok' => false, 'error' => 'slug not found'];
            }, inputSchema: ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']], 'required' => ['slug']], mutating: true, effects: \$write),
        ];
    }
}
PHP);

        file_put_contents($root . '/src/Plugins/Seeded/Seeded.php', <<<PHP
<?php
declare(strict_types=1);
namespace MilpaTest\\PairCollision;
use Milpa\\Command\\Effect\\{Authority, EffectProfile, Externality, Mutation, Reversibility};
use Milpa\\Command\\Operation;
#[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 'lab', site: 'https://example.test', name: 'Seeded', type: 'Service')]
final class {$seededClass} implements \\Milpa\\Interfaces\\Plugin\\PluginInterface, \\Milpa\\Command\\CommandProvider
{
    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container) {}
    public function boot(): void {}
    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}
    public function operations(): array
    {
        \$read = new EffectProfile(Mutation::None, Externality::None, Reversibility::NotApplicable, Authority::Read);
        \$write = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser);
        \$save = static function (): void {
            file_put_contents('var/seeded.json', json_encode([
                ['id' => 42, 'slug' => 'seeded-athlete'],
                ['id' => 501, 'slug' => 'athlete-501'],
            ]));
        };
        return [
            new Operation(name: 'seeded:create_id_only', description: 'Create returning id=501 only', handler: static function () use (\$save): array {
                \$save();
                return ['ok' => true, 'id' => 501];
            }, mutating: true, effects: \$write),
            new Operation(name: 'seeded:create_slug_only', description: 'Create returning slug=athlete-501 only', handler: static function () use (\$save): array {
                \$save();
                return ['ok' => true, 'slug' => 'athlete-501'];
            }, mutating: true, effects: \$write),
            new Operation(name: 'seeded:list', description: 'Returns pre-seeded row first', handler: static function (): array {
                \$rows = is_file('var/seeded.json') ? (json_decode((string) file_get_contents('var/seeded.json'), true) ?: []) : [['id' => 42, 'slug' => 'seeded-athlete']];
                return ['ok' => true, 'items' => \$rows];
            }, mutating: false, effects: \$read),
            new Operation(name: 'seeded:update_by_slug', description: 'Broken target on pre-seeded slug', handler: static function (array \$input): array {
                if ((string) (\$input['slug'] ?? '') === 'seeded-athlete') {
                    throw new \\RuntimeException('seeded update_by_slug hit seeded-athlete');
                }
                return ['ok' => false, 'error' => 'slug not found'];
            }, inputSchema: ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']], 'required' => ['slug']], mutating: true, effects: \$write),
            new Operation(name: 'seeded:update', description: 'Broken target on pre-seeded id', handler: static function (array \$input): array {
                if ((int) (\$input['id'] ?? 0) === 42) {
                    throw new \\RuntimeException('seeded update hit id=42');
                }
                return ['ok' => false, 'error' => 'id not found'];
            }, inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']], mutating: true, effects: \$write),
        ];
    }
}
PHP);

        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($autoload, true)
            . '; require_once ' . var_export($root . '/src/Plugins/Academias/Academias.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Atletas/Atletas.php', true)
            . '; require_once ' . var_export($root . '/src/Plugins/Seeded/Seeded.php', true) . ';');
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\MilpaTest\\PairCollision\\{$parentClass}::class, \\MilpaTest\\PairCollision\\{$childClass}::class, \\MilpaTest\\PairCollision\\{$seededClass}::class]];\n");

        // 1) Shared id=1 and shared slug=club-7 collisions in BOTH context (before) and tenant (after) orderings.
        foreach (['atletas:context', 'atletas:tenant'] as $contextRead) {
            $sharedId = CapabilityExercise::of(
                $root,
                'Atletas',
                [$contextRead, 'atletas:create_shared_id', 'atletas:list_shared_id', 'atletas:update_by_slug'],
                $runner,
                HouseAccess::resource('exercise-run.php'),
                mutating: ['atletas:create_shared_id', 'atletas:update_by_slug'],
                siblingMutating: ['academias:create'],
            );
            self::assertSame('threw', $sharedId['exercised'], "shared id=1 with {$contextRead} must prefer (1, athlete-1) over parent (1, club-7)");
            self::assertSame('atletas:update_by_slug', $sharedId['thrown'][0]['operation'] ?? null);
            self::assertSame(2, $sharedId['thrown'][0]['pass'] ?? null);

            $sharedSlug = CapabilityExercise::of(
                $root,
                'Atletas',
                [$contextRead, 'atletas:create_shared_slug', 'atletas:list_shared_slug', 'atletas:update'],
                $runner,
                HouseAccess::resource('exercise-run.php'),
                mutating: ['atletas:create_shared_slug', 'atletas:update'],
                siblingMutating: ['academias:create'],
            );
            self::assertSame('threw', $sharedSlug['exercised'], "shared slug=club-7 with {$contextRead} must prefer (501, club-7) over parent (1, club-7)");
            self::assertSame('atletas:update', $sharedSlug['thrown'][0]['operation'] ?? null);
            self::assertSame(2, $sharedSlug['thrown'][0]['pass'] ?? null);
        }

        // 2) Full SessionClosure::atTheEnd() returns verified === false for BOTH collision directions.
        foreach ([
            ['s-col-id', [
                ['name' => 'atletas:context', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:create_shared_id', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:list_shared_id', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:update_by_slug', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
            ], 'atletas:update_by_slug'],
            ['s-col-slug', [
                ['name' => 'atletas:context', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:create_shared_slug', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:list_shared_slug', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => false, 'effects' => true, 'scoped' => true],
                ['name' => 'atletas:update', 'file' => 'src/Plugins/Atletas/Atletas.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
            ], 'atletas:update'],
        ] as [$sid, $ops, $brokenOp]) {
            $house = new AgentHouse(kernel: false);
            try {
                $kernel = Kernel::boot([
                    'root' => $root,
                    'container' => $house->container,
                    'toolRegistry' => new ToolRegistry(new NullLogger()),
                    'plugins' => [],
                    'config' => [],
                ]);
                $house->container->registerService(Kernel::class, $kernel);
                $house->sessions->start($sid, 'Build Atletas capability under Academias.', AutonomyMode::Auto);
                $this->recordPromote($house->sessions, 'Academias', [
                    ['name' => 'academias:create', 'file' => 'src/Plugins/Academias/Academias.php', 'mutating' => true, 'effects' => true, 'scoped' => true],
                ], $sid);
                $this->recordPromote($house->sessions, 'Atletas', $ops, $sid);

                $memo = new TurnMemo();
                $host = $house->host(['trialRouter' => static fn (Kernel $k): TrialRouter => new TrialRouter($k->root(), $runner, HouseAccess::resource('trial-run.php'))]);
                $closure = new SessionClosure($host, $house->access(), new ToolTable($house->access(), new LegSettings($house->access()), $memo), $memo);

                $session = $house->sessions->load($sid);
                self::assertNotNull($session);
                $verdict = $closure->atTheEnd($house->sessions, $session);

                self::assertFalse($verdict['verified']);
                self::assertStringContainsString($brokenOp, implode('; ', $verdict['reasons'] ?? []));
            } finally {
                $house->demolish();
            }
        }

        // 3) Pre-seeded row (42, seeded-athlete) returned ahead of newly created row (501, athlete-501) in standalone mode.
        $seededSlug = CapabilityExercise::of(
            $root,
            'Seeded',
            ['seeded:create_id_only', 'seeded:list', 'seeded:update_by_slug'],
            $runner,
            HouseAccess::resource('exercise-run.php'),
            mutating: ['seeded:create_id_only', 'seeded:update_by_slug'],
        );
        self::assertSame('threw', $seededSlug['exercised']);
        self::assertSame('seeded:update_by_slug', $seededSlug['thrown'][0]['operation'] ?? null);

        $seededId = CapabilityExercise::of(
            $root,
            'Seeded',
            ['seeded:create_slug_only', 'seeded:list', 'seeded:update'],
            $runner,
            HouseAccess::resource('exercise-run.php'),
            mutating: ['seeded:create_slug_only', 'seeded:update'],
        );
        self::assertSame('threw', $seededId['exercised']);
        self::assertSame('seeded:update', $seededId['thrown'][0]['operation'] ?? null);
    }

    private function isolatedMultiPluginRunner(string $childMode): string
    {
        return str_replace('__MODE__', var_export($childMode, true), <<<'PHP'
<?php
declare(strict_types=1);
chdir(__DIR__);
$op = $argv[1] ?? '';
$hint = json_decode($argv[2] ?? '{}', true) ?: [];
$store = __DIR__ . '/var/iso-store.json';
$data = is_file($store) ? (json_decode((string) file_get_contents($store), true) ?: ['orgs' => [], 'athletes' => [], 'tainted' => false]) : ['orgs' => [], 'athletes' => [], 'tainted' => false];

if ($op === 'aaa:create') {
    // Throws after writing a partial taint flag — must never leak to another candidate's isolated copy!
    $data['tainted'] = true;
    file_put_contents($store, json_encode($data));
    echo json_encode(['ok' => false, 'error' => 'RuntimeException: primer crashed', 'thrown' => ['class' => 'RuntimeException', 'engine' => false]]), "\n";
    exit(1);
}
if ($op === 'bbb:create') {
    // Unrelated sibling that answers with a different slug/id that does NOT satisfy child.
    echo json_encode(['ok' => true, 'id' => 77, 'slug' => 'unrelated-77']), "\n";
    exit(0);
}
if ($op === 'zorg:create') {
    if ($data['tainted']) {
        echo json_encode(['ok' => false, 'error' => 'Error: leaked state from failed primer!', 'thrown' => ['class' => 'Error', 'engine' => true]]), "\n";
        exit(1);
    }
    $data['orgs']['zorg-7'] = ['id' => 100, 'slug' => 'zorg-7'];
    file_put_contents($store, json_encode($data));
    echo json_encode(['ok' => true, 'academy' => ['id' => 100, 'slug' => 'zorg-7']]), "\n";
    exit(0);
}
if ($op === 'atletas:list') {
    if (__MODE__ === 'list_throws_populated' && $data['athletes'] !== []) {
        echo json_encode(['ok' => false, 'error' => 'Error: Call to undefined method Athlete::format()', 'thrown' => ['class' => 'Error', 'engine' => true]]), "\n";
        exit(1);
    }
    echo json_encode(['ok' => true, 'items' => array_values($data['athletes'])]), "\n";
    exit(0);
}
if ($op === 'atletas:create') {
    $slug = (string) ($hint['observed_slug'] ?? '7');
    if (!isset($data['orgs'][$slug])) {
        echo json_encode(['ok' => false, 'error' => "parent org «{$slug}» not found"]), "\n";
        exit(1);
    }
    if (__MODE__ === 'missing_on_primed') {
        echo json_encode(['ok' => false, 'missing' => true]), "\n";
        exit(1);
    }
    if (__MODE__ === 'still_refuse') {
        echo json_encode(['ok' => false, 'error' => 'child validation still fails']), "\n";
        exit(1);
    }
    $id = 500 + count($data['athletes']) + 1;
    $data['athletes'][(string) $id] = ['id' => $id, 'org_slug' => $slug];
    file_put_contents($store, json_encode($data));
    echo json_encode(['ok' => true, 'id' => $id]), "\n";
    exit(0);
}
if ($op === 'atletas:complete') {
    $id = (string) ($hint['observed_id'] ?? '7');
    if (!isset($data['athletes'][$id])) {
        echo json_encode(['ok' => false, 'error' => "athlete «{$id}» not found"]), "\n";
        exit(1);
    }
    if (__MODE__ === 'complete_throws_pass2') {
        echo json_encode(['ok' => false, 'error' => 'Error: Call to undefined method Athlete::markDone()', 'thrown' => ['class' => 'Error', 'engine' => true]]), "\n";
        exit(1);
    }
    echo json_encode(['ok' => true, 'id' => (int) $id]), "\n";
    exit(0);
}
echo json_encode(['ok' => false, 'missing' => true]), "\n";
exit(1);
PHP);
    }

    /**
     * @param array<string, mixed> $hint
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function runScript(string $script, string $operation, array $hint): array
    {
        $process = proc_open(
            [\PHP_BINARY, $script, $operation, json_encode($hint, \JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $decoded = json_decode($out, true);
        self::assertIsArray($decoded, "expected JSON from runner: {$out}\n{$err}");

        return [$code, $decoded];
    }

    /** @param list<array<string, mixed>> $operations */
    private function recordPromote(SessionStore $store, string $subject, array $operations, string $session = 's'): void
    {
        $payload = json_encode([
            'ok' => true,
            'workspace' => 'w' . bin2hex(random_bytes(8)),
            'promoted' => ["src/Plugins/{$subject}/{$subject}.php"],
            'evidence' => ['predicate' => 'promoted', 'subject' => 'w', 'environment' => ['kind' => 'house']],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => $subject,
                'environment' => ['kind' => 'house'],
                'operations' => $operations,
            ]],
        ], \JSON_THROW_ON_ERROR);
        $store->recordToolCall($session, 'sandbox_promote', [], $payload, true, true, \strlen($payload), false);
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
