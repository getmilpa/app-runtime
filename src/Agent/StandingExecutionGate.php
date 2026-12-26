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

use Milpa\AppRuntime\Standing\HouseStandingJudge;
use Milpa\AppRuntime\Standing\NotAbsorbed;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Console\Http\OperationRefusedException;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\PolicyGate;

/**
 * Coordinates standing-grant lending, gate refusal enrichment, witnessed instrument runs,
 * and locked absorption around {@see PluginAuthoringPolicy}.
 */
final class StandingExecutionGate
{
    /**
     * @param \Closure(): HouseStandingJudge           $standing
     * @param \Closure(OperationId|string): ?Operation $operationNamed
     * @param \Closure(OperationId|string): ?string    $answeredTwice
     */
    public function __construct(
        private readonly string $root,
        private readonly \Closure $standing,
        private readonly \Closure $operationNamed,
        private readonly \Closure $answeredTwice,
    ) {
    }

    /**
     * Prepare the caller context as the tool runtime's gate sees it for one call.
     *
     * @param array<string, mixed>|null $arguments
     */
    public function contextFor(ToolContext $context, string $tool, ?array $arguments, ?CapabilityAdmissions $admissions): ToolContext
    {
        $context = HouseStandingJudge::withoutLent($context);
        $effectiveAdmissions = $context->hasScope('*') ? null : $admissions;
        $verb = $effectiveAdmissions?->seatOf($context->principal) === null ? null : $effectiveAdmissions->verb($tool);
        $words = $verb === null ? [] : array_values(array_diff($verb->operation->scopes, $context->scopes));
        if ($words !== []) {
            $context = new ToolContext(
                principal: $context->principal,
                channel: $context->channel,
                scopes: [...$context->scopes, ...$words],
                request_id: $context->request_id,
                ip: $context->ip,
                userAgent: $context->userAgent,
                extra: $context->extra,
                mode: $context->mode,
                resultBudget: $context->resultBudget,
            );
        }
        $operation = $verb === null ? ($this->operationNamed)($tool) : null;
        if ($operation === null) {
            return $context;
        }
        $standing = ($this->standing)();
        if ($arguments === null) {
            $lent = $standing->offers($context, $operation, $this->operationNamed, $this->answeredTwice);

            return $lent === [] ? $context : HouseStandingJudge::withLent($context, $tool, $lent);
        }
        $lent = $standing->lends($context, $operation, $standing->decide($context, $operation, $arguments, $this->operationNamed, $this->answeredTwice));

        return $lent === [] ? $context : HouseStandingJudge::withLent($context, $tool, $lent);
    }

    /**
     * Append the standing judge's refusal when a seat's call was refused at the gate for a missing word.
     *
     * @param list<string>         $scopes
     * @param array<string, mixed> $arguments
     */
    public function refusalAtTheGate(ToolContext $seen, string $tool, array $scopes, array $arguments, ?string $said = null, bool $written = true): ?string
    {
        $scoped = (new PolicyGate())->authorizeScopes($seen, $tool, $scopes);
        if ($scoped->allowed || ($said !== null && $said !== $scoped->reason)) {
            return null;
        }
        $operation = ($this->operationNamed)($tool);
        $standing = ($this->standing)();
        $decided = $operation === null ? null : $standing->decide(HouseStandingJudge::withoutLent($seen), $operation, $arguments, $this->operationNamed, $this->answeredTwice);
        $because = $decided?->refusal();
        if ($decided === null || $because === null) {
            return null;
        }
        if ($written) {
            $standing->refused($decided);
        }

        return $scoped->reason . ' ' . $because;
    }

    /**
     * Wrap an in-process operation run with instrument/watcher witnessing and writer budget checks.
     *
     * @param array<string, mixed> $input
     * @param \Closure(): mixed    $run
     */
    public function executeWitnessed(Operation $operation, array $input, ?ToolContext $authority, \Closure $run): mixed
    {
        $standing = ($this->standing)();
        $noted = $standing->witnessing($operation, $input);
        if ($noted !== null) {
            $denied = $standing->overspent($authority);
            if ($denied !== null) {
                throw new OperationRefusedException($denied, 409, 'standing_stopped');
            }
        }
        $result = $run();
        if ($noted !== null) {
            $standing->witnessed($noted, $operation, $input, $result, $authority, true);
        }

        return $result;
    }

    /**
     * Judge and witness a run that leaves this process (confined work or trial rehearsal).
     *
     * @template T
     *
     * @param array<string, mixed> $input
     * @param \Closure(): T        $run
     * @param \Closure(T): mixed   $answered
     *
     * @return T
     *
     * @throws NotAbsorbed when the judge refuses the run
     */
    public function crossing(?ToolContext $authority, Operation $operation, array $input, \Closure $run, \Closure $answered): mixed
    {
        $context = HouseStandingJudge::withoutLent($authority ?? ToolContext::cli());
        $standing = ($this->standing)();
        $noted = $standing->witnessing($operation, $input);
        if ($noted !== null && ($denied = $standing->overspent($authority)) !== null) {
            throw new NotAbsorbed($denied);
        }
        $heard = static function (mixed $result) use ($standing, $noted, $operation, $input, $answered, $authority): mixed {
            if ($noted !== null) {
                $standing->witnessed($noted, $operation, $input, $answered($result), $authority, false);
            }

            return $result;
        };
        if ($standing->decide($context, $operation, $input, $this->operationNamed, $this->answeredTwice)?->named() !== true) {
            return $heard($run());
        }

        return $heard($this->underAGrant($context, $operation, $input, $run, $answered));
    }

    /**
     * Re-judge under the standing-book lock, record absorption before running, and check post-run consumption.
     *
     * @template T
     *
     * @param array<string, mixed>      $input
     * @param \Closure(): T             $run
     * @param (\Closure(T): mixed)|null $answered
     *
     * @return T|array<array-key, mixed>
     *
     * @throws NotAbsorbed when the grant no longer stands or the line could not be written
     */
    public function underAGrant(ToolContext $context, Operation $operation, array $input, \Closure $run, ?\Closure $answered = null): mixed
    {
        $standing = ($this->standing)();
        $denied = $standing->overspent($context);
        if ($denied !== null) {
            throw new NotAbsorbed($denied);
        }
        try {
            $absorbed = $standing->absorbing($context, $operation, $input, $this->operationNamed, $this->answeredTwice);
        } catch (\RuntimeException $unwritten) {
            // The caller may be on the other side of a network: the book is named by its place in the house.
            throw new NotAbsorbed(str_replace(rtrim($this->root, '/') . '/', '', $unwritten->getMessage()), previous: $unwritten);
        }
        if ($absorbed?->passes() !== true) {
            if ($absorbed !== null) {
                $standing->refused($absorbed);
            }
            throw new NotAbsorbed($absorbed?->refusal() ?? "No standing grant names this call of «{$operation->name}» any more: the one it was judged under is gone. Nothing ran.");
        }
        try {
            $result = $run();
        } catch (\Throwable $failure) {
            $standing->absorbed($absorbed, $operation, null, false);
            throw $failure;
        }
        try {
            $filling = \is_array($result) && !isset($result['standing_book']) ? StandingLedger::forRoot($this->root)->nearlyFull() : null;

            return $filling === null ? $result : $result + ['standing_book' => $filling];
        } finally {
            $said = $answered !== null ? $answered($result) : $result;
            $standing->absorbed($absorbed, $operation, $said, $answered === null || $said !== null);
        }
    }
}
