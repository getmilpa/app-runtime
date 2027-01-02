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
use Milpa\AppRuntime\Agent\FileEffectObserver;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\RecordedEdit;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * End-to-end verification of RecordedEdit for unrestricted (`*`-scoped) callers across real Bubblewrap
 * trials, composable workspaces, chained repairs, and all fail-closed negative controls (getmilpa/framework#307).
 */
final class UnrestrictedRecordedEditTest extends TestCase
{
    private const SESSION = 's-unrestricted-recorded-edit';

    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            exec('rm -rf ' . escapeshellarg($path));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function hostPhasesAndSubjects(): iterable
    {
        foreach (['syntax', 'static-analysis', 'container', 'behavior'] as $phase) {
            yield "{$phase} · class" => [$phase, 'class'];
        }
        yield 'syntax · test' => ['syntax', 'test'];
        yield 'static-analysis · test' => ['static-analysis', 'test'];
    }

    #[DataProvider('hostPhasesAndSubjects')]
    public function testUnrestrictedCallerRepairsRejectedInlineImplementInRealBwrapAcrossPhasesAndSubjects(string $phase, string $subject): void
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('Host Bubblewrap confinement is unavailable.');
        }

        $house = $this->buildHouse(useRealBwrap: true);
        [$class] = self::SUBJECTS[$subject];
        $proposal = self::proposal($phase, $subject);

        [$failure, $seq, $producer] = $this->runRejectedImplement($house, ['plugin' => 'Blog', 'class' => $class, 'content' => $proposal]);

        self::assertSame($phase, $failure['summary']['phase'] ?? null);
        self::assertNotSame(FileEffectObserver::FINDING_ONLY, $producer);
        self::assertSame('app-runtime/file-effects/v1', $producer);
        self::assertStringContainsString('Repair the recorded proposal with edit', (string) ($failure['summary']['next'] ?? ''));
        self::assertStringContainsString('source.sha256=' . hash('sha256', $proposal), (string) ($failure['summary']['next'] ?? ''));

        $repaired = $house['door']->call('edit', [
            'plugin' => 'Blog',
            'class' => $class,
            'source' => ['session' => self::SESSION, 'seq' => $seq, 'sha256' => hash('sha256', $proposal)],
            'edits' => [['find' => self::defect($phase), 'replace' => self::REPAIRS[$phase]]],
        ], $house['caller']);

        self::assertTrue($repaired->success, (string) $repaired->error);
        self::assertTrue($repaired->data['ran_in_trial'] ?? false);
        self::assertTrue($repaired->data['output']['ok'] ?? false);
    }

    public function testUnrestrictedCallerCanChainSecondRecordedRepairAfterFirstRepairStillFails(): void
    {
        $house = $this->buildHouse(useRealBwrap: (new TrialRunner())->available());
        $initial = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Controllers;\n\nfinal class PostController\n{\n    // RED:static-analysis\n    // RED:second-defect\n}\n";

        [$firstFailure, $firstSeq, $firstProducer] = $this->runRejectedImplement($house, [
            'plugin' => 'Blog',
            'class' => 'PostController',
            'content' => $initial,
        ]);
        self::assertSame('app-runtime/file-effects/v1', $firstProducer);
        self::assertStringContainsString('Repair the recorded proposal with edit', (string) ($firstFailure['summary']['next'] ?? ''));

        // First repair removes defect 1 but leaves defect 2 -> fails static-analysis and remains a recorded source.
        $repair1Args = [
            'plugin' => 'Blog',
            'class' => 'PostController',
            'source' => ['session' => self::SESSION, 'seq' => $firstSeq, 'sha256' => hash('sha256', $initial)],
            'edits' => [['find' => '// RED:static-analysis', 'replace' => '// fixed first']],
        ];
        [$secondFailure, $secondSeq, $secondProducer] = $this->runRejectedCall($house, 'edit', $repair1Args);
        $afterRepair1 = str_replace('// RED:static-analysis', '// fixed first', $initial);
        self::assertSame('app-runtime/file-effects/v1', $secondProducer);
        self::assertStringContainsString('source.sha256=' . hash('sha256', $afterRepair1), (string) ($secondFailure['summary']['next'] ?? ''));

        // Second chained repair removes defect 2 -> succeeds cleanly.
        $repair2 = $house['door']->call('edit', [
            'plugin' => 'Blog',
            'class' => 'PostController',
            'source' => ['session' => self::SESSION, 'seq' => $secondSeq, 'sha256' => hash('sha256', $afterRepair1)],
            'edits' => [['find' => '// RED:second-defect', 'replace' => '// fixed second']],
        ], $house['caller']);

        self::assertTrue($repair2->success, (string) $repair2->error);
        self::assertTrue($repair2->data['output']['ok'] ?? false);
    }

    public function testUnrestrictedCallerRepairsBrandNewUnpromotedPluginInsideComposableTrialWorkspace(): void
    {
        $house = $this->buildHouse(useRealBwrap: (new TrialRunner())->available());

        // Create a composable trial workspace holding a brand-new plugin that does NOT exist on the host yet.
        $ws = TrialWorkspace::materialize($house['root'], 'w1234567890abcdef', $house['runner']);
        mkdir($ws->copy . '/src/Plugins/Fresh/Services', 0o700, true);
        mkdir($ws->copy . '/tests/Plugins/Fresh', 0o700, true);
        file_put_contents($ws->copy . '/src/Plugins/Fresh/Services/Calc.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Fresh\\Services;\n\nfinal class Calc\n{\n}\n");
        file_put_contents($ws->copy . '/tests/Plugins/Fresh/CalcTest.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Tests\\Plugins\\Fresh;\n\nfinal class CalcTest\n{\n}\n");
        self::assertDirectoryDoesNotExist($house['root'] . '/src/Plugins/Fresh');

        $initial = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Fresh\\Services;\n\nfinal class Calc\n{\n    // RED:static-analysis\n    // RED:second-defect\n}\n";
        [$firstFailure, $firstSeq, $producer] = $this->runRejectedImplement($house, [
            'plugin' => 'Fresh',
            'class' => 'Calc',
            'workspace' => $ws->id,
            'content' => $initial,
        ]);

        self::assertSame('app-runtime/file-effects/v1', $producer);
        self::assertStringContainsString('Repair the recorded proposal with edit', (string) ($firstFailure['summary']['next'] ?? ''));

        // Repair 1 inside the same composable workspace (still fails defect 2).
        $repair1Args = [
            'plugin' => 'Fresh',
            'class' => 'Calc',
            'workspace' => $ws->id,
            'source' => ['session' => self::SESSION, 'seq' => $firstSeq, 'sha256' => hash('sha256', $initial)],
            'edits' => [['find' => '// RED:static-analysis', 'replace' => '// fixed one']],
        ];
        [, $secondSeq, $secondProducer] = $this->runRejectedCall($house, 'edit', $repair1Args);
        self::assertSame('app-runtime/file-effects/v1', $secondProducer);

        // Repair 2 inside the same composable workspace succeeds.
        $afterRepair1 = str_replace('// RED:static-analysis', '// fixed one', $initial);
        $repair2 = $house['door']->call('edit', [
            'plugin' => 'Fresh',
            'class' => 'Calc',
            'workspace' => $ws->id,
            'source' => ['session' => self::SESSION, 'seq' => $secondSeq, 'sha256' => hash('sha256', $afterRepair1)],
            'edits' => [['find' => '// RED:second-defect', 'replace' => '// fixed two']],
        ], $house['caller']);

        self::assertTrue($repair2->success, (string) $repair2->error);
        self::assertSame($ws->id, $repair2->data['workspace'] ?? null);
        self::assertTrue($repair2->data['output']['ok'] ?? false);
        self::assertDirectoryDoesNotExist($house['root'] . '/src/Plugins/Fresh', 'host remains untouched until promotion');
    }

    /** @return iterable<string, array{string}> */
    public static function stagedModes(): iterable
    {
        foreach (['start', 'append', 'amend', 'reset', 'discard', 'finish'] as $mode) {
            yield $mode => [$mode];
        }
    }

    #[DataProvider('stagedModes')]
    public function testStagedPartialModesNeverBindAsRecordedSourceForUnrestrictedCaller(string $mode): void
    {
        $house = $this->buildHouse(useRealBwrap: false);
        $policy = new PluginAuthoringPolicy($house['root']);
        $ws = TrialWorkspace::materialize($house['root'], 'w2222222222222222', $house['runner']);

        self::assertNull(
            $policy->inlineDiagnosticPaths($house['caller'], 'implement', ['plugin' => 'Blog', 'class' => 'PostController', 'mode' => $mode], $ws),
            "staged mode={$mode} must never qualify for unrestricted inline diagnostic attribution",
        );

        if ($mode === 'finish') {
            $body = self::proposal('static-analysis', 'class');
            file_put_contents($house['root'] . '/src/Plugins/Blog/Controllers/PostController.php' . ImplementHandler::STAGING_SUFFIX, $body);
            [$failure, $seq, $producer] = $this->runRejectedImplement($house, [
                'plugin' => 'Blog',
                'class' => 'PostController',
                'mode' => 'finish',
            ]);
            self::assertSame(FileEffectObserver::FINDING_ONLY, $producer);
            self::assertStringNotContainsString('Repair the recorded proposal with edit', (string) ($failure['summary']['next'] ?? ''));

            $this->expectException(\RuntimeException::class);
            (new RecordedEdit($house['root'], $house['sessions']))->prepare([
                'plugin' => 'Blog',
                'class' => 'PostController',
                'source' => ['session' => self::SESSION, 'seq' => $seq, 'sha256' => hash('sha256', $body)],
                'edits' => [['find' => '// RED:static-analysis', 'replace' => '// ok']],
            ], $house['caller']);
        }
    }

    public function testPlainEditWithoutSourceStillRecordsFindingOnlyAndRefusesRecordedRepair(): void
    {
        $house = $this->buildHouse(useRealBwrap: false);
        $args = [
            'plugin' => 'Blog',
            'class' => 'PostController',
            'edits' => [['find' => '// scaffold', 'replace' => '// RED:static-analysis']],
        ];
        [, $seq, $producer] = $this->runRejectedCall($house, 'edit', $args);
        self::assertSame(FileEffectObserver::FINDING_ONLY, $producer);

        $this->expectExceptionMessage('no attributable rejection diagnostic');
        (new RecordedEdit($house['root'], $house['sessions']))->prepare([
            'plugin' => 'Blog',
            'class' => 'PostController',
            'source' => ['session' => self::SESSION, 'seq' => $seq, 'sha256' => str_repeat('a', 64)],
            'edits' => [['find' => '// RED:static-analysis', 'replace' => '// ok']],
        ], $house['caller']);
    }

    public function testSymlinksNonCanonicalPluginsCrossPluginWorkspacesAndTamperedBaselinesFailClosed(): void
    {
        $house = $this->buildHouse(useRealBwrap: false);
        $policy = new PluginAuthoringPolicy($house['root']);
        $ws = TrialWorkspace::materialize($house['root'], 'w3333333333333333', $house['runner']);

        // 1. Non-canonical plugin names fail closed.
        foreach (['../Blog', '123Bad', '', "Blog\n", 'Blog/Sub'] as $badPlugin) {
            self::assertNull($policy->inlineDiagnosticPaths($house['caller'], 'implement', ['plugin' => $badPlugin, 'content' => '<?php'], $ws), $badPlugin);
        }

        // 2. Non-implement tool names fail closed.
        foreach (['make', 'edit', 'test'] as $otherTool) {
            self::assertNull($policy->inlineDiagnosticPaths($house['caller'], $otherTool, ['plugin' => 'Blog', 'content' => '<?php'], $ws), $otherTool);
        }

        // 3. Workspace bound to another plugin fails closed.
        file_put_contents($ws->baseDirectory() . '/authoring.json', json_encode(['plugin' => 'Other'], \JSON_THROW_ON_ERROR));
        self::assertNull($policy->inlineDiagnosticPaths($house['caller'], 'implement', ['plugin' => 'Blog', 'content' => '<?php'], $ws));
        unlink($ws->baseDirectory() . '/authoring.json');

        // 4. Symlinked plugin directory fails closed.
        $outside = $house['root'] . '-outside';
        $this->temporary[] = $outside;
        mkdir($outside, 0o700, true);
        symlink($outside, $house['root'] . '/src/Plugins/LinkPlug');
        self::assertNull($policy->inlineDiagnosticPaths($house['caller'], 'implement', ['plugin' => 'LinkPlug', 'content' => '<?php'], $ws));

        // 5. Symlinked intermediate directory inside workspace copy fails closed in AuthoringDiagnostic.
        $realSub = $outside . '/RealControllers';
        mkdir($realSub, 0o700, true);
        file_put_contents($realSub . '/PostController.php', "<?php\n");
        exec('rm -rf ' . escapeshellarg($ws->copy . '/src/Plugins/Blog/Controllers'));
        symlink($realSub, $ws->copy . '/src/Plugins/Blog/Controllers');
        $state = FileEffectObserver::trialSnapshot($ws);
        self::assertNull(\Milpa\AppRuntime\Agent\AuthoringDiagnostic::prepare(
            'implement',
            ['plugin' => 'Blog', 'class' => 'PostController', 'content' => self::proposal('static-analysis', 'class')],
            $ws,
            $state,
            ['src/Plugins/Blog', 'tests/Plugins/Blog'],
        ));

        // 5b. Host intermediate symlink inside src/Plugins/<Plugin>/... fails closed even when the trial copy
        //     replaced it with a regular directory and the workspace inputs are still current with the host.
        $hostSymHouse = $this->buildHouse(useRealBwrap: false);
        $hostOutside = $hostSymHouse['root'] . '-host-outside';
        $this->temporary[] = $hostOutside;
        mkdir($hostOutside, 0o700, true);
        symlink($hostOutside, $hostSymHouse['root'] . '/src/Plugins/Blog/Services');
        $olderWs = TrialWorkspace::materialize($hostSymHouse['root'], 'w4444444444444444', $hostSymHouse['runner']);
        unlink($olderWs->copy . '/src/Plugins/Blog/Services');
        mkdir($olderWs->copy . '/src/Plugins/Blog/Services', 0o700, true);
        file_put_contents(
            $olderWs->copy . '/src/Plugins/Blog/Services/LeakService.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Services;\n\nfinal class LeakService {}\n",
        );

        // Trial copy holds a regular Services directory and host inputs did not change since materialize,
        // while host holds an intermediate symlink -> MUST still fail closed.
        self::assertTrue($olderWs->hasCurrentInputs());
        self::assertFalse(is_link($olderWs->copy . '/src/Plugins/Blog/Services'));
        self::assertTrue(is_link($hostSymHouse['root'] . '/src/Plugins/Blog/Services'));
        $hostSymProposal = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Services;\n\nfinal class LeakService\n{\n    // RED:static-analysis\n}\n";
        $olderState = FileEffectObserver::trialSnapshot($olderWs);
        self::assertNull(\Milpa\AppRuntime\Agent\AuthoringDiagnostic::prepare(
            'implement',
            ['plugin' => 'Blog', 'class' => 'LeakService', 'content' => $hostSymProposal],
            $olderWs,
            $olderState,
            ['src/Plugins/Blog', 'tests/Plugins/Blog'],
        ), 'AuthoringDiagnostic::bind must reject an intermediate symlink on the host root');
        [$hostSymFailure, $hostSymSeq] = $this->runRejectedImplement($hostSymHouse, [
            'plugin' => 'Blog',
            'class' => 'LeakService',
            'workspace' => $olderWs->id,
            'content' => $hostSymProposal,
        ]);
        self::assertStringContainsString('This rejection is not a recorded source', (string) ($hostSymFailure['summary']['next'] ?? ''));
        try {
            (new RecordedEdit($hostSymHouse['root'], $hostSymHouse['sessions']))->prepare([
                'plugin' => 'Blog',
                'class' => 'LeakService',
                'workspace' => $olderWs->id,
                'source' => ['session' => self::SESSION, 'seq' => $hostSymSeq, 'sha256' => hash('sha256', $hostSymProposal)],
                'edits' => [['find' => '// RED:static-analysis', 'replace' => '// ok']],
            ], $hostSymHouse['caller']);
            self::fail('host intermediate symlink must fail closed in RecordedEdit');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('no attributable rejection diagnostic', $e->getMessage());
        }

        // 6. Tampered baseline, wrong SHA-256, and missing scopes fail closed in RecordedEdit::prepare().
        $proposal = self::proposal('static-analysis', 'class');
        [, $seq] = $this->runRejectedImplement($house, ['plugin' => 'Blog', 'class' => 'PostController', 'content' => $proposal]);
        $door = new RecordedEdit($house['root'], $house['sessions']);
        $baseArgs = [
            'plugin' => 'Blog',
            'class' => 'PostController',
            'source' => ['session' => self::SESSION, 'seq' => $seq, 'sha256' => hash('sha256', $proposal)],
            'edits' => [['find' => '// RED:static-analysis', 'replace' => '// ok']],
        ];

        // Wrong SHA-256.
        try {
            $badSha = $baseArgs;
            $badSha['source']['sha256'] = str_repeat('0', 64);
            $door->prepare($badSha, $house['caller']);
            self::fail('wrong SHA-256 must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('source hash', $e->getMessage());
        }

        // Caller without agent:read / agent:answer.
        try {
            $door->prepare($baseArgs, new ToolContext(scopes: ['plugins.Blog:write']));
            self::fail('missing agent:read/agent:answer must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('agent:read or agent:answer', $e->getMessage());
        }

        // Caller without plugins.Blog:write.
        try {
            $door->prepare($baseArgs, new ToolContext(scopes: ['agent:read']));
            self::fail('missing plugins.Blog:write must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('plugins.Blog:write', $e->getMessage());
        }

        // Tampered host baseline.
        file_put_contents($house['root'] . '/src/Plugins/Blog/Controllers/PostController.php', "<?php // tampered\n");
        $this->expectExceptionMessage('baseline is stale');
        $door->prepare($baseArgs, $house['caller']);
    }

    public function testCallerWithoutPluginAuthoringPolicyStillRecordsFindingOnly(): void
    {
        $house = $this->buildHouse(useRealBwrap: false, withPolicy: false);
        $proposal = self::proposal('static-analysis', 'class');
        [$failure, $seq, $producer] = $this->runRejectedImplement($house, ['plugin' => 'Blog', 'class' => 'PostController', 'content' => $proposal]);

        self::assertSame(FileEffectObserver::FINDING_ONLY, $producer);
        self::assertStringContainsString('This rejection is not a recorded source', (string) ($failure['summary']['next'] ?? ''));

        $this->expectExceptionMessage('no attributable rejection diagnostic');
        (new RecordedEdit($house['root'], $house['sessions']))->prepare([
            'plugin' => 'Blog',
            'class' => 'PostController',
            'source' => ['session' => self::SESSION, 'seq' => $seq, 'sha256' => hash('sha256', $proposal)],
            'edits' => [['find' => '// RED:static-analysis', 'replace' => '// ok']],
        ], $house['caller']);
    }

    public function testMultiFileBehaviorRefusalResolvesByUpdatingTestInSameTrialWorkspaceThenReapplying(): void
    {
        $house = $this->buildHouse(useRealBwrap: (new TrialRunner())->available());
        $ws = TrialWorkspace::materialize($house['root'], 'w5555555555555555', $house['runner']);

        // Behavior judge checks that PostController and PostControllerTest agree on the contract marker (`// CONTRACT:v2`).
        $newController = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Controllers;\n\nfinal class PostController\n{\n    // CONTRACT:v2\n}\n";
        [$failure, $seq, $producer] = $this->runRejectedImplement($house, [
            'plugin' => 'Blog',
            'class' => 'PostController',
            'workspace' => $ws->id,
            'content' => $newController,
        ]);

        self::assertSame('behavior', $failure['summary']['phase'] ?? null);
        self::assertSame('app-runtime/file-effects/v1', $producer);
        self::assertStringContainsString('Repair the recorded proposal with edit', (string) ($failure['summary']['next'] ?? ''));
        self::assertStringContainsString(
            'update the collaborator or the test class in the same trial workspace first, then re-apply',
            (string) ($failure['summary']['next'] ?? ''),
        );

        // Step 1: update PostControllerTest in the same trial workspace to expect the v2 contract.
        $updatedTest = $house['door']->call('edit', [
            'plugin' => 'Blog',
            'class' => 'PostControllerTest',
            'workspace' => $ws->id,
            'edits' => [['find' => '// scaffold', 'replace' => '// EXPECTS:v2']],
        ], $house['caller']);
        self::assertTrue($updatedTest->success, (string) $updatedTest->error);

        // Step 2: re-apply PostController in that same trial workspace -> passes behavior judge!
        $reapplied = $house['door']->call('edit', [
            'plugin' => 'Blog',
            'class' => 'PostController',
            'workspace' => $ws->id,
            'source' => ['session' => self::SESSION, 'seq' => $seq, 'sha256' => hash('sha256', $newController)],
            'edits' => [['find' => '// CONTRACT:v2', 'replace' => "// CONTRACT:v2\n    // re-applied"]],
        ], $house['caller']);
        self::assertTrue($reapplied->success, (string) $reapplied->error);
        self::assertSame($ws->id, $reapplied->data['workspace'] ?? null);
        self::assertTrue($reapplied->data['output']['ok'] ?? false);
    }

    private const SUBJECTS = [
        'class' => ['PostController', 'src/Plugins/Blog/Controllers/PostController.php', 'App\\Plugins\\Blog\\Controllers'],
        'test' => ['PostControllerTest', 'tests/Plugins/Blog/PostControllerTest.php', 'App\\Tests\\Plugins\\Blog'],
    ];

    private const REPAIRS = [
        'syntax' => 'public function index(): void {}',
        'static-analysis' => '// conforms',
        'container' => '// asks for nothing',
        'behavior' => '// does it',
    ];

    private static function defect(string $phase): string
    {
        return $phase === 'syntax' ? 'public function index( {}' : '// RED:' . $phase;
    }

    private static function proposal(string $phase, string $subject): string
    {
        [$class, , $namespace] = self::SUBJECTS[$subject];

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nfinal class {$class}\n{\n    "
            . self::defect($phase) . "\n}\n";
    }

    /**
     * @param array{door: TrialAwareRegistry, sessions: SessionStore, root: string, caller: ToolContext, runner: string} $house
     * @param array<string, mixed>                                                                                       $arguments
     *
     * @return array{array<string, mixed>, int, ?string}
     */
    private function runRejectedImplement(array $house, array $arguments): array
    {
        return $this->runRejectedCall($house, 'implement', $arguments);
    }

    /**
     * @param array{door: TrialAwareRegistry, sessions: SessionStore, root: string, caller: ToolContext, runner: string} $house
     * @param array<string, mixed>                                                                                       $arguments
     *
     * @return array{array<string, mixed>, int, ?string}
     */
    private function runRejectedCall(array $house, string $tool, array $arguments): array
    {
        $beforeCount = \count($house['sessions']->stream(self::SESSION));
        $result = $house['door']->call($tool, $arguments, $house['caller']);
        self::assertFalse($result->success, "expected {$tool} call to be rejected");

        $failure = json_decode((string) $result->error, true);
        self::assertIsArray($failure, 'expected structured failure JSON: ' . (string) $result->error);

        $witness = null;
        $producer = null;
        foreach (\array_slice($house['sessions']->stream(self::SESSION), $beforeCount) as $event) {
            if ($event instanceof Event && $event->type === 'session.effect_observed') {
                $witness = $event->seq;
                $producer = \is_string($event->payload['observation']['producer'] ?? null)
                    ? $event->payload['observation']['producer']
                    : null;
            }
        }
        $seq = $house['sessions']->recordToolCall(
            self::SESSION,
            $tool,
            $arguments,
            (string) $result->error,
            false,
            true,
            resultChars: mb_strlen((string) $result->error),
            awaitingConfirmation: false,
            effectObservationSeq: $witness,
        );

        return [$failure, $seq, $producer];
    }

    /**
     * @return array{door: TrialAwareRegistry, sessions: SessionStore, root: string, caller: ToolContext, runner: string}
     */
    private function buildHouse(bool $useRealBwrap, bool $withPolicy = true): array
    {
        $root = (string) realpath(sys_get_temp_dir()) . '/milpa-unrestricted-re-' . bin2hex(random_bytes(5));
        $this->temporary[] = $root;
        foreach (self::SUBJECTS as [$class, $path, $namespace]) {
            mkdir(\dirname($root . '/' . $path), 0o700, true);
            file_put_contents($root . '/' . $path, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nfinal class {$class}\n{\n    // scaffold\n}\n");
        }
        file_put_contents($root . '/src/Plugins/Blog/Blog.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog;\n\nfinal class Blog {}\n");

        $judges = $root . '-judges';
        $this->temporary[] = $judges;
        mkdir($judges, 0o700);
        file_put_contents($judges . '/static.php', <<<'PHP'
            <?php
            $file = $argv[$argc - 1];
            $src = (string) file_get_contents($file);
            preg_match_all('~// RED:(static-analysis|second-defect)~', $src, $m);
            $messages = array_map(static fn (string $tag): array => [
                'message' => "Defect {$tag} detected.",
                'line' => 9,
                'ignorable' => true,
                'identifier' => 'class.notFound',
            ], $m[1]);
            echo json_encode(['totals' => ['errors' => 0, 'file_errors' => count($messages)], 'errors' => [], 'files' => $messages === [] ? [] : [$file => ['errors' => count($messages), 'messages' => $messages]]]), "\n";
            exit($messages === [] ? 0 : 1);
            PHP);
        file_put_contents($judges . '/behavior.php', <<<'PHP'
            <?php
            $testFile = $argv[$argc - 1];
            $subject = dirname($testFile, 4) . '/src/Plugins/Blog/Controllers/PostController.php';
            $subjectCode = is_file($subject) ? (string) file_get_contents($subject) : '';
            $testCode = is_file($testFile) ? (string) file_get_contents($testFile) : '';
            $red = str_contains($subjectCode, '// RED:behavior')
                || (str_contains($subjectCode, '// CONTRACT:v2') && !str_contains($testCode, '// EXPECTS:v2'));
            echo $red ? "FAILURES!\nTests: 1, Assertions: 1, Failures: 1.\n" : "OK (1 test, 1 assertion)\n";
            exit((int) $red);
            PHP);
        file_put_contents($judges . '/probe', "#!/usr/bin/env php\n" . <<<'PHP'
            <?php
            [, , $root, $class] = $argv;
            $file = $root . '/src/Plugins/Blog/Controllers/' . substr((string) strrchr($class, '\\'), 1) . '.php';
            $red = is_file($file) && str_contains((string) file_get_contents($file), '// RED:container');
            echo json_encode(['booted' => true, 'routes' => is_file($file) ? ['GET /blog'] : [], 'built' => !$red,
                'error' => 'ContainerResolutionException: Cannot resolve parameter $container',
                'unresolvable' => [['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']]]), "\n";
            PHP);
        chmod($judges . '/probe', 0o700);
        $runnerPath = $judges . '/trial-run.php';
        file_put_contents($runnerPath, '<?php
            chdir(__DIR__);
            require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
            @mkdir(__DIR__ . "/vendor");
            @touch(__DIR__ . "/vendor/autoload.php");
            $judges = ' . var_export($judges, true) . ';
            $gate = new Milpa\DevTools\Operations\ImplementHandler(
                new Milpa\DevTools\Support\RootResolver(__DIR__),
                escapeshellarg(PHP_BINARY) . " " . escapeshellarg($judges . "/static.php"),
                escapeshellarg(PHP_BINARY) . " " . escapeshellarg($judges . "/behavior.php"),
                new Milpa\DevTools\Operations\ConstructionProbe($judges . "/probe"),
            );
            $input = json_decode($argv[2], true);
            $result = $argv[1] === "edit" ? $gate->edit($input) : $gate->handle($input);
            echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
            exit(($result["ok"] ?? false) === true ? 0 : 1);
        ');

        if ($useRealBwrap) {
            $trialRunner = new TrialRunner();
        } else {
            $fakeBwrap = $judges . '/bwrap';
            file_put_contents($fakeBwrap, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do [ \"$1\" = \"--setenv\" ] && { export \"$2=$3\"; shift 2; }; shift; done\nshift\nexec \"$@\"\n");
            chmod($fakeBwrap, 0o700);
            $trialRunner = new TrialRunner(bwrap: $fakeBwrap);
        }

        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start(self::SESSION, 'build the blog', AutonomyMode::Auto);
        $inner = new ToolRegistry(new NullLogger());
        if ($withPolicy) {
            $inner->getPolicyGate()->setCallPolicy(new PluginAuthoringPolicy($root));
        }
        $operations = [];
        foreach (['implement' => ImplementHandler::class, 'edit' => EditHandler::class] as $name => $handler) {
            $inner->register($name, $name, ['type' => 'object'], static fn (): array => ['reached_the_host' => true]);
            $operations[] = RecordedEdit::operation(new Operation(
                name: $name,
                description: $name,
                handler: [$handler, 'handle'],
                mutating: true,
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::WriteAsUser,
                    subject: Subject::Executable,
                ),
            ));
        }
        $router = new TrialRouter($root, $trialRunner, $runnerPath);

        return [
            'door' => new TrialAwareRegistry($inner, $router, $operations, $sessions, self::SESSION),
            'sessions' => $sessions,
            'root' => $root,
            'caller' => new ToolContext(principal: 'local-owner', channel: 'cli', scopes: ['*']),
            'runner' => $runnerPath,
        ];
    }
}
