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

namespace Milpa\AppRuntime\Tests\Suite;

use PHPUnit\Framework\TestCase;

/**
 * EACH PARALLEL WORKER GETS ITS OWN TEMP DIRECTORY AND CLEANS IT ON EXIT.
 *
 * Verifies {@see TempDirOfTheWorker::isolate()} via real child PHP processes loading `tests/bootstrap.php`,
 * covering both parallel workers (distinct `TEST_TOKEN` values) and sequential runs (absent `TEST_TOKEN`).
 */
final class TheWorkerTempDirIsIsolatedTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/milpa-worker-tmp-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testParallelWorkersReceiveDistinctIsolatedTempDirsAndCleanThemOnExit(): void
    {
        $workerOne = $this->runBootstrapProbe('1');
        $workerTwo = $this->runBootstrapProbe('2');

        self::assertSame(0, $workerOne['code'], $workerOne['stderr']);
        self::assertSame(0, $workerTwo['code'], $workerTwo['stderr']);

        $dirOne = $workerOne['tempDir'];
        $dirTwo = $workerTwo['tempDir'];

        self::assertNotSame($this->dir, $dirOne, 'worker 1 must not share the base temp dir');
        self::assertNotSame($this->dir, $dirTwo, 'worker 2 must not share the base temp dir');
        self::assertNotSame($dirOne, $dirTwo, 'sibling workers must receive disjoint temp dirs');
        self::assertStringStartsWith($this->dir . '/milpa-paratest-worker-1-', $dirOne);
        self::assertStringStartsWith($this->dir . '/milpa-paratest-worker-2-', $dirTwo);
        self::assertTrue($workerOne['existedInside'], 'worker temp dir must exist while the worker runs');
        self::assertTrue($workerTwo['existedInside'], 'worker temp dir must exist while the worker runs');
        self::assertDirectoryDoesNotExist($dirOne, 'worker 1 shutdown removes its isolated temp dir');
        self::assertDirectoryDoesNotExist($dirTwo, 'worker 2 shutdown removes its isolated temp dir');
    }

    public function testSequentialRunWithoutTestTokenLeavesBaseTempDirUntouched(): void
    {
        $sequential = $this->runBootstrapProbe(null);

        self::assertSame(0, $sequential['code'], $sequential['stderr']);
        self::assertSame($this->dir, $sequential['tempDir']);
        self::assertSame([], glob($this->dir . '/milpa-paratest-worker-*') ?: []);
    }

    /**
     * @return array{code: int, tempDir: string, existedInside: bool, stderr: string}
     */
    private function runBootstrapProbe(?string $testToken): array
    {
        $bootstrap = \dirname(__DIR__) . '/bootstrap.php';
        $script = 'require ' . var_export($bootstrap, true) . '; '
            . '$dir = sys_get_temp_dir(); '
            . 'file_put_contents($dir . "/probe.txt", "ok"); '
            . 'echo json_encode(["tempDir" => $dir, "existedInside" => is_dir($dir)]);';

        $env = array_merge($_ENV, getenv() ?: []);
        $env['TMPDIR'] = $this->dir;
        if ($testToken === null) {
            unset($env['TEST_TOKEN']);
        } else {
            $env['TEST_TOKEN'] = $testToken;
        }

        $proc = proc_open(
            [\PHP_BINARY, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 2),
            $env,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $decoded = json_decode($stdout, true);
        self::assertIsArray($decoded, "Expected JSON from child probe, got stdout={$stdout} stderr={$stderr}");

        return [
            'code' => $code,
            'tempDir' => (string) ($decoded['tempDir'] ?? ''),
            'existedInside' => (bool) ($decoded['existedInside'] ?? false),
            'stderr' => $stderr,
        ];
    }
}
