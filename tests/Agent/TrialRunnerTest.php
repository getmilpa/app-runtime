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

use Milpa\AppRuntime\Agent\TrialCallOutcome;
use Milpa\AppRuntime\Agent\TrialPlan;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\Command\Effect\TrialConfinement;
use Milpa\Command\Operation;
use PHPUnit\Framework\TestCase;

/**
 * The runner is what makes the confinement TRUE rather than claimed: the trial process writes only
 * in its copy, reaches no network, and the host reads the result (greenhouse evidence/0271, 0272).
 * Tests that need a real sandbox skip where the kernel refuses unprivileged namespaces; the
 * fail-closed half never skips.
 */
final class TrialRunnerTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::rmrf($root);
        }
    }

    public function testWithoutBwrapTheRunnerIsNotAvailableAndSaysSo(): void
    {
        $runner = new TrialRunner(bwrap: '/nonexistent/bwrap');

        self::assertFalse($runner->available());
        self::assertFalse($runner->available(), 'it remains unavailable while the program is missing');
    }

    /**
     * A bubblewrap that is MISSING and one that is there and refused both leave the house without a trial, and the
     * step that fixes each is different (greenhouse evidence/1186: the image carries it, and its doctor said to
     * install it). The runner says which — by looking for the tool, never by running it a second time.
     */
    public function testItSaysWhetherBubblewrapIsThereWithoutRunningIt(): void
    {
        $dir = sys_get_temp_dir() . '/milpa-bwrap-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->roots[] = $dir;
        file_put_contents($dir . '/bwrap', "#!/bin/sh\necho ran >> " . escapeshellarg($dir . '/ran') . "\nexit 1\n");
        chmod($dir . '/bwrap', 0o755);

        $refused = new TrialRunner(bwrap: $dir . '/bwrap');
        self::assertTrue($refused->installed(), 'it is there');
        self::assertFileDoesNotExist($dir . '/ran', 'and asking whether it is there ran nothing');
        self::assertFalse($refused->available(), 'there, and refused');

        self::assertFalse((new TrialRunner(bwrap: '/nonexistent/bwrap'))->installed());
        self::assertFalse((new TrialRunner(bwrap: 'no-such-bwrap-on-any-path'))->installed(), 'looked for by name too');
    }

    /**
     * THE PROBE THAT WAITED (greenhouse evidence/1186; measured by t-0104 on 2026-10-10). Asked from inside a trial,
     * bubblewrap's parent died at once and left the child it had cloned blocked for ever, holding the probe's
     * output — and the runner waited on that child. A bubblewrap that dies is a bubblewrap that cannot confine,
     * said when it dies.
     */
    public function testAProbeWhoseProcessDiedIsNotWaitedOnForTheChildItLeftBehind(): void
    {
        $dir = sys_get_temp_dir() . '/milpa-bwrap-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->roots[] = $dir;
        file_put_contents($dir . '/bwrap', "#!/bin/sh\n(sleep 8 &)\necho 'bwrap: open /proc/3/ns/ns failed: No such file or directory' >&2\nexit 1\n");
        chmod($dir . '/bwrap', 0o755);

        $started = microtime(true);
        $runner = new TrialRunner(bwrap: $dir . '/bwrap');

        self::assertFalse($runner->available(), 'it cannot confine');
        self::assertLessThan(6.0, microtime(true) - $started, 'and says so when its process dies — two shapes asked, neither waited on');
        self::assertTrue($runner->installed());
    }

    public function testTheBoundsAreTheOnesTheContractNames(): void
    {
        self::assertSame(['fs' => 'ro-root+rw-copy', 'net' => 'unshared', 'pid' => 'unshared'], (new TrialRunner())->bounds());
        self::assertSame(TrialWorkspace::BOUNDS, (new TrialRunner())->bounds());
    }

    public function testARunWritesInTheCopyAndNotInTheHostAndReachesNoNetwork(): void
    {
        $runner = $this->realRunner();
        $root = $this->root();
        $ws = TrialWorkspace::materialize($root, 'r1', $this->stub());

        $run = $runner->run($ws, 'anything', ['host' => $root]);

        self::assertSame(0, $run->exit, $run->stderr);
        self::assertTrue($run->ok());
        self::assertIsArray($run->output);
        self::assertSame('anything', $run->output['operation']);
        self::assertFalse($run->output['net'], 'the network is unshared');
        self::assertFileExists($ws->copy . '/touched.txt', 'the copy is writable');
        self::assertFileDoesNotExist($root . '/host-touched.txt', 'the host is not');
        self::assertSame(TrialWorkspace::BOUNDS, $run->bounds);
        self::assertArrayHasKey('touched.txt', $run->report);
        self::assertSame('added', $run->report['touched.txt']['status']);
    }

    public function testPluginWriteSetConfinesTheVerifierAndItsChildAndDoesNotExportCache(): void
    {
        $runner = $this->realRunner();
        $root = $this->root();
        mkdir($root . '/src/Plugins/Owned', 0o700, true);
        mkdir($root . '/src/Plugins/Other', 0o700, true);
        $stub = $root . '/plugin-runner.php';
        file_put_contents($stub, <<<'PHP'
<?php
chdir(__DIR__);
$own = file_put_contents('src/Plugins/Owned/ok.txt', 'owned');
$other = @file_put_contents('src/Plugins/Other/no.txt', 'other');
$child = 'exit(@file_put_contents("src/Plugins/Other/child.txt", "other") === false ? 0 : 1);';
exec(PHP_BINARY . ' -r ' . escapeshellarg($child), $lines, $childExit);
$cache = file_put_contents('.phpunit.cache/result', 'cache');
echo json_encode(['own' => $own, 'other' => $other, 'child' => $childExit, 'cache' => $cache]);
PHP);
        $workspace = TrialWorkspace::materialize($root, 'plugin', $stub);
        $run = $runner->run($workspace, 'test', [], ['src/Plugins/Owned', 'tests/Plugins/Owned']);
        self::assertTrue($run->ok(), $run->stdout . $run->stderr);
        self::assertSame(['own' => 5, 'other' => false, 'child' => 0, 'cache' => 5], $run->output);
        self::assertSame(['src/Plugins/Owned/ok.txt'], array_keys($run->report));
        self::assertFileDoesNotExist($root . '/src/Plugins/Owned/ok.txt');
        self::assertFileDoesNotExist($workspace->copy . '/src/Plugins/Other/no.txt');
        self::assertFileDoesNotExist($workspace->copy . '/src/Plugins/Other/child.txt');
    }

    public function testANonZeroExitIsReportedNotHidden(): void
    {
        $runner = $this->realRunner();
        $ws = TrialWorkspace::materialize($this->root(), 'r2', $this->stub());

        $run = $runner->run($ws, 'fail', []);

        self::assertSame(1, $run->exit);
        self::assertFalse($run->ok());
        self::assertSame('asked to fail', $run->output['error'] ?? null);
    }

    public function testAStdoutFatalReachesTheCallerWithoutForwardingArbitraryOutput(): void
    {
        $root = $this->root();
        $wrap = $root . '/bwrap';
        file_put_contents($wrap, <<<'SH'
            #!/bin/sh
            echo 'private preamble'
            case " $* " in
                *" unrelated "*) exit 255 ;;
                *" parse "*) echo 'PHP Parse error: private details'; exit 255 ;;
                *" explicit "*) echo 'specific failure' >&2 ;;
                *" ordinary "*) echo 'Fatal error: quoted text'; exit 1 ;;
            esac
            echo 'Fatal error: Class Secret contains 1 abstract method in /private/file.php'
            exit 255
            SH);
        chmod($wrap, 0o755);
        $runner = new TrialRunner(bwrap: $wrap);
        $ws = TrialWorkspace::materialize($root, 'fatal', $this->stub());
        $run = $runner->run($ws, 'implement', []);
        self::assertSame(255, $run->exit);
        self::assertFalse($run->ok());
        self::assertStringContainsString('Secret', $run->stdout);
        $plan = new TrialPlan($ws, new TrialConfinement($ws->id, 'digest', $runner->bounds(), 'test'));
        $operation = new Operation('implement', 'Repair', static fn (): array => []);
        $result = TrialCallOutcome::failure($operation, 'implement', [], $plan, $run, null, false, []);
        self::assertSame($run->stderr, $result->error);
        self::assertStringContainsString('PHP fatal error during the trial', $run->stderr);
        self::assertStringContainsString('source:read', $run->stderr);
        self::assertStringNotContainsString('private', $run->stderr);
        self::assertStringNotContainsString('Secret', $run->stderr);

        $work = $runner->work($root, $this->stub(), 'work', [], ['bwrap'], $this->root());
        self::assertStringContainsString('PHP fatal error during the call', $work->stderr);
        self::assertSame("specific failure\n", $runner->run($ws, 'explicit', [])->stderr);
        self::assertSame('PHP fatal error during the trial (exit 255).', $runner->run($ws, 'parse', [])->stderr);
        self::assertSame('', $runner->run($ws, 'ordinary', [])->stderr);
        self::assertSame('', $runner->run($ws, 'unrelated', [])->stderr);
    }

    public function testVerificationAndItsChildProcessCanUsePrivateTemporaryFiles(): void
    {
        $runner = $this->realRunner();
        $root = $this->root();
        $stub = $root . '/temporary-runner.php';
        file_put_contents($stub, <<<'PHP'
<?php
$path = @tempnam(sys_get_temp_dir(), 'verification-');
$child = 'echo json_encode(["path" => @tempnam(sys_get_temp_dir(), "child-")]);';
exec(PHP_BINARY . ' -r ' . escapeshellarg($child), $lines, $exit);
echo json_encode(['ok' => $path !== false && $exit === 0, 'path' => $path, 'child' => json_decode(implode('', $lines), true)]);
PHP);
        $ws = TrialWorkspace::materialize($root, 'temporary', $stub);
        $run = $runner->run($ws, 'verify', []);

        self::assertTrue($run->ok(), $run->stdout . $run->stderr);
        foreach ([$run->output['path'] ?? null, $run->output['child']['path'] ?? null] as $path) {
            self::assertIsString($path);
            self::assertStringStartsWith($ws->copy . '/', $path);
            self::assertFileExists($path);
        }
        self::assertSame([], $run->report, 'temporary verification files must not become promoted artifacts');
    }

    public function testTheShippedRunnerResolvesInstanceHandlersAndPreservesClosures(): void
    {
        $runner = $this->realRunner();
        $root = $this->root();
        mkdir($root . '/vendor');
        mkdir($root . '/config');
        file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';');
        file_put_contents($root . '/config/boot.php', '<?php return ["container" => new \\Milpa\\Container\\DIContainer(), "plugins" => []];');
        file_put_contents($root . '/config/app.php', '<?php return [];');
        file_put_contents($root . '/config/operations.php', '<?php return [\\Milpa\\AppRuntime\\Tests\\Fixtures\\TrialOperations::class];');
        $ws = TrialWorkspace::materialize($root, 'shipped', \dirname(__DIR__, 2) . '/resources/trial-run.php');

        foreach (['trial:instance', 'trial.instance', 'trial_instance'] as $spelling) {
            $run = $runner->run($ws, $spelling, ['path' => 'built.txt']);
            self::assertSame(0, $run->exit, $run->stdout . $run->stderr);
            self::assertSame(['written' => true], $run->output);
            self::assertFileExists($ws->copy . '/built.txt');
            self::assertFileDoesNotExist($root . '/built.txt');
        }
        $run = $runner->run($ws, 'trial:closure', ['value' => 'control']);
        self::assertSame(0, $run->exit, $run->stdout . $run->stderr);
        self::assertSame(['value' => 'control'], $run->output);

        $missing = $runner->run($ws, 'missing', []);
        self::assertSame(1, $missing->exit);
        self::assertSame('no operation «missing» in this app', $missing->output['error'] ?? null);
    }

    public function testARunThatOverstaysItsTimeoutIsKilled(): void
    {
        $runner = $this->realRunner(timeoutSeconds: 1);
        $ws = TrialWorkspace::materialize($this->root(), 'r3', $this->stub());

        $run = $runner->run($ws, 'sleep', []);

        self::assertNotSame(0, $run->exit);
        self::assertFalse($run->ok());
        self::assertStringContainsString('timeout', $run->stderr);
    }

    public function testTheRunBindsHostVendorReadOnlyIntoTheCopy(): void
    {
        $root = $this->root();
        mkdir($root . '/vendor', 0o777, true);
        file_put_contents($root . '/vendor/autoload.php', "<?php\n");
        $log = $root . '/bwrap-argv.txt';
        // a spy bwrap: record its argv, then exec the command after `--` (no real sandbox needed)
        $spy = $root . '/spy-bwrap';
        file_put_contents($spy, "#!/bin/sh\nprintf '%s\\n' \"$*\" >> " . escapeshellarg($log) . "\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($spy, 0o755);

        $runner = new TrialRunner(bwrap: $spy);
        self::assertTrue($runner->available(), 'the spy bwrap execs, so the probe passes');
        $ws = TrialWorkspace::materialize($root, 'rv', $this->stub());

        $runner->run($ws, 'anything', []);

        $argv = (string) file_get_contents($log);
        self::assertStringContainsString('--ro-bind ' . $root . '/vendor ' . $ws->copy . '/vendor', $argv, 'the host vendor is bound READ-ONLY at the copy path — the trial boots from it, cannot write it');
        self::assertStringContainsString('--unshare-net', $argv);
    }

    private function realRunner(int $timeoutSeconds = 60): TrialRunner
    {
        $runner = new TrialRunner(timeoutSeconds: $timeoutSeconds);
        if (! $runner->available()) {
            self::markTestSkipped('this host offers no unprivileged user namespace for bwrap');
        }

        return $runner;
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/milpa-trial-' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        file_put_contents($root . '/src/A.php', "<?php // a\n");
        $this->roots[] = $root;

        return $root;
    }

    private function stub(): string
    {
        return \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php';
    }

    private static function rmrf(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($path);
    }
}
