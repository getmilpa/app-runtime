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

namespace Milpa\AppRuntime\Support;

/**
 * The capability→package index, DERIVED from what the registry publishes.
 *
 * ── WHY DERIVED, AND FROM WHERE ──────────────────────────────────────────────────────────────────
 *
 * The hand-written list inside the framework was the exact defect ADR-0041 names: a package could
 * not announce itself without somebody editing the acoplador. Since Q-P19-T every announcing
 * package declares `"type": "milpa-capability"` — discoverable BY WHAT IT IS, not by its name
 * prefix, which is what lets a third party in — and Packagist publishes its full `composer.json`
 * per version, `extra.milpa.capability` included. Verified live on 2026-08-06: nine packages.
 *
 * ── THE RANK OF AUTHORITIES, WRITTEN DOWN ────────────────────────────────────────────────────────
 *
 * Three places answer «what exists»; unranked they diverge on the case nobody tested. The rank:
 *
 *   1. `installed.json` — what IS in this app. {@see Capabilities::declaredBy()}.
 *   2. this index       — what EXISTS in the registry, DATED: the reader knows how stale it reads.
 *   3. the offline floor — {@see Capabilities::knownOptIns()}, for the app that cannot reach the
 *      network. It answers less and it SAYS it is the floor.
 *
 * ── WHAT IT RECORDS ON PURPOSE ───────────────────────────────────────────────────────────────────
 *
 * The signed catalogue records the published contract, release, provenance and evidence for
 * each package. Verification establishes who signed the index. `capabilities:enable` still
 * compares the delivered manifest with that promise after installation.
 *
 * Keep the signed bytes and check them under the operator's current policy at every read
 * (decision 0654). A network failure preserves a verified snapshot. Without one, a valid
 * Packagist listing can supply an explicitly unverified catalogue. If both sources fail,
 * the previous cache stays in place and the caller gets its date and age when available.
 *
 * ── AND WHAT AN ANSWER PROVES, WHICH IS NOT THE SAME AS ARRIVING ─────────────────────────────────
 *
 * A registry that ANSWERS is not a registry (greenhouse decisions/0239). During that measurement
 * `/index.json` returned `200` with a 22 KB HTML page. This class used to read
 * that page, decode it to `null`, list zero names, and return an index with no error at all. The
 * refresh then wrote it: a good dated artifact replaced by an empty one carrying a FRESH date, after
 * which every «unknown capability» was caused by the blanking rather than by the registry.
 *
 * Deriving from Packagist distinguishes three refusals:
 *
 *   `registry_unreachable`  nothing came back.
 *   `not_an_index`          something came back and it is not the registry's listing.
 *   `registry_unreadable`   the listing is real and named packages, and NOT ONE could be read —
 *                           a network that half-answers, told apart from a registry that is empty.
 *
 * The refusal carries a `reason` beside its sentence, because a caller that has to string-match an
 * English phrase to decide what to do is a caller that breaks when the phrase improves. And the two
 * causes that `undeclared` used to collapse are split: {@see $unreadable} is «I could not read it»,
 * `undeclared` stays «I read it and it declares no contract».
 *
 * An EMPTY registry is not an error: zero names, zero capabilities, no reason. A house whose registry
 * legitimately lists nothing must be able to say so, or this class would refuse the truth.
 */
final class CapabilityIndex
{
    public const LIST_URL = 'https://packagist.org/packages/list.json?type=milpa-capability';
    private const P2_BASE = 'https://repo.packagist.org/p2/';

    /**
     * Derive the index from the registry: the type listing, then one p2 document per package.
     *
     * @param null|callable(string): ?string $fetch the network seam — a test that needs the live
     *                                              registry is a test nobody runs offline
     *
     * @return array{capabilities: array<string, array<string, mixed>>, undeclared: list<string>, unreadable: list<string>, error?: string, reason?: string}
     */
    public static function derive(?callable $fetch = null): array
    {
        $fetch ??= self::httpFetcher();

        $listing = $fetch(self::LIST_URL);
        if ($listing === null) {
            return self::refusal('registry_unreachable', 'the registry was unreachable — nothing derived, nothing invented');
        }

        // Preserve [] versus {} here too. An explicit empty list is a valid publication.
        $names = json_decode($listing)->packageNames ?? null;
        $packages = \is_array($names) ? array_filter($names, self::packageName(...)) : [];
        if ($names !== [] && $packages === []) {
            return self::refusal('not_an_index', 'the registry answered with something that is not its listing — nothing derived, and what was there was left alone');
        }

        return self::fromListing($packages, $fetch);
    }

    /**
     * @param array<array-key, string>  $names
     * @param callable(string): ?string $fetch
     *
     * @return array{capabilities: array<string, array<string, mixed>>, undeclared: list<string>, unreadable: list<string>, error?: string, reason?: string}
     */
    private static function fromListing(array $names, callable $fetch): array
    {
        $capabilities = $withoutContract = $unreadable = [];
        foreach ($names as $name) {
            $newest = self::packageVersion($name, $fetch);
            $row = self::normalizeEntry($newest['extra']['milpa']['capability'] ?? null, $newest['version'] ?? null);
            if ($newest === null) {
                // Distinguish a broken p2 response from a package that declares no contract.
                $unreadable[] = $name;
            } elseif ($row === null) {
                $withoutContract[] = $name;
            } else {
                $capabilities[$name] = $row + ['kind' => 'capability', 'latest' => $row['version']];
            }
        }

        ksort($capabilities);
        sort($withoutContract);
        sort($unreadable);

        if ($unreadable !== [] && $capabilities === [] && $withoutContract === []) {
            // The listing was real and named packages, and not one of them could be read. That is a
            // network that half-answers, and writing its zero over a good index would be the same
            // blanking by a slower road. An EMPTY registry —zero names— is not this, and is not an
            // error: it reaches the return below with three empty lists and no reason.
            return self::refusal(
                'registry_unreadable',
                'the registry listed ' . \count($unreadable) . ' package(s) and none could be read — nothing derived, and what was there was left alone',
                $unreadable,
            );
        }

        return ['capabilities' => $capabilities, 'undeclared' => $withoutContract, 'unreadable' => $unreadable];
    }

    /**
     * A refusal, shaped like an index so no caller has to branch on the shape to read the reason.
     *
     * The `reason` travels beside the sentence because a caller that string-matches English to decide
     * what to do breaks the day the sentence improves — and this one names three different worlds:
     * nobody answered, somebody answered something else, or the answer named packages it could not
     * deliver. The sentence is for a human; the reason is for the code.
     *
     * @param list<string> $unreadable
     *
     * @return array{capabilities: array<string, array<string, mixed>>, undeclared: list<string>, unreadable: list<string>, error: string, reason: string}
     */
    private static function refusal(string $reason, string $sentence, array $unreadable = []): array
    {
        return [
            'capabilities' => [],
            'undeclared' => [],
            'unreadable' => $unreadable,
            'error' => $sentence,
            'reason' => $reason,
        ];
    }

    /**
     * Persist a derived index with its source and observation date. Signed snapshots
     * enter through refresh() instead, before any object shape is lost to normalization.
     *
     * @param array<string, mixed> $index
     */
    public static function write(array $index, string $derivedAt, ?string $root = null): void
    {
        self::store($root ?? Capabilities::raizDeLaApp(), $index, $derivedAt);
    }

    /**
     * Commit a complete snapshot with one rename. Recheck the cache under the writer
     * lock so a slow unsigned refresh cannot overwrite a concurrent verified result.
     * Network access always happens before locking.
     *
     * @param array<string, mixed> $index
     *
     * @return array<string, mixed>|null The signed snapshot that prevented a downgrade
     */
    private static function store(string $root, array $index, string $date, ?string $signed = null): ?array
    {
        if (isset($index['error'])) {
            throw new \InvalidArgumentException('a refused derivation is not an index and is never written: ' . (string) $index['error']);
        }
        $dir = $root . '/var';
        $lock = self::lock($dir);

        try {
            $previous = $signed === null ? self::read($root) : null;
            if ($previous['verified'] ?? false) {
                return $previous;
            }
            self::replace($dir, $signed ?? json_encode([
                'derived_at' => $date, 'verified' => false,
            ] + $index + ['source' => self::LIST_URL], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n");

            return null;
        } finally {
            fclose($lock);
        }
    }

    /** @return resource */
    private static function lock(string $dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create {$dir}");
        }
        $lock = @fopen($dir . '/capability-index.lock', 'c');
        if (!$lock || !flock($lock, \LOCK_EX)) {
            throw new \RuntimeException('cannot lock the capability index');
        }

        return $lock;
    }

    private static function replace(string $dir, string $contents): void
    {
        $path = $dir . '/.capabilities-' . bin2hex(random_bytes(12));
        if (@file_put_contents($path, $contents) !== \strlen($contents) || !@rename($path, $dir . '/capability-index.json')) {
            @unlink($path);

            throw new \RuntimeException('cannot publish the capability index');
        }
    }

    /**
     * Re-establish trust on every read with the current local key. A valid signed
     * snapshot outranks a derived one. Only the legacy local marketplace mirror may
     * still contain an unsigned marketplace document (decision 0650).
     *
     * @return array<string, mixed>|null
     */
    public static function read(?string $root = null): ?array
    {
        $root ??= Capabilities::raizDeLaApp();
        $native = self::decodeJsonFile($root, 'capability-index.json');
        if ($native['verified'] ?? false) {
            return $native;
        }
        $mirror = self::decodeJsonFile($root, 'marketplace/index.json');

        return ($mirror['verified'] ?? false) ? $mirror : ($native ?? $mirror);
    }

    /** @return array<string, mixed>|null */
    private static function decodeJsonFile(string $root, string $path): ?array
    {
        $file = $root . '/var/' . $path;
        $raw = is_file($file) ? (string) @file_get_contents($file) : '';
        $doc = json_decode($raw, true);
        if (!\is_array($doc)) {
            return null;
        }
        if (\array_key_exists('signature', $doc)) {
            $config = CapabilityRegistryConfig::load($root);
            $proof = $config->verify($raw);

            return $proof['verified'] ? $proof + ['registry' => $config->registry] + (array) self::fromMarketplace($doc) : null;
        }
        if ($path === 'marketplace/index.json') {
            $legacy = self::fromMarketplace($doc);

            return $legacy === null ? null : $legacy + ['fallback_reason' => 'unsigned'];
        }

        return self::nativeIndex($doc);
    }

    /**
     * An old native cache may have no verification fields. Never import a trust
     * assertion, a key id, or a signed wire envelope from this path.
     *
     * @param array<string, mixed> $doc
     *
     * @return array<string, mixed>|null
     */
    private static function nativeIndex(array $doc): ?array
    {
        if (isset($doc['schema']) || !\is_string($doc['derived_at'] ?? null) || !\is_array($doc['capabilities'] ?? null)) {
            return null;
        }

        return [
            'verified' => false,
            'capabilities' => array_filter($doc['capabilities'], self::packageName(...), \ARRAY_FILTER_USE_KEY),
        ] + array_intersect_key($doc, array_flip(['derived_at', 'source', 'registry', 'fallback_reason', 'undeclared', 'unreadable']));
    }

    /**
     * Normalizes a `milpahq/index@1` marketplace index document into the capability-index shape
     * consumed by {@see Capabilities::state()} (greenhouse decisions/0650).
     *
     * @param array<string, mixed> $doc
     *
     * @return array<string, mixed>|null
     */
    public static function fromMarketplace(array $doc): ?array
    {
        if (($doc['schema'] ?? null) !== 'milpahq/index@1' || !\is_array($doc['entries'] ?? null)) {
            return null;
        }

        $capabilities = [];
        foreach (array_filter($doc['entries'], self::capabilityEntry(...)) as $entry) {
            $row = self::marketplaceEntry($entry);
            if ($row !== null) {
                $capabilities[$entry['package']] = $row;
            }
        }

        ksort($capabilities);

        return [
            'derived_at' => self::text($doc['generatedAt'] ?? null),
            'source' => 'milpahq/index@1',
            'verified' => false,
            'capabilities' => $capabilities,
            'undeclared' => [],
            'unreadable' => [],
        ];
    }

    private static function capabilityEntry(mixed $entry): bool
    {
        return \is_array($entry) && ($entry['kind'] ?? null) === 'capability'
            && self::packageName($entry['package'] ?? null);
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>|null
     */
    private static function marketplaceEntry(array $entry): ?array
    {
        $entry += ['versions' => [], 'provenance' => [], 'evidence' => []];
        $versions = $entry['versions'];
        $graduated = self::text($versions['graduated'] ?? null);
        $latest = self::text($versions['latest'] ?? null);
        $row = self::normalizeEntry($entry['capability'] ?? null, $graduated !== '' ? $graduated : $latest);

        return $row === null ? null : $row + [
            'kind' => $entry['kind'],
            'graduated' => $graduated === '' ? null : $graduated,
            'latest' => $latest,
            'evidence' => array_values(array_filter(self::values($entry['evidence']), 'is_string')),
        ] + (\is_array($entry['provenance']) && !array_is_list($entry['provenance']) ? ['provenance' => $entry['provenance']] : []);
    }

    /**
     * @param callable(string): ?string $fetch
     *
     * @return array<string, mixed>|null
     */
    private static function packageVersion(string $name, callable $fetch): ?array
    {
        $raw = $fetch(self::P2_BASE . $name . '.json');
        $versions = json_decode((string) $raw, true)['packages'][$name] ?? null;

        return \is_array($versions) ? self::newestStable($versions) : null;
    }

    /** Both path segments must start and end in an alphanumeric character, even in a p2 URL. */
    public static function packageName(mixed $name): bool
    {
        return \is_string($name) && preg_match('#\A[a-z0-9](?:[a-z0-9_.-]*[a-z0-9])?/[a-z0-9](?:[a-z0-9_.-]*[a-z0-9])?\z#i', $name) === 1;
    }

    /**
     * A package promises the same contract through either registry. Keep the optional
     * declarations, including an explicit false for a non-development dependency.
     *
     * @return array<string, mixed>|null
     */
    private static function normalizeEntry(mixed $cap, mixed $version): ?array
    {
        if (!\is_array($cap) || !\is_string($cap['id'] ?? null)) {
            return null;
        }

        $optional = array_intersect_key($cap, array_flip(['contracts', 'operations', 'plugins', 'operator_scopes', 'phpstan_extensions']));

        return [
            'id' => $cap['id'],
            'title' => self::text($cap['title'] ?? null),
            'unlocks' => self::values($cap['unlocks'] ?? null),
            'provides' => self::values($cap['provides'] ?? null),
            'briefing' => self::text($cap['briefing'] ?? null),
            'version' => self::text($version),
        ] + array_filter($optional, static fn (mixed $field): bool => \is_array($field) && $field !== [])
            + array_filter(array_intersect_key($cap, ['dev' => true]), 'is_bool');
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    /** @return list<mixed> */
    private static function values(mixed $value): array
    {
        return \is_array($value) ? array_values($value) : [];
    }

    /**
     * Picks the newest stable release from a Packagist p2 version list, skipping pre-releases
     * (`dev-*`, `*-alpha*`, `*-beta*`, `*-rc*`, `*-dev*`) unless no stable version exists
     * (greenhouse decisions/0650).
     *
     * @param array<int|string, mixed> $versions
     *
     * @return array<string, mixed>|null
     */
    private static function newestStable(array $versions): ?array
    {
        $first = null;
        foreach ($versions as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $first ??= $entry;
            $version = strtolower(self::text($entry['version'] ?? null));
            if ($version !== ''
                && !str_starts_with($version, 'dev-')
                && preg_match('/-(?:dev|alpha|beta|rc)/i', $version) !== 1) {
                return $entry;
            }
        }

        return $first;
    }

    /**
     * Try the pinned registry first. If it fails, Packagist can populate an empty
     * or unverified cache, but cannot replace a currently valid signed snapshot.
     * A failed attempt reports the date of the retained data (decision 0239).
     *
     * @param null|callable(string): ?string $fetch
     *
     * @return array<string, mixed>
     */
    public static function refresh(?callable $fetch = null, ?string $derivedAt = null, ?string $root = null): array
    {
        $root ??= Capabilities::raizDeLaApp();
        $fetch ??= self::httpFetcher();
        $config = CapabilityRegistryConfig::load($root);
        $raw = $config->fetch($fetch);
        $proof = $config->verify($raw);
        if ($proof['verified']) {
            $index = self::fromMarketplace(json_decode((string) $raw, true, 512, \JSON_THROW_ON_ERROR))
                ?? throw new \LogicException('Verified index could not be normalized.');
            self::store($root, $index, $index['derived_at'], $raw);

            return $proof + ['registry' => $config->registry] + self::summary($index);
        }

        return self::fallback($root, $config->registry, $proof['reason'], $fetch, $derivedAt);
    }

    /**
     * @param callable(string): ?string $fetch
     *
     * @return array<string, mixed>
     */
    private static function fallback(string $root, string $registry, string $reason, callable $fetch, ?string $date): array
    {
        $previous = self::read($root);
        if ($previous['verified'] ?? false) {
            return self::kept($previous, $reason, $registry);
        }

        $index = self::derive($fetch) + [
            'derived_at' => $date ?? date(\DATE_ATOM),
            'source' => self::LIST_URL,
            'registry' => $registry,
            'verified' => false,
            'fallback_reason' => $reason,
        ];
        if (isset($index['error'])) {
            return self::kept(self::read($root), $reason, $registry, $index);
        }
        $protected = self::store($root, $index, $index['derived_at']);

        return $protected === null ? self::summary($index) : self::kept($protected, $reason, $registry);
    }

    /**
     * @param array<string, mixed>|null $cache
     * @param array<string, mixed>      $fallback
     *
     * @return array<string, mixed>
     */
    private static function kept(?array $cache, string $reason, string $registry, array $fallback = []): array
    {
        return [
            'ok' => false,
            'reason' => $reason,
            'fallback_reason' => $reason,
            'registry' => $registry,
            'error' => $fallback['error'] ?? 'registry refresh failed; kept the last verified index instead of an unsigned replacement',
            'unreadable' => $fallback['unreadable'] ?? [],
            'kept' => $cache['derived_at'] ?? null,
            'stale' => $cache !== null,
            'verified' => $cache['verified'] ?? false,
            'source' => $cache['source'] ?? 'offline_floor',
        ] + (isset($fallback['reason']) ? ['packagist_reason' => $fallback['reason']] : [])
            + CapabilityCatalogue::origin($cache);
    }

    /**
     * Return the facts of the refresh without sending every package contract.
     *
     * @param array<string, mixed> $index
     *
     * @return array<string, mixed>
     */
    private static function summary(array $index): array
    {
        return [
            'ok' => true,
            'capabilities' => \count($index['capabilities']),
            'packages' => array_keys($index['capabilities']),
        ] + $index;
    }

    /** The production fetcher: plain HTTP GET with a short ceiling, `null` on any failure. */
    private static function httpFetcher(): callable
    {
        return static function (string $url): ?string {
            $context = stream_context_create(['http' => [
                'timeout' => 10, 'follow_location' => 0, 'header' => 'User-Agent: milpa/app-runtime',
            ]]);
            $body = @file_get_contents($url, false, $context);

            return $body === false ? null : $body;
        };
    }
}
