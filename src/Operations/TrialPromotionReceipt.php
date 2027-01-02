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

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\HtmlObservation;

/**
 * The observations and evidence returned by an applied trial.
 *
 * @internal
 */
final readonly class TrialPromotionReceipt
{
    /**
     * Observe the actual house after collapse. Seeding has to precede the first request.
     *
     * @param array{unjudged: list<array<string, mixed>>, room?: string}                    $routes
     * @param array<string, mixed>                                                          $directRecord
     * @param list<array{workspace: string, files: list<string>, conflicts?: list<string>}> $otherTrials
     *
     * @return array<string, mixed>
     */
    public static function describe(
        TrialPromotionPlan $plan,
        ?HouseRouteObserver $observer,
        array $routes,
        array $directRecord,
        array $otherTrials = [],
    ): array {
        // THE HOUSE LOOKS AT WHAT LANDED (greenhouse decisions/0494). A route is code, and this process booted
        // before that code existed — so a fresh process of the house requests the GET routes the touched
        // plugins declare, through its own front controller, and the receipt says what the house answered.
        // THE HOUSE SEEDS WHAT WAS DECLARED (greenhouse decisions/0574). A trial cannot write the house's store — it
        // lives in var/, which no trial copies or promotes — so the rows of a seed declaration that just landed are
        // saved now, by a fresh process of the house, BEFORE it looks at the pages that list them.
        $sown = $observer?->seed($plan->workspace->root, $plan->paths) ?? ['seeded' => []];

        $observation = $observer?->observe($plan->workspace->root, $plan->paths) ?? ['observed' => []];

        // THE PROMOTION EARNS ITS OWN VERB (greenhouse decisions/0463). Its receipt says what crossed
        // and where from; it does NOT carry forward what the trial observed. «Served in the copy» stays
        // a fact about the copy, and a fact about the house is observed in the house.
        return [
            'ok' => true,
            'promoted' => $plan->paths,
            // Which keys of a moved declaration store were joined into the house (decisions/0467).
            ...($plan->merges !== [] ? ['merged' => array_map(static fn (array $merge): array => $merge['touched'], $plan->merges)] : []),
            'evidence' => [
                'predicate' => 'promoted',
                'subject' => $plan->workspace->id,
                'environment' => ['kind' => 'house'],
                'from' => ['kind' => 'trial', 'workspace' => $plan->workspace->id],
                'paths' => $plan->paths,
            ],
            ...($sown['seeded'] !== [] ? ['seeded' => $sown['seeded']] : []),
            ...(isset($sown['error']) ? ['seed_error' => $sown['error']] : []),
            // Keep capabilities distinct from routes (0595). Pre-existing 5xx responses
            // remain visible as unjudged routes (0540).
            ...array_filter([
                'observed' => $observation['observed'],
                'unobserved' => $observation['unobserved'] ?? 0,
                'capabilities' => $observation['capabilities'] ?? [],
                'unjudged' => $routes['unjudged'],
            ]),
            // Where the routes were judged: confined, or UNCONFINED on a host without bwrap — said, never silent
            // (greenhouse decisions/0626, Rod's answer (a); the boot check's `boot_room`, decisions/0607).
            ...(isset($routes['room']) ? ['route_room' => $routes['room']] : []),
            ...(isset($observation['error']) ? ['observation_error' => $observation['error']] : []),
            ...($otherTrials !== [] ? ['other_trials_with_changes' => $otherTrials] : []),
            ...$directRecord,
            'note' => 'Promoted into the house. What the trial observed (served, passed) was observed in the '
                . 'copy; observe it here before claiming it about the house.' . self::whatTheHouseSowed($sown['seeded']) . self::whatTheHouseSaw($observation) . self::whatOtherTrialsHold($otherTrials),
        ];
    }

    /**
     * One concise sentence naming remaining open trials that still hold uncommitted changes, or empty when none do.
     *
     * @param list<array{workspace: string, files: list<string>, conflicts?: list<string>}> $otherTrials
     */
    private static function whatOtherTrialsHold(array $otherTrials): string
    {
        if ($otherTrials === []) {
            return '';
        }

        $parts = [];
        foreach ($otherTrials as $trial) {
            $files = implode(', ', $trial['files']);
            $hasConflicts = ($trial['conflicts'] ?? []) !== [];
            $parts[] = sprintf(
                '%s (%s — %s)',
                $trial['workspace'],
                $files,
                $hasConflicts ? 'conflicts with updated house, replay in a fresh trial' : 'promote or discard',
            );
        }

        return ' Other open trial(s) still hold uncommitted changes: ' . implode('; ', $parts) . '.';
    }

    /**
     * The house's own observation of what landed, in one sentence for the note — empty when it asked nothing.
     *
     * @param array{observed: list<array<string, mixed>>, capabilities?: list<array<string, mixed>>, error?: string, unobserved?: int} $observation
     */
    private static function whatTheHouseSaw(array $observation): string
    {
        if (isset($observation['error'])) {
            return ' The house could not be observed: ' . $observation['error'] . '.';
        }
        $declared = self::whatTheHouseSawDeclared($observation['capabilities'] ?? []);
        if ($observation['observed'] === []) {
            return (isset($observation['unobserved'])
                ? " Routes requiring a specific host were left unobserved ({$observation['unobserved']})."
                : '') . $declared;
        }
        $answers = array_map(TrialRouteObservation::answer(...), $observation['observed']);
        $htmlNotes = implode('', array_map(HtmlObservation::note(...), $observation['observed']));

        return ' The house requested the routes this promotion declares, the way a browser does: ' . implode('; ', $answers)
            . (isset($observation['unobserved']) ? "; {$observation['unobserved']} more were not requested" : '') . '.' . $htmlNotes . $declared;
    }

    /**
     * What the house read of the capabilities built where this landed, in one sentence — it read their declarations
     * and called nothing (greenhouse decisions/0595).
     *
     * @param list<array<string, mixed>> $capabilities
     */
    private static function whatTheHouseSawDeclared(array $capabilities): string
    {
        $said = [];
        foreach ($capabilities as $capability) {
            $operations = \is_array($capability['operations'] ?? null) ? $capability['operations'] : [];
            $said[] = sprintf('«%s» declares %d operation%s', (string) ($capability['subject'] ?? '?'), \count($operations), \count($operations) === 1 ? '' : 's');
        }

        return $said === [] ? '' : ' The house read what the capabilities built here declare, and called none of it: ' . implode('; ', $said) . '.';
    }

    /**
     * What the house seeded, in one sentence for whoever reads the receipt.
     *
     * @param list<array<string, mixed>> $seeded
     */
    private static function whatTheHouseSowed(array $seeded): string
    {
        $said = [];
        foreach ($seeded as $one) {
            $said[] = sprintf(
                'seeded %d row(s) of %s%s',
                (int) ($one['added'] ?? 0),
                (string) ($one['entity'] ?? '?'),
                isset($one['unseeded']) ? ' — ' . $one['unseeded'] : ((int) ($one['already'] ?? 0) > 0 ? ' (' . (int) $one['already'] . ' were already there)' : ''),
            );
        }

        return $said === [] ? '' : ' The house ' . implode('; ', $said) . '.';
    }
}
