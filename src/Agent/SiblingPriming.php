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

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionEvent;
use Milpa\EventStore\Event;

/**
 * Best-effort prerequisite priming for {@see CapabilityExercise} when a child capability's
 * mutating verbs all refuse on an empty store because a sibling plugin owns their parent records.
 *
 * @internal
 */
final class SiblingPriming
{
    /** Maximum number of sibling mutating primers run per exercise. */
    public const int MAX_PRIMERS = 8;

    /** Action suffixes prioritized first when priming sibling prerequisite records. */
    private const array CREATORS = ['create', 'add', 'register', 'new', 'store', 'insert', 'open', 'seed', 'init', 'make', 'alta', 'crear'];

    /** Destructive action suffixes skipped during sibling priming so newly seeded parent rows survive. */
    private const array DESTRUCTIVE = ['delete', 'remove', 'destroy', 'drop', 'purge', 'clear', 'reset', 'wipe', 'baja'];

    /**
     * Mutating operations declared by OTHER capabilities in prior promotion receipts of `$stream`,
     * keeping the latest promotion per sibling capability.
     *
     * @param list<Event> $stream
     *
     * @return list<string>
     */
    public static function mutatingInStream(array $stream, string $capability): array
    {
        $bySibling = [];
        foreach ($stream as $event) {
            if ($event->type !== SessionEvent::ToolCalled->value) {
                continue;
            }
            $raw = $event->payload['result'] ?? null;
            $decoded = \is_string($raw) ? json_decode($raw, true) : null;
            $capabilities = \is_array($decoded) && \is_array($decoded['capabilities'] ?? null) ? $decoded['capabilities'] : [];
            foreach ($capabilities as $entry) {
                if (!\is_array($entry)) {
                    continue;
                }
                $subject = $entry['subject'] ?? null;
                if (!\is_string($subject) || $subject === '' || $subject === $capability) {
                    continue;
                }
                $ops = \is_array($entry['operations'] ?? null) ? $entry['operations'] : [];
                $mutating = [];
                foreach ($ops as $op) {
                    if (\is_array($op) && ($op['mutating'] ?? null) === true && \is_string($op['name'] ?? null) && $op['name'] !== '') {
                        $mutating[] = $op['name'];
                    }
                }
                $bySibling[$subject] = $mutating;
            }
        }
        $names = $bySibling === [] ? [] : array_values(array_unique(array_merge(...array_values($bySibling))));
        sort($names);

        return $names;
    }

    /**
     * Orders non-destructive sibling primers with creation verbs first and caps at {@see self::MAX_PRIMERS}.
     *
     * @param list<string> $operations
     * @param list<string> $siblingMutating
     *
     * @return list<string>
     */
    public static function prioritize(array $operations, array $siblingMutating): array
    {
        $candidates = array_values(array_diff(array_unique($siblingMutating), $operations));
        sort($candidates);
        $creators = [];
        $others = [];
        foreach ($candidates as $op) {
            $parts = preg_split('/[:.\/_-]+/', strtolower($op)) ?: [];
            $action = $parts !== [] ? $parts[array_key_last($parts)] : '';
            if (\in_array($action, self::DESTRUCTIVE, true)) {
                continue;
            }
            if (\in_array($action, self::CREATORS, true)) {
                $creators[] = $op;
            } else {
                $others[] = $op;
            }
        }

        return \array_slice([...$creators, ...$others], 0, self::MAX_PRIMERS);
    }

    /**
     * Runs up to {@see self::MAX_PRIMERS} sibling primers inside `$copy`, capturing observed IDs and slugs
     * while ignoring sibling refusals or errors so setup never crashes or masks target failures.
     *
     * @param list<string>                                        $operations
     * @param list<string>                                        $siblingMutating
     * @param \Closure(TrialRun, int): array{0: string, 1: mixed} $classify
     *
     * @return array{0: int|string|null, 1: ?string}
     */
    public static function run(
        TrialWorkspace $copy,
        array $operations,
        array $siblingMutating,
        TrialRunner $runner,
        int $ceiling,
        int|string|null $observedId,
        ?string $observedSlug,
        \Closure $classify,
    ): array {
        foreach (self::prioritize($operations, $siblingMutating) as $primer) {
            try {
                $run = $runner->run($copy, $primer, self::hint($observedId, $observedSlug));
            } catch (\Throwable) {
                continue;
            }
            [$answer] = $classify($run, $ceiling);
            if ($answer === 'answered') {
                $observedId ??= ExerciseInput::extractId($run->output);
                $observedSlug ??= ExerciseInput::extractSlug($run->output);
            }
        }

        return [$observedId, $observedSlug];
    }

    /**
     * Build the runner hint JSON payload carrying any observed identifier and slug.
     *
     * @return array<string, int|string>
     */
    public static function hint(int|string|null $observedId, ?string $observedSlug): array
    {
        $hint = [];
        if ($observedId !== null) {
            $hint['observed_id'] = $observedId;
        }
        if ($observedSlug !== null) {
            $hint['observed_slug'] = $observedSlug;
        }

        return $hint;
    }
}
