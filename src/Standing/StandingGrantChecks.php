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

namespace Milpa\AppRuntime\Standing;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\Command\Standing\GrantCondition;
use Milpa\Command\Standing\GrantState;
use Milpa\Command\Standing\StandingGrant;
use Milpa\Console\McpProjector;

/**
 * Pre-append validation and operation pinning for `standing:grant`.
 *
 * @internal
 */
final class StandingGrantChecks
{
    /**
     * TAKING A GRANT OUT OF THE WAY IS HELD TO THE STANDARD OF REINSTATING IT (greenhouse decisions/0615, «Lo que la
     * revisión encontró», 6): whoever supersedes answers for the seats of the grant it replaces, and when that
     * grant is suspended the new one names the very suspension it lifts.
     */
    public static function checkSupersedes(StandingGrant $grant, GrantRecord $older, StandingBook $book, string $fingerprint): ?string
    {
        if (\in_array($older->state, [GrantState::Revoked, GrantState::Superseded], true)) {
            return \sprintf('«%s» is already %s: there is nothing to supersede — give «%s» without «supersedes» — nothing was granted', $older->grant->id, $older->state->value, $grant->id);
        }
        $notTheirs = $book->notAPersonFor($fingerprint, $older->grant->to);
        if ($notTheirs !== null) {
            return "«{$grant->id}» supersedes «{$older->grant->id}», and {$notTheirs} — nothing was granted";
        }
        if ($older->state === GrantState::Suspended && $grant->lifts !== $older->suspension) {
            return \sprintf(
                '«%1$s» is %4$s (%2$s). A grant that supersedes it takes that stop out of the way, which is growing back: it names the stop it lifts — add "lifts": "%2$s" to «%3$s»%5$s — nothing was granted',
                $older->grant->id,
                (string) $older->suspension,
                $grant->id,
                $older->stopped ? 'stopped' : 'suspended',
                $older->stopped ? '' : ' — or a person lifts it first',
            );
        }
        if ($older->state !== GrantState::Suspended && $grant->lifts !== null) {
            return "«{$grant->id}» says it lifts a suspension of «{$older->grant->id}», and no suspension stands on it — nothing was granted";
        }

        return null;
    }

    /**
     * Validate and pin every covered operation, collecting ceiling and seat-scope warnings.
     *
     * @return array{operations: array<string, string>, warnings: list<string>}|string
     */
    public static function pinCoveredOperations(
        StandingGrant $grant,
        PluginAuthoringPolicy $policy,
        FileEnrollmentStore $enrollments,
        string $root,
    ): array|string {
        $warnings = [];
        $operations = [];
        foreach ($grant->covers as $act) {
            $operation = $policy->operationNamed($act->operation);
            if ($operation === null) {
                return 'this house has no operation `' . $act->operation->forCli() . '` to grant — nothing was granted';
            }
            $twice = $policy->answeredTwice($act->operation);
            if ($twice !== null) {
                return $twice . '. One of them takes another name first — nothing was granted';
            }
            // A VERB OF A CAPABILITY BUILT IN THIS HOUSE IS NOT GRANTED (decided by Rod, 2026-10-12). What opens such
            // a verb to a seat is a person's admission of that verb (greenhouse decisions/0590).
            $built = $policy->admissions()?->verb($operation->name);
            if ($built !== null) {
                return \sprintf(
                    '`%s` is a verb of «%s», a capability built in this house. What opens it to a seat is a person admitting that verb, not a standing grant: one over it would never lend — nothing was granted',
                    $act->operation->forCli(),
                    $built->capability,
                );
            }
            $refusal = GrantableOperation::refusal($operation);
            if ($refusal !== null) {
                return $refusal . ' — nothing was granted';
            }
            // What the operation IS today, written beside the grant.
            $pin = OperationPin::of($operation, $root);
            if ($pin === null) {
                return \sprintf('`%s` cannot be pinned: %s. A grant is given over what an operation is — nothing was granted', $act->operation->forCli(), (string) OperationPin::whyNot($operation, $root));
            }
            $operations[$act->operation->canonical] = $pin;
            if (!$operation->effectCeiling()->isNoWiderThan($grant->ceiling)) {
                $warnings[] = \sprintf('`%s` can do more than this grant\'s ceiling allows: only calls whose arguments bring its effect under the ceiling will pass', $act->operation->forCli());
            }
            foreach ($grant->to as $seat) {
                $held = array_values(array_intersect($enrollments->scopesFor($seat) ?? [], $operation->scopes));
                if ($held !== []) {
                    $warnings[] = \sprintf('seat …%s already holds «%s» on its own: from now on this grant governs its calls to `%s` that the grant names', substr($seat, -16), implode('», «', $held), $act->operation->forCli());
                }
            }
        }

        return ['operations' => $operations, 'warnings' => $warnings];
    }

    /**
     * Validate and pin condition instruments and the falsifier's watcher, collecting off-process warnings.
     *
     * @return array{instruments: array<string, string>, warnings: list<string>}|string
     */
    public static function pinInstrumentsAndWatcher(StandingGrant $grant, PluginAuthoringPolicy $policy, string $root): array|string
    {
        $speakerError = self::checkSpeakers($grant, $policy);
        if ($speakerError !== null) {
            return $speakerError;
        }
        $instruments = self::pinConditions($grant, $policy, $root);
        if (\is_string($instruments)) {
            return $instruments;
        }
        $watcher = $policy->operationNamed($grant->falsifier->watcher->operation);
        if ($watcher === null) {
            return \sprintf('falsifier «%s» is watched by `%s`, which this house does not have. A position nothing watches is not granted — nothing was granted', $grant->falsifier->name, $grant->falsifier->watcher->operation->forCli());
        }
        $pin = OperationPin::of($watcher, $root);
        if ($pin === null) {
            return \sprintf('falsifier «%s» is watched by `%s`, which this house cannot pin: %s. It could not tell the day another watcher took its name — nothing was granted', $grant->falsifier->name, $grant->falsifier->watcher->operation->forCli(), (string) OperationPin::whyNot($watcher, $root));
        }
        $instruments[$grant->falsifier->watcher->operation->canonical] = $pin;

        return [
            'instruments' => $instruments,
            'warnings' => self::collectElsewhereWarnings($grant, $policy, $watcher),
        ];
    }

    private static function checkSpeakers(StandingGrant $grant, PluginAuthoringPolicy $policy): ?string
    {
        $speakers = [
            ...array_map(
                static fn (GrantCondition $condition): array => [$condition->by->operation, \sprintf('condition «%s» is measured by', $condition->name)],
                $grant->conditions,
            ),
            [$grant->falsifier->watcher->operation, \sprintf('falsifier «%s» is watched by', $grant->falsifier->name)],
        ];
        foreach ($speakers as [$named, $role]) {
            $twice = $policy->answeredTwice($named);
            if ($twice !== null) {
                return \sprintf('%s `%s`, and %s. One of them takes another name first — nothing was granted', $role, $named->forCli(), $twice);
            }
            $speaker = $policy->operationNamed($named);
            $built = $speaker === null ? null : $policy->admissions()?->verb($speaker->name);
            if ($built !== null) {
                return \sprintf('%s `%s`, a verb of «%s», a capability built in this house. Before a person admits it a seat only rehearses such a verb, in a copy where this house hears nothing: it does not measure or watch a standing grant — nothing was granted', $role, $named->forCli(), $built->capability);
            }
            if ($speaker !== null && \in_array(McpProjector::toolName($speaker->name), PluginAuthoringPolicy::BUILD, true)) {
                return \sprintf('%s `%s`, an authoring call: it runs in a trial, and what it answers there is not read as a measurement or as a watcher\'s sign — nothing was granted', $role, $named->forCli());
            }
        }

        return null;
    }

    /**
     * @return array<string, string>|string
     */
    private static function pinConditions(StandingGrant $grant, PluginAuthoringPolicy $policy, string $root): array|string
    {
        $instruments = [];
        foreach ($grant->conditions as $condition) {
            $instrument = $policy->operationNamed($condition->by->operation);
            $pin = $instrument?->instrumentDigest() === null ? null : OperationPin::of($instrument, $root);
            if ($pin === null) {
                return \sprintf(
                    'condition «%s» is measured by `%s`, and this house cannot use it as an instrument: %s. A condition nothing can measure does not fit in a grant — nothing was granted',
                    $condition->name,
                    $condition->by->operation->forCli(),
                    $instrument === null ? 'it does not exist here' : ($instrument->instrumentDigest() === null ? 'it does not say what it acts on, or its handler cannot be read' : (string) OperationPin::whyNot($instrument, $root)),
                );
            }
            $instruments[$condition->by->operation->canonical] = $pin;
        }

        return $instruments;
    }

    /**
     * @return list<string>
     */
    private static function collectElsewhereWarnings(StandingGrant $grant, PluginAuthoringPolicy $policy, \Milpa\Command\Operation $watcher): array
    {
        $warnings = [];
        foreach ($grant->conditions as $condition) {
            $instrument = $policy->operationNamed($condition->by->operation);
            if ($instrument !== null && $policy->runsElsewhereOnALeg($instrument)) {
                $warnings[] = \sprintf('`%s`, which measures condition «%s», is an operation a leg with trials on runs outside its own process: from such a run this house hears a no, and never a yes. A yes that counts for this grant is measured in the house\'s own process — at a terminal', $condition->by->operation->forCli(), $condition->name);
            }
        }
        if ($policy->runsElsewhereOnALeg($watcher)) {
            $warnings[] = \sprintf('`%s`, which watches falsifier «%s», is an operation a leg with trials on runs outside its own process: from such a run this house hears «fired», and never a sign of life. This grant lends only while its watcher is run in the house\'s own process — at a terminal — every %d s at most', $grant->falsifier->watcher->operation->forCli(), $grant->falsifier->name, $grant->falsifier->withinSeconds);
        }

        return $warnings;
    }
}
