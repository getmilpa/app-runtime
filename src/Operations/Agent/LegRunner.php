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

use Milpa\AppRuntime\Agent\FatalTermination;
use Milpa\Command\InvocationContext;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * One leg: a line of phases — admitted, opened, seated, attempted, reported — where each may answer in its place.
 */
final readonly class LegRunner
{
    /** Hold the phases of a leg, in the order they run. */
    public function __construct(
        private TurnMemo $memo,
        private LegEntry $entry,
        private LegOpening $opening,
        private LegSeat $seat,
        private LegAttempt $attempt,
        private LegReport $report,
    ) {
    }

    /**
     * Run it, disarmed on every way out (greenhouse decisions/0517): the line check arms the record of a death as soon as it
     * passes, and a leg that returns early must not leave it armed for whatever the process does next.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function run(array $input, ?InvocationContext $caller, ?ToolContext $authority): array
    {
        $producers = $this->memo->debtProducers;
        $this->memo->debtProducers = [];
        try {
            $leg = $this->entry->admit($input, $caller, $authority);
            if (!$leg instanceof Leg) {
                return $leg;
            }
            $refused = $this->opening->open($leg);
            if ($refused !== null) {
                return $refused;
            }
            $tools = $this->seat->seat($leg);
            if (!$tools instanceof SeatedTools) {
                return $tools;
            }

            return $this->attempt->run($leg, $tools) ?? $this->report->of($leg, $tools->registry);
        } finally {
            $this->memo->debtProducers = $producers;
            FatalTermination::disarm();
        }
    }
}
