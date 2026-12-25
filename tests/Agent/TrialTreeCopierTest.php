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

use Milpa\AppRuntime\Agent\TrialTreeCopier;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\AppRuntime\Support\ChildProcess;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Exercise the public copy boundary with real names, permissions, links and special files. */
final class TrialTreeCopierTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-copy-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o700);
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    public function testWithheldInputsAreNeverNeededEvenToEstablishFreshness(): void
    {
        $private = [
            '.env', '.env.local', '.ENV', 'src/.Env.Test', '.milpa/secrets.json', 'auth.json',
            '.git/config', '.git/worktrees/one/config.worktree', 'src/.GiT/config',
            'storage/Tokens.json', 'storage/admin-wire/queue', 'storage/authorizations/pending',
            StandingLedger::PATH, StandingLedger::PATH . StandingLedger::HEAD, ProposalStore::RELATIVE_PATH,
            ...SecretFiles::BEARER_CREDENTIAL_STORES, ...SecretFiles::NON_BEARER_STATE,
        ];
        foreach ($private as $name) {
            self::assertTrue(SecretFiles::withheldFromCopy($name), $name);
            $this->put($name, 0o000);
        }
        $this->put('.env.example');
        $this->put('storage/open.json');
        $this->put('vendor/absent');
        $this->put('var/absent');
        $aliases = [
            '.env', '.ENV', 'storage/Tokens.json', 'storage/admin-wire/queue',
            'src/.GiT/config', 'storage/authorizations/pending', 'var/agent-sessions.jsonl',
        ];
        foreach ($aliases as $index => $name) {
            link($this->root . '/' . $name, $this->root . '/second-' . $index);
            $private[] = 'second-' . $index;
        }

        $trial = $this->copy();
        foreach ([...$private, 'storage/admin-wire', 'storage/authorizations', 'vendor', 'var/absent'] as $name) {
            self::assertFalse(is_link($trial->copy . '/' . $name) || file_exists($trial->copy . '/' . $name), $name);
            self::assertArrayNotHasKey($name, $trial->manifest());
        }
        self::assertSame('.env.example', file_get_contents($trial->copy . '/.env.example'));
        self::assertFileExists($trial->copy . '/storage/open.json');
        self::assertTrue($trial->hasCurrentInputs());
        file_put_contents($this->root . '/storage/open.json', 'changed');
        self::assertFalse($trial->hasCurrentInputs());
    }

    public function testGitCanReadTheHardLinkedObjectsOfALocalCloneInTheTrial(): void
    {
        $this->put('origin/src/A.php');
        $origin = $this->root . '/origin';
        $clone = $this->root . '/clone';
        $git = ['env', 'GIT_CONFIG_NOSYSTEM=1', 'GIT_CONFIG_GLOBAL=/dev/null', 'git'];
        $this->command($origin, [...$git, 'init', '-q']);
        $this->command($origin, [...$git, 'add', 'src/A.php']);
        $this->command($origin, [...$git, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.com', 'commit', '-qm', 'fixture']);
        $this->command($this->root, [...$git, 'clone', '--local', $origin, $clone]);
        $head = $this->command($clone, [...$git, 'rev-parse', 'HEAD']);
        $object = '/.git/objects/' . substr($head, 0, 2) . '/' . substr($head, 2);
        self::assertGreaterThanOrEqual(2, lstat($clone . $object)['nlink'] ?? 0);

        $trial = TrialWorkspace::materialize($clone, 'clone', $this->runner());
        self::assertFileDoesNotExist($trial->copy . '/.git/config');
        self::assertFileEquals($origin . $object, $trial->copy . $object);
        self::assertSame('origin/src/A.php', $this->command($trial->copy, [...$git, 'show', 'HEAD:src/A.php']));
        self::assertTrue($trial->hasCurrentInputs());
    }

    public function testAHardLinkedDeploymentCopiesEveryPublicFileAndDetectsEdits(): void
    {
        $names = ['src/A.php', 'src/VAR/keep', 'bin/run.php'];
        for ($i = 0; $i < 20; ++$i) {
            $names[] = 'src/file-' . $i;
        }
        foreach ($names as $name) {
            $this->put('source/' . $name);
        }
        $this->put('source/VAR/drop');
        $this->put('source/.env');
        $this->put('source/storage/Tokens.json');
        $this->command($this->root, ['cp', '-al', 'source', 'deploy']);
        $house = $this->root . '/deploy';
        link($house . '/.env', $house . '/second-name');
        link($house . '/storage/Tokens.json', $house . '/second-store');
        $trial = TrialWorkspace::materialize($house, 'deploy', $house . '/bin/run.php');
        self::assertFileEquals($house . '/bin/run.php', $trial->runnerPath());
        self::assertFileDoesNotExist($trial->copy . '/VAR/drop');
        $manifest = $trial->manifest();
        self::assertCount(\count($names), $manifest);
        foreach ($names as $name) {
            self::assertSame(2, lstat($house . '/' . $name)['nlink'] ?? 0, $name);
            self::assertSame(1, lstat($trial->copy . '/' . $name)['nlink'] ?? 0, $name);
            self::assertFileEquals($house . '/' . $name, $trial->copy . '/' . $name);
            self::assertArrayHasKey($name, $manifest);
        }
        foreach (['.env', 'second-name', 'storage/Tokens.json', 'second-store'] as $name) {
            self::assertFileDoesNotExist($trial->copy . '/' . $name);
        }
        self::assertTrue($trial->hasCurrentInputs());
        file_put_contents($house . '/src/A.php', 'edited');
        self::assertFalse($trial->hasCurrentInputs());
        self::assertSame('source/src/A.php', file_get_contents($trial->copy . '/src/A.php'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAppendsAndAnEntryRemovedAfterListingLeaveABoundedCopy(): void
    {
        require \dirname(__DIR__) . '/Fixtures/trial-file-events.php';
        $this->put('storage/gone');
        $this->put('storage/growing.log');
        $trial = $this->copy();
        self::assertFileDoesNotExist($this->root . '/storage/gone');
        self::assertArrayNotHasKey('storage/gone', $trial->manifest());
        self::assertSame('storage/growing.log-first-later', file_get_contents($this->root . '/storage/growing.log'));
        self::assertSame('storage/growing.log-first', file_get_contents($trial->copy . '/storage/growing.log'));
        self::assertSame([], $trial->diff());
        self::assertFalse($trial->hasCurrentInputs());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAShortTransferDiscardsTheWholeTrial(): void
    {
        require \dirname(__DIR__) . '/Fixtures/trial-file-events.php';
        $this->put('storage/truncated');
        $this->assertRefused($this->runner(), 'Incomplete trial copy');
    }

    public function testTheSelectedFileCannotBeReplacedByAnotherInodeOrALink(): void
    {
        $this->put('selected');
        $source = $this->root . '/selected';
        $destination = $this->root . '/new';
        $selected = lstat($source);
        self::assertIsArray($selected);
        rename($source, $source . '-original');
        $copy = new \ReflectionMethod(TrialTreeCopier::class, 'file');
        foreach (['replacement', 'link'] as $kind) {
            if ($kind === 'link') {
                symlink('selected-original', $source);
            } else {
                $this->put('selected');
            }
            try {
                $copy->invoke(null, $source, $destination, $selected);
                self::fail('The copy accepted a ' . $kind);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('selected', $e->getMessage());
                self::assertFileDoesNotExist($destination);
            }
            unlink($source);
        }
    }

    public function testWithheldSubtreesMustBeInspectableBeforeAdmittingAliases(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can read the test directory.');
        }
        $this->put('storage/admin-wire/queue');
        link($this->root . '/storage/admin-wire/queue', $this->root . '/alias');
        chmod($this->root . '/storage/admin-wire', 0o000);
        try {
            $this->assertRefused($this->runner(), 'admin-wire');
        } finally {
            chmod($this->root . '/storage/admin-wire', 0o700);
        }
    }

    public function testLinksWithAdmittedNamesTravelAsTextRegardlessOfTheirTargets(): void
    {
        $this->put('src/sub/real');
        $this->put('storage/Tokens.json');
        $this->put('.env');
        mkdir($this->root . '/bin');
        $links = [
            'bin/coa' => '../vendor/bin/coa',
            'src/sub/alias' => './real',
            'local' => $this->root . '/src/sub/real',
            'directory' => 'src/sub',
            'chain' => 'directory/alias',
            'src/relative' => '../chain',
            'external' => '/etc/hosts',
            'outside' => '../other',
            'prefix' => $this->root . '-other/src/sub/real',
            'broken' => 'missing',
            'private' => 'storage/Tokens.json',
            'secret' => $this->root . '/.env',
            'nested' => 'directory/../../.env',
            'indirect' => 'private',
            'loop' => 'loop',
            'escape' => 'directory/../../../other',
        ];
        symlink('.env', $this->root . '/.env.link');
        foreach ($links as $name => $target) {
            symlink($target, $this->root . '/' . $name);
        }

        $trial = $this->copy();
        foreach ($links as $name => $target) {
            self::assertTrue(is_link($trial->copy . '/' . $name), $name);
            self::assertSame($target, readlink($trial->copy . '/' . $name));
        }
        self::assertFalse(is_link($trial->copy . '/.env.link'));
        self::assertArrayNotHasKey('.env.link', $trial->manifest());
        self::assertSame([], $trial->diff());
        self::assertTrue($trial->hasCurrentInputs());
        unlink($this->root . '/chain');
        symlink('.env', $this->root . '/chain');
        self::assertFalse($trial->hasCurrentInputs());
        symlink($this->root . '/src', $trial->copy . '/outside-directory');
        $trial->discard();
        self::assertSame('src/sub/real', file_get_contents($this->root . '/src/sub/real'));
    }

    public function testKeyedSnapshotsUseOnlyTheTrialsOwnRegularFiles(): void
    {
        $this->put('config/screens.json');
        symlink('screens.json', $this->root . '/config/components.json');
        $trial = $this->copy();
        self::assertSame('screens.json', readlink($trial->copy . '/config/components.json'));
        self::assertSame('config/screens.json', file_get_contents($trial->baseDirectory() . '/base/config/screens.json'));
        self::assertFileDoesNotExist($trial->baseDirectory() . '/base/config/components.json');
    }

    public function testNamesAndModesSurviveWithoutAnyCopyToolOrWritableSourceDirectory(): void
    {
        $names = ['-foo', 'a b', "both'\"", "a\nb", '*', '?', '[a]', 'src/var/kept', 'src/vendor/kept'];
        foreach ($names as $name) {
            $this->put($name);
        }
        $this->put('bin/coa', 0o755);
        $this->put('locked/note', 0o400);
        mkdir($this->root . '/locked/empty', 0o700);
        chmod($this->root . '/locked', 0o500);
        symlink('bin/coa', $this->root . '/trial-run.php');
        $path = getenv('PATH');
        try {
            putenv('PATH=/nonexistent');
            $trial = $this->copy();
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            chmod($this->root . '/locked', 0o700);
        }
        foreach ($names as $name) {
            self::assertSame($name, file_get_contents($trial->copy . '/' . $name));
        }
        self::assertTrue(is_dir($trial->copy . '/locked/empty'));
        self::assertSame(0o500, fileperms($trial->copy . '/locked') & 0o777);
        self::assertSame(0o400, fileperms($trial->copy . '/locked/note') & 0o777);
        self::assertSame(0o755, fileperms($trial->copy . '/bin/coa') & 0o777);
        self::assertSame('bin/coa', file_get_contents($trial->copy . '/bin/coa'));
        self::assertFalse(is_link($trial->runnerPath()));
        self::assertFileEquals($this->runner(), $trial->runnerPath());
        $trial->discard();
        self::assertDirectoryDoesNotExist($trial->baseDirectory());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSpecialFilesNeverBecomeCopyStreams(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('This host cannot create a FIFO.');
        }
        self::assertTrue(posix_mkfifo($this->root . '/fifo', 0o600));
        $socket = stream_socket_server('unix://' . $this->root . '/socket');
        self::assertIsResource($socket);
        if (\function_exists('pcntl_alarm')) {
            pcntl_alarm(10);
        }
        try {
            $trial = $this->copy();
            self::assertFileDoesNotExist($trial->copy . '/fifo');
            self::assertFileDoesNotExist($trial->copy . '/socket');
            self::assertTrue($trial->hasCurrentInputs());
        } finally {
            fclose($socket);
            if (\function_exists('pcntl_alarm')) {
                pcntl_alarm(0);
            }
        }
    }

    public function testAnUnreadableOrdinaryFileRefusesTheWholeCopy(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can read the test input.');
        }
        $this->put('good');
        $this->put('closed', 0o000);
        $this->assertRefused($this->runner(), 'closed');
    }

    public function testTheExplicitRunnerCannotReintroduceAWithheldFile(): void
    {
        $this->put('storage/Tokens.json');
        $this->assertRefused($this->root . '/storage/./Tokens.json', 'withheld');
        link($this->root . '/storage/Tokens.json', $this->root . '/runner');
        $this->assertRefused($this->root . '/runner', 'withheld');
    }

    public function testLateFailureAlsoRemovesTheBaseAndItsLockedChildren(): void
    {
        $this->put('locked/file');
        chmod($this->root . '/locked', 0o500);
        try {
            $this->assertRefused($this->root . '/missing-runner', 'runner');
        } finally {
            chmod($this->root . '/locked', 0o700);
        }
    }

    /** @param list<string> $command */
    private function command(string $directory, array $command): string
    {
        $result = ChildProcess::run($command, $directory);
        self::assertNotNull($result);
        self::assertSame(0, $result['exit'], $result['stderr']);

        return trim($result['stdout']);
    }

    private function assertRefused(string $runner, string $reason): void
    {
        $error = null;
        try {
            TrialWorkspace::materialize($this->root, 'sample', $runner);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        self::assertNotNull($error);
        self::assertStringContainsString($reason, $error);
        self::assertDirectoryDoesNotExist($this->root . '/var/trials/sample');
        self::assertSame([], TrialWorkspace::ids($this->root));
    }

    private function copy(): TrialWorkspace
    {
        return TrialWorkspace::materialize($this->root, 'sample', $this->runner());
    }

    private function runner(): string
    {
        return \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php';
    }

    private function put(string $name, int $mode = 0o600): void
    {
        $path = $this->root . '/' . $name;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o700, true);
        }
        file_put_contents($path, $name);
        chmod($path, $mode);
    }
}
