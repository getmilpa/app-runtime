<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Composer\Autoload\ClassLoader;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/** Every permanent instruction pays for its bytes on every turn (0662). */
final class ResidentPromptBudgetTest extends TestCase
{
    private const ALWAYS_ON_BYTES = 1283;

    public function testTheActualBaseMessageFitsTheBudget(): void
    {
        self::assertFits($this->basePrompt());
    }

    public function testThereIsNoSpareByteAfterAChange(): void
    {
        $prompt = $this->basePrompt();
        $this->expectException(ExpectationFailedException::class);
        self::assertFits($prompt . 'x');
    }

    private static function assertFits(string $prompt): void
    {
        self::assertLessThanOrEqual(self::ALWAYS_ON_BYTES, strlen($prompt), 'Trim the base text or move guidance to the relevant tool or state.');
    }

    /** An empty app keeps installed briefings and identity-specific text out of the measurement. */
    private function basePrompt(): string
    {
        $root = sys_get_temp_dir() . '/resident-prompt-' . bin2hex(random_bytes(8));
        $loader = new ClassLoader($root . '/vendor');
        try {
            mkdir($root . '/vendor/composer', 0o700, true);
            file_put_contents($root . '/vendor/composer/installed.php', '<?php return ["root" => ["install_path" => dirname(__DIR__, 2)], "versions" => []];');
            $loader->register(true);
            self::assertSame($root, Capabilities::raizDeLaApp());
            self::assertSame([], Capabilities::declaredBy());
            $agent = new AgentOperations(new DIContainer());
            $prompt = (new \ReflectionMethod($agent, 'systemPrompt'))->invoke($agent);
            self::assertIsString($prompt);
            self::assertNotSame('', $prompt);

            return $prompt;
        } finally {
            $loader->unregister();
            TinyHouse::remove($root);
        }
    }
}
