<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/**
 * File consultations for an assembly continuation or reset must include one staging sibling in its
 * plugin. The observer identifies the consulted path; this class does not guess a class filename or
 * grant authority. Inline content, new assemblies and unobserved staging retain the unknown fallback.
 */
final readonly class AuthoringInputWitness extends TrialInputWitness
{
    /** A class as `implement` takes it and `allowed_next` names it: bare or qualified, never a path. */
    private const CLASS_SELECTOR = '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    /**
     * Bind the pre-image, native judgment and router-owned workspace to one
     * execution. Never infer a consultation from an arbitrary file delta.
     *
     * @param array<string, mixed>       $arguments
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     */
    public static function finish(
        TrialWorkspace $ws,
        TrialRun $run,
        array $arguments,
        ?AuthoringDiagnostic $judge,
        ?array $before,
        ?array $after,
    ): ?self {
        $call = $run->stagingAttempt;
        if ($call === null || !self::bound($ws, $call, $arguments)
            || $judge === null || $judge->identities($before, $after, $run->output, $run->exit) === []) {
            return null;
        }
        $receipt = $run->output['diagnostic'] ?? null;
        if (!is_array($receipt)) {
            return null;
        }
        $part = $receipt['subject'] . '.milpa-part';
        $sha = self::active($ws, $call, $part);
        if ($sha === null || $sha !== $receipt['submitted_sha256']) {
            return null;
        }
        $attempt = new TrialInputAttempt($call->id, $call->root, $call->copy, $call->operation, $arguments);

        return new self($attempt, 'known', [
            $part => ['facets' => ['content', 'presence'], 'before' => ['kind' => 'file', 'sha256' => $sha]],
        ], static function () use ($ws, $call, $part, $sha): ?bool {
            $current = self::active($ws, $call, $part);
            return $current === null ? null : $current === $sha;
        });
    }

    /** @param array<string, mixed> $arguments */
    private static function bound(TrialWorkspace $ws, TrialInputAttempt $call, array $arguments): bool
    {
        return $call->operation === 'implement' && ($arguments['mode'] ?? null) === 'finish'
            && $call->copy === $ws->copy && $call->root === $ws->root && ($arguments['workspace'] ?? null) === $ws->id
            && $call->arguments === TrialRouter::stripWorkspace($arguments);
    }

    /** Recheck both the selected target and its intact host attribution. */
    private static function active(TrialWorkspace $ws, TrialInputAttempt $attempt, string $part): ?string
    {
        try {
            $entry = TrialStagingAttribution::read($ws)[$part] ?? null;
            $plugin = $entry['plugin'] ?? null;
            if (!is_string($plugin) || ($entry['state'] ?? null) !== 'active') {
                return null;
            }
            $paths = $entry['scope'] === 'plugin' ? ['src/Plugins/' . $plugin, 'tests/Plugins/' . $plugin] : null;
            $step = TrialStagingStep::capture($ws, $attempt->arguments, $paths);
            return $step?->part === $part && $step->before === $entry['staging_sha256'] ? $step->before : null;
        } catch (\RuntimeException | \JsonException | \TypeError) {
            return null;
        }
    }

    /** Limit observation admission to operations whose result depends on multipart state. */
    protected static function supports(TrialInputAttempt $attempt): bool
    {
        return $attempt->operation === 'implement'
            && in_array($attempt->arguments['mode'] ?? null, ['append', 'amend', 'reset', 'finish', 'discard'], true);
    }

    /** @param array<array-key, mixed> $inputs */
    protected static function covers(TrialInputAttempt $attempt, array $inputs): bool
    {
        $plugin = $attempt->arguments['plugin'] ?? null;
        $class = $attempt->arguments['class'] ?? null;
        if (!is_string($plugin) || !is_string($class)
            || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $plugin)
            || !preg_match(self::CLASS_SELECTOR, $class)) {
            return false;
        }
        $staging = 0;
        foreach ($inputs as $path => $entry) {
            if (is_string($path) && str_ends_with($path, '.php.milpa-part')
                && (str_starts_with($path, 'src/Plugins/' . $plugin . '/')
                    || str_starts_with($path, 'tests/Plugins/' . $plugin . '/'))
                && is_array($entry) && is_array($entry['facets'] ?? null)
                && in_array('presence', $entry['facets'], true)) {
                ++$staging;
            }
        }

        return $staging === 1;
    }
}
