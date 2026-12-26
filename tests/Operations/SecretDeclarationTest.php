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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Config\ProviderCredentials;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\AppRuntime\Operations\ConfigOperations;
use Milpa\AppRuntime\Tests\Fixtures\SecretFileFaults;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Exercise both write handlers against a private application root. */
final class SecretDeclarationTest extends TestCase
{
    private string $root;
    private string $file;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-declare-' . bin2hex(random_bytes(8));
        $this->file = $this->root . SecretOverlay::RUTA;
        mkdir($this->root, 0o700);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir(\dirname($this->file));
        @rmdir($this->root);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(array $arguments, string $name = 'provider:declare'): array
    {
        foreach (ConfigOperations::para($this->root)->operations() as $operation) {
            if ($operation->name === $name) {
                self::assertIsCallable($operation->handler);

                return ($operation->handler)($arguments);
            }
        }
        self::fail("Missing operation {$name}");
    }

    public function testForgettingAnAbsentLeafPreservesItsParentAndNeighbours(): void
    {
        self::assertTrue($this->call(['key' => 'one.two', 'value' => 'first'])['ok']);
        self::assertTrue($this->call(['key' => 'other', 'value' => 'second'])['ok']);
        foreach (['absent.child', 'one.missing', 'other.child'] as $path) {
            self::assertSame(['one.two', 'other'], $this->call(['key' => $path, 'forget' => true])['holds']);
        }
        self::assertSame(['other'], $this->call(['key' => 'one.two', 'forget' => true])['holds']);
        self::assertSame(['other' => 'second'], SecretOverlay::sobre([], $this->root));
    }

    /** Whoever reads a redacted conversation can hand the mark back; it stands for a credential and is none. */
    public function testTheMarkOfASecretIsNotWrittenAsOne(): void
    {
        self::assertTrue($this->call(['key' => 'api', 'value' => 'first'])['ok']);
        $file = $this->root . '/../milpa-mark-' . bin2hex(random_bytes(4));
        file_put_contents($file, "[secret]\n");
        try {
            foreach ([['value' => '[secret]'], ['value' => 'https://user:[secret]@host'], ['file' => (string) realpath($file)]] as $given) {
                $answer = $this->call(['key' => 'api'] + $given);
                self::assertFalse($answer['ok']);
                self::assertStringContainsString('nothing was written', $answer['error']);
                self::assertStringContainsString('[secret]', $answer['error']);
            }
        } finally {
            unlink($file);
        }
        self::assertSame(['api' => 'first'], SecretOverlay::sobre([], $this->root));
        self::assertSame([], $this->call(['key' => 'api', 'value' => '[secret]', 'forget' => true])['holds'], 'taking a declaration away writes no value');
    }

    public function testAnEmptyPublicKeyCannotWriteToEitherOverlay(): void
    {
        self::assertFalse($this->call(['key' => '', 'value' => 'x'], 'config:set')['ok']);
        self::assertDirectoryDoesNotExist(\dirname($this->file));
    }

    public function testAnUnusableParentCannotReportSuccess(): void
    {
        $parent = \dirname($this->file);
        file_put_contents($parent, 'occupied');
        try {
            self::assertFalse($this->call(['key' => 'api', 'value' => 'example'])['ok']);
            self::assertSame('occupied', file_get_contents($parent));
        } finally {
            unlink($parent);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badDocuments(): iterable
    {
        yield 'truncated' => ['{"keep":"existing-marker",'];
        yield 'empty bytes' => [''];
        yield 'invalid encoding' => ["{\"key\":\"\xff\"}"];
        yield 'empty list' => ['[]'];
        yield 'list' => ['[{"keep":"existing-marker"}]'];
        yield 'string' => ['"existing-marker"'];
        yield 'number' => ['1'];
        yield 'boolean' => ['false'];
        yield 'null' => ['null'];
    }

    #[DataProvider('badDocuments')]
    public function testNoReaderOrWriterTreatsInvalidBytesAsAbsence(string $bytes): void
    {
        mkdir(\dirname($this->file), 0o700);
        file_put_contents($this->file, $bytes);
        $this->assertUnusable();
        self::assertSame($bytes, file_get_contents($this->file));
    }

    private function assertUnusable(): void
    {
        foreach ([
            fn () => SecretOverlay::sobre(['fallback' => 'config-marker'], $this->root),
            fn () => SecretOverlay::declared($this->root),
            fn () => SecretOverlay::any($this->root),
            fn () => ProviderCredentials::endpointKey($this->root),
        ] as $read) {
            try {
                $read();
                self::fail('The reader accepted an unsafe overlay.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('.milpa/secrets.json', $error->getMessage());
                self::assertStringNotContainsString('marker', $error->getMessage());
                self::assertStringNotContainsString($this->root, $error->getMessage());
            }
        }
        $report = $this->call([], 'config');
        self::assertFalse($report['ok']);
        self::assertArrayNotHasKey('holds_secrets', $report);
        self::assertStringNotContainsString('marker', (string) json_encode($report));
        self::assertSame(SecretRedaction::REDACTED, SecretRedaction::inText('untrusted input', $this->root));
        foreach ([['value' => 'new-marker'], ['forget' => true]] as $input) {
            $out = $this->call(['key' => 'keep'] + $input);
            self::assertFalse($out['ok']);
            self::assertStringContainsString('.milpa/secrets.json', $out['error']);
            self::assertStringNotContainsString('marker', $out['error']);
            self::assertStringNotContainsString($this->root, $out['error']);
        }
    }

    public function testAFileLinkAndADanglingLinkCannotBeFollowedOrReplaced(): void
    {
        mkdir(\dirname($this->file), 0o700);
        $target = $this->root . '/elsewhere';
        symlink($target, $this->file);
        $this->assertUnusable();
        self::assertFileDoesNotExist($target);
        $original = '{"keep":"existing-marker"}';
        file_put_contents($target, $original);
        try {
            $this->assertUnusable();
            self::assertSame($target, readlink($this->file));
            self::assertSame($original, file_get_contents($target));
        } finally {
            unlink($target);
        }
    }

    public function testTheParentCannotRedirectTheWrite(): void
    {
        $dir = \dirname($this->file);
        symlink($this->root, $dir);
        try {
            $this->assertUnusable();
            self::assertFileDoesNotExist($this->root . '/secrets.json');
            self::assertTrue(is_link($dir));
        } finally {
            unlink($dir);
        }
    }

    public function testAnExistingDirectoryOrHardLinkIsNeverAnEmptyFile(): void
    {
        mkdir($this->file, 0o700, true);
        try {
            $this->assertUnusable();
        } finally {
            rmdir($this->file);
        }

        $other = $this->root . '/other';
        file_put_contents($other, '{"keep":"existing-marker"}');
        link($other, $this->file);
        try {
            $this->assertUnusable();
            self::assertSame(fileinode($other), fileinode($this->file));
        } finally {
            unlink($other);
        }
    }

    public function testUnreadableBytesSurviveADeclarationAndARemoval(): void
    {
        mkdir(\dirname($this->file), 0o700);
        $original = '{"keep":"existing-marker"}';
        file_put_contents($this->file, $original);
        chmod($this->file, 0o000);
        try {
            if (is_readable($this->file)) {
                self::markTestSkipped('This account can read a mode 000 file.');
            }
            $this->assertUnusable();
        } finally {
            chmod($this->file, 0o600);
        }
        self::assertSame($original, file_get_contents($this->file));
    }

    public function testAtomicReplacementPreservesNeighbourTypesAndTheOldOpenHandle(): void
    {
        mkdir(\dirname($this->file), 0o700);
        $original = '{"empty":{},"list":[],"numeric":{"0":"one"},"group":{"other":"keep"},"number":1.0}';
        file_put_contents($this->file, $original);
        $previous = fopen($this->file, 'rb');
        self::assertIsResource($previous);
        $mask = umask(0);
        try {
            self::assertTrue($this->call(['key' => 'group.new', 'value' => 'new-marker'])['ok']);
            self::assertSame(0, umask());
            self::assertSame($original, stream_get_contents($previous));
        } finally {
            umask($mask);
            fclose($previous);
        }
        self::assertSame(0o600, fileperms($this->file) & 0o777);
        self::assertSame(['.', '..', 'secrets.json'], scandir(\dirname($this->file)));
        self::assertTrue($this->call(['key' => 'empty.absent', 'forget' => true])['ok']);
        $doc = json_decode((string) file_get_contents($this->file), flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $doc->empty);
        self::assertSame([], $doc->list);
        self::assertInstanceOf(\stdClass::class, $doc->numeric);
        self::assertSame('one', $doc->numeric->{'0'});
        self::assertSame(1.0, $doc->number);
        self::assertSame(['other' => 'keep', 'new' => 'new-marker'], (array) $doc->group);
    }

    public function testForgettingTheLastDeclarationLeavesAReadableObject(): void
    {
        self::assertTrue($this->call(['key' => 'deep.nested.key', 'value' => 'x'])['ok']);
        self::assertSame([], $this->call(['key' => 'deep.nested.key', 'forget' => true])['holds']);
        self::assertSame('{}', trim((string) file_get_contents($this->file)));
        self::assertFalse(SecretOverlay::any($this->root));
    }

    public function testInvalidInputAndLossyEditsLeaveTheSourceUntouched(): void
    {
        mkdir(\dirname($this->file), 0o700);
        foreach ([
            ['{"old":"existing-marker"}', 'new', "\xff"],
            ['{"old":"existing-marker"}', 'old.child', 'new-marker'],
            ['{"old":null}', 'old.child', 'new-marker'],
            ['{"old":12345678901234567890123456789}', 'new', 'new-marker'],
            ['{"old":1e9999}', 'new', 'new-marker'],
        ] as [$original, $key, $value]) {
            file_put_contents($this->file, $original);
            $result = $this->call(['key' => $key, 'value' => $value]);
            self::assertFalse($result['ok']);
            self::assertStringNotContainsString('marker', $result['error']);
            self::assertSame($original, file_get_contents($this->file));
            self::assertSame(['.', '..', 'secrets.json'], scandir(\dirname($this->file)));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFailuresBeforeRenamePreserveTheDestinationAndCleanTheStage(): void
    {
        require_once \dirname(__DIR__) . '/Fixtures/SecretFileFaults.php';
        SecretFileFaults::$target = $this->file;
        $steps = ['directory', 'lock', 'stage', 'write', 'flush', 'sync', 'rename'];
        $original = '{"previous":"existing-marker"}';
        mkdir(\dirname($this->file), 0o700);
        foreach ([...$steps, 'permissions', 'changed', ''] as $fault) {
            file_put_contents($this->file, $original);
            SecretFileFaults::$fail = $fault;
            SecretFileFaults::$steps = [];
            $mask = umask();
            $out = $this->call(['key' => 'next', 'value' => 'new-marker']);
            self::assertSame($mask, umask());
            self::assertSame($fault === '', $out['ok'], $fault);
            self::assertStringNotContainsString('marker', (string) json_encode($out));
            self::assertSame(['.', '..', 'secrets.json'], scandir(\dirname($this->file)));
            $count = match ($fault) {
                '' => \count($steps),
                'permissions' => 3,
                'changed' => 6,
                default => (int) array_search($fault, $steps, true) + 1,
            };
            self::assertSame(\array_slice($steps, 0, $count), SecretFileFaults::$steps, $fault);
            if ($fault !== '') {
                $expected = $fault === 'changed' ? '{"newer":"independent edit"}' : $original;
                self::assertSame($expected, file_get_contents($this->file), $fault);
            }
        }
        self::assertSame(['next', 'previous'], SecretOverlay::declared($this->root));
    }
}
