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
        $config = self::config($container);
        $declared = $config?->get('agent.trialWorkspace');
        $required = $config?->get('agent.requireConfinement') === true;
        if (($declared === false && !$required) || $store === null || !HouseWork::canBeRecordedBy($store)) {
            return null;
        }

        return new HouseWork(
            $kernel->root(),
            static fn (): array => $kernel->plugins(),
            $config?->get('storage'),
            $router?->runner() ?? new TrialRunner(),
        );
    }

    /**
     * Builds the {@see TrialRouter} for an invocation, or null when disabled or unavailable without fail-closed requirement.
     */
    public static function trialRouter(
        DIContainerInterface $container,
        Kernel $kernel,
        ?ToolContext $toolAuthority,
    ): ?TrialRouter {
        $config = self::config($container);
        $declared = $config?->get('agent.trialWorkspace');
        $required = $config?->get('agent.requireConfinement') === true;
        if ($declared === false && !$required) {
            return null;
        }

        $runner = self::buildRunner($container, $declared === false);
        $failClosed = $required || $declared === true;
        if (!$runner->available() && !$failClosed) {
            return null;
        }

        $scopes = $toolAuthority->scopes ?? PresentedToken::scopes(PresentedToken::identity($container), ['*']);

        return new TrialRouter(
            $kernel->root(),
            $runner,
            \dirname(__DIR__, 2) . '/resources/trial-run.php',
            confinedTesting: !\in_array('*', $scopes, true),
            failClosedWhenUnavailable: $failClosed,
        );
    }

    private static function config(DIContainerInterface $container): ?Config
    {
        if (!$container->has(Config::class)) {
            return null;
        }
        $config = $container->get(Config::class);

        return $config instanceof Config ? $config : null;
    }

    private static function buildRunner(DIContainerInterface $container, bool $disabled): TrialRunner
    {
        return $disabled
            ? new TrialRunner(bwrap: '/dev/null/confinement-disabled')
            : new TrialRunner(inputObserver: self::resolveObserver($container));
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
