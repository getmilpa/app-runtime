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

use Milpa\AppRuntime\Agent\ConfinedPhpExtensions;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Support\ChildProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Run the real parent, child and grandchild with an extra PHP configuration directory under /tmp. */
final class ConfinedPhpExtensionsTest extends TestCase
{
    private string $base;
    private string|false $originalScan;

    protected function setUp(): void
    {
        $this->originalScan = getenv('PHP_INI_SCAN_DIR');
        if (!(new TrialRunner())->available()) {
            self::markTestSkipped('The host cannot confine a process with bubblewrap.');
        }
        $this->base = (string) realpath(sys_get_temp_dir()) . '/milpa-confined-ini-' . bin2hex(random_bytes(6));
        foreach (['house/var/data', 'keyring', 'scan'] as $directory) {
            mkdir($this->base . '/' . $directory, 0o700, true);
        }
        file_put_contents($this->base . '/scan/private.txt', 'private');
        file_put_contents($this->base . '/keyring/private.key', 'private');
        symlink($this->base . '/scan', $this->base . '/alias');
    }

    protected function tearDown(): void
    {
        putenv($this->originalScan === false ? 'PHP_INI_SCAN_DIR' : 'PHP_INI_SCAN_DIR=' . $this->originalScan);
        if (isset($this->base)) {
            ChildProcess::run(['rm', '-rf', '--', $this->base]);
        }
    }

    public function testTheMaskResolvesAliasesAndLeavesTheSystemAndHouseUsableWithoutADelta(): void
    {
        $scan = $this->base . '/scan';
        $house = $this->base . '/house';
        mkdir($scan . '/nested');
        $paths = [
            '', '/', '/usr', '/tmp', '/etc', '/etc/php', '/etc/php/conf.d', '/var', \PHP_CONFIG_FILE_SCAN_DIR,
            $this->base, $house, $house . '/var', $this->base . '/absent', $scan . '/private.txt',
            $scan, $this->base . '/alias', $scan . '/nested',
        ];
        putenv('PHP_INI_SCAN_DIR=' . implode(\PATH_SEPARATOR, $paths));
        $alternate = $this->base . '/alternate-php';
        file_put_contents($alternate, "#!/bin/sh\ntouch " . escapeshellarg($this->base . '/executed'));
        chmod($alternate, 0o700);

        self::assertSame('', ConfinedPhpExtensions::directives($alternate));
        self::assertSame([
            '--tmpfs', $scan . '/nested', '--remount-ro', $scan . '/nested',
            '--tmpfs', $scan, '--remount-ro', $scan,
        ], ConfinedPhpExtensions::mounts($alternate, $house . '/var/data', $house));
        self::assertFileDoesNotExist($this->base . '/executed');

        putenv('PHP_INI_SCAN_DIR=' . \PHP_CONFIG_FILE_SCAN_DIR);
        self::assertSame([], ConfinedPhpExtensions::mounts(\PHP_BINARY, $house, $house));
        putenv('PHP_INI_SCAN_DIR');
        self::assertSame([], ConfinedPhpExtensions::mounts(\PHP_BINARY, $house, $house));
    }

    public function testTheDeltaExcludesZendExtensionsAndUntrustedModules(): void
    {
        putenv('PHP_INI_SCAN_DIR=:' . $this->base . '/scan');
        $directives = ConfinedPhpExtensions::directives(\PHP_BINARY);
        foreach (get_loaded_extensions(true) as $zend) {
            self::assertStringNotContainsString('/' . strtolower($zend) . '.so', $directives);
        }
        self::assertSame($directives, ConfinedPhpExtensions::directives(\PHP_BINARY));
        $module = new \ReflectionMethod(ConfinedPhpExtensions::class, 'trustedModule');
        $file = $this->base . '/scan/untrusted.so';
        file_put_contents($file, 'not an extension');
        chmod($file, 0o444);
        self::assertFalse($module->invoke(null, $file));
        symlink(\PHP_BINARY, $this->base . '/alias.so');
        self::assertFalse($module->invoke(null, $this->base . '/alias.so'));
        self::assertFalse($module->invoke(null, $file . "\nextension=other.so"));
    }

    public function testAPathSeparatorCannotInjectADirectoryIntoTheSyntheticScanPath(): void
    {
        putenv('PHP_INI_SCAN_DIR=:' . $this->base . '/scan');
        if (ConfinedPhpExtensions::directives(\PHP_BINARY) === '') {
            self::markTestSkipped('No additional trusted module needs a synthetic directory on this host.');
        }
        $scratch = $this->base . '/scratch' . \PATH_SEPARATOR . 'extra';
        mkdir($scratch);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('single real scratch path');
        ConfinedPhpExtensions::mounts(\PHP_BINARY, $scratch, $this->base . '/house');
    }

    #[TestWith(['work'])]
    #[TestWith(['run'])]
    #[TestWith(['confinement'])]
    public function testOnlyExtensionsReachPhpAndItsChildren(string $door): void
    {
        $clean = ChildProcess::run(['/usr/bin/env', '-i', \PHP_BINARY, '-r', 'echo json_encode(get_loaded_extensions());']);
        self::assertNotNull($clean);
        self::assertSame(0, $clean['exit'], $clean['stderr']);
        $builtIn = json_decode($clean['stdout'], true, 512, \JSON_THROW_ON_ERROR);
        $extra = [];
        foreach (['pdo_sqlite', 'iconv', 'sodium', 'calendar'] as $name) {
            if (!\in_array($name, $builtIn, true) && is_file(\PHP_EXTENSION_DIR . '/' . $name . '.so')) {
                $extra[] = $name;
            }
        }
        if (!\in_array('pdo_sqlite', [...$builtIn, ...$extra], true)) {
            self::markTestSkipped('PDO SQLite is unavailable for this PHP installation.');
        }
        $ini = "; private configuration\nprecision=37\nauto_prepend_file=/private/prepend.php\n";
        foreach ($extra as $name) {
            $ini .= "extension={$name}\n";
        }
        file_put_contents($this->base . '/scan/host.ini', $ini);
        file_put_contents($this->base . '/probe.php', str_replace('BASE_PATH', var_export($this->base, true), self::PROBE));
        $run = ChildProcess::run([
            '/usr/bin/env', 'PHP_INI_SCAN_DIR=:' . $this->base . '/alias',
            'MILPA_AGENT_API_KEY=private-key', 'SERVICE_TOKEN=private-token', 'MILPA_AGENT_BASIC_AUTH=private-auth',
            'HOME=' . $this->base, 'GNUPGHOME=' . $this->base . '/keyring',
            \PHP_BINARY, '-r', self::PARENT, \dirname(__DIR__, 2) . '/vendor/autoload.php', $this->base, $door,
        ]);
        self::assertNotNull($run);
        self::assertSame(0, $run['exit'], $run['stderr'] . $run['stdout']);
        [$parent, $child] = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], array_values(array_diff($extra, $parent)), 'The parent must load every fixture extension.');
        self::assertSame([], array_values(array_diff($extra, $child['extensions'])));
        self::assertSame([], array_values(array_diff($extra, $child['grandchild'])));
        self::assertSame(42, $child['sqlite']);
        self::assertSame('1', $child['trial']);
        self::assertSame([], $child['leaks']);
        self::assertSame($extra !== [], $child['synthetic']);
        self::assertSame($ini, file_get_contents($this->base . '/scan/host.ini'));
        self::assertFileDoesNotExist($this->base . '/scan/new.ini');
    }

    private const PARENT = <<<'PHP'
        use Milpa\AppRuntime\Agent\ConfinedWork;
        use Milpa\AppRuntime\Agent\TrialRunner;
        use Milpa\AppRuntime\Agent\TrialWorkspace;
        use Milpa\AppRuntime\Agent\WorkPlan;
        use Milpa\AppRuntime\Support\ChildProcess;

        require $argv[1];
        $house = $argv[2] . '/house';
        $file = $argv[2] . '/probe.php';
        $runner = new TrialRunner();
        if ($argv[3] === 'confinement') {
            $process = ChildProcess::run([...$runner->confinement($house, $house), '--', PHP_BINARY, $file]);
            [$exit, $out, $err] = [$process['exit'], $process['stdout'], $process['stderr']];
        } else {
            $trial = $argv[3] === 'work'
                ? (new ConfinedWork($house, $runner, $file))->run(new WorkPlan('db:migrate', ['var/data'], 'declared', confined: true), [])->run
                : $runner->run(TrialWorkspace::materialize($house, 'ini', $file), 'db:migrate', []);
            [$exit, $out, $err] = [$trial->exit, $trial->stdout, $trial->stderr];
        }
        fwrite(STDERR, $err);
        if ($exit !== 0) {
            fwrite(STDERR, $out);
            exit($exit);
        }
        echo json_encode([get_loaded_extensions(), json_decode($out, true, 512, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
        PHP;

    private const PROBE = <<<'PHP'
        <?php
        $base = BASE_PATH;
        $scan = $base . '/scan';
        $synthetic = ltrim((string) getenv('PHP_INI_SCAN_DIR'), ':');
        $leaks = [
            'api' => getenv('MILPA_AGENT_API_KEY'), 'token' => getenv('SERVICE_TOKEN'), 'keyring' => getenv('GNUPGHOME'),
            'home' => getenv('HOME') === $base, 'auth' => getenv('MILPA_AGENT_BASIC_AUTH'),
            'key' => is_readable($base . '/keyring/private.key'), 'host-ini' => is_readable($scan . '/host.ini'),
            'neighbor' => is_readable($scan . '/private.txt'), 'alias' => is_readable($base . '/alias/private.txt'),
            'path' => str_contains($synthetic, $scan) || str_contains($synthetic, $base . '/alias'),
            'ini-settings' => ini_get('precision') === '37' || ini_get('auto_prepend_file') === '/private/prepend.php',
            'write-host' => @file_put_contents($scan . '/host.ini', 'changed', FILE_APPEND) !== false,
            'write-neighbor' => @file_put_contents($scan . '/new.ini', 'changed') !== false,
        ];
        if ($synthetic !== '') {
            $leaks['scan-root'] = dirname($synthetic) !== getenv('HOME') || str_contains($synthetic, PATH_SEPARATOR);
            $files = glob($synthetic . '/*');
            $leaks['unexpected-files'] = count($files) !== 1 || !is_file($files[0]) || !str_ends_with($files[0], '.ini');
            $leaks['host-content'] = str_contains((string) file_get_contents($files[0]), 'private');
            $leaks['write-synthetic'] = @file_put_contents($files[0], 'changed', FILE_APPEND) !== false;
            $leaks['add-synthetic'] = @file_put_contents($synthetic . '/new.ini', 'changed') !== false;
        }
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('echo json_encode(get_loaded_extensions());'), $lines);
        echo json_encode([
            'extensions' => get_loaded_extensions(), 'grandchild' => json_decode(implode('', $lines), true, 512, JSON_THROW_ON_ERROR),
            'trial' => getenv('MILPA_TRIAL'), 'synthetic' => $synthetic !== '', 'leaks' => array_filter($leaks),
            'sqlite' => (int) (new PDO('sqlite::memory:'))->query('SELECT 42')->fetchColumn(),
        ], JSON_THROW_ON_ERROR);
        PHP;
}
