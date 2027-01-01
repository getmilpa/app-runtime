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

use Milpa\AppRuntime\Config\SecretFiles;

/**
 * Discovers the default house-local JSON state files a plugin uses when no explicit `storage` block is configured.
 *
 * Combines the conventional entity-derived `var/<entity>s.json` paths with safe static token inspection of
 * `src/Plugins/<Plugin>/<Plugin>.php`, accepting `var/*.json` literals ONLY in explicit store-declaration
 * positions (`'path' => <expr>` or `new ...FileRepository(<expr>, ...)`). Every discovered path is validated
 * fail-closed against traversal, symlinks, secrets, and house-internal runtime files.
 *
 * @internal
 */
final class PluginStoreScanner
{
    /** Upper bound on plugin class file bytes tokenized during static store discovery (512 KiB). */
    private const MAX_PLUGIN_BYTES = 524_288;

    /** Strict relative `var/*.json` path pattern: no leading slash, traversal, dotfiles, backslashes, or control bytes. */
    private const VALID_STORE_PATTERN = '/\Avar\/(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*\/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.json\z/';

    /** Depth of `src/Plugins/<Plugin>/<Plugin>.php` below the house root. */
    private const PLUGIN_DEPTH = 3;

    /** Runtime/house files under `var/` that auto-discovery must never mount writable (lowercased). */
    private const DENIED_FILES = [
        'var/live-nonces.json',
        'var/layout-state.json',
        'var/presentation-overrides.json',
        'var/screens.json',
    ];

    /** Runtime/house subtrees under `var/` that auto-discovery must never mount writable (lowercased). */
    private const DENIED_SUBTREES = [
        'var/screen-review',
        'var/screen-drafts',
        'var/seeds',
    ];

    /** @var array<int, true> */
    private const TRIVIA_TOKENS = [
        \T_WHITESPACE => true,
        \T_COMMENT => true,
        \T_DOC_COMMENT => true,
    ];

    /**
     * Returns the sorted, deduplicated default relative `var/*.json` store paths for `$plugin`.
     *
     * @return list<string>
     */
    public static function defaultPaths(string $root, string $plugin): array
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $plugin) !== 1) {
            return [];
        }

        $derived = array_map(
            static fn (string $file): string => 'var/' . strtolower(basename($file, '.php')) . 's.json',
            glob(rtrim($root, '/') . '/src/Plugins/' . $plugin . '/Entities/*.php') ?: [],
        );
        $discovered = self::scanPluginClass($root, $plugin);
        $paths = array_values(array_unique([...$derived, ...$discovered]));
        sort($paths, \SORT_STRING);

        return $paths;
    }

    /**
     * Tokenizes `src/Plugins/<Plugin>/<Plugin>.php` without executing it and returns validated relative `var/*.json` paths.
     *
     * @return list<string>
     */
    private static function scanPluginClass(string $root, string $plugin): array
    {
        $source = self::readPluginSource($root, $plugin);
        if ($source === null) {
            return [];
        }

        $tokens = self::significantTokens($source);
        $found = [];
        foreach (self::storeExpressions($tokens) as $expr) {
            $candidate = self::extractFromExpression($expr);
            if ($candidate !== null && self::isValidStorePath($root, $candidate)) {
                $found[$candidate] = true;
            }
        }

        $paths = array_keys($found);
        sort($paths, \SORT_STRING);

        return $paths;
    }

    /**
     * @return list<array{int, string, int}|string>
     */
    private static function significantTokens(string $source): array
    {
        $sig = [];
        foreach (token_get_all($source) as $token) {
            if (!\is_array($token) || !isset(self::TRIVIA_TOKENS[$token[0]])) {
                $sig[] = $token;
            }
        }

        return $sig;
    }

    /**
     * Extracts value token slices from `'path' => <expr>` array entries and `new ...FileRepository(<expr>, ...)` calls.
     *
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return list<list<array{int, string, int}|string>>
     */
    private static function storeExpressions(array $tokens): array
    {
        $expressions = [];
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (
                \is_array($token)
                && $token[0] === \T_CONSTANT_ENCAPSED_STRING
                && self::unquoteLiteral($token[1]) === 'path'
                && \is_array($tokens[$i + 1] ?? null)
                && $tokens[$i + 1][0] === \T_DOUBLE_ARROW
            ) {
                $slice = self::readExpression($tokens, $i + 2);
                if ($slice !== []) {
                    $expressions[] = $slice;
                }
                continue;
            }

            if (self::isNewFileRepository($tokens, $i)) {
                $argStart = $i + 3;
                $expr = self::firstOrPathArgument($tokens, $argStart);
                if ($expr !== []) {
                    $expressions[] = $expr;
                }
            }
        }

        return $expressions;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function isNewFileRepository(array $tokens, int $index): bool
    {
        $newTok = $tokens[$index] ?? null;
        $classTok = $tokens[$index + 1] ?? null;
        $openParen = $tokens[$index + 2] ?? null;
        if (!\is_array($newTok) || $newTok[0] !== \T_NEW || !\is_array($classTok) || $openParen !== '(') {
            return false;
        }
        if (!\in_array($classTok[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)) {
            return false;
        }
        $parts = explode('\\', ltrim($classTok[1], '\\'));

        return strtolower($parts[array_key_last($parts)]) === 'filerepository';
    }

    /**
     * Reads either the first positional argument or a named `file:` argument of `new ...FileRepository(...)`.
     *
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return list<array{int, string, int}|string>
     */
    private static function firstOrPathArgument(array $tokens, int $start): array
    {
        $count = \count($tokens);
        if ($start >= $count || $tokens[$start] === ')') {
            return [];
        }

        // Positional first argument (not `name: ...`).
        if (!(\is_array($tokens[$start]) && $tokens[$start][0] === \T_STRING && ($tokens[$start + 1] ?? null) === ':')) {
            return self::readExpression($tokens, $start);
        }

        // Named arguments: locate `file: <expr>` at argument-list depth 0.
        $depth = 0;
        for ($i = $start; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if ($tok === '(' || $tok === '[' || $tok === '{' || (\is_array($tok) && ($tok[0] === \T_CURLY_OPEN || $tok[0] === \T_DOLLAR_OPEN_CURLY_BRACES))) {
                ++$depth;
                continue;
            }
            if ($tok === ')' || $tok === ']' || $tok === '}') {
                if ($depth === 0) {
                    return [];
                }
                --$depth;
                continue;
            }
            if (
                $depth === 0
                && \is_array($tok)
                && $tok[0] === \T_STRING
                && strtolower($tok[1]) === 'file'
                && ($tokens[$i + 1] ?? null) === ':'
            ) {
                return self::readExpression($tokens, $i + 2);
            }
        }

        return [];
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return list<array{int, string, int}|string>
     */
    private static function readExpression(array $tokens, int $start): array
    {
        $expr = [];
        $depth = 0;
        $count = \count($tokens);
        for ($i = $start; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if ($depth === 0 && ($tok === ',' || $tok === ']' || $tok === ')' || $tok === ';' || $tok === '}')) {
                break;
            }
            if ($tok === '(' || $tok === '[' || $tok === '{' || (\is_array($tok) && ($tok[0] === \T_CURLY_OPEN || $tok[0] === \T_DOLLAR_OPEN_CURLY_BRACES))) {
                ++$depth;
            } elseif ($tok === ')' || $tok === ']' || $tok === '}') {
                --$depth;
            }
            $expr[] = $tok;
            if (\count($expr) > 64) {
                return [];
            }
        }

        return $expr;
    }

    /**
     * Extracts a candidate house-relative `var/*.json` path from a store-declaration value expression.
     *
     * @param list<array{int, string, int}|string> $expr
     */
    private static function extractFromExpression(array $expr): ?string
    {
        $count = \count($expr);
        if ($count === 1 && \is_array($expr[0]) && $expr[0][0] === \T_CONSTANT_ENCAPSED_STRING) {
            $value = self::unquoteLiteral($expr[0][1]);

            return $value !== null && str_starts_with($value, 'var/') ? $value : null;
        }

        if ($count >= 4 && $expr[0] === '"' && $expr[$count - 1] === '"') {
            return self::extractFromInterpolatedString($expr);
        }

        $dotIndex = self::lastTopLevelDot($expr);
        if ($dotIndex === null || $dotIndex === 0 || $dotIndex !== $count - 2) {
            return null;
        }
        $rhs = $expr[$dotIndex + 1];
        if (!\is_array($rhs) || $rhs[0] !== \T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        $suffix = self::unquoteLiteral($rhs[1]);
        if ($suffix === null) {
            return null;
        }

        $lhs = \array_slice($expr, 0, $dotIndex);

        return self::resolveConcatenation($lhs, $suffix);
    }

    /**
     * @param list<array{int, string, int}|string> $expr
     */
    private static function extractFromInterpolatedString(array $expr): ?string
    {
        $count = \count($expr);
        $tail = $expr[$count - 2];
        $beforeTail = $expr[$count - 3];
        if (!\is_array($tail) || $tail[0] !== \T_ENCAPSED_AND_WHITESPACE) {
            return null;
        }
        // Reject leading literal prefixes like `"/tmp{$root}/var/x.json"`.
        for ($i = 1; $i < $count - 2; ++$i) {
            if (\is_array($expr[$i]) && $expr[$i][0] === \T_ENCAPSED_AND_WHITESPACE) {
                return null;
            }
        }
        $validAnchor = $beforeTail === '}'
            || (\is_array($beforeTail) && $beforeTail[0] === \T_VARIABLE)
            || (\is_array($beforeTail) && $beforeTail[0] === \T_STRING && \is_array($expr[$count - 4] ?? null) && $expr[$count - 4][0] === \T_OBJECT_OPERATOR);
        if (!$validAnchor) {
            return null;
        }

        $decoded = self::decodeDoubleQuoted($tail[1]);

        return $decoded !== null && str_starts_with($decoded, '/var/') ? substr($decoded, 1) : null;
    }

    /**
     * @param list<array{int, string, int}|string> $lhs
     */
    private static function resolveConcatenation(array $lhs, string $suffix): ?string
    {
        if (\count($lhs) === 1 && \is_array($lhs[0]) && $lhs[0][0] === \T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        if (\count($lhs) === 1 && \is_array($lhs[0]) && $lhs[0][0] === \T_DIR) {
            $prefix = str_repeat('/..', self::PLUGIN_DEPTH) . '/var/';

            return str_starts_with($suffix, $prefix) ? 'var/' . substr($suffix, \strlen($prefix)) : null;
        }
        if (self::isWrongDepthDirname($lhs)) {
            return null;
        }

        return str_starts_with($suffix, '/var/') ? substr($suffix, 1) : null;
    }

    /**
     * Rejects `dirname(__DIR__, N)` when `N !== PLUGIN_DEPTH` so paths outside the house root cannot alias `var/`.
     *
     * @param list<array{int, string, int}|string> $lhs
     */
    private static function isWrongDepthDirname(array $lhs): bool
    {
        $first = $lhs[0] ?? null;
        if (!\is_array($first) || !(\in_array($first[0], [\T_STRING, \T_NAME_FULLY_QUALIFIED], true) && strtolower(ltrim($first[1], '\\')) === 'dirname')) {
            return false;
        }
        if (($lhs[1] ?? null) !== '(' || !\is_array($lhs[2] ?? null) || $lhs[2][0] !== \T_DIR) {
            return false;
        }
        if (($lhs[3] ?? null) === ')') {
            return true;
        }

        return !(
            ($lhs[3] ?? null) === ','
            && \is_array($lhs[4] ?? null)
            && $lhs[4][0] === \T_LNUMBER
            && (int) $lhs[4][1] === self::PLUGIN_DEPTH
            && ($lhs[5] ?? null) === ')'
        );
    }

    /**
     * @param list<array{int, string, int}|string> $expr
     */
    private static function lastTopLevelDot(array $expr): ?int
    {
        $depth = 0;
        $last = null;
        foreach ($expr as $index => $tok) {
            if ($tok === '(' || $tok === '[' || $tok === '{' || (\is_array($tok) && ($tok[0] === \T_CURLY_OPEN || $tok[0] === \T_DOLLAR_OPEN_CURLY_BRACES))) {
                ++$depth;
            } elseif ($tok === ')' || $tok === ']' || $tok === '}') {
                --$depth;
            } elseif ($depth === 0 && $tok === '.') {
                $last = $index;
            }
        }

        return $last;
    }

    private static function readPluginSource(string $root, string $plugin): ?string
    {
        $base = rtrim($root, '/');
        $walked = $base;
        foreach (['src', 'Plugins', $plugin, $plugin . '.php'] as $segment) {
            $walked .= '/' . $segment;
            if (is_link($walked)) {
                return null;
            }
        }
        if (!is_file($walked)) {
            return null;
        }

        $realRoot = realpath($base);
        $realFile = realpath($walked);
        if ($realRoot === false || $realFile === false || !str_starts_with($realFile, rtrim($realRoot, '/') . '/src/Plugins/' . $plugin . '/')) {
            return null;
        }

        $size = filesize($realFile);
        if ($size === false || $size === 0 || $size > self::MAX_PLUGIN_BYTES) {
            return null;
        }

        $contents = file_get_contents($realFile);

        return \is_string($contents) ? $contents : null;
    }

    private static function unquoteLiteral(string $literal): ?string
    {
        if (\strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            return preg_replace('/\\\\([\\\\\'])/', '$1', $inner);
        }
        if ($quote === '"') {
            return self::decodeDoubleQuoted($inner);
        }

        return null;
    }

    private static function decodeDoubleQuoted(string $inner): ?string
    {
        if (str_contains($inner, "\0") || preg_match('/(?:^|[^\\\\])(?:\\\\\\\\)*\\\\(?:0|x00|u\{0+\})/i', $inner) === 1) {
            return null;
        }

        return preg_replace('/\\\\([\\\\"$])/', '$1', $inner);
    }

    private static function isDeniedRuntimeStore(string $candidate): bool
    {
        $low = strtolower($candidate);
        if (\in_array($low, self::DENIED_FILES, true)) {
            return true;
        }
        foreach (self::DENIED_SUBTREES as $subtree) {
            if ($low === $subtree || str_starts_with($low, $subtree . '/')) {
                return true;
            }
        }

        return false;
    }

    private static function isValidStorePath(string $root, string $candidate): bool
    {
        if (
            preg_match(self::VALID_STORE_PATTERN, $candidate) !== 1
            || self::isDeniedRuntimeStore($candidate)
            || HouseWork::notAPlaceForState($root, $candidate) !== null
            || SecretFiles::isSecret($candidate)
            || SecretFiles::withheldFromCopy($candidate)
        ) {
            return false;
        }

        $realRoot = realpath(rtrim($root, '/'));
        if ($realRoot === false) {
            return false;
        }

        $expectedVar = rtrim($realRoot, '/') . '/var';
        $realVar = realpath($expectedVar);
        if ($realVar !== false && $realVar !== $expectedVar) {
            return false;
        }

        $walked = rtrim($root, '/');
        foreach (explode('/', $candidate) as $segment) {
            $walked .= '/' . $segment;
            if (is_link($walked)) {
                return false;
            }
            $realWalked = realpath($walked);
            if ($realWalked !== false && $realWalked !== $expectedVar && !str_starts_with($realWalked, $expectedVar . '/')) {
                return false;
            }
        }

        return true;
    }
}
