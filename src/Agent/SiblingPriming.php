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
 * Best-effort creator-only sibling prerequisite priming helpers for {@see CapabilityExercise}.
 *
 * @internal
 */
final class SiblingPriming
{
    /** Maximum number of sibling creator candidates tried per exercise. */
    public const int MAX_PRIMERS = 8;

    /** Creation verb tokens allowed on the leading or trailing word of a sibling verb segment. */
    private const array CREATORS = [
        'create', 'add', 'register', 'new', 'open', 'start', 'make', 'store',
        'post', 'insert', 'record', 'submit', 'issue', 'enroll',
        'crear', 'agregar', 'registrar', 'nuevo', 'abrir', 'alta',
    ];

    /** Destructive or closing verb tokens never permitted anywhere in a sibling primer verb segment. */
    private const array DESTRUCTIVE = [
        'delete', 'remove', 'drop', 'destroy', 'purge', 'truncate', 'revoke',
        'archive', 'close', 'cancel', 'eliminar', 'borrar', 'clear', 'reset',
        'wipe', 'undo', 'rollback', 'baja',
    ];

    /**
     * Mutating operations declared by OTHER capabilities in genuine house promotion receipts
     * of `$stream`, keyed by capability subject. Newer promotions replace the subject's list
     * completely—preserving `[]` when a subject's latest promotion declared no safe mutators—so
     * callers can suppress superseded booted operations before merging.
     *
     * @param list<Event> $stream
     *
     * @return array<string, list<string>>
     */
    public static function fromStreamBySubject(array $stream, string $capability): array
    {
        $bySibling = [];
        foreach ($stream as $event) {
            $decoded = self::housePromotionPayload($event);
            if ($decoded === null) {
                continue;
            }
            foreach (self::rows($decoded, 'capabilities') as $entry) {
                $subject = $entry['subject'] ?? null;
                if (!\is_string($subject) || $subject === '' || $subject === $capability) {
                    continue;
                }
                if (($entry['predicate'] ?? 'declared') !== 'declared' || !self::isHouseEnvironment($entry['environment'] ?? null)) {
                    continue;
                }
                $bySibling[$subject] = self::safeMutatingNames(self::rows($entry, 'operations'));
            }
        }
        ksort($bySibling);

        return $bySibling;
    }

    /**
     * Flattened sorted list of safe mutating operations declared by OTHER capabilities in
     * genuine house promotion receipts of `$stream`.
     *
     * @param list<Event> $stream
     *
     * @return list<string>
     */
    public static function fromStream(array $stream, string $capability): array
    {
        $bySibling = self::fromStreamBySubject($stream, $capability);
        $names = $bySibling === [] ? [] : array_values(array_unique(array_merge(...array_values($bySibling))));
        sort($names);

        return $names;
    }

    /**
     * Selects ONLY creation verbs (exact or compound verb segments whose first or last
     * hyphen/underscore token is in {@see self::CREATORS} and containing no token in
     * {@see self::DESTRUCTIVE}), excluding target operations and capping at {@see self::MAX_PRIMERS}.
     *
     * @param list<string> $operations
     * @param list<string> $siblingMutating
     *
     * @return list<string>
     */
    public static function select(array $operations, array $siblingMutating): array
    {
        $candidates = array_values(array_diff(array_unique($siblingMutating), $operations));
        sort($candidates);
        $creators = [];
        foreach ($candidates as $op) {
            if (self::isCreatorVerb($op)) {
                $creators[] = $op;
            }
        }

        return \array_slice($creators, 0, self::MAX_PRIMERS);
    }

    /**
     * Build the runner hint JSON payload carrying observed target references, parent primer
     * references, or the primer marker.
     *
     * @return array<string, int|string|bool>
     */
    public static function hint(
        int|string|null $observedId,
        ?string $observedSlug,
        bool $primer = false,
        int|string|null $parentId = null,
        ?string $parentSlug = null,
    ): array {
        $hint = [];
        if ($primer) {
            $hint['primer'] = true;
        }
        if ($observedId !== null) {
            $hint['observed_id'] = $observedId;
        }
        if ($observedSlug !== null) {
            $hint['observed_slug'] = $observedSlug;
        }
        if ($parentId !== null) {
            $hint['parent_id'] = $parentId;
        }
        if ($parentSlug !== null) {
            $hint['parent_slug'] = $parentSlug;
        }

        return $hint;
    }

    private static function isCreatorVerb(string $operation): bool
    {
        $segments = preg_split('/[:.\/]+/', strtolower($operation)) ?: [];
        $verb = $segments !== [] ? $segments[array_key_last($segments)] : '';
        $tokens = array_values(array_filter(preg_split('/[-_]+/', $verb) ?: [], static fn (string $t): bool => $t !== ''));
        if ($tokens === [] || array_intersect($tokens, self::DESTRUCTIVE) !== []) {
            return false;
        }

        return \in_array($tokens[0], self::CREATORS, true) || \in_array($tokens[array_key_last($tokens)], self::CREATORS, true);
    }

    /**
     * Returns the decoded payload ONLY for genuine, succeeded, applied house promotions
     * (`sandbox:promote` / `sandbox_promote`), never failed/pending/trial/discard tool calls.
     *
     * @return array<string, mixed>|null
     */
    private static function housePromotionPayload(Event $event): ?array
    {
        if ($event->type !== SessionEvent::ToolCalled->value) {
            return null;
        }
        $tool = $event->payload['tool'] ?? null;
        if (!\is_string($tool) || !\in_array($tool, ['sandbox_promote', 'sandbox:promote'], true)) {
            return null;
        }
        if (($event->payload['ok'] ?? true) !== true || ($event->payload['awaitingConfirmation'] ?? null) === true) {
            return null;
        }
        $raw = $event->payload['result'] ?? null;
        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($decoded)
            || ($decoded['ok'] ?? null) !== true
            || ($decoded['applied'] ?? null) === false
            || ($decoded['ran_in_trial'] ?? null) === true) {
            return null;
        }
        $evidence = \is_array($decoded['evidence'] ?? null) ? $decoded['evidence'] : null;
        if ($evidence === null || ($evidence['predicate'] ?? null) !== 'promoted' || !self::isHouseEnvironment($evidence['environment'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function isHouseEnvironment(mixed $environment): bool
    {
        return $environment === null || (\is_array($environment) && ($environment['kind'] ?? null) === 'house');
    }

    /**
     * @param list<array<array-key, mixed>> $operations
     *
     * @return list<string>
     */
    private static function safeMutatingNames(array $operations): array
    {
        $names = [];
        foreach ($operations as $op) {
            if (($op['mutating'] ?? null) !== true || !\is_string($op['name'] ?? null) || $op['name'] === '') {
                continue;
            }
            if (($op['requiresConfirmation'] ?? false) !== false || ($op['effects'] ?? null) === false) {
                continue;
            }
            $externality = $op['externality'] ?? (\is_array($op['effects'] ?? null) ? ($op['effects']['externality'] ?? 'none') : 'none');
            if ($externality !== 'none') {
                continue;
            }
            $names[] = $op['name'];
        }

        return $names;
    }

    /**
     * @param array<array-key, mixed> $record
     *
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $record, string $field): array
    {
        $rows = $record[$field] ?? null;

        return \is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
