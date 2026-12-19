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
    private const GUIDANCE = 'Continue implement in the same workspace through mode=finish. '
        . 'mode=reset rebuilds a draft from current PHP. Use sandbox:discard to discard an open trial. '
        . 'For a promoted .milpa-part use sandbox:undo while the base still matches, or explicitly '
        . 'remove or replace that exact file with its hash and permission. Never sweep by age.';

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
        try {
            $parts = array_filter($diff, static fn (string $path): bool =>
                str_ends_with(strtolower($path), self::PART), ARRAY_FILTER_USE_KEY);
            if (count($diff) > 1 && array_filter($parts, static fn (array $entry): bool => $entry['status'] !== 'deleted')) {
                throw new \DomainException('Unfinished staging must be the only change.');
            }
            $entries = TrialStagingAttribution::read($ws);
            $source = $parts === [] ? null : $session();
            return self::check($ws, $diff, $parts, $entries ?? $source?->evidence($ws, $diff) ?? []);
        } catch (\DomainException | \RuntimeException | \JsonException | \TypeError $failure) {
            $reason = $failure instanceof \DomainException ? $failure->getMessage() : 'The trial has no intact staging evidence.';
            throw new \RuntimeException($reason . ' ' . self::GUIDANCE, previous: $failure);
        }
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
        foreach ($parts as $part => $change) {
            $file = substr($part, 0, -strlen(self::PART));
            $watch[$file] = self::verified($change, $entries[$part] ?? []);
        }
        foreach ($diff as $file => $entry) {
            if ($entry['status'] !== 'deleted' && str_ends_with(strtolower($file), '.php')) {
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
