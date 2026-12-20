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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Support\ChildProcess;
use Milpa\AppRuntime\Tests\Fixtures\RepairTools;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each process loads the declarations on disk. An incompatible implementation kills that process. */
final class RepairOperationsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create('Examples');
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . RepairTools::class . '::class];');
        copy(\dirname(__DIR__, 2) . '/resources/trial-run.php', $this->root . '/trial-run.php');
        $plugin = str_replace('function boot(): void {}', 'function boot(): void { new Sample(); new OtherSample(); }', TinyHouse::pluginSource('Examples'));
        $this->write('Examples', $plugin);
        $this->write('SampleInterface', 'interface SampleInterface { public function label(): string; }');
        foreach (['Sample', 'OtherSample'] as $class) {
            $this->write($class, "final class {$class} implements SampleInterface {}");
        }
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    /** @return iterable<string, array{string}> */
    public static function surfaces(): iterable
    {
        foreach (['trial', 'work', 'cli'] as $surface) {
            yield $surface => [$surface];
        }
    }

    #[DataProvider('surfaces')]
    public function testOnlyConfiguredSourceOperationsSkipTheBrokenPlugin(string $surface): void
    {
        foreach (['test', 'test:delta', 'plugins.register', 'domain:run', 'source:other', 'edit:more'] as $name) {
            $this->assertBroken($surface, $name, 'Sample');
        }
        foreach ([
            'make', 'source:read', 'source:page', 'artifact:list', 'artifact:contract', 'contract:search',
            'package:artifacts', 'test:list', 'test:show', 'discover', 'implement',
        ] as $name) {
            $this->assertRuns($surface, $name);
        }
        $this->repair('Sample');
        $this->assertBroken($surface, 'domain:run', 'OtherSample');
        $this->assertRuns($surface, 'edit');
        $this->repair('OtherSample');
        $this->assertRuns($surface, 'domain:run');
    }

    public function testAHandlerFailureIsReportedOnceEvenWhenTheHouseBoots(): void
    {
        TinyHouse::register($this->root);
        $result = $this->runTool('trial', 'implement', '{"fail":true}');
        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('repair refused', $result['stdout']);
        self::assertSame('attempt', $result['stderr']);
    }

    public function testAnUnconfiguredRepairStillNeedsThePluginCatalogue(): void
    {
        $file = $this->root . '/config/operations.php';
        file_put_contents($file, '<?php return [];');
        $this->assertBroken('trial', 'edit', 'Sample');
        unlink($file);
        $this->assertBroken('work', 'make', 'Sample');

        $plugin = str_replace(
            'implements \Milpa\Interfaces\Plugin\PluginInterface',
            'implements \Milpa\Interfaces\Plugin\PluginInterface, \Milpa\Command\CommandProvider',
            TinyHouse::pluginSource('Examples'),
        );
        $this->write('Examples', str_replace('function boot(): void {}', <<<'PHP'
            function boot(): void {}
            public function operations(): array {
                return [new \Milpa\Command\Operation('make', 'Plugin command', static fn (): array => ['ok' => true, 'ran' => 'make'])];
            }
            PHP, $plugin));
        file_put_contents($file, '<?php return [];');
        $this->assertRuns('trial', 'make');
    }

    public function testAMutationNamedAfterAReaderStillRequiresAFullBoot(): void
    {
        file_put_contents($this->root . '/config/operations.php', <<<'PHP'
            <?php
            final class MutatingReader implements \Milpa\Command\CommandProvider {
                public function operations(): array {
                    return [new \Milpa\Command\Operation('source:read', 'Change data', static fn (): array => ['ok' => true], mutating: true)];
                }
            }
            return [MutatingReader::class];
            PHP);
        $this->assertBroken('trial', 'source:read', 'Sample');
    }

    public function testAPluginSuppliedTokenStoreStillBoundsTheTerminal(): void
    {
        $this->write('Examples', str_replace('function boot(): void {}', <<<'PHP'
            function boot(): void {
                $tokens = new \Milpa\Data\InMemoryRepository(\Milpa\AppRuntime\Auth\ApiToken::class);
                $tokens->save(new \Milpa\AppRuntime\Auth\ApiToken(
                    hash: \Milpa\AppRuntime\Auth\TokenVerifier::hash('fixture-reader'),
                    actor: 'reader', scopes: [], createdAt: '2026-09-11T00:00:00+00:00',
                ));
                $this->container->registerService(\Milpa\AppRuntime\Auth\TokenVerifier::class . '.repository', $tokens);
            }
            PHP, TinyHouse::pluginSource('Examples')));
        $result = $this->child(['-r', <<<'PHP'
            require 'vendor/autoload.php';
            putenv('MILPA_TOKEN=fixture-reader');
            exit((new Milpa\AppRuntime\Console\Application(getcwd()))->run(['coa', 'source:read', '--json']));
            PHP]);
        self::assertSame(1, $result['exit'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('Missing required scope', $result['stdout']);
    }

    public function testAnEmbeddedTerminalCannotReuseThePartialKernelForTheNextCall(): void
    {
        $result = $this->child(['-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = new Milpa\AppRuntime\Console\Application(getcwd());
            if ($app->run(['coa', 'source:read', '--json']) !== 0) {
                exit(2);
            }
            exit($app->run(['coa', 'domain:run', '--json']));
            PHP]);
        self::assertStringContainsString('source:read', $result['stdout']);
        self::assertSame(255, $result['exit']);
        self::assertStringContainsString('SampleInterface::label', $result['stdout'] . $result['stderr']);
    }

    private function write(string $name, string $source): void
    {
        $prefix = $name === 'Examples' ? '' : '<?php namespace App\Plugins\Examples; ';
        file_put_contents($this->root . '/src/Plugins/Examples/' . $name . '.php', $prefix . $source);
    }

    private function repair(string $class): void
    {
        $this->write($class, "final class {$class} implements SampleInterface { public function label(): string { return 'ready'; } }");
    }

    private function assertBroken(string $surface, string $name, string $class): void
    {
        $result = $this->runTool($surface, $name);
        $error = $result['stdout'] . $result['stderr'];
        self::assertSame(255, $result['exit'], $name . ' ' . $error);
        self::assertStringContainsString('\\' . $class . ' contains 1 abstract method', $error);
        self::assertStringContainsString('SampleInterface::label', $error);
    }

    private function assertRuns(string $surface, string $name): void
    {
        $result = $this->runTool($surface, $name);
        self::assertSame(0, $result['exit'], $result['stdout'] . $result['stderr']);
        $json = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['ok' => true, 'ran' => $name], $json['result'] ?? $json);
    }

    /** @return array{exit: int, stdout: string, stderr: string} */
    private function runTool(string $surface, string $name, string $input = '{}'): array
    {
        return $this->child(match ($surface) {
            'trial' => ['trial-run.php', $name, $input],
            'work' => [\dirname(__DIR__, 2) . '/resources/work-run.php', $this->root, $name, $input],
            'cli' => ['-r', 'require "vendor/autoload.php"; exit((new Milpa\AppRuntime\Console\Application(getcwd()))->run($argv));', str_replace('.', ':', $name), '--json'],
        });
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function child(array $arguments): array
    {
        $result = ChildProcess::run([\PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', ...$arguments], $this->root);
        self::assertNotNull($result);

        return $result;
    }
}
