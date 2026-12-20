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

use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Operations\ConfigOperations;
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
}
