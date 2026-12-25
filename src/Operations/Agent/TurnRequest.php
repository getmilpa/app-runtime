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

use Milpa\AiGateway\OptionTable;
use Milpa\AiGateway\PlanBoard;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * One run of the model: what it is asked, with which tools, under which gate, for how many steps.
 */
final readonly class TurnRequest
{
    /**
     * @param \Closure(): void                 $onStep   heard after each step
     * @param array<int, array<string, mixed>> $history  what was already said in this session, empty without one
     * @param ToolCallGate|null                $gate     who judges each call
     * @param OptionTable|null                 $table    where a withdrawn tool leaves the catalogue
     * @param ToolCallRecorder|null            $recorder who writes each call down, kept apart from who judges it
     * @param PlanBoard|null                   $board    the plan put back in front of the agent
     */
    public function __construct(
        public string $prompt,
        public int $steps,
        public ToolRegistry $registry,
        public ModelCredential $credential,
        public \Closure $onStep,
        public array $history = [],
        public ?ToolCallGate $gate = null,
        public ?OptionTable $table = null,
        public ?ToolCallRecorder $recorder = null,
        public ?PlanBoard $board = null,
    ) {
    }

    /**
     * The same run in the order the overridable `ask()` declares its parameters.
     *
     * @return array{string, int, ToolRegistry, string, string, string, \Closure, array<int, array<string, mixed>>, ToolCallGate|null, OptionTable|null, ToolCallRecorder|null, PlanBoard|null}
     */
    public function arguments(): array
    {
        return [
            $this->prompt,
            $this->steps,
            $this->registry,
            $this->credential->provider,
            $this->credential->key,
            $this->credential->model,
            $this->onStep,
            $this->history,
            $this->gate,
            $this->table,
            $this->recorder,
            $this->board,
        ];
    }
}
