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

use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\ApprovedPromotion;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A REHEARSAL NEVER WRITES WHAT GIT KEEPS FOR ITSELF.
 *
 * Git runs commands that its own files name. A trial is confined; the git of whoever keeps the house is not. A
 * promotion that carried `.git/commondir`, one line that reads like nothing, pointed the house's repository at a
 * configuration the trial had planted among ordinary files, and the next `git status` ran the command in it.
 */
final class APromotionNeverCarriesWhatGitKeepsForItselfTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create('Blog');
        $this->git('init -q');
        $this->git('config user.name Someone');
        $this->git('config user.email someone@example.invalid');
        $this->git('add -A');
        $this->git('commit -q -m first');
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    /** @return iterable<string, array{string}> */
    public static function inside(): iterable
    {
        foreach ([
            '.git/commondir', '.git/hooks/pre-commit', '.git/config', '.git/HEAD', '.git/info/attributes', '.GIT/HEAD', '.Git/hooks/post-checkout',
            'packages/x/.git/config', 'packages/x/.git/hooks/pre-commit', 'packages/x/.git',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('inside')]
    public function testItIsRefusedByItsNameAndTheHouseIsLeftAsItWas(string $path): void
    {
        $trial = $this->trial();
        self::write($trial->copy . '/' . $path, "written in a rehearsal\n");
        self::write($trial->copy . '/config/app.php', "<?php return ['promoted' => true];\n");
        $before = self::snapshot($this->root);

        $promoted = $this->promote($trial);

        self::assertFalse($promoted['ok'], (string) json_encode($promoted));
        self::assertStringStartsWith('a trial never carries what git keeps for itself', $promoted['error']);
        self::assertStringContainsString("«{$path}»", $promoted['error']);
        self::assertSame($before, self::snapshot($this->root), 'nothing of the trial landed, the ordinary change included');
    }

    public function testDeletingOneIsRefusedToo(): void
    {
        $trial = $this->trial();
        unlink($trial->copy . '/.git/HEAD');

        self::assertStringContainsString('«.git/HEAD»', $this->promote($trial)['error'] ?? '');
        self::assertFileExists($this->root . '/.git/HEAD');
    }

    public function testAPlantedCommandDoesNotRunOnTheNextGitOfTheHouse(): void
    {
        $ran = $this->root . '/var/the-planted-command-ran';
        $plant = static function (string $house) use ($ran): void {
            exec('cp -r ' . escapeshellarg($house . '/.git') . ' ' . escapeshellarg($house . '/resources-shared'));
            self::write($house . '/resources-shared/config', "[core]\n\trepositoryformatversion = 0\n\tfsmonitor = \"touch '{$ran}'; false\"\n");
            self::write($house . '/.git/commondir', "../resources-shared\n");
        };
        $trial = $this->trial();
        $plant($trial->copy);

        $promoted = $this->promote($trial);
        $this->git('status --short');

        self::assertFileDoesNotExist($ran, 'a rehearsal ran a command outside its confinement');
        self::assertFalse($promoted['ok']);

        // The control: the same files, once they are in the house, do run it. What stopped it is the refusal.
        $plant($this->root);
        $this->git('status --short');
        self::assertFileExists($ran);
    }

    public function testFilesThatOnlyBeginLikeItStillLand(): void
    {
        $trial = $this->trial();
        $ordinary = ['.gitignore', '.gitattributes', '.github/workflows/ci.yml', 'packages/x/.gitignore', 'resources/.gitkeep', 'resources/git/notes.md'];
        foreach ($ordinary as $path) {
            self::write($trial->copy . '/' . $path, "# {$path}\n");
        }

        $promoted = $this->promote($trial);

        self::assertTrue($promoted['ok'], (string) json_encode($promoted));
        foreach ($ordinary as $path) {
            self::assertStringEqualsFile($this->root . '/' . $path, "# {$path}\n");
        }
    }

    public function testATrialThatOnlyAskedGitForItsStatusIsStillPromoted(): void
    {
        // An operation of the app may ask it. Git takes the chance to rewrite its index, which would be refused.
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('this host offers no unprivileged user namespace for bwrap');
        }
        self::write($this->root . '/var/runner.php', <<<'RUNNER'
            <?php
            file_put_contents(__DIR__ . '/config/app.php', "<?php return ['promoted' => true];\n");
            exec('git -C ' . escapeshellarg(__DIR__) . ' status --porcelain 2>&1', $said, $exit);
            echo json_encode(['exit' => $exit, 'said' => $said]), "\n";
            RUNNER);
        $trial = TrialWorkspace::materialize($this->root, 'asks-git', $this->root . '/var/runner.php');

        $run = $runner->run($trial, 'status', []);
        self::assertSame(0, $run->output['exit'] ?? null, $run->stdout . $run->stderr);
        self::assertContains(' M config/app.php', $run->output['said'], 'the control: git did look at the files');
        $promoted = $this->promote($trial);

        self::assertTrue($promoted['ok'], (string) json_encode($promoted));
        self::assertStringEqualsFile($this->root . '/config/app.php', "<?php return ['promoted' => true];\n");
    }

    public function testTheRuleReadsAPathHoweverItIsWritten(): void
    {
        foreach (['.git', '.git/', './.git/HEAD', '.git//HEAD', '.git\\hooks\\pre-commit', 'packages\\x\\.GIT\\config', 'a//.git/b'] as $path) {
            self::assertTrue(SecretFiles::isInsideRepository($path), $path);
        }
        foreach (['', '.gitignore', '.github/workflows/ci.yml', '.gitmodules', 'x.git/HEAD', 'git/HEAD', 'src/.gitkeep', '.githooks/pre-commit'] as $path) {
            self::assertFalse(SecretFiles::isInsideRepository($path), $path);
        }
    }

    private function trial(): TrialWorkspace
    {
        return TrialWorkspace::materialize($this->root, 'git-' . bin2hex(random_bytes(3)), \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
    }

    /** @return array<string, mixed> */
    private function promote(TrialWorkspace $trial): array
    {
        $promote = (new TrialOperations(new DIContainer(), root: $this->root))->operations()[0];

        return ($promote->handler)(['workspace' => $trial->id], null, ApprovedPromotion::of(new ToolContext(principal: 'worker', channel: 'cli', scopes: ['*']), $this->root, $trial->id));
    }

    private function git(string $command): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . $command . ' 2>&1', $said, $exit);
        self::assertSame(0, $exit, "git {$command}: " . implode("\n", $said));
    }

    private static function write(string $path, string $bytes): void
    {
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o777, true);
        }
        file_put_contents($path, $bytes);
    }

    /** @return array<string, string> every file of the house but `var/`, by its digest */
    private static function snapshot(string $root): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var \SplFileInfo $file */
            $relative = substr($file->getPathname(), \strlen($root) + 1);
            if (!str_starts_with($relative, 'var/') && $file->isFile()) {
                $files[$relative] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
