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

use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\CapabilityAdmissions;
use Milpa\AppRuntime\Agent\HouseExecutedWork;
use Milpa\AppRuntime\Support\AppRoot;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;

/**
 * How the agent's collaborators reach the app they run in: its kernel, its configuration and its root.
 *
 * Everything is looked up at the point of use: a container may finish booting between two calls, and a service bound
 * late must take effect.
 */
final readonly class HouseAccess
{
    /** Hold the app's container; nothing is read from it yet. */
    public function __construct(public DIContainerInterface $container)
    {
    }

    /** The booted kernel, or null when this app has none. */
    public function kernel(): ?Kernel
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;

        return $kernel instanceof Kernel ? $kernel : null;
    }

    /** The app's typed configuration, or null when none is bound. */
    public function config(): ?Config
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;

        return $config instanceof Config ? $config : null;
    }

    /** The app's root, or null when its location cannot be told — redaction is then a no-op. */
    public function root(): ?string
    {
        try {
            return AppRoot::of($this->container, 'agent');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether a person's admission covers an operation for a principal, memoized for one invocation — or null without a kernel.
     *
     * @return (\Closure(string, ?string): ?bool)|null
     */
    public function admittedWork(TurnMemo $memo): ?\Closure
    {
        if ($memo->admittedWork !== false) {
            return $memo->admittedWork;
        }
        $kernel = $this->kernel();
        try {
            return $memo->admittedWork = $kernel === null ? null
                : HouseExecutedWork::admittedBy(CapabilityAdmissions::forRoot($kernel->root(), BuiltCapabilities::of($kernel)));
        } catch (\Throwable) {
            return $memo->admittedWork = null;
        }
    }

    /**
     * Lazy invocation-scoped resolver that observes memo resets when capabilities grow mid-leg, or null without a kernel.
     *
     * @return (\Closure(string, ?string): ?bool)|null
     */
    public function admittedWorkResolver(TurnMemo $memo): ?\Closure
    {
        return $this->kernel() === null ? null : function (string $operation, ?string $principal) use ($memo): ?bool {
            $judge = $this->admittedWork($memo);

            return $judge === null ? null : $judge($operation, $principal);
        };
    }

    /** A script this package ships for a confined process, by its file name. */
    public static function resource(string $name): string
    {
        return \dirname(__DIR__, 3) . '/resources/' . $name;
    }
}
