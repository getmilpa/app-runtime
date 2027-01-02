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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\AuthoringTrialExecutor;
use Milpa\AppRuntime\Agent\AuthoringWriteSetPolicy;
use Milpa\AppRuntime\Agent\MissingPermission;
use Milpa\AppRuntime\Agent\StandingExecutionGate;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Standing\HouseStandingJudge;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\TestCase;

final class AuthoringPolicyCollaboratorsUnitTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-policy-collab-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Plugins/Notes', 0700, true);
        mkdir($this->root . '/tests/Plugins/Notes', 0700, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $entry */
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testWriteSetPolicyResolvesScopedWritePathsAndTestTargets(): void
    {
        $policy = new AuthoringWriteSetPolicy($this->root);
        $context = new ToolContext(principal: 'key:seat1', channel: 'mcp', scopes: ['plugins.Notes:write']);

        self::assertTrue($policy->pluginExists('Notes'));
        self::assertFalse($policy->pluginExists('Missing'));
        self::assertFalse($policy->pluginExists('../Escape'));

        self::assertSame(
            ['src/Plugins/Notes', 'tests/Plugins/Notes'],
            $policy->writePaths($context, 'implement', ['plugin' => 'Notes']),
        );
        self::assertSame(
            ['Notes', 'tests/Plugins/Notes'],
            $policy->resolveScopedTestTarget(['filter' => 'NotesTest'], $context),
        );
    }

    public function testWriteSetPolicyRefusesMissingPluginScopeWithActionableHints(): void
    {
        $policy = new AuthoringWriteSetPolicy($this->root);
        $context = new ToolContext(principal: 'key:seat1', channel: 'mcp', scopes: ['plugins.notes:write']);

        try {
            $policy->requirePlugin($context, 'Notes');
            self::fail('Expected MissingPermission for mismatched casing.');
        } catch (MissingPermission $missing) {
            self::assertSame('plugins.Notes:write', $missing->permission);
            self::assertSame('Notes', $missing->plugin);
            self::assertStringContainsString('case-sensitive', $missing->getMessage());
        }
    }

    public function testTrialExecutorPassesThroughUnrestrictedNonRecordedCalls(): void
    {
        $writeSet = new AuthoringWriteSetPolicy($this->root);
        $executor = new AuthoringTrialExecutor($this->root, new TrialRunner(), null, $writeSet);
        $operation = new Operation(name: 'notes:list', description: 'List notes', handler: static fn (): array => ['ok' => true]);
        $context = new ToolContext(principal: 'operator', channel: 'cli', scopes: ['*']);

        $result = $executor->run($operation, [], $context, 'notes_list', static fn (): string => 'passed');
        self::assertSame('passed', $result);
    }

    public function testStandingExecutionGateLeavesUncoveredCallsUntouched(): void
    {
        $judge = new HouseStandingJudge($this->root);
        $operation = new Operation(name: 'notes:list', description: 'List notes', handler: static fn (): array => ['ok' => true]);
        $gate = new StandingExecutionGate(
            $this->root,
            static fn (): HouseStandingJudge => $judge,
            static fn (): ?Operation => $operation,
            static fn (): ?string => null,
        );
        $context = new ToolContext(principal: 'operator', channel: 'cli', scopes: ['notes:read']);

        self::assertSame($context->scopes, $gate->contextFor($context, 'notes_list', null, null)->scopes);
        self::assertNull($gate->refusalAtTheGate($context, 'notes_list', ['notes:read'], []));
        self::assertSame(
            'direct',
            $gate->executeWitnessed($operation, [], $context, static fn (): string => 'direct'),
        );
        self::assertSame(
            'crossed',
            $gate->crossing($context, $operation, [], static fn (): string => 'crossed', static fn (string $v): string => $v),
        );
    }

    public function testInstantiatingWriteSetPolicyDoesNotEagerlyAutoloadOptionalPathProviders(): void
    {
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        $script = <<<'PHP'
require $argv[1];
new \Milpa\AppRuntime\Agent\AuthoringWriteSetPolicy('/tmp');
$classes = [
    \Milpa\AppRuntime\Web\ScreenStore::class,
    \Milpa\AppRuntime\Web\ComponentWords::class,
    \Milpa\AppRuntime\Web\ComponentWordOperations::class,
    \Milpa\AppRuntime\Web\ThemeStore::class,
    \Milpa\AppRuntime\Web\ThemeOperations::class,
    \Milpa\AppRuntime\Operations\HttpExposureOperations::class,
];
echo json_encode(array_values(array_filter($classes, static fn (string $class): bool => class_exists($class, false))));
PHP;
        $command = \sprintf('%s -r %s %s', escapeshellarg(\PHP_BINARY), escapeshellarg($script), escapeshellarg($autoload));
        $output = shell_exec($command);
        self::assertSame('[]', $output);
    }
}
