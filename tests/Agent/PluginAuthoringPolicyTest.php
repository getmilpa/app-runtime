<?php

/**
 * (c) Rodrigo Vicente - TeamX Agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A plugin permission must name the actual files, not just a requested label. */
final class PluginAuthoringPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function escapes(): iterable
    {
        yield 'other plugin' => ['make', ['plugin' => 'Other']];
        yield 'name traversal' => ['make', ['plugin' => '../Owned']];
        yield 'no target' => ['make', []];
        yield 'unscoped test' => ['test', []];
        yield 'filter-only unscoped test' => ['test', ['filter' => 'OwnedTest']];
        yield 'test plugin traversal' => ['test', ['plugin' => '../Owned']];
        yield 'test foreign plugin' => ['test', ['plugin' => 'Other']];
        yield 'test path and plugin disagree' => ['test', ['path' => 'tests/Plugins/Owned', 'plugin' => 'Other']];
        yield 'test traversal' => ['test', ['path' => 'tests/Plugins/Owned/../Other']];
        yield 'absolute test' => ['test', ['path' => '/tests/Plugins/Owned']];
        yield 'unsupported edit mode' => ['edit', ['plugin' => 'Owned', 'mode' => 'start']];
    }

    #[DataProvider('escapes')]
    public function testInvalidOrForeignTargetsAreRefused(string $name, array $arguments): void
    {
        $policy = new PluginAuthoringPolicy(sys_get_temp_dir());
        $this->expectException(\RuntimeException::class);
        $policy->writePaths(new ToolContext(scopes: ['plugins.Owned:write']), $name, $arguments);
    }

    public function testOwnedWritesAreExactAndAnEmptyCurrentGrantIsNotAnOldGrant(): void
    {
        $policy = new PluginAuthoringPolicy(sys_get_temp_dir());
        $owned = new ToolContext(scopes: ['plugins.Owned:write']);
        self::assertSame(['src/Plugins/Owned', 'tests/Plugins/Owned'], $policy->writePaths($owned, 'make', ['plugin' => 'Owned']));
        self::assertSame(['src/Plugins/Owned', 'tests/Plugins/Owned'], $policy->writePaths($owned, 'test', ['path' => 'tests/Plugins/Owned/Test.php']));
        self::assertSame(['src/Plugins/Owned', 'tests/Plugins/Owned'], $policy->writePaths($owned, 'test', ['plugin' => 'Owned', 'filter' => 'OwnedTest']));
        self::assertSame(['Owned', 'tests/Plugins/Owned'], $policy->resolveScopedTestTarget(['plugin' => 'Owned', 'filter' => 'OwnedTest']));
        foreach (['start', 'append', 'reset', 'finish'] as $mode) {
            self::assertSame(['src/Plugins/Owned', 'tests/Plugins/Owned'], $policy->writePaths($owned, 'implement', ['plugin' => 'Owned', 'mode' => $mode]));
        }
        $policy->authorizePaths($owned, ['src/Plugins/Owned/Service.php'], sys_get_temp_dir());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Missing required permission 'plugins.Owned:write'");
        $policy->authorizePaths(new ToolContext(scopes: []), ['src/Plugins/Owned/Service.php'], sys_get_temp_dir());
    }

    public function testMixedExportIsNotAuthorizedByItsFirstPath(): void
    {
        $policy = new PluginAuthoringPolicy(sys_get_temp_dir());
        $this->expectExceptionMessage("Missing required permission 'plugins.Other:write'");
        $policy->authorizePaths(new ToolContext(scopes: ['plugins.Owned:write']), ['src/Plugins/Owned/A.php', 'src/Plugins/Other/B.php'], sys_get_temp_dir());
    }

    public function testOtherMutationsRequireDeclaredAuthorityAndNoSandboxCannotFallBack(): void
    {
        $policy = new PluginAuthoringPolicy(sys_get_temp_dir(), new TrialRunner(bwrap: '/missing/bwrap'));
        $context = new ToolContext(scopes: ['plugins.Owned:write']);
        $unknown = new ToolDefinition('stubs_publish', '', [], static fn (): null => null, mutating: true);
        self::assertFalse($policy->authorize($context, $unknown, [])->allowed);
        $make = new ToolDefinition('make', '', [], static fn (): null => null, mutating: true);
        self::assertStringContainsString('requires an available write-confined trial', (string) $policy->authorize($context, $make, ['plugin' => 'Owned'])->reason);
        self::assertTrue($policy->authorize(ToolContext::cli(), $make, ['plugin' => 'Owned'])->allowed);
    }

    public function testFilteredTestInfersSingleGrantedExistingPluginAndRefusesAmbiguousOrEmptyCalls(): void
    {
        $root = sys_get_temp_dir() . '/milpa-scoped-test-' . bin2hex(random_bytes(4));
        mkdir($root . '/tests/Plugins/Owned', 0777, true);
        mkdir($root . '/tests/Plugins/Other', 0777, true);
        try {
            $policy = new PluginAuthoringPolicy($root);
            $single = new ToolContext(scopes: ['plugins.Owned:write']);
            $multiple = new ToolContext(scopes: ['plugins.Owned:write', 'plugins.Other:write']);

            self::assertSame(
                ['Owned', 'tests/Plugins/Owned'],
                $policy->resolveScopedTestTarget(['filter' => 'OwnedTest'], $single),
            );
            self::assertSame(
                ['src/Plugins/Owned', 'tests/Plugins/Owned'],
                $policy->writePaths($single, 'test', ['filter' => 'OwnedTest']),
            );

            // Ambiguous multi-plugin caller MUST stay fail-closed.
            try {
                $policy->resolveScopedTestTarget(['filter' => 'OwnedTest'], $multiple);
                self::fail('Expected multi-plugin filtered test without path/plugin to fail closed.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('tests/Plugins/<Plugin>', $e->getMessage());
            }

            // Empty test call without filter, path, plugin, or workspace MUST stay fail-closed.
            try {
                $policy->resolveScopedTestTarget([], $single);
                self::fail('Expected empty test call without filter/path/plugin to fail closed.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('tests/Plugins/<Plugin>', $e->getMessage());
            }
        } finally {
            @rmdir($root . '/tests/Plugins/Owned');
            @rmdir($root . '/tests/Plugins/Other');
            @rmdir($root . '/tests/Plugins');
            @rmdir($root . '/tests');
            @rmdir($root);
        }
    }
}
