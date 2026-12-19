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
use Milpa\DevTools\Operations\VerifiedStagingLanding;
use Milpa\AppRuntime\Agent\TrialRun;
use Milpa\AppRuntime\Agent\TrialStagingAttribution;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\TrialWriteBoundary;
use Milpa\AppRuntime\Operations\TrialOperations;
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
    private function begin(array $args, bool $scoped = true, string $operation = 'implement'): TrialStagingAttribution
    {
        $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $this->ws->copy, $operation, $args);
        $pending = TrialStagingAttribution::begin($this->ws, $attempt, $scoped ? self::PATHS : null);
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
        return ($op->handler)(['workspace' => $this->ws->id]);
    }

    private function refused(bool $staging = true): void
    {
        $result = $this->promote();
        self::assertFalse($result['ok'], (string) json_encode($result));
        if ($staging) {
            foreach (['.milpa-part', 'mode=reset', 'sandbox:discard', 'sandbox:undo', 'hash', 'permission', 'age'] as $word) {
                self::assertStringContainsString($word, $result['error']);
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
        foreach (['start', 'append', 'amend', 'reset', 'whole-copy', 'pending', 'exit', 'hash', 'verified', 'file', 'collateral', 'changed', 'bad-marker', 'linked-marker', 'manifest', 'scope', 'replay', 'wrong-content', 'bad-prefix', 'bad-suffix', 'wrong-starting-hash', 'wrong-reset', 'noisy', 'crash', 'marker-attempt', 'marker-digest', 'marker-before',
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
        $step = $this->begin(self::INPUT + ['mode' => $mode] + $args, $scoped);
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
        if (!in_array($case, ['start', 'append', 'amend', 'reset', 'whole-copy'], true)) {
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
}
