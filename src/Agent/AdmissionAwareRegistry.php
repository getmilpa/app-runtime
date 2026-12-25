<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\PolicyGate;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ToolRuntime\ToolResult;

/**
 * The registry a leg calls through, judging a seat's call to a built verb the house's way (greenhouse
 * decisions/0590).
 *
 * Everything is the wrapped registry's — its tools, its definitions, its gate's policy. Two things differ, and
 * both only for a seat calling a verb of a capability built in this house: the gate it hands out
 * ({@see AdmissionAwareGate}) and the call itself are asked with that verb's own declared words in hand, for that
 * one call. The tool runtime asks for the word first; this is what lets the house's policy be the one that answers
 * — did a person admit this verb — instead of a word its author chose. No other tool sees those words, and nothing
 * is written to the seat.
 */
final class AdmissionAwareRegistry extends ForwardingToolRegistry
{
    private readonly AdmissionAwareGate $gate;

    public function __construct(ToolRegistry $inner)
    {
        parent::__construct($inner);
        $this->gate = new AdmissionAwareGate($inner->getPolicyGate());
    }

    /** The registry this one wraps. */
    public function inner(): ToolRegistry
    {
        return $this->inner;
    }

    /**
     * Call through the wrapped registry, as the caller is to be seen for this one tool.
     *
     * @param array<string, mixed> $args
     */
    public function call(string $name, array $args, ?ToolContext $ctx = null): ToolResult
    {
        return $this->runWithAdmission($name, $args, $ctx, fn (?ToolContext $seen): ToolResult => $this->inner->call($name, $args, $seen));
    }

    /**
     * Runs the wrapped registry's pre-dispatch pipeline with a custom executor under the same admission context.
     *
     * @param array<string, mixed> $args
     */
    public function executeWith(string $name, array $args, ?ToolContext $ctx, \Closure $executor): ToolResult
    {
        return $this->runWithAdmission($name, $args, $ctx, fn (?ToolContext $seen): ToolResult => $this->inner->executeWith($name, $args, $seen, $executor));
    }

    /** The wrapped registry's gate, asked the house's way. */
    public function getPolicyGate(): PolicyGate
    {
        return $this->gate;
    }

    /**
     * @param array<string, mixed>               $args
     * @param \Closure(?ToolContext): ToolResult $dispatch
     */
    private function runWithAdmission(string $name, array $args, ?ToolContext $ctx, \Closure $dispatch): ToolResult
    {
        $seen = $ctx === null ? null : $this->gate->contextFor($ctx, $name, $args);
        $result = $dispatch($seen);
        if ($result->success || $seen === null) {
            return $result;
        }
        // REFUSED FOR A WORD THE SEAT LACKS, UNDER A STANDING GRANT THAT DOES NOT STAND (greenhouse decisions/0615):
        // nothing was lent, and the refusal says why — and, this being the call itself, the house writes it down.
        $policy = PluginAuthoringPolicy::behind($this->inner->getPolicyGate()->getCallPolicy());
        $refusal = $policy !== null
            ? $policy->refusalAtTheGate($seen, $name, array_values($this->inner->getDefinition($name)->scopes ?? []), $args, $result->error)
            : null;

        return $refusal === null ? $result : new ToolResult(false, $result->data, null, $refusal, $result->meta);
    }
}
