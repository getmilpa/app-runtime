<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Structural complexity ratchet: no single source file under `src/` may exceed
 * {@see self::MAX_LINES} lines.
 */
final class SourceFileSizeRatchetTest extends TestCase
{
    public const MAX_LINES = 900;

    public function testNoSourceFileExceedsTheLineCeiling(): void
    {
        $srcDir = \dirname(__DIR__, 2) . '/src';
        self::assertDirectoryExists($srcDir);

        $violations = self::findViolations($srcDir, self::MAX_LINES);
        self::assertSame([], $violations, 'Source files exceeding ' . self::MAX_LINES . " lines:\n" . implode("\n", $violations));
    }

    public function testRatchetAllowsBoundaryAndDetectsAnOversizedSourceFile(): void
    {
        $tmpDir = sys_get_temp_dir() . '/milpa-app-runtime-ratchet-' . bin2hex(random_bytes(6));
        mkdir($tmpDir . '/Nested', 0700, true);
        try {
            $atCeiling = $tmpDir . '/AtCeiling.php';
            file_put_contents($atCeiling, "<?php\n" . str_repeat("// line\n", self::MAX_LINES - 1));
            self::assertSame([], self::findViolations($tmpDir, self::MAX_LINES));

            $oversized = $tmpDir . '/Nested/Oversized.php';
            file_put_contents($oversized, "<?php\n" . str_repeat("// line\n", self::MAX_LINES - 1) . '// overflow');
            $violations = self::findViolations($tmpDir, self::MAX_LINES);
            self::assertCount(1, $violations);
            self::assertStringContainsString('Nested/Oversized.php', $violations[0]);
            self::assertStringContainsString('901 lines > 900', $violations[0]);
        } finally {
            @unlink($tmpDir . '/Nested/Oversized.php');
            @rmdir($tmpDir . '/Nested');
            @unlink($tmpDir . '/AtCeiling.php');
            @rmdir($tmpDir);
        }
    }

    /**
     * @return list<string>
     */
    private static function findViolations(string $directory, int $ceiling): array
    {
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $lines = \count(file($file->getPathname()) ?: []);
            if ($lines > $ceiling) {
                $relative = ltrim(substr($file->getPathname(), \strlen($directory)), '/');
                $violations[] = \sprintf('%s (%d lines > %d)', $relative, $lines, $ceiling);
            }
        }

        sort($violations);

        return $violations;
    }
}
