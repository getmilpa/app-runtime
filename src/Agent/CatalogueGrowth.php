<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * Re-folds the live operation catalogue when a step enables a capability mid-leg (greenhouse
 * decisions/0226, evidence/1317).
 *
 * Projection, trial confinement ({@see TrialAwareRegistry}), the consent gate ({@see SessionToolGate})
 * and any caller-held catalogue snapshots advance from the same snapshot under the exact same
 * admission filters (`AgentTable::offers`, read-only mode, optional frontier). Ordinary steps where
 * `config/operations.php` did not change remain a zero-allocation hash check with no offer churn.
 *
 * @internal
 */
final class CatalogueGrowth
{
    /**
     * Returns a closure that re-folds the live catalogue whenever `config/operations.php` changes.
     *
     * @param (\Closure(list<Operation>): void)|null $onGrown
     *
     * @return \Closure(string): void
     */
    public static function watch(
        Kernel $kernel,
        string $root,
        ToolRegistry $registry,
        ?SessionToolGate $gate = null,
        bool $readOnly = false,
        ?TransitionGate $frontier = null,
        ?\Closure $onGrown = null,
    ): \Closure {
        $declared = $root . '/config/operations.php';
        $folded = self::fileStamp($declared);
        $autoloadFolded = self::autoloadStamp($root);

        return static function (string $tool) use (
            $kernel,
            $root,
            $registry,
            $gate,
            $readOnly,
            $frontier,
            $onGrown,
            $declared,
            &$folded,
            &$autoloadFolded,
        ): void {
            if ($tool !== '' && $registry->getDefinition($tool) !== null) {
                return;
            }
            $now = self::fileStamp($declared);
            if ($now === $folded) {
                return;
            }
            $folded = $now;
            self::invalidateOpcache($declared);

            $autoloadNow = self::autoloadStamp($root);
            if ($autoloadNow !== $autoloadFolded) {
                $autoloadFolded = $autoloadNow;
                self::refreshAutoload($root);
            }

            $all = Operations::all($kernel, $root);
            $fresh = array_values(array_filter(
                $all,
                static fn (Operation $op): bool => AgentTable::offers($op)
                    && (!$readOnly || !$op->mutating)
                    && ($frontier === null || $frontier->offers(McpProjector::toolName($op->name)))
                    && $registry->getDefinition(McpProjector::toolName($op->name)) === null,
            ));
            if ($fresh !== []) {
                (new McpProjector(AppKernel::dispatcherOf($kernel)))->projectAll($fresh, $registry, $kernel->container());
            }
            if ($registry instanceof TrialAwareRegistry) {
                $registry->sees($all);
            }
            $gate?->sees($all);
            $onGrown?->__invoke($all);
        };
    }

    private static function fileStamp(string $path): string
    {
        return is_file($path) ? (string) hash_file('xxh128', $path) : '';
    }

    private static function autoloadStamp(string $root): string
    {
        return self::fileStamp($root . '/vendor/composer/autoload_psr4.php')
            . ':' . self::fileStamp($root . '/vendor/composer/autoload_classmap.php');
    }

    private static function refreshAutoload(string $root): void
    {
        foreach ([
            $root . '/vendor/composer/autoload_psr4.php',
            $root . '/vendor/composer/autoload_classmap.php',
            $root . '/vendor/composer/autoload_static.php',
            $root . '/vendor/composer/autoload_real.php',
            $root . '/vendor/autoload.php',
        ] as $path) {
            self::invalidateOpcache($path);
        }
        $autoload = $root . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require $autoload;
        }
    }

    private static function invalidateOpcache(string $path): void
    {
        if (\function_exists('opcache_invalidate') && is_file($path)) {
            @opcache_invalidate($path, true);
        }
    }
}
