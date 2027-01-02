<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/** A bounded, actionable front matter for a complete native trial failure. */
final class TrialFailureSummary
{
    private const ERROR_CHARS = 4096;

    /**
     * The original output and stderr remain in the failure envelope. This summary goes first so a
     * bounded tool projection can show what failed and what transition is useful without forcing an
     * agent to page through incidental stack traces or rendered state envelopes.
     *
     * ── `next` NAMES A CALL THE HOUSE RUNS (greenhouse decisions/0571) ──────────────────────────────
     *
     * It used to send every rejected `implement` to `edit` with a recorded source, while that door took
     * three phases of four, no test class, and nothing from an unrestricted caller. Rod's second live run
     * followed it, was asked to confirm the call, said yes, and the house refused what he had approved
     * (evidence/1099). So whoever ran the trial says whether {@see RecordedEdit::admits()} this rejection,
     * and the hint names the recorded door only then.
     *
     * @param array<string, mixed>|null $output
     * @param array<string, mixed>      $arguments
     * @param bool                      $recorded  whether `edit` with `source` takes this rejection as its producer
     *
     * @return array<string, mixed>
     */
    public static function from(string $operation, ?array $output, string $stderr, array $arguments, bool $recorded = false, ?TrialStagingState $state = null): array
    {
        $diagnostic = \is_array($output['diagnostic'] ?? null) ? $output['diagnostic'] : [];
        $counts = \is_array($diagnostic['result'] ?? null) ? $diagnostic['result'] : [];
        if ($counts === []) {
            foreach (['ran', 'tests', 'assertions', 'failures', 'errors'] as $name) {
                if (\array_key_exists($name, $output ?? [])) {
                    $counts[$name] = $output[$name];
                }
            }
        }
        $error = $output['error'] ?? $output['output'] ?? null;
        $mode = \is_string($arguments['mode'] ?? null) ? $arguments['mode'] : null;

        return array_filter([
            'schema' => 'milpa.trial-failure-summary/v1',
            'complete' => true,
            'operation' => $operation,
            'phase' => \is_string($diagnostic['phase'] ?? null) ? $diagnostic['phase'] : null,
            'subject' => \is_string($diagnostic['subject'] ?? null) ? $diagnostic['subject'] : null,
            'judge' => \is_string($diagnostic['selector'] ?? null) ? $diagnostic['selector'] : null,
            'candidate_sha256' => \is_string($diagnostic['submitted_sha256'] ?? null) ? $diagnostic['submitted_sha256'] : null,
            'counts' => $counts === [] ? null : $counts,
            'error_excerpt' => \is_string($error) && $error !== '' ? self::excerpt($error) : null,
            'stderr' => $stderr === '' ? null : ['chars' => mb_strlen($stderr, 'UTF-8'), 'sha256' => hash('sha256', $stderr)],
            ...($state?->feedback() ?? []),
            'next' => $state !== null && ($state->manualOnly() || $mode === 'finish')
                ? $state->project()['note'] : self::next($operation, $mode, $diagnostic, $recorded),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function excerpt(string $error): string
    {
        if (mb_strlen($error, 'UTF-8') <= self::ERROR_CHARS) {
            return $error;
        }
        $half = intdiv(self::ERROR_CHARS - 32, 2);

        return mb_substr($error, 0, $half, 'UTF-8')
            . "\n… diagnostic middle omitted …\n"
            . mb_substr($error, -$half, null, 'UTF-8');
    }

    /** @param array<string, mixed> $diagnostic */
    private static function next(string $operation, ?string $mode, array $diagnostic, bool $recorded): string
    {
        if ($operation === 'implement' && $mode === 'finish') {
            return 'Read the current host staging state before another attempt.';
        }
        if ($operation === 'implement') {
            // WHEN THE CURE IS NOT IN THE FILE, THE HINT DOES NOT SEND THE AGENT BACK TO THE FILE (greenhouse
            // evidence/1156). Two refusals of the landing gate say themselves what cures them, and neither cure is
            // a corrected body: beside them «resubmit the corrected file» is a second instruction, and it came first.
            $phase = $diagnostic['phase'] ?? null;
            if ($phase === 'collaborators') {
                return 'This file can be right as it is: what run() takes is handed by the entry that lists the '
                    . 'operation in its plugin, not by this class. Make the edit this refusal writes out on the plugin '
                    . 'class — a plain edit with find and replace, and no source —, then send this same '
                    . 'implement again.';
            }
            if ($phase === 'behavior' && self::names($diagnostic['scaffolds'] ?? null)) {
                return 'This file can be right as it is: its judge names operations that are still scaffolds, and no '
                    . 'judge goes green over a scaffold. Fill those first, in the order this refusal gives, '
                    . 'and send this same implement again.';
            }
            // The construction or behavioral judge can be right about the class and the cure still lie elsewhere:
            // a missing container binding lands on the plugin class, and a contract change may require updating a
            // collaborator or test in the same trial workspace first.
            $elsewhere = match ($phase) {
                'container' => ' If the cure is to register what the constructor asks for, land that first with edit on the plugin class.',
                'behavior' => ' If the failing test expects the old contract or depends on a collaborator change, update the collaborator or the test class in the same trial workspace first, then re-apply.',
                default => '',
            };
            if (!$recorded) {
                return 'Resubmit the complete corrected file with implement. This rejection is not a recorded '
                    . 'source: edit with source would be refused.' . $elsewhere;
            }
            $sha = \is_string($diagnostic['submitted_sha256'] ?? null) ? $diagnostic['submitted_sha256'] : '<candidate_sha256>';

            return 'Repair the recorded proposal with edit instead of reconstructing it: use source.session=current '
                . 'session, source.seq=this failed tool-call seq, source.sha256=' . $sha
                . ', and exact find/replace edits. Do not resubmit the complete file.' . $elsewhere;
        }

        return 'Repair the named failure before running this test again.';
    }

    /** Whether the gate named at least one thing, and nothing that is not a name. */
    private static function names(mixed $named): bool
    {
        return \is_array($named) && $named !== [] && array_is_list($named)
            && array_filter($named, static fn (mixed $name): bool => \is_string($name) && $name !== '') === $named;
    }
}
