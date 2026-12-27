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

namespace Milpa\AppRuntime\Console;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SessionSequenceReceipts;
use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\Auth\AuthContext;
use Milpa\Command\Operation;
use Milpa\Console\SequenceReceipts;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;

/**
 * The house one invocation of `coa` works on: its root, the kernel it boots and the catalogue it offers.
 *
 * The kernel boots at the first question that needs it and never before: the commands that explain or repair a house
 * that does not boot are built over this very object, and must not boot it by existing.
 */
final readonly class ConsoleHouse
{
    /**
     * Hold where the app lives and how its kernel and its operations are reached.
     *
     * @param \Closure(): Kernel          $kernel     the kernel of this invocation, booted once
     * @param \Closure(): list<Operation> $operations the catalogue of this invocation, resolved once
     * @param \Closure(): ?SessionStore   $sessions   the sessions of this app, or null when the agent package is not here
     */
    public function __construct(public string $root, private \Closure $kernel, private \Closure $operations, private \Closure $sessions)
    {
    }

    /** The kernel of this invocation. */
    public function kernel(): Kernel
    {
        return ($this->kernel)();
    }

    /** The container of that kernel. */
    public function container(): DIContainerInterface
    {
        return $this->kernel()->container();
    }

    /**
     * What this app knows how to do.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return ($this->operations)();
    }

    /** What of that can work here now, by the command it is typed as (greenhouse decisions/0674). */
    public function readiness(): HouseReadiness
    {
        $operations = $this->operations();

        return ReadinessChecks::in($this->container())->of($operations, $this->root)->named(CommandName::of(...));
    }

    /** Who a token presented in the environment names, or null when none is presented. */
    public function identity(): ?AuthContext
    {
        return PresentedToken::identity($this->container());
    }

    /** The configuration this app resolves against, or null when its kernel cannot answer. */
    public function config(): ?Config
    {
        try {
            $container = $this->container();
        } catch (\Throwable) {
            return null;
        }
        $config = $container->has(Config::class) ? $container->get(Config::class) : null;

        return $config instanceof Config ? $config : null;
    }

    /** The sessions of this app, or null when the agent package is not here. */
    public function sessions(): ?SessionStore
    {
        return ($this->sessions)();
    }

    /**
     * Where the sequences of this house keep their receipts — the book every door cites from.
     *
     * ONE SIGNATURE PER SEQUENCE (greenhouse decisions/0458, 0500): the first signed call of a session keeps its
     * receipt there, and the calls that continue it cite it instead of signing again. Without the agent package there
     * are no sessions, and nothing to cite.
     */
    public function receipts(): ?SequenceReceipts
    {
        return class_exists(SessionStore::class) ? new SessionSequenceReceipts(fn (): ?SessionStore => $this->sessions()) : null;
    }

    /** The script a supervisor starts its children with — this app's `bin/coa`. */
    public function script(): string
    {
        $script = $this->root . '/bin/coa';

        return is_file($script) ? $script : (string) (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: $script);
    }
}
