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

namespace Milpa\AppRuntime\Tests\Console;

use Composer\Autoload\ClassLoader;
use Milpa\AppRuntime\Console\ConsoleHelp;
use Milpa\AppRuntime\Console\McpCommand;
use Milpa\AppRuntime\Support\Capabilities;
use PHPUnit\Framework\TestCase;

/**
 * The terminal asks whether a capability is here by the id its package declares.
 *
 * `milpa/mcp-server` declares `mcp`, and the help asked for `mcp-server`: `coa mcp` was in no help, with the package
 * installed. Without it, `coa mcp` answered with a line that is refused as printed and with `composer require`, which
 * lands the code and wires nothing (greenhouse decisions/0241), and left with 0, so an MCP client whose server never
 * started was told it had finished well.
 *
 * @guards `coa mcp` in the help exactly when the capability is installed, and a line that runs when it is not
 *
 * @refuses an id no package of the family declares
 */
final class ACapabilityIsAnnouncedByTheNameItDeclaresTest extends TestCase
{
    use OpensAConsole;

    /**
     * Do this in a house whose vendor holds exactly these capabilities, by package.
     *
     * @template T
     *
     * @param array<string, string> $capabilities
     * @param \Closure(): T         $act
     *
     * @return T
     */
    private function having(array $capabilities, \Closure $act): mixed
    {
        mkdir($this->root . '/vendor/composer', 0o777, true);
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => array_map(
            static fn (string $package, string $id): array => ['name' => $package, 'extra' => ['milpa' => ['capability' => ['id' => $id]]]],
            array_keys($capabilities),
            array_values($capabilities),
        )], \JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/vendor/composer/installed.php', '<?php return ["root" => ["install_path" => dirname(__DIR__, 2)], "versions" => []];');
        $loader = new ClassLoader($this->root . '/vendor');
        $loader->register(true);
        try {
            self::assertSame($this->root, Capabilities::raizDeLaApp());

            return $act();
        } finally {
            $loader->unregister();
        }
    }

    private function help(): string
    {
        return $this->said((new ConsoleHelp($this->house($this->operation('book.read'))))->all(...))[1];
    }

    public function testTheHelpAnnouncesTheMcpServerWhenItIsInstalled(): void
    {
        self::assertStringContainsString("\n    mcp [--profile=domain] [--only=<a,b>] Serve this app's operations over MCP stdio", $this->having(['milpa/mcp-server' => 'mcp'], $this->help(...)));
    }

    public function testAndOnlyThen(): void
    {
        self::assertStringNotContainsString('MCP stdio', $this->having(['milpa/data' => 'persistence'], $this->help(...)));
    }

    public function testWithoutItTheCommandFailsAndSaysTheLineThatSwitchesItOn(): void
    {
        [$exit, $protocol, $said] = $this->having([], function (): array {
            [$in, $out, $errors] = array_map(static fn (): mixed => fopen('php://memory', 'w+'), range(0, 2));
            $exit = (new McpCommand($this->house(), 'milpa · mcp — ', static fn (): ?array => null, $in, $out, $errors))->run(['coa', 'mcp']);
            rewind($out);
            rewind($errors);

            return [$exit, stream_get_contents($out), stream_get_contents($errors)];
        });

        self::assertSame(1, $exit, 'a server that did not start did not finish well');
        self::assertSame('', $protocol, 'the standard output is the protocol');
        self::assertSame("MCP surface not enabled. Run: php bin/coa capabilities:enable milpa/mcp-server --sign\n", $said);
    }

    /** The slip was one word in one place; the next one is caught wherever it is written. */
    public function testEveryIdTheRuntimeAsksForIsOneThatExists(): void
    {
        $asked = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/Capabilities::installed\(\s*[\'"]([^\'"]+)/', (string) file_get_contents((string) $file), $ids);
            $asked = [...$asked, ...$ids[1]];
        }

        self::assertContains('mcp', $asked, 'the sweep reads the questions it judges');
        self::assertSame([], array_values(array_diff(array_unique($asked), Capabilities::knownIds())));
    }
}
