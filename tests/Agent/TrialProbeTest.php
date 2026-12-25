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

use Milpa\AppRuntime\Agent\TrialProbeClock;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Count the program executions, independently of how TrialRunner stores successful probes. */
final class TrialProbeTest extends TestCase
{
    private string $dir;
    private string|false $path;

    protected function setUp(): void
    {
        $this->path = getenv('PATH');
        $this->dir = sys_get_temp_dir() . '/milpa-probe-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        putenv($this->path === false ? 'PATH' : 'PATH=' . $this->path);
        TinyHouse::remove($this->dir);
    }

    public function testAnUnsetPathStillFindsAndUsesTheSystemConfinement(): void
    {
        $system = is_executable('/bin/bwrap') ? '/bin/bwrap' : '/usr/bin/bwrap';
        if (!is_executable($system)) {
            self::markTestSkipped('The default system path has no bubblewrap.');
        }
        if (!(new TrialRunner(bwrap: $system))->available()) {
            self::markTestSkipped('This host cannot create unprivileged namespaces.');
        }
        putenv('PATH');
        self::assertFalse(getenv('PATH'));
        $runner = new TrialRunner();
        self::assertTrue($runner->installed());
        self::assertTrue($runner->available());
        self::assertTrue((new BootProbe(runner: $runner))->canConfine());
        $trial = TrialWorkspace::materialize($this->dir, 'run', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        $result = $runner->run($trial, 'write', ['host' => $this->dir]);
        self::assertSame(0, $result->exit, $result->stderr);
        self::assertFalse($result->output['host_write'] ?? null);
        self::assertFalse($result->output['net'] ?? null);
        self::assertFileExists($trial->copy . '/touched.txt');
        self::assertFileDoesNotExist($this->dir . '/host-touched.txt');

        putenv('PATH=');
        self::assertSame('', getenv('PATH'));
        self::assertFalse($runner->installed());
        self::assertFalse($runner->available());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnExternalEngineIsHashedOnlyWhileItsTimestampsAreRecent(): void
    {
        require \dirname(__DIR__) . '/Fixtures/trial-probe-clock.php';
        $tool = $this->tool('counter', 'exit 0');
        $engine = $this->script('engine', 'exit 0');
        $runner = new TrialRunner(bwrap: $tool, php: $engine);
        touch($engine, time() - 60);
        clearstatcache(true);
        $changed = filectime($engine);
        self::assertIsInt($changed);
        TrialProbeClock::$now = $changed + 2;
        // The second ticks over during the probe without a change to either executable.
        TrialProbeClock::$advanceAfter = $engine;
        self::assertTrue($runner->procMountable());
        self::assertContains($engine, TrialProbeClock::$hashed);

        self::assertSame($changed + 3, TrialProbeClock::$now);
        TrialProbeClock::$hashed = [];
        self::assertTrue($runner->procMountable());
        $calls = $this->calls();
        self::assertTrue((new TrialRunner(bwrap: $tool, php: $engine))->procMountable());
        self::assertSame($calls, $this->calls());
        self::assertNotContains($engine, TrialProbeClock::$hashed);
    }

    public function testTwoRunnersAndAnotherCeilingShareRealProbesButEveryTrialStillLaunches(): void
    {
        $real = new TrialRunner();
        if (!$real->available()) {
            self::markTestSkipped('This host cannot run a real confined trial.');
        }
        $proc = $real->procMountable();
        $wrapper = $this->tool('counter', 'exec bwrap "$@"');
        $one = new TrialRunner(bwrap: $wrapper);
        self::assertTrue($one->installed());
        self::assertSame([], $this->calls());
        self::assertTrue($one->available());
        $shape = $one->namespaces();
        self::assertSame($proc, $one->procMountable());
        $initial = $this->calls();
        self::assertGreaterThanOrEqual(2, \count($initial));

        $two = new TrialRunner(bwrap: $wrapper);
        self::assertTrue($two->available());
        self::assertSame($shape, $two->within(20)->namespaces());
        self::assertSame($initial, $this->calls());
        self::assertSame($proc, $two->procMountable());
        self::assertCount(\count($initial) + ($proc ? 0 : 1), $this->calls());

        $root = $this->dir . '/house';
        mkdir($root, 0o700);
        $trial = TrialWorkspace::materialize($root, 'run', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        foreach ([$one, $two->within(20)] as $runner) {
            $before = \count($this->calls());
            $run = $runner->run($trial, 'write', ['host' => $root]);
            self::assertSame(0, $run->exit, $run->stderr);
            self::assertFalse($run->output['host_write'] ?? null);
            self::assertFalse($run->output['net'] ?? null);
            $calls = $this->calls();
            self::assertCount($before + ($proc ? 1 : 2), $calls);
            self::assertStringContainsString($trial->runnerPath(), $calls[\count($calls) - 1]);
        }
        self::assertFileExists($trial->copy . '/touched.txt');
        self::assertFileDoesNotExist($root . '/host-touched.txt');
    }

    public function testRepairWithoutAnIdentityChangeIsVisibleIncludingForProcfs(): void
    {
        $lock = escapeshellarg($this->dir . '/deny');
        $proc = escapeshellarg($this->dir . '/deny-proc');
        $wrapper = $this->tool('changing', <<<SH
            [ ! -f {$lock} ] || exit 1
            case " \$* " in *" --proc "*) [ ! -f {$proc} ] || exit 1 ;; esac
            exit 0
            SH);
        touch($this->dir . '/deny');
        $runner = new TrialRunner(bwrap: $wrapper);
        self::assertFalse($runner->available());
        self::assertFalse($runner->available());
        self::assertNull($runner->within(1)->namespaces());
        self::assertCount(6, $this->calls());

        unlink($this->dir . '/deny');
        touch($this->dir . '/deny-proc');
        self::assertTrue($runner->available());
        self::assertFalse($runner->procMountable());
        self::assertFalse($runner->within(1)->procMountable());
        self::assertCount(9, $this->calls());
        unlink($this->dir . '/deny-proc');
        self::assertTrue($runner->procMountable());
        self::assertTrue((new TrialRunner(bwrap: $wrapper))->procMountable());
        self::assertCount(10, $this->calls());
    }

    public function testAnInPlaceRewriteWithTheSameSizeAndMtimeInvalidatesBothResults(): void
    {
        $tool = $this->tool('rewrite', 'exit 0');
        $runner = new TrialRunner(bwrap: $tool);
        self::assertTrue($runner->procMountable());
        $mtime = filemtime($tool);
        $inode = fileinode($tool);
        $size = filesize($tool);
        self::assertIsInt($mtime);
        $this->tool('rewrite', 'exit 1');
        touch($tool, $mtime);
        clearstatcache(true);
        self::assertSame($inode, fileinode($tool));
        self::assertSame($size, filesize($tool));
        self::assertFalse($runner->available());
        self::assertFalse($runner->procMountable());
        self::assertCount(6, $this->calls());

        $this->tool('rewrite', 'exit 0');
        self::assertTrue($runner->procMountable());
        self::assertCount(8, $this->calls());
    }

    public function testAnIdenticalFileOnANewInodeNeedsAFreshProbe(): void
    {
        $body = 'test ! -e ' . escapeshellarg($this->dir . '/deny');
        $tool = $this->tool('current', $body);
        $other = $this->tool('replacement', $body);
        self::assertFileEquals($tool, $other);
        self::assertNotSame(fileinode($tool), fileinode($other));
        $runner = new TrialRunner(bwrap: $tool);
        self::assertTrue($runner->available());
        touch($this->dir . '/deny');
        rename($other, $tool);
        self::assertFalse($runner->available());
        self::assertCount(3, $this->calls());
        unlink($this->dir . '/deny');
        self::assertTrue($runner->available());
        self::assertCount(4, $this->calls());
    }

    public function testPathAndBothRequestedProgramsBelongToTheIdentity(): void
    {
        $tool = $this->tool('counter', 'exit 0');
        $other = $this->tool('other', 'exit 0');
        $first = new TrialRunner(bwrap: $tool);
        self::assertTrue($first->available());
        putenv('PATH=' . $this->dir . \PATH_SEPARATOR . $this->path);
        self::assertTrue($first->available());
        self::assertCount(2, $this->calls());
        self::assertTrue((new TrialRunner(bwrap: $other))->available());
        self::assertCount(3, $this->calls());
        $php = $this->script('engine', 'exit 0');
        self::assertTrue((new TrialRunner(bwrap: $other, php: $php))->available());
        self::assertCount(4, $this->calls());
        self::assertTrue((new TrialRunner(bwrap: 'other', php: $php))->available());
        self::assertCount(5, $this->calls());
    }

    public function testReplacingThePhpWrapperIsDetectedOnTheSameRunner(): void
    {
        $tool = $this->tool('forward', <<<'SH'
            while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done
            shift
            exec "$@"
            SH);
        $php = $this->script('php', 'exit 0');
        $runner = new TrialRunner(bwrap: $tool, php: $php);
        self::assertTrue($runner->procMountable());
        $this->script('php', 'exit 1');
        self::assertFalse($runner->available());
        self::assertCount(4, $this->calls());
        rename($this->script('repaired', 'exit 0'), $php);
        self::assertTrue($runner->procMountable());
        self::assertCount(6, $this->calls());
    }

    public function testResolutionIsFreshEvenWhenOnlyALinkInTheSearchPathChanges(): void
    {
        mkdir($this->dir . '/first');
        mkdir($this->dir . '/next');
        $this->tool('first/tool', 'exit 0');
        $bad = $this->tool('next/tool', 'exit 1');
        symlink('first', $this->dir . '/bin');
        putenv('PATH=' . $this->dir . '/bin');
        $runner = new TrialRunner(bwrap: 'tool');
        self::assertTrue($runner->available());
        unlink($this->dir . '/bin');
        symlink('next', $this->dir . '/bin');
        self::assertFalse($runner->available());
        self::assertTrue($runner->installed());
        chmod($bad, 0o600);
        self::assertFalse($runner->installed());
        self::assertFalse($runner->available());
        self::assertCount(3, $this->calls());
    }

    public function testChangingTheProgramDuringAProbeCannotPublishItsSuccess(): void
    {
        $replacement = $this->tool('new', 'exit 1');
        $tool = $this->tool('current', 'mv ' . escapeshellarg($replacement) . ' "$0"');
        $runner = new TrialRunner(bwrap: $tool);
        self::assertFalse($runner->available());
        self::assertFalse($runner->available());
        self::assertCount(3, $this->calls());
    }

    public function testAReplacementDuringTheMountProbeInvalidatesTheNamespaceSuccessToo(): void
    {
        $replacement = $this->tool('new', 'exit 1');
        $tool = $this->tool('current', 'case " $* " in *" --proc "*) mv ' . escapeshellarg($replacement) . ' "$0" ;; esac');
        $runner = new TrialRunner(bwrap: $tool);
        self::assertTrue($runner->available());
        self::assertFalse($runner->procMountable());
        self::assertFalse($runner->available());
        self::assertCount(4, $this->calls());
    }

    private function tool(string $name, string $body): string
    {
        return $this->script($name, 'printf "%s\n" "$*" >> ' . escapeshellarg($this->dir . '/log') . "\n" . $body);
    }

    private function script(string $name, string $body): string
    {
        $file = $this->dir . '/' . $name;
        file_put_contents($file, "#!/bin/sh\n" . $body . "\n");
        chmod($file, 0o700);

        return $file;
    }

    /** @return list<string> */
    private function calls(): array
    {
        $path = $this->dir . '/log';

        return is_file($path) ? (file($path, \FILE_IGNORE_NEW_LINES) ?: []) : [];
    }
}
