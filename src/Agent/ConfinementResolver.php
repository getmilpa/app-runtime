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

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Resolves the active {@see TrialRouter} and {@see HouseWork} confinement layers for an agent
 * invocation from container config and host capabilities.
 *
 * @internal
 */
final class ConfinementResolver
{
    /**
     * Builds the house's {@see HouseWork} layer for an invocation, or null when switched off or unrecordable.
     */
    public static function houseWork(
        DIContainerInterface $container,
        Kernel $kernel,
        ?SessionStore $store,
        ?TrialRouter $router,
    ): ?HouseWork {
        $config = $container->has(Config::class) ? $container->get(Config::class) : null;
        if (($config instanceof Config && $config->get('agent.trialWorkspace') === false) || $store === null || !HouseWork::canBeRecordedBy($store)) {
            return null;
        }

        return new HouseWork(
            $kernel->root(),
            static fn (): array => $kernel->plugins(),
            $config instanceof Config ? $config->get('storage') : null,
            $router?->runner() ?? new TrialRunner(),
        );
    }

    /**
     * Builds the {@see TrialRouter} for an invocation, or null when disabled or unavailable.
     */
    public static function trialRouter(
        DIContainerInterface $container,
        Kernel $kernel,
        ?ToolContext $toolAuthority,
    ): ?TrialRouter {
        $config = $container->has(Config::class) ? $container->get(Config::class) : null;
        $declared = $config instanceof Config ? $config->get('agent.trialWorkspace') : null;
        if ($declared === false) {
            return null;
        }

        $runner = new TrialRunner(inputObserver: self::resolveObserver($container));
        if (!$runner->available()) {
            return null;
        }

        $scopes = $toolAuthority->scopes ?? PresentedToken::scopes(PresentedToken::identity($container), ['*']);

        return new TrialRouter(
            $kernel->root(),
            $runner,
            \dirname(__DIR__, 2) . '/resources/trial-run.php',
            confinedTesting: !\in_array('*', $scopes, true),
        );
    }

    private static function resolveObserver(DIContainerInterface $container): ?TrialInputObserver
    {
        if (!$container->has(TrialInputObserver::class)) {
            return null;
        }
        $observer = $container->get(TrialInputObserver::class);
        if (!$observer instanceof TrialInputObserver) {
            throw new \RuntimeException('The declared observer must implement TrialInputObserver.');
        }

        return $observer;
    }
}
