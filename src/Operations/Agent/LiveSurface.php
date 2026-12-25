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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\AppRuntime\Agent\BroadcastingEventStore;
use Milpa\AppRuntime\Agent\MercureBroadcaster;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\Interfaces\Di\DIContainerInterface;

/**
 * Whom live facts are pushed to, if anybody.
 */
final class LiveSurface
{
    private const string HUB = 'Milpa\\Mercure\\MercureService';

    /** The surface the app declares, or else its hub; null when nobody is watching. */
    public static function of(DIContainerInterface $container): ?SurfaceBroadcaster
    {
        if (!class_exists(BroadcastingEventStore::class)) {
            return null;
        }
        $declared = $container->has(SurfaceBroadcaster::class) ? $container->get(SurfaceBroadcaster::class) : null;
        if ($declared instanceof SurfaceBroadcaster) {
            return $declared;
        }
        $hub = $container->has(self::HUB) ? $container->get(self::HUB) : null;

        return \is_object($hub) && method_exists($hub, 'publish') ? new MercureBroadcaster($hub) : null;
    }
}
