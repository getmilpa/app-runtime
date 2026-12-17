<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\Application;
use PHPUnit\Framework\TestCase;

final class ApplicationJsonBootErrorTest extends TestCase
{
    public function testBootFailureWithJsonFlagEmitsValidJsonError(): void
    {
        $root = sys_get_temp_dir() . '/milpa-json-boot-err-' . bin2hex(random_bytes(5));
        mkdir($root . '/config', 0o775, true);
        file_put_contents($root . '/config/app.php', "<?php return [];\n");
        file_put_contents($root . '/config/boot.php', "<?php throw new \\RuntimeException('broken declaration at boot');\n");

        try {
            $app = new Application($root);

            ob_start();
            $codeJson = $app->run(['bin/coa', 'plugins:architecture', '--json']);
            $outJson = (string) ob_get_clean();

            self::assertSame(1, $codeJson);
            $decoded = json_decode(trim($outJson), true);
            self::assertIsArray($decoded, 'Expected valid JSON output under --json, got: ' . $outJson);
            self::assertFalse($decoded['ok'] ?? true);
            self::assertStringContainsString('broken declaration at boot', (string) ($decoded['error'] ?? ''));

            ob_start();
            $codePlain = $app->run(['bin/coa', 'plugins:architecture']);
            $outPlain = (string) ob_get_clean();

            self::assertSame(1, $codePlain);
            self::assertStringContainsString('✗ broken declaration at boot', $outPlain);
        } finally {
            @unlink($root . '/config/boot.php');
            @unlink($root . '/config/app.php');
            @rmdir($root . '/config');
            @rmdir($root);
        }
    }
}
