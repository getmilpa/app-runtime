<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\AppRuntime\Support\KernelGeneration;
use PHPUnit\Framework\TestCase;

/**
 * Proves ADR 0675 Decision #4 (`portable-plus-gen`):
 * - Phase 1 portable steady-state skips redundant digest recomputation while STILL detecting
 *   same-size writes with restored mtime (100% negative control).
 * - Phase 2 exclusive immutable generation detects atomic advances and automatically falls back
 *   to portable content hashing whenever the generation marker is absent or corrupt.
 */
final class KernelGenerationAndPortableSpeedTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-kgen-' . bin2hex(random_bytes(5));
        foreach (['storage', '.milpa', 'vendor/composer'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o777, true);
        }
        file_put_contents($this->root . '/storage/plugins.json', '{"Blog":true}');
        file_put_contents($this->root . '/.milpa/agent.json', '{"model":"alpha"}');
        file_put_contents($this->root . '/vendor/composer/installed.php', '<?php return [];');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testPortableSteadyStateStillDetectsSameSizeRestoredMtimeMutation(): void
    {
        $file = $this->root . '/.milpa/agent.json';
        touch($file, 1_700_000_000);
        $definition = KernelDefinition::before($this->root, exclusiveGeneration: false);

        // Warm steady-state path across multiple checks.
        for ($i = 0; $i < 5; $i++) {
            self::assertNull($definition->staleBecause());
        }

        // Negative control: exact same byte length + exact original mtime restored.
        file_put_contents($file, '{"model":"bravo"}');
        self::assertSame(\strlen('{"model":"alpha"}'), \strlen('{"model":"bravo"}'));
        touch($file, 1_700_000_000);
        clearstatcache();

        self::assertSame('.milpa/agent.json', $definition->staleBecause());
    }

    public function testExclusiveGenerationAdvancesAtomicallyAndDetectsChange(): void
    {
        $gen1 = KernelGeneration::advance($this->root);
        self::assertSame($gen1, KernelGeneration::read($this->root));

        $definition = KernelDefinition::before($this->root, exclusiveGeneration: true);
        self::assertNull($definition->staleBecause());
        self::assertNull($definition->staleBecause());

        $gen2 = KernelGeneration::advance($this->root);
        self::assertNotSame($gen1, $gen2);
        self::assertSame(KernelGeneration::FILE, $definition->staleBecause());
    }

    public function testExclusiveGenerationFallsBackToPortableWhenMarkerMissingOrCorrupt(): void
    {
        $file = $this->root . '/.milpa/agent.json';
        touch($file, 1_700_000_000);

        // 1. Missing marker at boot -> automatic portable mode.
        $noMarker = KernelDefinition::before($this->root, exclusiveGeneration: true);
        self::assertNull($noMarker->staleBecause());
        file_put_contents($file, '{"model":"delta"}');
        touch($file, 1_700_000_000);
        clearstatcache();
        self::assertSame('.milpa/agent.json', $noMarker->staleBecause());

        // Reset baseline and create a valid generation marker.
        file_put_contents($file, '{"model":"alpha"}');
        touch($file, 1_700_000_000);
        KernelGeneration::advance($this->root);
        $corrupted = KernelDefinition::before($this->root, exclusiveGeneration: true);
        self::assertNull($corrupted->staleBecause());

        // 2. Corrupt the marker + perform a same-size restored-mtime write -> fallback MUST catch it.
        file_put_contents($this->root . '/' . KernelGeneration::FILE, "not-a-valid-token\n");
        file_put_contents($file, '{"model":"gamma"}');
        touch($file, 1_700_000_000);
        clearstatcache();

        self::assertNull(KernelGeneration::read($this->root));
        self::assertSame('.milpa/agent.json', $corrupted->staleBecause());
    }
}
