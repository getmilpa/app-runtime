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

use Milpa\Agent\SessionFile;
use Milpa\Agent\SessionStore;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\FileEventStore;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Kernel;

/**
 * Resolve the store and the exact event sink that a session writes to. A closure verdict belongs
 * on that same stream. An application can supply a ready-made store without exposing its sink:
 * in that case the envelope is the only place the verdict can travel.
 *
 * @internal
 */
final class SessionStores
{
    /**
     * One entry per process. Switching houses releases the previous log. A leg and the console's
     * sequence receipt used to construct eight file readers, keeping four simultaneous copies of
     * the same 21 MiB stream (greenhouse evidence/1042, 1045). The file reader itself verifies its
     * position on each read and sees subsequent appends, including those made by other processes.
     *
     * @var array{string, FileEventStore}|null
     */
    private static ?array $last = null;

    /**
     * With a surface, decorate the underlying sink before asking for SessionStore. The container
     * can fabricate a store as soon as a sink is registered. Taking that route first would persist
     * the right events while quietly bypassing live delivery. Without a surface, an explicitly
     * supplied store keeps precedence. The bridge is per invocation, never cached with the file.
     *
     * @return array{?SessionStore, ?EventStoreInterface}
     */
    public static function forAgent(DIContainerInterface $container, ?SurfaceBroadcaster $surface): array
    {
        $events = self::registeredEvents($container);
        if (($events === null || $surface === null) && $container->has(SessionStore::class)) {
            $declared = $container->get(SessionStore::class);
            if ($declared instanceof SessionStore) {
                return [$declared, $events];
            }
        }

        if ($events === null) {
            $kernel = $container->has(Kernel::class) ? $container->get(Kernel::class) : null;
            $events = $kernel instanceof Kernel ? self::file($kernel->root()) : null;
        }
        if ($events === null) {
            return [null, null];
        }

        $sink = $surface === null ? $events : new BroadcastingEventStore($events, $surface);

        return [new SessionStore($sink), $sink];
    }

    /**
     * A direct promotion has already tried the declared session store. Resolve its fallback
     * without registering a new service in the container (greenhouse evidence/1268, fact 4).
     */
    public static function forPromotion(DIContainerInterface $container, string $root): ?SessionStore
    {
        if (!class_exists(SessionStore::class)) {
            return null;
        }
        $events = self::registeredEvents($container) ?? self::file($root);

        return $events === null ? null : new SessionStore($events);
    }

    /** Honor a supplied sink without assuming the container can construct one. */
    private static function registeredEvents(DIContainerInterface $container): ?EventStoreInterface
    {
        $events = $container->has(EventStoreInterface::class) ? $container->get(EventStoreInterface::class) : null;

        return $events instanceof EventStoreInterface ? $events : null;
    }

    /** Only the per-house fallback owns the choice of ledger path and file reader. */
    private static function file(string $root): ?FileEventStore
    {
        $dir = $root . '/var';
        if (!class_exists(FileEventStore::class) || (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir))) {
            return null;
        }

        $path = $dir . '/agent-sessions.jsonl';
        if (self::$last === null || self::$last[0] !== $path) {
            // Read both formats. New rows stay on v1 until every consumer understands the new format (0656).
            $reader = class_exists(SessionFile::class) ? SessionFile::open($path, writeV2: false) : new FileEventStore($path);
            self::$last = [$path, $reader];
        }

        return self::$last[1];
    }
}
