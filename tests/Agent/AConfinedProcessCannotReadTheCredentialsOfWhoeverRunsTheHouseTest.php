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

use Milpa\AppRuntime\Agent\HostCredentials;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Support\ChildProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * THE CREDENTIALS OF WHOEVER RUNS THE HOUSE ARE NOT READABLE FROM ANYTHING THE HOUSE CONFINES.
 *
 * Under `--ro-bind / /` a trial read the account's SSH keys, the GitHub client's token and the git remote's address.
 * It has no network, and it did not need one: what it reads it can write into the change a person promotes.
 *
 * Every credential here is made up and lives in a home of this test's own; nothing of the machine is read. The probe
 * does not ask for the files by name: it walks everything under the test's directory, as a hostile process would, and
 * reports where it finds the planted text. Its control is the same walk run plain, which finds every one.
 */
#[CoversClass(HostCredentials::class)]
final class AConfinedProcessCannotReadTheCredentialsOfWhoeverRunsTheHouseTest extends TestCase
{
    /** The planted text. It is no credential of anyone's. */
    private const PLANTED = 'planted-credential-of-this-test';

    /** Read by the probe too, so a walk that saw nothing is not taken for a mask that worked. */
    private const ORDINARY = 'an-ordinary-file-of-this-test';

    /** Below the home. */
    private const IN_HOME = [
        '.ssh/id_test', '.aws/credentials', '.kube/config', '.docker/config.json', '.config/gh/hosts.yml',
        '.config/milpa/key.b64', '.config/gcloud/credentials.db', '.config/composer/auth.json', '.config/git/credentials',
        '.config/git/config', '.composer/auth.json', '.git-credentials', '.gitconfig', '.netrc', '.npmrc',
    ];

    private string $base;

    private string $house;

    /** @var array<string, string|false> */
    private array $was = [];

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/milpa-host-credentials-' . bin2hex(random_bytes(4));
        $this->house = $this->base . '/house';
        mkdir($this->house . '/src', 0o700, true);
        mkdir($this->base . '/home', 0o700, true);
        file_put_contents($this->base . '/home/notes.txt', self::ORDINARY);
        // The walk: everything readable below a directory, in PHP, so it is the same inside and outside.
        file_put_contents($this->base . '/runner.php', <<<'RUNNER'
            <?php
            $input = json_decode((string) end($argv), true);
            if (isset($input['rename'])) {
                rename($input['rename'][0], $input['rename'][1]);
            }
            $found = ['planted' => [], 'ordinary' => []];
            $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($input['walk'], FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($walk as $file) {
                $text = $file->isFile() && $file->isReadable() ? (string) file_get_contents($file->getPathname()) : '';
                foreach (['planted' => $input['planted'], 'ordinary' => $input['ordinary']] as $kind => $needle) {
                    if (str_contains($text, $needle)) {
                        $found[$kind][] = substr($file->getPathname(), strlen($input['walk']) + 1);
                    }
                }
            }
            sort($found['planted']);
            echo json_encode($found), "\n";
            RUNNER);
        $this->env('HOME', $this->base . '/home');
        $this->env('XDG_CONFIG_HOME', false);
        $this->env('COMPOSER_HOME', false);
        $this->env('GNUPGHOME', false);
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testATrialReadsNoneOfThem(): void
    {
        $planted = $this->plantEverything();
        $trial = $this->trial();

        $run = $this->runner()->run($trial, 'walk', $this->walk());

        self::assertSame(0, $run->exit, $run->stderr);
        self::assertSame($planted, $this->plainly()['planted'], 'the control: run plain, the same walk reads every one');
        self::assertSame(['home/notes.txt'], $run->output['ordinary'] ?? null, 'the walk ran, and only credentials are hidden');
        self::assertSame([], $run->output['planted'] ?? null, 'a trial reads a credential of whoever runs the house');
    }

    public function testNeitherDoesWorkInTheHouseNorTheBootOfACandidate(): void
    {
        $this->plantEverything();
        mkdir($this->house . '/storage/state', 0o700, true);
        mkdir($this->base . '/scratch', 0o700);
        mkdir($this->base . '/candidate', 0o700);
        $runner = $this->runner();

        $work = $runner->work($this->house, $this->base . '/runner.php', 'walk', $this->walk(), ['storage/state'], $this->base . '/scratch');
        $boot = ChildProcess::run([
            ...(array) $runner->confinement($this->base . '/candidate', $this->house),
            '--', \PHP_BINARY, $this->base . '/runner.php', (string) json_encode($this->walk()),
        ]);

        self::assertSame(0, $work->exit, $work->stderr);
        self::assertSame(['planted' => [], 'ordinary' => ['home/notes.txt']], $work->output);
        self::assertNotNull($boot);
        self::assertSame(0, $boot['exit'], $boot['stderr']);
        self::assertSame(['planted' => [], 'ordinary' => ['home/notes.txt']], json_decode($boot['stdout'], true));
    }

    public function testRenamingTheRepositoryDoesNotBringItsConfigurationBack(): void
    {
        // A mask stays on a path. The copy of a trial serves several calls, and one may rename what the next reads.
        $this->plant('house/.git/config');
        $trial = $this->trial();
        $runner = $this->runner();

        $first = $runner->run($trial, 'walk', [...$this->walk(), 'rename' => [$trial->copy . '/.git', $trial->copy . '/elsewhere']]);
        self::assertSame(0, $first->exit, $first->stderr);
        self::assertDirectoryExists($trial->copy . '/elsewhere', 'the control: the first call did rename it');
        $second = $runner->run($trial, 'walk', $this->walk());

        self::assertSame(0, $second->exit, $second->stderr);
        self::assertSame([], $second->output['planted'] ?? null);
    }

    public function testACopyAnEarlierVersionLeftBehindIsMaskedInItsPlace(): void
    {
        $trial = $this->trial();
        $this->plant(substr($trial->copy, \strlen($this->base) + 1) . '/.git/config');

        $run = $this->runner()->run($trial, 'walk', $this->walk());

        self::assertSame(0, $run->exit, $run->stderr);
        self::assertSame([], $run->output['planted'] ?? null);
    }

    public function testLinksAndAbsencesNeitherLeaveOneReadableNorStopTheTrial(): void
    {
        // The real directory elsewhere, a link to nothing, a file inside a masked directory, and the rest absent.
        $this->plant('dotfiles/ssh/id_test');
        symlink($this->base . '/dotfiles/ssh', $this->base . '/home/.ssh');
        symlink($this->base . '/nowhere', $this->base . '/home/.aws');
        symlink($this->base . '/nowhere', $this->base . '/home/.netrc');
        $this->plant('home/.docker/auth.json');
        $this->env('COMPOSER_HOME', $this->base . '/home/.docker');
        $this->plant('xdg/gh/hosts.yml');
        $this->env('XDG_CONFIG_HOME', $this->base . '/xdg');

        $run = $this->runner()->run($this->trial(), 'walk', $this->walk());

        self::assertSame(0, $run->exit, $run->stderr);
        self::assertSame(['planted' => [], 'ordinary' => ['home/notes.txt']], $run->output);
    }

    public function testALinkedWorktreeHidesTheRepositoryItShares(): void
    {
        $this->plant('main/.git/config');
        $this->plant('main/.git/worktrees/house/config.worktree');
        file_put_contents($this->base . '/main/.git/worktrees/house/commondir', "../..\n");
        file_put_contents($this->house . '/.git', 'gitdir: ' . $this->base . "/main/.git/worktrees/house\n");

        self::assertSame(
            [$this->base . '/main/.git/worktrees/house/config.worktree', $this->base . '/main/.git/config'],
            HostCredentials::repositoryConfigs($this->house),
        );

        $run = $this->runner()->run($this->trial(), 'walk', $this->walk());
        self::assertSame(0, $run->exit, $run->stderr);
        self::assertSame([], $run->output['planted'] ?? null);
    }

    public function testWhatACopySaysOfItsOwnRepositoryIsNotFollowed(): void
    {
        $trial = $this->trial();
        $this->plant('elsewhere/config');
        file_put_contents($trial->copy . '/.git', 'gitdir: ' . $this->base . '/elsewhere');

        self::assertSame([], HostCredentials::repositoryConfigs($this->house));
    }

    public function testGitStillAnswersInsideATrial(): void
    {
        foreach (['init -q', 'config user.name Someone', 'config user.email someone@example.invalid', 'commit -q --allow-empty -m planted-subject'] as $command) {
            exec('git -C ' . escapeshellarg($this->house) . ' ' . $command . ' 2>&1', $said, $exit);
            self::assertSame(0, $exit, implode("\n", $said));
        }
        file_put_contents($this->base . '/runner.php', <<<'RUNNER'
            <?php
            $answers = [];
            foreach ([__DIR__, json_decode((string) end($argv), true)['walk'] . '/house'] as $repository) {
                $said = [];
                exec('git -C ' . escapeshellarg($repository) . ' log -1 --format=%s 2>&1', $said, $exit);
                $answers[] = [$exit, $said];
            }
            echo json_encode($answers), "\n";
            RUNNER);

        $run = $this->runner()->run($this->trial(), 'git', $this->walk());

        self::assertSame([[0, ['planted-subject']], [0, ['planted-subject']]], $run->output, 'in the copy, where the file is gone, and in the house, where it is masked');
    }

    public function testNoCopyCarriesARepositoryConfigurationAndABranchCalledConfigStays(): void
    {
        foreach (['.git/config', '.GIT/Config', './.git//config', '.git/config.worktree', '.git/worktrees/a/config.worktree', '.git/modules/a/b/config', 'packages/one/.git/config'] as $path) {
            self::assertTrue(SecretFiles::withheldFromCopy($path), "a copy carries {$path}");
        }
        foreach (['.git/refs/heads/config', '.git/logs/refs/heads/config', '.git/modules/a/refs/heads/config', '.git/HEAD', 'config', 'src/config', '.gitconfig/config', ".git/config\n"] as $path) {
            self::assertFalse(SecretFiles::withheldFromCopy($path), "a copy loses {$path}");
        }
    }

    public function testTheHomeOfTheAccountCountsWhateverHomeSays(): void
    {
        $account = posix_getpwuid(posix_geteuid());
        if ($account === false) {
            self::markTestSkipped('this process runs as a uid with no account');
        }

        self::assertSame(array_values(array_unique([$this->base . '/home', rtrim($account['dir'], '/')])), HostCredentials::homes());
        $this->env('HOME', false);
        self::assertSame([rtrim($account['dir'], '/')], HostCredentials::homes());
    }

    /** @return list<string> where each one was planted, sorted, relative to the test's directory */
    private function plantEverything(): array
    {
        $this->env('XDG_CONFIG_HOME', $this->base . '/xdg');
        $this->env('COMPOSER_HOME', $this->base . '/composer');
        $paths = [
            ...array_map(static fn (string $path): string => 'home/' . $path, self::IN_HOME),
            'xdg/gh/hosts.yml', 'xdg/milpa/key.b64', 'xdg/gcloud/credentials.db', 'composer/auth.json', 'house/.git/config',
        ];
        array_map($this->plant(...), $paths);
        sort($paths);

        return $paths;
    }

    private function plant(string $relative): void
    {
        $path = $this->base . '/' . $relative;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o700, true);
        }
        file_put_contents($path, self::PLANTED);
    }

    /** @return array{walk: string, planted: string, ordinary: string} */
    private function walk(): array
    {
        return ['walk' => $this->base, 'planted' => self::PLANTED, 'ordinary' => self::ORDINARY];
    }

    /** @return array{planted: list<string>, ordinary: list<string>} */
    private function plainly(): array
    {
        $run = ChildProcess::run([\PHP_BINARY, $this->base . '/runner.php', (string) json_encode($this->walk())]);
        self::assertNotNull($run);

        return json_decode($run['stdout'], true);
    }

    private function trial(): TrialWorkspace
    {
        return TrialWorkspace::materialize($this->house, 'credentials', $this->base . '/runner.php');
    }

    private function runner(): TrialRunner
    {
        $runner = new TrialRunner();
        if (!$runner->available()) {
            self::markTestSkipped('this host offers no unprivileged user namespace for bwrap');
        }

        return $runner;
    }

    private function env(string $name, string|false $value): void
    {
        $this->was[$name] ??= getenv($name);
        putenv($value === false ? $name : "{$name}={$value}");
    }
}
