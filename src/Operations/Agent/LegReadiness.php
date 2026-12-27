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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\Console\McpProjector;
use Milpa\EventStore\Event;

/**
 * What could work in this house when a leg started: read once, handed to its door, and kept in the session's log
 * (greenhouse decisions/0674, over the rule D of 0601).
 *
 * WHY IT IS KEPT. A session is judged by its log, and a log that says a verb was never called did not say whether it
 * could have been. This is the step between «installed» and «offered»: with it, a failure of the house is not read as
 * one of whoever worked in it.
 */
final readonly class LegReadiness
{
    /**
     * The event it is kept under: the tools of the house by state, with what each one lacks, and a digest of the three
     * lists, so that two legs are compared without reading them. Never an argument and never a value.
     */
    public const EVENT = 'session.readiness_fixed';

    /** Hold the leg and the house it runs in. */
    public function __construct(private AgentHost $host, private HouseAccess $house)
    {
    }

    /** The state of every operation the leg started with, by the name its tool has. */
    public function asTheLegStarts(): HouseReadiness
    {
        $scope = $this->host->scope();
        $readiness = ReadinessChecks::in($this->house->container)
            ->of($scope->catalogue, $this->house->root())
            ->named(McpProjector::toolName(...));
        // The session whose stream records what the model is handed: a sub-agent's, for its turn.
        $session = $scope->intakeSession ?? $scope->session;
        $events = $this->host->events();
        if ($session !== null && $scope->catalogue !== [] && $events !== null) {
            $kept = $readiness->toArray();
            $events->append(new Event(
                streamId: SessionStore::PREFIX . $session,
                type: self::EVENT,
                payload: $kept + ['digest' => 'sha256:' . hash('sha256', json_encode($kept, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE))],
                seq: $events->nextSeq(),
            ));
        }

        return $readiness;
    }
}
