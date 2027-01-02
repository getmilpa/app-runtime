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

use Milpa\Command\Operation;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\EventStore\Event;

/**
 * Tracks exact `(scope, relativePath)` targets eligible for `source:page` continuation (`offset > 0`)
 * during progress recovery: unread pages from an earlier `source:page` or a single uniquely resolved
 * target of a failed `edit`/`implement` call in the current turn.
 *
 * @internal
 */
final class RecoverySourcePageTargets
{
    /**
     * Allows continuing a paged source read (`offset > 0`) only for an exact `(scope, relativePath)`
     * target already in play in the active turn.
     *
     * @param array<string, mixed> $arguments
     * @param list<Event>          $stream
     */
    public static function isAllowedContinuation(
        Operation $operation,
        array $arguments,
        array $stream,
        int $turnStartSeq,
        ?string $houseRoot = null,
    ): bool {
        if (
            $operation->name !== 'source:page'
            || !\is_int($arguments['offset'] ?? null)
            || $arguments['offset'] <= 0
            || \array_key_exists('cursor', $arguments)
        ) {
            return false;
        }

        $requestedKey = self::canonicalTargetKey($arguments['path'] ?? null, $arguments['workspace'] ?? null);
        if ($requestedKey === null) {
            return false;
        }

        $targets = self::inPlay($stream, $turnStartSeq, $houseRoot);

        return isset($targets[$requestedKey]);
    }

    /**
     * Collects canonical `(scope, relativePath)` target keys that still have unread pages
     * (`source:page` with positive `next_offset` before EOF) or were targeted by a failed
     * `edit`/`implement` in the active turn.
     *
     * @param list<Event> $stream
     *
     * @return array<string, true>
     */
    public static function inPlay(array $stream, int $turnStartSeq, ?string $houseRoot = null): array
    {
        $incompletePages = [];
        $failedTargets = [];

        foreach ($stream as $event) {
            if ($event->seq <= $turnStartSeq || $event->type !== 'session.tool_called') {
                continue;
            }
            $payload = $event->payload;
            $tool = $payload['tool'] ?? null;
            if (!\is_string($tool)) {
                continue;
            }

            if ($tool === 'source_page' || $tool === 'source:page') {
                self::recordSourcePageState($payload, $incompletePages);
                continue;
            }

            if (
                ($tool === 'edit' || $tool === 'implement')
                && ($payload['ok'] ?? null) === false
                && ($payload['awaitingConfirmation'] ?? false) !== true
            ) {
                self::recordFailedAuthoringTarget($payload, $failedTargets, $houseRoot);
            }
        }

        return $incompletePages + $failedTargets;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, true>  $incompletePages
     */
    private static function recordSourcePageState(array $payload, array &$incompletePages): void
    {
        if (($payload['ok'] ?? null) !== true || !\is_string($payload['result'] ?? null)) {
            return;
        }
        $decoded = json_decode($payload['result'], true);
        if (!\is_array($decoded) || ($decoded['ok'] ?? null) === false) {
            return;
        }

        $args = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
        $key = self::canonicalTargetKey($decoded['path'] ?? ($args['path'] ?? null), $args['workspace'] ?? null);
        if ($key === null) {
            return;
        }

        $nextOffset = $decoded['next_offset'] ?? null;
        $totalBytes = $decoded['total_bytes'] ?? null;
        $hasCursorKey = \array_key_exists('next_cursor', $decoded);
        $nextCursor = $decoded['next_cursor'] ?? null;
        $incomplete = \is_int($nextOffset)
            && $nextOffset > 0
            && (!\is_int($totalBytes) || $nextOffset < $totalBytes)
            && (!$hasCursorKey || (\is_string($nextCursor) && $nextCursor !== ''));

        if ($incomplete) {
            $incompletePages[$key] = true;
        } else {
            unset($incompletePages[$key]);
        }
    }

    /**
     * Records at most ONE exact `(scope, relativePath)` target from a failed `edit`/`implement`.
     * Fails closed on class-selection ambiguity, contradictory workspace identities, or conflicting
     * recorded subjects, and never wildcard-opens sibling directories.
     *
     * @param array<string, mixed> $payload
     * @param array<string, true>  $failedTargets
     */
    private static function recordFailedAuthoringTarget(array $payload, array &$failedTargets, ?string $houseRoot): void
    {
        $args = \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
        $rawResult = \is_string($payload['result'] ?? null) ? $payload['result'] : '';
        $decoded = $rawResult !== '' ? json_decode($rawResult, true) : null;
        $decoded = \is_array($decoded) ? $decoded : [];

        if (self::isClassSelectionAmbiguity($rawResult, $decoded)) {
            return;
        }

        $scope = self::failedAuthoringScope($args, $decoded);
        if ($scope === null) {
            return;
        }

        $presentSubjects = array_values(array_filter(
            self::recordedSubjectCandidates($args, $decoded),
            static fn (mixed $candidate): bool => $candidate !== null,
        ));
        if ($presentSubjects !== []) {
            $resolvedKey = null;
            foreach ($presentSubjects as $candidate) {
                $key = self::canonicalTargetKey($candidate, $scope['workspace'], allowTrialPrefix: $scope['allowTrialPrefix']);
                if ($key === null || ($resolvedKey !== null && $key !== $resolvedKey)) {
                    return;
                }
                $resolvedKey = $key;
            }
            $failedTargets[$resolvedKey] = true;

            return;
        }

        $path = $houseRoot !== null && $houseRoot !== ''
            ? self::resolveUniqueScaffoldPath($args, $scope['workspace'], $houseRoot)
            : self::unambiguousPluginClassPath($args);
        if ($path === null) {
            return;
        }

        $key = self::canonicalTargetKey($path, $scope['workspace'], allowTrialPrefix: false);
        if ($key !== null) {
            $failedTargets[$key] = true;
        }
    }

    /**
     * Distinguishes class-selection ambiguity (`ImplementStaging::resolve()`) from hunk/fragment
     * ambiguity (`EditPairs::apply()`: `edit #N is ambiguous`) and arbitrary user search text.
     *
     * @param array<string, mixed> $decoded
     */
    private static function isClassSelectionAmbiguity(string $rawResult, array $decoded): bool
    {
        $candidates = $decoded === []
            ? [$rawResult]
            : [
                $decoded['error'] ?? null,
                \is_array($decoded['output'] ?? null) ? ($decoded['output']['error'] ?? null) : null,
                \is_array($decoded['summary'] ?? null) ? ($decoded['summary']['error_excerpt'] ?? null) : null,
            ];

        foreach ($candidates as $message) {
            if (\is_string($message) && preg_match('/\Aclass «[^»\r\n]+» is ambiguous in plugin «[^»\r\n]+»/u', ltrim($message)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the surviving scope of a failed `edit`/`implement` call (`workspace: ?string` where
     * `null` means the house, plus `allowTrialPrefix: bool`). Fails closed (`null`) on invalid workspace
     * values, unresolved `workspace="new"` calls, or contradictory argument/receipt identities.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $decoded
     *
     * @return array{workspace: ?string, allowTrialPrefix: bool}|null
     */
    private static function failedAuthoringScope(array $args, array $decoded): ?array
    {
        $rawArgWs = $args['workspace'] ?? null;
        $hasArgWs = \array_key_exists('workspace', $args) && $rawArgWs !== null;
        $argIsNew = \is_string($rawArgWs) && strtolower(trim($rawArgWs)) === 'new';
        $argWs = null;
        if ($hasArgWs && !$argIsNew) {
            $argWs = self::validConcreteTrialId($rawArgWs);
            if ($argWs === null) {
                return null;
            }
        }

        $hasDecodedWs = \array_key_exists('workspace', $decoded) && $decoded['workspace'] !== null;
        $decodedWs = null;
        if ($hasDecodedWs) {
            $decodedWs = self::validConcreteTrialId($decoded['workspace']);
            if ($decodedWs === null) {
                return null;
            }
        }

        $ranInTrial = $decoded['ran_in_trial'] ?? false;
        $discarded = $decoded['workspace_discarded'] ?? false;
        if (!\is_bool($ranInTrial) || !\is_bool($discarded)) {
            return null;
        }

        $explicitNotInTrial = \array_key_exists('ran_in_trial', $decoded) && $decoded['ran_in_trial'] === false;
        if (
            ($discarded && $ranInTrial)
            || ($discarded && ($argWs !== null || $argIsNew))
            || ($argWs !== null && $decodedWs !== null && $argWs !== $decodedWs)
            || ($ranInTrial && $decodedWs === null && $argWs === null)
            || ($explicitNotInTrial && !$discarded && ($argWs !== null || $decodedWs !== null))
        ) {
            return null;
        }

        if ($discarded) {
            return ['workspace' => null, 'allowTrialPrefix' => false];
        }
        if ($ranInTrial) {
            return ['workspace' => $decodedWs ?? $argWs, 'allowTrialPrefix' => true];
        }
        if ($argWs !== null) {
            return ['workspace' => $argWs, 'allowTrialPrefix' => true];
        }
        if ($argIsNew || $decodedWs !== null) {
            return null;
        }

        return ['workspace' => null, 'allowTrialPrefix' => !$explicitNotInTrial];
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $decoded
     *
     * @return list<mixed>
     */
    private static function recordedSubjectCandidates(array $args, array $decoded): array
    {
        return [
            \is_array($decoded['summary'] ?? null) ? ($decoded['summary']['subject'] ?? null) : null,
            \is_array($decoded['diagnostic'] ?? null) ? ($decoded['diagnostic']['subject'] ?? null) : null,
            \is_array($decoded['output'] ?? null) && \is_array($decoded['output']['diagnostic'] ?? null)
                ? ($decoded['output']['diagnostic']['subject'] ?? null)
                : null,
            $decoded['file'] ?? null,
            \is_array($decoded['output'] ?? null) ? ($decoded['output']['file'] ?? null) : null,
            $args['path'] ?? null,
        ];
    }

    /**
     * Resolves a unique `(plugin, class)` scaffold relative to `$treeRoot` using
     * `ImplementHandler::resolveScaffold()` when available (`milpa/devtools >= 0.47.1`).
     * Never falls back to legacy `scaffold()` (which cannot distinguish homonyms) and
     * swallows traversal exceptions (such as unreadable directories) fail-closed.
     *
     * @internal
     */
    public static function resolveUniqueScaffold(
        string $treeRoot,
        string $plugin,
        string $class,
        string $handlerClass = ImplementHandler::class,
    ): ?string {
        $resolver = [$handlerClass, 'resolveScaffold'];
        if (!class_exists($handlerClass) || !\is_callable($resolver)) {
            return null;
        }

        $realTree = realpath($treeRoot);
        if ($realTree === false) {
            return null;
        }

        try {
            $resolved = $resolver($realTree, trim($plugin), trim($class));
        } catch (\Throwable) {
            return null;
        }

        if (
            !\is_array($resolved)
            || !\is_array($resolved['ambiguous'] ?? null)
            || $resolved['ambiguous'] !== []
            || !\is_string($resolved['file'] ?? null)
            || is_link($resolved['file'])
        ) {
            return null;
        }

        $prefix = rtrim($realTree, '/') . '/';

        return str_starts_with($resolved['file'], $prefix)
            ? substr($resolved['file'], \strlen($prefix))
            : null;
    }

    /**
     * Resolves a unique `(plugin, class)` target inside the exact house or trial tree when the
     * tool receipt did not carry an explicit subject path. Fails closed on ambiguous or missing classes.
     *
     * @param array<string, mixed> $args
     */
    private static function resolveUniqueScaffoldPath(array $args, ?string $workspace, string $houseRoot): ?string
    {
        $plugin = $args['plugin'] ?? null;
        $class = $args['class'] ?? null;
        if (!\is_string($plugin) || !\is_string($class)) {
            return null;
        }

        $tree = $workspace === null
            ? $houseRoot
            : rtrim($houseRoot, '/\\') . '/var/trials/' . $workspace . '/copy';

        return self::resolveUniqueScaffold($tree, $plugin, $class);
    }

    /**
     * Resolves `(plugin, class)` ONLY when it unambiguously determines one single file path without
     * scanning or wildcard-opening sibling directories (`Entities/`, `Services/`, `tests/`).
     *
     * @param array<string, mixed> $args
     */
    private static function unambiguousPluginClassPath(array $args): ?string
    {
        $plugin = $args['plugin'] ?? null;
        $class = $args['class'] ?? null;
        if (
            !\is_string($plugin)
            || !\is_string($class)
            || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $plugin) !== 1
            || preg_match('/\A\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $class) !== 1
        ) {
            return null;
        }

        $clean = ltrim($class, '\\');
        if ($clean === $plugin) {
            return 'src/Plugins/' . $plugin . '/' . $plugin . '.php';
        }
        $srcNs = 'App\\Plugins\\' . $plugin . '\\';
        if (str_starts_with($clean, $srcNs)) {
            return 'src/Plugins/' . $plugin . '/' . str_replace('\\', '/', substr($clean, \strlen($srcNs))) . '.php';
        }
        foreach (['App\\Tests\\Plugins\\' . $plugin . '\\', 'Tests\\Plugins\\' . $plugin . '\\'] as $testNs) {
            if (str_starts_with($clean, $testNs)) {
                return 'tests/Plugins/' . $plugin . '/' . str_replace('\\', '/', substr($clean, \strlen($testNs))) . '.php';
            }
        }
        if (str_contains($clean, '\\') && !str_ends_with($clean, 'Test')) {
            return 'src/Plugins/' . $plugin . '/' . str_replace('\\', '/', $clean) . '.php';
        }
        if (!str_contains($clean, '\\') && str_ends_with($clean, 'Test')) {
            return 'tests/Plugins/' . $plugin . '/' . $clean . '.php';
        }

        return null;
    }

    /**
     * Canonicalizes `(rawPath, rawWorkspace)` into `'house::<rel>'` or `'trial:<id>::<rel>'`.
     * Fails closed (`null`) on invalid paths, invalid workspace ids, or conflicting workspace vs path prefix.
     */
    private static function canonicalTargetKey(mixed $rawPath, mixed $rawWorkspace = null, bool $allowTrialPrefix = true): ?string
    {
        $path = self::normalizeRelativePath($rawPath);
        if ($path === null) {
            return null;
        }

        $explicitWs = null;
        if ($rawWorkspace !== null) {
            $explicitWs = self::validConcreteTrialId($rawWorkspace);
            if ($explicitWs === null) {
                return null;
            }
        }

        if (preg_match('#\Avar/trials/([^/]+)/copy/(.+)\z#', $path, $match) === 1) {
            if (!$allowTrialPrefix) {
                return null;
            }
            $prefixWs = self::validConcreteTrialId($match[1]);
            $innerPath = self::normalizeRelativePath($match[2]);
            if ($prefixWs === null || $innerPath === null) {
                return null;
            }
            if ($explicitWs !== null && $explicitWs !== $prefixWs) {
                return null;
            }

            return 'trial:' . $prefixWs . '::' . $innerPath;
        }

        if (str_starts_with($path, 'var/trials/')) {
            return null;
        }

        if ($explicitWs !== null) {
            return 'trial:' . $explicitWs . '::' . $path;
        }

        return 'house::' . $path;
    }

    private static function validConcreteTrialId(mixed $id): ?string
    {
        return \is_string($id)
            && $id !== ''
            && $id !== '.'
            && strtolower(trim($id)) !== 'new'
            && !str_contains($id, '..')
            && strpbrk($id, "/\\\0") === false
            && strcasecmp(trim($id), TrialWorkspace::HOUSE) !== 0
            ? $id
            : null;
    }

    private static function normalizeRelativePath(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }
        $path = str_replace('\\', '/', trim($raw));
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }
        $path = ltrim($path, '/');

        return $path !== '' && !str_contains($path, "\0") && !\in_array('..', explode('/', $path), true)
            ? $path
            : null;
    }
}
