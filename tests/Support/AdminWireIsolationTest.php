<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Support\BootCandidate;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The house owns the panel key and replay journal. A copy must initialize independent storage. */
final class AdminWireIsolationTest extends TestCase
{
    private const WIRE = 'storage/admin-wire';
    private string $root;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create();
        $dir = $this->root . '/' . self::WIRE;
        mkdir($dir, 0700);
        foreach (['.env.signing' => random_bytes(32), 'nonces.json' => '{"spent":2000000000}', '.init.lock' => '', '.gitignore' => "*\n"] as $file => $bytes) {
            file_put_contents($dir . '/' . $file, $bytes);
            chmod($dir . '/' . $file, 0600);
        }
        file_put_contents($this->root . '/storage/admin-wire.txt', 'public');
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    public function testEveryCopyOmitsTheDirectoryIncludingCaseVariantsAndPendingWrites(): void
    {
        $variant = 'storage/ADMIN-WIRE/pending';
        mkdir($this->root . '/' . $variant, 0700, true);
        file_put_contents($this->root . '/' . $variant . '/next', 'private');
        self::assertTrue(SecretFiles::withheldFromCopy('Storage\\admin-wire\\.env.signing'));
        self::assertTrue(SecretFiles::withheldFromCopy('./storage//./admin-wire/'));
        self::assertFalse(SecretFiles::withheldFromCopy('storage/admin-wire-backup/nonces.json'));
        self::assertContains(self::WIRE, SecretFiles::withheldUnder($this->root));

        $script = \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php';
        $trial = TrialWorkspace::materialize($this->root, 'panel', $script);
        $exercise = TrialWorkspace::forExercise($this->root, 'panel', $script);
        $candidate = BootCandidate::of($this->root, []);
        try {
            foreach ([$trial->copy, $exercise->copy, $candidate->path] as $copy) {
                self::assertDirectoryDoesNotExist($copy . '/' . self::WIRE);
                self::assertFalse(is_link($copy . '/' . self::WIRE));
                self::assertDirectoryDoesNotExist($copy . '/storage/ADMIN-WIRE');
                self::assertFileDoesNotExist($copy . '/' . self::WIRE . '/.env.signing');
                self::assertFileDoesNotExist($copy . '/' . self::WIRE . '/nonces.json');
                self::assertSame('public', file_get_contents($copy . '/storage/admin-wire.txt'));
            }
            file_put_contents($this->root . '/' . self::WIRE . '/nonces.json', '{}');
            self::assertSame([], $trial->stale());
        } finally {
            $candidate->remove();
        }
    }

    public function testAProposedWriteCannotRepopulateThePrivateDirectory(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private panel state');
        BootCandidate::of($this->root, ['storage/./admin-wire/nonces.json' => '{}']);
    }

    /** @return iterable<string, array{int}> */
    public static function masks(): iterable
    {
        yield 'ordinary' => [0022];
        yield 'private' => [0077];
    }

    #[DataProvider('masks')]
    public function testConfinedStageBootHasPrivateWritableStorageAndCannotReadTheHouse(int $mask): void
    {
        $runner = new TrialRunner();
        $wire = $this->root . '/' . self::WIRE;
        $args = $runner->maskArgs($this->root);
        foreach (['.env.signing', 'nonces.json'] as $file) {
            $index = array_search($wire . '/' . $file, $args, true);
            self::assertIsInt($index);
            self::assertSame(['--ro-bind', '/dev/null'], \array_slice($args, $index - 2, 2));
        }
        if (!$runner->available()) {
            self::markTestSkipped('A confined stage requires an unprivileged user namespace.');
        }

        // Run the checks in the same process that boots the stage, after the mask has been applied.
        $guard = <<<'PHP'
            $dir = dirname(__DIR__) . '/storage/admin-wire';
            if (file_exists($dir) || is_link($dir) || !mkdir($dir, 0700)) {
                throw new RuntimeException('The panel cannot initialize isolated storage.');
            }
            foreach (['.env.signing', 'nonces.json'] as $name) {
                if ((string) @file_get_contents($original . '/' . $name) !== '') {
                    throw new RuntimeException('The original panel state was readable.');
                }
            }
            PHP;
        $previous = umask($mask);
        try {
            $stage = BootCandidate::staged($this->root);
            try {
                $loader = $stage->path . '/vendor/autoload.php';
                $original = (string) file_get_contents($loader);
                file_put_contents($loader, '<?php $original = ' . var_export($wire, true) . ";\n" . $guard . "\n" . substr($original, 5));
                $result = (new BootProbe())->checkTree($stage->path, $this->root);
                self::assertTrue($result['confined']);
                self::assertNull($result['why']);
                self::assertDirectoryExists($stage->path . '/' . self::WIRE);
            } finally {
                $stage->remove();
            }
        } finally {
            umask($previous);
        }

        self::assertSame(0700, fileperms($wire) & 0777);
        self::assertSame('{"spent":2000000000}', file_get_contents($wire . '/nonces.json'));
        foreach (['.env.signing', 'nonces.json'] as $file) {
            $stat = lstat($wire . '/' . $file);
            self::assertIsArray($stat);
            self::assertSame(0100600, $stat['mode'] & 0177777);
            self::assertSame(1, $stat['nlink']);
        }
    }
}
