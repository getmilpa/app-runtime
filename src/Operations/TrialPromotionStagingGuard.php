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

use Milpa\AppRuntime\Agent\TrialPromotionSession;
use Milpa\AppRuntime\Agent\TrialStagingAttribution;
use Milpa\AppRuntime\Agent\TrialStagingRefusal;
use Milpa\AppRuntime\Agent\TrialStagingState;
use Milpa\AppRuntime\Agent\TrialStagingStep;
use Milpa\AppRuntime\Agent\TrialWorkspace;

/**
 * Only a single attributed live part may travel on its own. A deletion
 * must belong to a verified landing, including one with unchanged PHP.
 * Keep unrelated plugins out of that judgment (greenhouse decisions/0655).
 *
 * @phpstan-type Report array<string, array{status: string, sha256: ?string}>
 *
 * @internal
 */
final class TrialPromotionStagingGuard
{
    private const PART = '.milpa-part';

    /**
     * Return read-only host preconditions checked again during application.
     *
     * @param Report                             $diff
     * @param \Closure(): ?TrialPromotionSession $session
     *
     * @return array<string, ?string>
     */
    public static function inspect(TrialWorkspace $ws, array $diff, \Closure $session): array
    {
        $state = self::state($ws, $diff, $session);
        if (!$state->promotable()) {
            throw new TrialStagingRefusal($state);
        }
        return $state->watch;
    }

    /**
     * Compute the same checked state for a result and a promotion. Only
     * the latter may reconstruct a legacy receipt from its bound session.
     *
     * @param Report                                    $diff
     * @param (\Closure(): ?TrialPromotionSession)|null $session
     */
    public static function state(TrialWorkspace $ws, array $diff, ?\Closure $session = null, ?bool $discardSupported = null): TrialStagingState
    {
        try {
            return self::evaluate($ws, $diff, TrialStagingAttribution::read($ws), $session, $discardSupported);
        } catch (\DomainException | \RuntimeException | \JsonException | \TypeError) {
            return TrialStagingState::corrupt($ws->id);
        }
    }

    /**
     * Bind admission to the same receipt that the writer will replace.
     *
     * @param Report                                    $diff
     * @param array<string, array<string, mixed>>|null  $entries
     * @param (\Closure(): ?TrialPromotionSession)|null $session
     */
    public static function evaluate(TrialWorkspace $ws, array $diff, ?array $entries, ?\Closure $session = null, ?bool $discardSupported = null): TrialStagingState
    {
        $parts = array_filter($diff, static fn (string $path): bool =>
            str_ends_with(strtolower($path), self::PART), ARRAY_FILTER_USE_KEY);
        $entries ??= $parts === [] || $session === null ? [] : ($session()?->evidence($ws, $diff) ?? []);
        $watch = self::check($ws, $diff, $parts, $entries);
        return TrialStagingState::checked($ws->id, $diff, $entries, $watch, $discardSupported);
    }

    /**
     * @param Report                              $diff
     * @param Report                              $parts
     * @param array<string, array<string, mixed>> $entries
     *
     * @return array<string, ?string>
     */
    private static function check(TrialWorkspace $ws, array $diff, array $parts, array $entries): array
    {
        $watch = [];
        $drafts = [];
        foreach ($parts as $part => $change) {
            $file = substr($part, 0, -strlen(self::PART));
            $watch[$file] = self::verified($change, $entries[$part] ?? []);
            if ($change['sha256'] !== null) {
                $drafts[$part] = $change['sha256'];
            }
        }
        foreach ($diff as $file => $entry) {
            // A changed scaffold beside its attributed draft is already a
            // mandatory mixed-trial veto. It can still be finished in place.
            if ($entry['status'] !== 'deleted' && str_ends_with(strtolower($file), '.php') && !isset($drafts[$file . self::PART])) {
                self::absent($ws, $file . self::PART);
                $watch[$file . self::PART] = null;
            }
        }
        return array_diff_key($watch, $diff);
    }

    /**
     * @param array{status: string, sha256: ?string} $change
     * @param array<string, mixed>                   $entry
     */
    private static function verified(array $change, array $entry): string
    {
        $state = $change['status'] === 'deleted' ? 'cleaned' : 'active';
        if (($entry['state'] ?? null) !== $state || !is_string($entry['landed_sha256'] ?? null)
            || $change['sha256'] !== ($entry['staging_sha256'] ?? null)) {
            throw new \DomainException('The sibling lacks a matching host observation.');
        }
        return $entry['landed_sha256'];
    }

    private static function absent(TrialWorkspace $ws, string $part): void
    {
        if (TrialStagingStep::sha($ws, $part) !== null) {
            throw new \DomainException('The PHP still has a staging sibling in the copy.');
        }
    }
}
