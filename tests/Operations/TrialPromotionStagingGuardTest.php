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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Agent\TrialInputAttempt;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\VerifiedStagingLanding;
use Milpa\AppRuntime\Agent\TrialRun;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialStagingAttribution;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\TrialWriteBoundary;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
use Milpa\AppRuntime\Agent\TrialStagingRefusal;
use Milpa\AppRuntime\Agent\TrialStagingState;
use Milpa\AppRuntime\Agent\TrialStagingStep;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Drive the parent process with controlled child claims, including claims
 * a real producer must never make. The permission and runner tests cover
 * the actual confined processes. This suite needs no namespace support.
 *
 * @guards attributed staging, physical absence and the exact cleanup step
 *
 * @refuses fabricated staging and unrelated changes hidden in a landing
 *
 * @subject-in milpa/app-runtime
 */
final class TrialPromotionStagingGuardTest extends TestCase
{
    private const FILE = 'src/Plugins/Owned/Probe.php';
    private const PART = self::FILE . '.milpa-part';
    private const PATHS = ['src/Plugins/Owned', 'tests/Plugins/Owned'];
    private const SOURCE = "<?php\nnamespace App\\Plugins\\Owned;\nclass Probe {}\n";
    private const LIVE = "<?php\nnamespace App\\Plugins\\Owned;\nfinal class Probe {}\n";
    private const INPUT = ['plugin' => 'Owned', 'class' => 'Probe'];

    private string $root;
    private TrialWorkspace $ws;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/staging-guard-' . bin2hex(random_bytes(5));
        foreach (self::PATHS as $dir) {
            mkdir($this->root . '/' . $dir, 0o700, true);
        }
        file_put_contents($this->root . '/' . self::FILE, self::SOURCE);
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    private function open(?string $draft = null, bool $scoped = true): void
    {
        if ($draft !== null) {
            file_put_contents($this->root . '/' . self::PART, $draft);
        }
        $this->ws = TrialWorkspace::materialize($this->root, 'w1111222233334444', dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        if ($scoped) {
            TrialWriteBoundary::trialBinds($this->ws, self::PATHS);
        }
    }

    private function copy(string $file): string
    {
        return $this->ws->copy . '/' . $file;
    }

    private function record(): string
    {
        return $this->ws->baseDirectory() . '/staging-attribution.json';
    }

    /** @param array<string, mixed> $args */
    private function begin(array $args, bool $scoped = true, string $operation = 'implement', ?bool $discardSupported = null): TrialStagingAttribution
    {
        $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $this->ws->copy, $operation, $args);
        $pending = TrialStagingAttribution::begin($this->ws, $attempt, $scoped ? self::PATHS : null, $discardSupported);
        self::assertNotNull($pending);
        self::assertStringContainsString($attempt->id, (string) file_get_contents($this->record()));
        return $pending;
    }

    /** @param array<string, mixed> $output */
    private function complete(TrialStagingAttribution $step, array $output, int $exit = 0): void
    {
        $step->complete(new TrialRun($exit, $output, json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", '', TrialWriteBoundary::PLUGIN_BOUNDS, $this->ws->diff()));
    }

    /** @return array<string, mixed> */
    private function promote(): array
    {
        $op = (new TrialOperations(new DIContainer(), root: $this->root, bootProbe: null))->operations()[0];
        self::assertIsCallable($op->handler);
        return ($op->handler)(['workspace' => $this->ws->id]);
    }

    private function refused(bool $staging = true): void
    {
        $result = $this->promote();
        self::assertFalse($result['ok'], (string) json_encode($result));
        if ($staging) {
            self::assertSame('pending_corrupt', $result['staging_state'], $result['error']);
            self::assertSame([['tool' => 'sandbox:discard', 'args' => ['workspace' => $this->ws->id]]], $result['allowed_next']);
            self::assertArrayNotHasKey('to_apply', $result);
            self::assertStringContainsString('workspace=new', $result['error']);
            foreach (['mode=reset', 'mode=finish', 'mode=discard', 'sandbox:promote'] as $misleading) {
                self::assertStringNotContainsString($misleading, $result['error']);
            }
        }
        self::assertDirectoryExists($this->ws->copy);
        self::assertFileDoesNotExist($this->ws->baseDirectory() . '/promoted.json');
    }

    /** @return iterable<string, array{string}> */
    public static function untrusted(): iterable
    {
        foreach (['one', 'multiple', 'mixed', 'deleted', 'residual', 'dangling', 'inside-copy', 'case', 'wrong-suffix'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('untrusted')]
    public function testNothingInTheWritableCopyCanSupplyAttribution(string $case): void
    {
        $this->open(in_array($case, ['residual', 'deleted'], true) ? 'base' : null);
        if ($case === 'deleted') {
            unlink($this->copy(self::PART));
        } elseif ($case === 'dangling') {
            symlink('missing', $this->copy(self::PART));
        } elseif ($case !== 'residual') {
            $path = match ($case) {
                'case' => self::FILE . '.MILPA-PART',
                'wrong-suffix' => 'src/Plugins/Owned/other.milpa-part',
                default => self::PART,
            };
            file_put_contents($this->copy($path), 'forged');
        }
        if ($case === 'multiple') {
            file_put_contents($this->copy('second.php.milpa-part'), 'second');
        }
        if (in_array($case, ['mixed', 'residual', 'dangling'], true)) {
            file_put_contents($this->copy(self::FILE), self::LIVE);
        }
        if ($case === 'inside-copy') {
            file_put_contents($this->copy('var/staging-attribution.json'), '{"state":"active"}');
        }
        $this->refused();
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/' . self::FILE));
    }

    /** @return iterable<string, array{string}> */
    public static function partialClaims(): iterable
    {
        foreach (['start', 'append', 'amend', 'reset', 'whole-copy', 'pending', 'exit', 'hash', 'verified', 'file', 'collateral', 'changed', 'bad-marker', 'linked-marker', 'manifest', 'scope', 'replay', 'wrong-content', 'bad-prefix', 'bad-suffix', 'wrong-starting-hash', 'typed', 'staged', 'phase', 'limit', 'untyped', 'false-only', 'wrong-reset', 'noisy', 'crash', 'marker-attempt', 'marker-digest', 'marker-before',
            'marker-mode', 'marker-class', 'marker-extra'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('partialClaims')]
    public function testOnlyTheMatchingActiveSiblingCanTravelAlone(string $case): void
    {
        $mode = match ($case) {
            'append', 'bad-prefix', 'bad-suffix' => 'append',
            'amend', 'wrong-starting-hash' => 'amend',
            'reset', 'wrong-reset' => 'reset',
            default => 'start',
        };
        $scoped = $case !== 'whole-copy';
        $this->open($mode === 'start' ? null : 'old', $scoped);
        $args = match ($mode) {
            'reset' => [],
            'amend' => ['expected_sha256' => hash('sha256', $case === 'amend' ? 'old' : 'wrong'),
                'edits' => [['find' => 'old', 'replace' => self::LIVE]]],
            default => ['content' => self::LIVE],
        };
        $input = self::INPUT + ['mode' => $mode] + $args;
        if ($case === 'wrong-starting-hash') {
            $target = TrialStagingStep::capture($this->ws, $input, self::PATHS);
            self::assertNotNull($target);
            try {
                $this->begin($input);
                self::fail('A stale amendment must stop before pending.');
            } catch (TrialStagingRefusal $refusal) {
                self::assertFileDoesNotExist($this->record());
                self::assertSame('old', file_get_contents($this->copy(self::PART)));
                $actions = array_column($refusal->state->feedback()['allowed_next'], 'args');
                self::assertSame([hash('sha256', 'old')], array_column($actions, 'expected_sha256'));
            }
            file_put_contents($this->copy(self::PART), self::LIVE);
            self::assertNull($target->witness($input, ['ok' => true, 'file' => self::FILE, 'staging' => self::PART,
                'partial' => 'draft', 'sha256' => hash('sha256', self::LIVE)], [self::PART => 'modified']));
            $this->refused();
            return;
        }
        $step = $this->begin($input, $scoped);
        $bytes = match ($case) {
            'append' => 'old' . self::LIVE,
            'bad-prefix' => 'other' . self::LIVE,
            'bad-suffix' => 'old' . self::LIVE . '!',
            'wrong-content' => 'different',
            'reset' => self::SOURCE,
            default => self::LIVE,
        };
        file_put_contents($this->copy(self::PART), $bytes);
        $out = ['ok' => true, 'file' => self::FILE, 'staging' => self::PART, 'partial' => 'draft', 'sha256' => hash('sha256', $bytes)];
        match ($case) {
            'hash' => $out['sha256'] = str_repeat('0', 64),
            'file' => $out['file'] = 'other.php',
            'verified' => $out['verified'] = null,
            'false-only' => $out['verified'] = false,
            'typed', 'staged', 'phase', 'limit', 'untyped' => $out += [
                'staged' => $case === 'staged' ? null : true,
                'phase' => $case === 'phase' ? 'finish' : $mode,
                'max_inline_bytes' => $case === 'limit' ? (string) ImplementHandler::MAX_INLINE_BYTES : ImplementHandler::MAX_INLINE_BYTES,
            ] + ($case === 'untyped' ? [] : ['verified' => false]),
            'collateral' => file_put_contents($this->copy('other.txt'), 'hidden'),
            default => null,
        };
        if ($case === 'noisy' || $case === 'crash') {
            $step->complete(new TrialRun(
                $case === 'crash' ? 137 : 0,
                $out,
                ($case === 'noisy' ? "noise\n" : '') . json_encode($out, JSON_UNESCAPED_SLASHES) . "\n",
                '',
                TrialWriteBoundary::PLUGIN_BOUNDS,
                $this->ws->diff()
            ));
        } elseif ($case !== 'pending') {
            $this->complete($step, $out, $case === 'exit' ? 1 : 0);
        }
        if ($case === 'collateral') {
            unlink($this->copy('other.txt'));
        }
        if ($case === 'linked-marker') {
            rename($this->record(), $this->record() . '.old');
            symlink($this->record() . '.old', $this->record());
        }
        match ($case) {
            'bad-marker' => file_put_contents($this->record(), '{}'),
            'manifest' => file_put_contents($this->ws->baseDirectory() . '/manifest.json', "\n", FILE_APPEND),
            'scope' => unlink($this->ws->baseDirectory() . '/authoring.json'),
            'changed' => file_put_contents($this->copy(self::PART), 'changed'),
            default => null,
        };
        if (str_starts_with($case, 'marker-')) {
            $this->damageRecord($case);
        }
        if ($case === 'replay') {
            $copy = $this->ws;
            $this->ws = TrialWorkspace::materialize($this->root, 'w3333444455556666', dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
            TrialWriteBoundary::trialBinds($this->ws, self::PATHS);
            copy($copy->baseDirectory() . '/staging-attribution.json', $this->record());
            file_put_contents($this->copy(self::PART), $bytes);
        }
        if (!in_array($case, ['start', 'append', 'amend', 'reset', 'whole-copy', 'typed', 'false-only'], true)) {
            $this->refused();
            return;
        }
        self::assertStringNotContainsString($bytes, (string) file_get_contents($this->record()));
        self::assertTrue($this->promote()['ok']);
        self::assertSame($bytes, file_get_contents($this->root . '/' . self::PART));
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/' . self::FILE));
    }

    /** @return iterable<string, array{string}> */
    public static function cleanups(): iterable
    {
        foreach (['finish', 'inline', 'normalized', 'legacy', 'legacy-normalized', 'identical', 'compound',
            'no-inline-proof', 'explicit-null', 'wrong-before', 'wrong-after', 'wrong-part', 'wrong-action', 'schema',
            'extra-key', 'false-deletion', 'bad-class', 'boolean', 'empty', 'unverified', 'exit', 'failed', 'side-effect',
            'reappeared', 'reappeared-link', 'mutated', 'target-moved', 'wrong-selector', 'missing-deletion'] as $case) {
            yield $case => [$case];
        }
    }

    /** @return array<string, mixed> */
    private static function landing(string $source, string $php, bool $inline): array
    {
        return [
            'ok' => true, 'file' => self::FILE, 'class' => 'App\\Plugins\\Owned\\Probe',
            'verified' => 'syntax, strict_types, class, namespace',
            'staging_cleanup' => [
                'schema' => 'milpa.staging-cleanup/v1', 'action' => $inline ? 'replaced' : 'consumed',
                'staging' => self::PART, 'before_sha256' => hash('sha256', $source),
                'landed_sha256' => hash('sha256', $php), 'deleted' => true,
            ],
        ];
    }

    #[DataProvider('cleanups')]
    public function testCleanupsRequireAnExactWitnessAndStayBoundThroughLaterSteps(string $case): void
    {
        $inline = in_array($case, ['inline', 'no-inline-proof', 'wrong-selector'], true);
        $php = in_array($case, ['identical', 'target-moved'], true) ? self::SOURCE : self::LIVE;
        $prior = $inline ? 'unrelated partial' : (in_array($case, ['normalized', 'legacy-normalized'], true) ? rtrim($php) : $php);
        $this->open($prior);
        $args = $inline ? ['content' => $php] : ['mode' => 'finish'];
        if ($case === 'wrong-selector') {
            $args['replace_staging_sha256'] = hash('sha256', 'different');
        }
        $step = $this->begin(self::INPUT + $args);
        $out = self::landing($prior, $php, $inline);
        if ($case !== 'missing-deletion') {
            unlink($this->copy(self::PART));
        }
        file_put_contents($this->copy(self::FILE), $php);
        if (in_array($case, ['legacy', 'legacy-normalized', 'no-inline-proof'], true)) {
            unset($out['staging_cleanup']);
        }
        self::alter($out, $case);
        if ($case === 'side-effect') {
            file_put_contents($this->copy('hidden'), 'collateral');
        }
        $this->complete($step, $out, $case === 'exit' ? 2 : 0);
        $this->laterChanges($case);

        if ($case === 'target-moved') {
            file_put_contents($this->root . '/' . self::FILE, 'a later edit');
            $this->refused(false);
            self::assertSame('a later edit', file_get_contents($this->root . '/' . self::FILE));
        } elseif (in_array($case, ['finish', 'inline', 'normalized', 'identical', 'compound'], true)
            || ($case === 'legacy' && !class_exists(VerifiedStagingLanding::class))) {
            $this->accepted($php, $prior);
            return;
        } else {
            $this->refused();
        }
        self::assertSame($prior, file_get_contents($this->root . '/' . self::PART));
    }

    /**
     * Independent oracle for the staging gate. Contents and human approval
     * are separate checks. Each action gets a fresh, identical trial.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function transitions(): iterable
    {
        $draft = ['append', 'amend', 'finish', 'reset', ...(TrialStagingState::supportsDiscard() ? ['discard'] : [])];
        $table = [
            'active_composable' => $draft,
            'active_composable after reset' => [...$draft, 'start'],
            'active_standalone_part' => [...$draft, 'sandbox:promote'],
            'active_standalone_part after reset' => [...$draft, 'start', 'sandbox:promote'],
            'clean_ready' => ['edit', 'implement', 'start', 'reset', 'sandbox:promote'],
            'cleaned' => ['sandbox:promote'],
            'pending_corrupt' => [],
        ];
        foreach ($table as $state => $actions) {
            foreach (['edit', 'implement', 'start', 'append', 'amend', 'finish', 'reset', 'discard', 'sandbox:promote', 'sandbox:discard'] as $action) {
                yield $state . ' ' . $action => [$state, $action, in_array($action, [...$actions, 'sandbox:discard'], true)];
            }
            yield $state . ' make test' => [$state, 'make test', $state !== 'pending_corrupt'];
            yield $state . ' make preview' => [$state, 'make preview', $state !== 'pending_corrupt'];
            yield $state . ' make unresolved' => [$state, 'make unresolved', $state === 'clean_ready'];
        }
    }

    private function prepareState(string $state): void
    {
        $this->open();
        if ($state === 'clean_ready') {
            file_put_contents($this->copy(self::FILE), self::LIVE);
            return;
        }
        $step = $this->begin(self::INPUT + ['mode' => 'start', 'content' => self::LIVE]);
        file_put_contents($this->copy(self::PART), self::LIVE);
        if ($state === 'pending_corrupt') {
            return;
        }
        $this->complete($step, ['ok' => true, 'partial' => 'draft', 'staging' => self::PART,
            'file' => self::FILE, 'sha256' => hash('sha256', self::LIVE)]);
        if (str_ends_with($state, ' after reset')) {
            $reset = $this->begin(self::INPUT + ['mode' => 'reset']);
            file_put_contents($this->copy(self::PART), self::SOURCE);
            $this->complete($reset, ['ok' => true, 'partial' => 'draft', 'staging' => self::PART,
                'file' => self::FILE, 'sha256' => hash('sha256', self::SOURCE)]);
        }
        if (str_starts_with($state, 'active_composable')) {
            file_put_contents($this->copy('tests/Plugins/Owned/ProbeTest.php'), '<?php');
        }
        if ($state === 'cleaned') {
            $finish = $this->begin(self::INPUT + ['mode' => 'finish']);
            unlink($this->copy(self::PART));
            file_put_contents($this->copy(self::FILE), self::LIVE);
            $this->complete($finish, self::landing(self::LIVE, self::LIVE, false));
        }
    }

    #[DataProvider('transitions')]
    public function testProjectedTransitionsAgreeWithRealGuards(string $state, string $action, bool $allowed): void
    {
        $this->prepareState($state);
        $draft = str_ends_with($state, ' after reset') ? self::SOURCE : self::LIVE;
        $state = explode(' ', $state)[0];
        $diff = $this->ws->diff();
        $projection = TrialPromotionStagingGuard::state($this->ws, $diff)->project();
        self::assertSame($state, $projection['staging_state']);
        $actions = [];
        foreach ($projection['allowed_next'] as $row) {
            self::assertSame(['tool', 'args'], array_keys($row));
            self::assertSame($this->ws->id, $row['args']['workspace']);
            $key = $row['args']['mode'] ?? $row['tool'];
            self::assertArrayNotHasKey($key, $actions);
            $actions[$key] = $row;
        }
        // A concrete plan may be independent. The projection never grants an unrestricted make.
        $make = str_starts_with($action, 'make ');
        if ($make) {
            self::assertArrayNotHasKey('make', $actions);
        } else {
            self::assertSame($allowed, isset($actions[$action]), 'wrong public action set');
        }
        self::assertSame(isset($actions['sandbox:promote']), isset($projection['to_apply']));
        if (isset($actions['sandbox:promote'])) {
            self::assertSame($diff, $projection['diff'] ?? null);
            self::assertSame(['workspace' => $this->ws->id], $actions['sandbox:promote']['args']);
        }
        $args = $actions[$action]['args'] ?? ['workspace' => $this->ws->id];
        if ($action === 'sandbox:discard') {
            $op = (new TrialOperations(new DIContainer(), root: $this->root, bootProbe: null))->operations()[2];
            self::assertIsCallable($op->handler);
            self::assertTrue(($op->handler)($args)['ok']);
            self::assertDirectoryDoesNotExist($this->ws->copy);
            return;
        }
        if ($action === 'sandbox:promote') {
            $promotion = $this->promote();
            self::assertSame($allowed, $promotion['ok'], (string) json_encode($promotion));
            if (!$allowed) {
                self::assertSame($projection['allowed_next'], $promotion['allowed_next']);
                self::assertSame($state, $promotion['staging_state']);
                self::assertSame($diff, $this->ws->diff());
            }
            return;
        }
        if ($action === 'amend' && $allowed) {
            self::assertSame(hash('sha256', $draft), $args['expected_sha256']);
        }
        $tool = $make ? 'make' : ($action === 'edit' ? 'edit' : 'implement');
        $input = $make ? ['plugin' => 'Owned'] : TrialRouter::stripWorkspace($args) + self::INPUT;
        $input += match ($action) {
            'make test' => ['what' => 'test', 'name' => 'NewTest'],
            'make preview' => ['what' => 'unknown', 'name' => 'Probe', 'dry_run' => true],
            'make unresolved' => ['what' => 'unknown', 'name' => 'Probe'],
            'implement' => ['content' => self::SOURCE],
            'edit' => ['edits' => [['find' => 'Probe', 'replace' => 'Probe']]],
            'amend' => ['mode' => 'amend', 'expected_sha256' => hash('sha256', self::LIVE),
                'edits' => [['find' => 'final ', 'replace' => '']]],
            'finish', 'reset', 'discard' => ['mode' => $action],
            default => ['mode' => $action, 'content' => 'one section'],
        };
        $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $this->ws->copy, $tool, $input);
        $before = $this->ws->hostFile('staging-attribution.json')->read();
        try {
            TrialStagingAttribution::begin($this->ws, $attempt, self::PATHS);
            self::assertTrue($allowed, 'the host admitted an unannounced transition');
        } catch (TrialStagingRefusal $refusal) {
            self::assertFalse($allowed, $refusal->getMessage());
            self::assertSame($projection, $refusal->state->project());
            self::assertSame($before, $this->ws->hostFile('staging-attribution.json')->read());
            self::assertSame($diff, $this->ws->diff());
        }
    }

    public function testEachDraftHasOnlyItsOwnHashAndACleanedPairCannotReopenInAMixedTrial(): void
    {
        $this->prepareState('active_standalone_part');
        $file = 'src/Plugins/Owned/Next.php';
        $source = str_replace('Probe', 'Next', self::SOURCE);
        $live = str_replace('Probe', 'Next', self::LIVE);
        file_put_contents($this->copy($file), $source);
        $step = $this->begin(['class' => 'Next', 'mode' => 'start', 'content' => $live] + self::INPUT);
        file_put_contents($this->copy($file . '.milpa-part'), $live);
        $this->complete($step, ['ok' => true, 'file' => $file, 'staging' => $file . '.milpa-part',
            'partial' => 'draft', 'sha256' => hash('sha256', $live)]);
        $projection = TrialPromotionStagingGuard::state($this->ws, $this->ws->diff())->project();
        self::assertSame('active_composable', $projection['staging_state']);
        self::assertArrayNotHasKey('to_apply', $projection);
        $actions = array_column($projection['allowed_next'], 'args');
        self::assertCount(TrialStagingState::supportsDiscard() ? 11 : 9, $actions);
        self::assertSame([hash('sha256', self::LIVE), hash('sha256', $live)], array_column($actions, 'expected_sha256'));
        self::assertSame(['App\\Plugins\\Owned\\Probe', 'App\\Plugins\\Owned\\Next'], array_slice(array_column($actions, 'class'), 0, 2));
        $finish = $this->begin(self::INPUT + ['mode' => 'finish']);
        unlink($this->copy(self::PART));
        file_put_contents($this->copy(self::FILE), self::LIVE);
        $this->complete($finish, self::landing(self::LIVE, self::LIVE, false));
        $receipt = file_get_contents($this->record());
        try {
            $this->begin(self::INPUT + ['mode' => 'reset']);
            self::fail('The first draft is already cleaned.');
        } catch (TrialStagingRefusal $refusal) {
            self::assertSame($receipt, file_get_contents($this->record()));
            $actions = $refusal->state->feedback()['allowed_next'];
            self::assertSame(['App\\Plugins\\Owned\\Next'], array_unique(array_column(array_column($actions, 'args'), 'class')));
            self::assertSame([hash('sha256', $live)], array_column(array_column($actions, 'args'), 'expected_sha256'));
        }
        $this->begin(['class' => 'Next', 'mode' => 'finish'] + self::INPUT);
    }

    public function testAnUnattributedSiblingCannotAcquireAReceiptByStartingOver(): void
    {
        $this->open();
        file_put_contents($this->copy(self::PART), self::LIVE);
        try {
            $this->begin(self::INPUT + ['mode' => 'reset']);
            self::fail('A fabricated sibling is corrupt before the child starts.');
        } catch (TrialStagingRefusal $refusal) {
            self::assertSame('pending_corrupt', $refusal->state->name);
            self::assertSame(['sandbox:discard'], array_column($refusal->state->feedback()['allowed_next'], 'tool'));
            self::assertFileDoesNotExist($this->record());
            self::assertSame(self::LIVE, file_get_contents($this->copy(self::PART)));
        }
    }

    public function testAnotherTargetRemainsWritableButAnAmbiguousSelectorOrStaleHashCannotChangeTheRecord(): void
    {
        $this->prepareState('active_composable');
        $entry = $this->ws->hostFile('staging-attribution.json')->read();
        file_put_contents($this->copy('tests/Plugins/Owned/Probe.php'), '<?php');
        foreach (['Probe' => 'ambiguous', 'App\\Plugins\\Owned\\Probe' => 'wrong hash'] as $class => $case) {
            $args = ['class' => $class, 'mode' => 'amend', 'expected_sha256' => str_repeat('0', 64)] + self::INPUT;
            $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $this->ws->copy, 'implement', $args);
            try {
                TrialStagingAttribution::begin($this->ws, $attempt, self::PATHS);
                self::fail($case);
            } catch (TrialStagingRefusal) {
                self::assertSame($entry, $this->ws->hostFile('staging-attribution.json')->read());
            }
        }
        $other = $this->begin(['class' => 'ProbeTest'] + self::INPUT, operation: 'edit');
        $this->complete($other, ['ok' => true]);
        self::assertNotNull(TrialStagingAttribution::read($this->ws));
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool}> */
    public static function afterLanding(): iterable
    {
        foreach ([false, true] as $scoped) {
            $scope = $scoped ? 'plugin' : 'whole copy';
            yield 'O5 edit ' . $scope => ['edit', ['edits' => [['find' => 'final ', 'replace' => '']]], $scoped];
            yield 'O8 reset ' . $scope => ['implement', ['mode' => 'reset'], $scoped];
            yield 'replace ' . $scope => ['implement', ['content' => self::LIVE], $scoped];
            yield 'qualified ' . $scope => ['edit', ['class' => ' \\App\\Plugins\\Owned\\Probe '], $scoped];
            yield 'reopen ' . $scope => ['implement', ['mode' => 'start', 'content' => self::SOURCE], $scoped];
        }
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('afterLanding')]
    public function testASecondWriteCannotSpendTheProofOfLanding(string $tool, array $args, bool $scoped): void
    {
        $this->open(self::LIVE, $scoped);
        $pending = $this->begin(self::INPUT + ['mode' => 'finish'], $scoped);
        unlink($this->copy(self::PART));
        file_put_contents($this->copy(self::FILE), self::LIVE);
        $this->complete($pending, self::landing(self::LIVE, self::LIVE, false));
        $record = file_get_contents($this->record());
        $before = $this->ws->diff();
        $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $this->ws->copy, $tool, $args + self::INPUT);
        try {
            TrialStagingAttribution::begin($this->ws, $attempt, $scoped ? self::PATHS : null);
            self::fail('A cleaned pair must be refused before writing pending.');
        } catch (\RuntimeException $error) {
            foreach (['cleaned', 'approval', 'workspace=new'] as $word) {
                self::assertStringContainsString($word, $error->getMessage());
            }
        }
        self::assertSame($before, $this->ws->diff());
        self::assertSame($record, file_get_contents($this->record()));
        self::assertFileDoesNotExist($this->copy(self::PART));
        self::assertSame(self::LIVE, file_get_contents($this->copy(self::FILE)));
        $this->accepted(self::LIVE, self::LIVE);
    }

    public function testAMixedActiveTrialGetsTheHashButDamagedEvidenceHasNoInPlaceCure(): void
    {
        $this->open();
        $step = $this->begin(self::INPUT + ['mode' => 'start', 'content' => self::LIVE]);
        file_put_contents($this->copy(self::PART), self::LIVE);
        $hash = hash('sha256', self::LIVE);
        $this->complete($step, ['ok' => true, 'partial' => 'draft', 'staging' => self::PART, 'file' => self::FILE, 'sha256' => $hash]);
        file_put_contents($this->copy('other.txt'), 'other');
        $active = $this->promote();
        self::assertFalse($active['ok']);
        foreach (['mode=amend', 'expected_sha256=' . $hash, 'mode=finish', 'same workspace'] as $hint) {
            self::assertStringContainsString($hint, $active['error']);
        }
        $this->begin([], operation: 'test');
        $this->refused();
        file_put_contents($this->record(), 'not JSON');
        $this->refused();
        self::assertSame(self::LIVE, file_get_contents($this->copy(self::PART)));
    }

    /** @param array<string, mixed> $out */
    private static function alter(array &$out, string $case): void
    {
        match ($case) {
            'explicit-null' => $out['staging_cleanup'] = null,
            'wrong-before' => $out['staging_cleanup']['before_sha256'] = hash('sha256', 'other'),
            'wrong-after' => $out['staging_cleanup']['landed_sha256'] = hash('sha256', 'other'),
            'wrong-part' => $out['staging_cleanup']['staging'] = 'other.php.milpa-part',
            'wrong-action' => $out['staging_cleanup']['action'] = 'replaced',
            'schema' => $out['staging_cleanup']['schema'] = 'milpa.staging-cleanup/v0',
            'extra-key' => $out['staging_cleanup']['unverified'] = true,
            'false-deletion' => $out['staging_cleanup']['deleted'] = false,
            'bad-class' => $out['class'] = 'Other\\Probe',
            'boolean' => $out['verified'] = true,
            'empty' => $out['verified'] = '',
            'unverified' => $out['verified'] = 'unrelated claim',
            'failed' => $out['ok'] = false,
            default => null,
        };
    }

    private function laterChanges(string $case): void
    {
        if ($case === 'compound') {
            $test = $this->begin([], operation: 'test');
            file_put_contents($this->copy('tests/Plugins/Owned/ProbeTest.php'), '<?php');
            $this->complete($test, ['ok' => true]);
        }
        match ($case) {
            'side-effect' => unlink($this->copy('hidden')),
            'reappeared' => file_put_contents($this->copy(self::PART), self::LIVE),
            'reappeared-link' => symlink('missing', $this->copy(self::PART)),
            'mutated' => file_put_contents($this->copy(self::FILE), 'changed after cleanup'),
            default => null,
        };
    }

    private function accepted(string $php, string $prior): void
    {
        $diff = $this->ws->diff();
        $result = $this->promote();
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame($php, file_get_contents($this->root . '/' . self::FILE));
        self::assertFileDoesNotExist($this->root . '/' . self::PART);
        self::assertFalse(is_link($this->root . '/' . self::PART));
        self::assertSame($diff, json_decode((string) file_get_contents($this->ws->baseDirectory() . '/promoted.json'), true));
        self::assertTrue(TrialWorkspace::undo($this->root, $this->ws->id)['ok']);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/' . self::FILE));
        self::assertSame($prior, file_get_contents($this->root . '/' . self::PART));
    }

    public function testAHostSiblingThatAppearsAfterTheTrialBlocksTheLandingWithoutTouchingEitherFile(): void
    {
        $this->open();
        file_put_contents($this->copy(self::FILE), self::LIVE);
        file_put_contents($this->root . '/' . self::PART, 'other proposal');
        $this->refused(false);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/' . self::FILE));
        self::assertSame('other proposal', file_get_contents($this->root . '/' . self::PART));
    }

    public function testAnUnrelatedUntouchedPluginIsNeverSweptOrUsedToVetoTheProposal(): void
    {
        $other = $this->root . '/src/Plugins/Other';
        mkdir($other);
        file_put_contents($other . '/Probe.php.milpa-part', 'other plugin');
        $this->open();
        file_put_contents($this->copy(self::FILE), self::LIVE);
        self::assertTrue($this->promote()['ok']);
        self::assertSame('other plugin', file_get_contents($other . '/Probe.php.milpa-part'));
    }

    private function damageRecord(string $case): void
    {
        $record = json_decode((string) file_get_contents($this->record()), true, flags: JSON_THROW_ON_ERROR);
        unset($record['sha256']);
        $entry = &$record['entries'][self::PART];
        match ($case) {
            'marker-attempt' => $entry['attempt_id'] = '',
            'marker-digest' => $entry['arguments_digest'] = 'not a digest',
            'marker-before' => $entry['before_sha256'] = false,
            'marker-mode' => $entry['mode'] = 'finish',
            'marker-class' => $entry['class'] = 'App\\Plugins\\Owned\\Other',
            'marker-extra' => $entry['extra'] = 'ignored?',
            default => self::fail('Unknown damage fixture.'),
        };
        $record['sha256'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        file_put_contents($this->record(), json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    public function testIndependentVerifiedCleanupsCanTravelTogetherAndUndoRestoresBoth(): void
    {
        $other = str_replace('Probe', 'Second', self::FILE);
        $php = str_replace('Probe', 'Second', self::LIVE);
        file_put_contents($this->root . '/' . $other, $php);
        file_put_contents($this->root . '/' . $other . '.milpa-part', $php);
        $this->open(self::LIVE);
        foreach (['Probe' => self::LIVE, 'Second' => $php] as $class => $live) {
            $step = $this->begin(['mode' => 'finish', 'class' => $class] + self::INPUT);
            $file = str_replace('Probe', $class, self::FILE);
            $output = self::landing($live, $live, false);
            $output['file'] = $file;
            $output['class'] = 'App\\Plugins\\Owned\\' . $class;
            $output['staging_cleanup']['staging'] = $file . '.milpa-part';
            unlink($this->copy($file . '.milpa-part'));
            file_put_contents($this->copy($file), $live);
            $this->complete($step, $output);
        }
        self::assertCount(3, $this->ws->diff());
        $result = $this->promote();
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertFileDoesNotExist($this->root . '/' . self::PART);
        self::assertFileDoesNotExist($this->root . '/' . $other . '.milpa-part');
        self::assertTrue(TrialWorkspace::undo($this->root, $this->ws->id)['ok']);
        self::assertSame(self::LIVE, file_get_contents($this->root . '/' . self::PART));
        self::assertSame($php, file_get_contents($this->root . '/' . $other . '.milpa-part'));
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/' . self::FILE));
    }

    public function testQualifiedTestClassesKeepTheirOwnTreeAndNamespace(): void
    {
        $file = 'tests/Plugins/Owned/Cases/NestedProbe.php';
        mkdir(dirname($this->root . '/' . $file));
        file_put_contents($this->root . '/' . $file, '<?php');
        $this->open();
        $args = [
            'class' => 'App\\Tests\\Plugins\\Owned\\Cases\\NestedProbe',
            'mode' => 'start',
            'content' => 'draft',
        ] + self::INPUT;
        $step = $this->begin($args);
        $part = $file . '.milpa-part';
        file_put_contents($this->copy($part), 'draft');
        $this->complete($step, ['ok' => true, 'file' => $file, 'staging' => $part, 'partial' => 'started',
            'sha256' => hash('sha256', 'draft')]);
        $result = $this->promote();
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame('draft', file_get_contents($this->root . '/' . $part));
        self::assertSame('<?php', file_get_contents($this->root . '/' . $file));
        self::assertFileDoesNotExist($this->root . '/' . self::PART);
    }

    public function testDiscardOfTrialCreatedDraftReturnsToCleanReadyAndUnblocksAnotherClassAndPromote(): void
    {
        $otherFile = 'src/Plugins/Owned/PanelDataProvider.php';
        $otherSource = "<?php\nnamespace App\\Plugins\\Owned;\nclass PanelDataProvider {}\n";
        $otherLive = "<?php\nnamespace App\\Plugins\\Owned;\nfinal class PanelDataProvider { public function rows(): array { return []; } }\n";
        file_put_contents($this->root . '/' . $otherFile, $otherSource);
        $this->open();

        // Start a trial-created draft on Probe alongside another file change (active_composable).
        $start = $this->begin(self::INPUT + ['mode' => 'start', 'content' => '<?php // broken draft']);
        file_put_contents($this->copy(self::PART), '<?php // broken draft');
        $this->complete($start, [
            'ok' => true, 'file' => self::FILE, 'staging' => self::PART,
            'partial' => 'draft', 'sha256' => hash('sha256', '<?php // broken draft'),
        ]);
        file_put_contents($this->copy('tests/Plugins/Owned/ProbeTest.php'), "<?php // test\n");
        self::assertSame('active_composable', TrialPromotionStagingGuard::state($this->ws, $this->ws->diff())->name);
        self::assertFalse($this->promote()['ok'], 'active composable draft must block promotion before discard');

        // Discard the trial-created draft via mode=discard.
        $discard = $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: true);
        unlink($this->copy(self::PART));
        $this->complete($discard, [
            'ok' => true,
            'file' => self::FILE,
            'staging' => self::PART,
            'staged' => false,
            'discarded' => true,
            'verified' => false,
            'phase' => 'discard',
        ]);

        self::assertSame([], TrialStagingAttribution::read($this->ws), 'trial-created entry is removed on discard');
        $state = TrialPromotionStagingGuard::state($this->ws, $this->ws->diff(), discardSupported: true);
        self::assertSame('clean_ready', $state->name);
        self::assertTrue($state->promotable());
        self::assertArrayNotHasKey(self::PART, $this->ws->diff());

        // Now authoring another class (PanelDataProvider) in the SAME workspace succeeds cleanly.
        $otherAttempt = new TrialInputAttempt(
            bin2hex(random_bytes(16)),
            $this->root,
            $this->ws->copy,
            'implement',
            ['plugin' => 'Owned', 'class' => 'PanelDataProvider', 'content' => $otherLive],
        );
        self::assertNull(TrialStagingAttribution::begin($this->ws, $otherAttempt, self::PATHS, discardSupported: true));
        file_put_contents($this->copy($otherFile), $otherLive);

        // And sandbox:promote succeeds, landing PanelDataProvider + ProbeTest while leaving Probe untouched and zero .milpa-part!
        $promoted = $this->promote();
        self::assertTrue($promoted['ok'], (string) json_encode($promoted));
        self::assertSame($otherLive, file_get_contents($this->root . '/' . $otherFile));
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/' . self::FILE));
        self::assertFileDoesNotExist($this->root . '/' . self::PART);
    }

    public function testDiscardOfHostOwnedPartRecordsCleanedAttributionAndPromotesDeletionSafely(): void
    {
        $hostDraft = '<?php // pre-existing host draft';
        $this->open($hostDraft);

        // Host-owned .milpa-part exists before trial: mode=discard is admitted when supported.
        $discard = $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: true);
        unlink($this->copy(self::PART));
        $this->complete($discard, [
            'ok' => true,
            'file' => self::FILE,
            'staging' => self::PART,
            'staged' => false,
            'discarded' => true,
            'verified' => false,
            'phase' => 'discard',
            'before_sha256' => hash('sha256', $hostDraft),
        ]);

        $entries = TrialStagingAttribution::read($this->ws);
        self::assertIsArray($entries);
        self::assertSame('cleaned', $entries[self::PART]['state'] ?? null);
        self::assertSame('discard', $entries[self::PART]['mode'] ?? null);
        self::assertArrayHasKey('staging_sha256', $entries[self::PART]);
        self::assertNull($entries[self::PART]['staging_sha256']);
        self::assertSame(hash('sha256', self::SOURCE), $entries[self::PART]['landed_sha256'] ?? null);

        $state = TrialPromotionStagingGuard::state($this->ws, $this->ws->diff(), discardSupported: true);
        self::assertSame('cleaned', $state->name);
        self::assertTrue($state->promotable());
        self::assertStringStartsWith('This staged draft was discarded and cleaned.', $state->project()['note']);
        self::assertStringNotContainsString('This pair is verified and cleaned.', $state->project()['note']);

        // Promotion removes host-owned .milpa-part cleanly while leaving live PHP intact; undo restores it.
        $this->accepted(self::SOURCE, $hostDraft);
    }

    public function testDiscardCapabilityGateControlsProjectionAndWriteAdmission(): void
    {
        // Active draft state: discardSupported=false omits mode=discard and refuses it; true advertises and admits it.
        $this->prepareState('active_standalone_part');
        $diff = $this->ws->diff();
        $unsupported = TrialPromotionStagingGuard::state($this->ws, $diff, discardSupported: false)->project();
        self::assertSame(['amend', 'append', 'finish', 'reset'], array_column(array_column($unsupported['allowed_next'], 'args'), 'mode'));
        self::assertStringNotContainsString('mode=discard', $unsupported['note']);
        self::assertStringContainsString('mode=reset restores the draft from live PHP.', $unsupported['note']);
        try {
            $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: false);
            self::fail('mode=discard must be refused when the installed producer does not support it');
        } catch (TrialStagingRefusal $refusal) {
            self::assertSame($unsupported, $refusal->state->project());
        }

        $supported = TrialPromotionStagingGuard::state($this->ws, $diff, discardSupported: true)->project();
        self::assertSame(['amend', 'append', 'finish', 'reset', 'discard'], array_column(array_column($supported['allowed_next'], 'args'), 'mode'));
        self::assertStringContainsString('mode=discard removes the unfinished draft so this workspace can author another file or promote.', $supported['note']);
        $pending = $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: true);
        $this->complete($pending, ['ok' => false, 'error' => 'aborted'], exit: 1);

        // Host-owned .milpa-part baseInput: discardSupported=false refuses mode=discard; true admits it.
        $this->open('<?php // host draft');
        try {
            $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: false);
            self::fail('mode=discard on host-owned draft must be refused when producer lacks discard');
        } catch (TrialStagingRefusal $refusal) {
            self::assertNotContains('discard', array_column(array_column($refusal->state->feedback()['allowed_next'], 'args'), 'mode'));
        }
        $hostPending = $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: true);
        self::assertNotNull($hostPending->step);
        unlink($this->root . '/' . self::PART);

        // Verified finish cleanup preserves the "This pair is verified and cleaned." phrasing.
        $this->prepareState('cleaned');
        $cleanedNote = TrialPromotionStagingGuard::state($this->ws, $this->ws->diff(), discardSupported: true)->project()['note'];
        self::assertStringStartsWith('This pair is verified and cleaned.', $cleanedNote);
    }

    public function testDiscardOfOneDraftInTwoDraftTrialKeepsTheOtherDraftProtected(): void
    {
        $otherFile = 'src/Plugins/Owned/Next.php';
        file_put_contents($this->root . '/' . $otherFile, str_replace('Probe', 'Next', self::SOURCE));
        $this->open();

        foreach ([['Probe', self::FILE, self::PART, '<?php // first'], ['Next', $otherFile, $otherFile . '.milpa-part', '<?php // second']] as [$class, $file, $part, $draft]) {
            $step = $this->begin(['class' => $class, 'mode' => 'start', 'content' => $draft] + self::INPUT);
            file_put_contents($this->copy($part), $draft);
            $this->complete($step, ['ok' => true, 'file' => $file, 'staging' => $part, 'partial' => 'draft', 'sha256' => hash('sha256', $draft)]);
        }
        self::assertSame('active_composable', TrialPromotionStagingGuard::state($this->ws, $this->ws->diff())->name);

        // Discard Probe only: Next remains an active standalone part.
        $discard = $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: true);
        unlink($this->copy(self::PART));
        $this->complete($discard, ['ok' => true, 'file' => self::FILE, 'staging' => self::PART, 'staged' => false, 'discarded' => true, 'phase' => 'discard']);

        $entries = TrialStagingAttribution::read($this->ws);
        self::assertIsArray($entries);
        self::assertSame([$otherFile . '.milpa-part'], array_keys($entries));
        self::assertSame('active_standalone_part', TrialPromotionStagingGuard::state($this->ws, $this->ws->diff())->name);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDiscards(): iterable
    {
        foreach (['still-present', 'php-mutated', 'collateral', 'staged-true', 'discarded-false', 'wrong-phase', 'verified-true', 'has-partial', 'wrong-before', 'extra-content'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('invalidDiscards')]
    public function testInvalidOrForgedDiscardClaimsFailClosedAsPendingCorrupt(string $case): void
    {
        $this->open();
        $start = $this->begin(self::INPUT + ['mode' => 'start', 'content' => self::LIVE]);
        file_put_contents($this->copy(self::PART), self::LIVE);
        $this->complete($start, ['ok' => true, 'file' => self::FILE, 'staging' => self::PART, 'partial' => 'draft', 'sha256' => hash('sha256', self::LIVE)]);

        $args = self::INPUT + ['mode' => 'discard'] + ($case === 'extra-content' ? ['content' => 'x'] : []);
        $discard = $this->begin($args, discardSupported: true);
        if ($case !== 'still-present') {
            unlink($this->copy(self::PART));
        }
        if ($case === 'php-mutated') {
            file_put_contents($this->copy(self::FILE), self::LIVE);
        }
        if ($case === 'collateral') {
            file_put_contents($this->copy('hidden.txt'), 'collateral');
        }
        $out = [
            'ok' => true,
            'file' => self::FILE,
            'staging' => self::PART,
            'staged' => $case === 'staged-true',
            'discarded' => $case !== 'discarded-false',
            'phase' => $case === 'wrong-phase' ? 'reset' : 'discard',
        ];
        if ($case === 'verified-true') {
            $out['verified'] = true;
        }
        if ($case === 'has-partial') {
            $out['partial'] = 'still partial';
        }
        if ($case === 'wrong-before') {
            $out['before_sha256'] = str_repeat('0', 64);
        }
        $this->complete($discard, $out);
        if ($case === 'collateral') {
            unlink($this->copy('hidden.txt'));
        }

        $this->refused();
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/' . self::FILE));
    }

    public function testFailedDiscardWithUnchangedCopyKeepsActiveDraftIntact(): void
    {
        $this->open();
        $start = $this->begin(self::INPUT + ['mode' => 'start', 'content' => self::LIVE]);
        file_put_contents($this->copy(self::PART), self::LIVE);
        $this->complete($start, ['ok' => true, 'file' => self::FILE, 'staging' => self::PART, 'partial' => 'draft', 'sha256' => hash('sha256', self::LIVE)]);

        $discard = $this->begin(self::INPUT + ['mode' => 'discard'], discardSupported: true);
        $this->complete($discard, ['ok' => false, 'error' => 'unknown mode'], exit: 1);

        self::assertSame('active_standalone_part', TrialPromotionStagingGuard::state($this->ws, $this->ws->diff())->name);
        self::assertSame(self::LIVE, file_get_contents($this->copy(self::PART)));
    }
}
