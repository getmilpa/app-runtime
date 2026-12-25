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

namespace Milpa\AppRuntime\Operations\Session;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\EventStore\EventStoreInterface;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Kernel;

/**
 * What the session operations read of the house: its sessions, its kernel, its ledger of identities.
 *
 * Everything is asked when an operation RUNS and nothing is kept: the container may hold another caller, and another
 * signature, by the next call.
 */
final readonly class SessionHouse
{
    /** Hold the app's container; nothing is read from it here. */
    public function __construct(private DIContainerInterface $container)
    {
    }

    /**
     * A service of the app, or null when it has none of that type.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T|null
     */
    public function service(string $type): ?object
    {
        $service = $this->container->has($type) ? $this->container->get($type) : null;

        return $service instanceof $type ? $service : null;
    }

    /** The kernel this app booted, or null when it has none. */
    public function kernel(): ?Kernel
    {
        return $this->service(Kernel::class);
    }

    /**
     * The same store {@see AgentOperations} writes to, by the same way.
     *
     * Resolved there and never built here: two places that decide where the sessions live are two places that can stop
     * agreeing, and that day `agent:answer` would answer in a session `agent` is not reading.
     */
    public function sessions(): ?SessionStore
    {
        return class_exists(SessionStore::class) ? (new AgentOperations($this->container))->sessionStore() : null;
    }

    /** The log under that store, or null when the store hides it. */
    public function log(): ?EventStoreInterface
    {
        return (new AgentOperations($this->container))->sessionLog();
    }

    /** The ledger of identities of a house, by its root. */
    public static function ledger(string $root): FileEnrollmentStore
    {
        return new FileEnrollmentStore($root . '/storage/identity/enrollments.json');
    }
}
