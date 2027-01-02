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

/**
 * Pure static PHP token extractor for plugin store-declaration expressions.
 *
 * Recognises relative `var/...` paths ONLY in explicit store-declaration positions (`'path' => <expr>`,
 * `'dsn' => 'sqlite:...'`, `new ...FileRepository(<expr>, ...)`, and `new ...SqliteRepository(<expr>, ...)`),
 * without executing the source file or touching the filesystem.
 *
 * @internal
 */
final class PluginStoreExpression
{
    /** Depth of `src/Plugins/<Plugin>/<Plugin>.php` below the house root. */
    private const PLUGIN_DEPTH = 3;

    /**
     * Supported repository short class names mapped to `[kind, accepted named argument names (lowercased)]`.
     *
     * @var array<string, array{0: 'json'|'sqlite', 1: list<string>}>
     */
    private const REPOSITORIES = [
        'filerepository' => ['json', ['file']],
        'sqliterepository' => ['sqlite', ['dbpath', 'path', 'dsn', 'file']],
    ];

    /** @var array<int, true> */
    private const TRIVIA_TOKENS = [
        \T_WHITESPACE => true,
        \T_COMMENT => true,
        \T_DOC_COMMENT => true,
    ];

    /**
     * Extracts `[kind, relativePath]` candidate pairs from tokenized PHP plugin source.
     *
     * @return list<array{0: 'any'|'json'|'sqlite'|'dsn', 1: string}>
     */
    public static function candidates(string $source): array
    {
        $candidates = [];
        foreach (self::storeExpressions(self::significantTokens($source)) as [$kind, $expr]) {
            $path = $kind === 'dsn' ? self::extractDsn($expr) : self::extractFromExpression($expr);
            if ($path !== null) {
                $candidates[] = [$kind, $path];
            }
        }

        return $candidates;
    }

    /**
     * @return list<array{int, string, int}|string>
     */
    private static function significantTokens(string $source): array
    {
        return array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => !\is_array($token) || !isset(self::TRIVIA_TOKENS[$token[0]]),
        ));
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return list<array{0: 'any'|'json'|'sqlite'|'dsn', 1: list<array{int, string, int}|string>}>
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
                && \is_array($tokens[$i + 1] ?? null)
                && $tokens[$i + 1][0] === \T_DOUBLE_ARROW
            ) {
                $key = self::unquoteLiteral($token[1]);
                if ($key === 'path' || $key === 'dsn') {
                    $kind = self::kindForArrayKey($key, self::enclosingArrayDriver($tokens, $i));
                    if ($kind !== null) {
                        $slice = self::readExpression($tokens, $i + 2);
                        if ($slice !== []) {
                            $expressions[] = [$kind, $slice];
                        }
                    }
                }
                continue;
            }

            $repo = self::repositorySpec($tokens, $i);
            if ($repo !== null) {
                [$kind, $expr] = self::firstOrNamedArgument($tokens, $i + 3, $repo[0], $repo[1]);
                if ($expr !== []) {
                    $expressions[] = [$kind, $expr];
                }
            }
        }

        return $expressions;
    }

    /** @return 'any'|'json'|'sqlite'|'dsn'|null */
    private static function kindForArrayKey(string $key, ?string $driver): ?string
    {
        if ($key === 'dsn') {
            return $driver === null || $driver === 'sqlite' ? 'dsn' : null;
        }

        return match ($driver) {
            null => 'any',
            'file' => 'json',
            'sqlite' => 'sqlite',
            default => null,
        };
    }

    /**
     * Reads the effective literal `'driver'` value at depth 0 of the immediately enclosing array (`[...]` or `array(...)`),
     * returning `null` when absent, non-array, or dynamically assigned.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function enclosingArrayDriver(array $tokens, int $keyIndex): ?string
    {
        $open = self::enclosingArrayOpen($tokens, $keyIndex);
        if ($open === null) {
            return null;
        }

        $depth = 0;
        $driver = null;
        $count = \count($tokens);
        for ($j = $open + 1; $j < $count; ++$j) {
            $tok = $tokens[$j];
            $delta = self::depthDelta($tok);
            if ($delta < 0 && $depth === 0) {
                break;
            }
            if ($delta !== 0) {
                $depth += $delta;
                continue;
            }
            if (
                $depth === 0
                && \is_array($tok)
                && $tok[0] === \T_CONSTANT_ENCAPSED_STRING
                && \is_array($tokens[$j + 1] ?? null)
                && $tokens[$j + 1][0] === \T_DOUBLE_ARROW
                && self::unquoteLiteral($tok[1]) === 'driver'
            ) {
                $val = self::unwrapParens(self::readExpression($tokens, $j + 2));
                $literal = \count($val) === 1 && \is_array($val[0]) && $val[0][0] === \T_CONSTANT_ENCAPSED_STRING
                    ? self::unquoteLiteral($val[0][1])
                    : null;
                $driver = $literal !== null ? strtolower($literal) : null;
            }
        }

        return $driver;
    }

    /**
     * Returns the token index of `[` or `array(` immediately enclosing `$keyIndex`, or `null` outside an array literal.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function enclosingArrayOpen(array $tokens, int $keyIndex): ?int
    {
        $depth = 0;
        for ($i = $keyIndex - 1; $i >= 0; --$i) {
            $tok = $tokens[$i];
            $delta = self::depthDelta($tok);
            if ($delta < 0) {
                ++$depth;
            } elseif ($delta > 0) {
                if ($depth > 0) {
                    --$depth;
                } elseif ($tok === '[' || ($tok === '(' && \is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === \T_ARRAY)) {
                    return $i;
                } else {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return array{0: 'json'|'sqlite', 1: list<string>}|null
     */
    private static function repositorySpec(array $tokens, int $index): ?array
    {
        $newTok = $tokens[$index] ?? null;
        $classTok = $tokens[$index + 1] ?? null;
        if (
            !\is_array($newTok)
            || $newTok[0] !== \T_NEW
            || !\is_array($classTok)
            || ($tokens[$index + 2] ?? null) !== '('
            || !\in_array($classTok[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)
        ) {
            return null;
        }
        $parts = explode('\\', ltrim($classTok[1], '\\'));

        return self::REPOSITORIES[strtolower($parts[array_key_last($parts)])] ?? null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param 'json'|'sqlite'                      $defaultKind
     * @param list<string>                         $namedParams
     *
     * @return array{0: 'json'|'sqlite'|'dsn', 1: list<array{int, string, int}|string>}
     */
    private static function firstOrNamedArgument(array $tokens, int $start, string $defaultKind, array $namedParams): array
    {
        $count = \count($tokens);
        if ($start >= $count || $tokens[$start] === ')') {
            return [$defaultKind, []];
        }

        // Positional first argument (not `name: ...`).
        if (!(\is_array($tokens[$start]) && $tokens[$start][0] === \T_STRING && ($tokens[$start + 1] ?? null) === ':')) {
            return [$defaultKind, self::readExpression($tokens, $start)];
        }

        // Named arguments: locate an accepted parameter at argument-list depth 0.
        $depth = 0;
        for ($i = $start; $i < $count; ++$i) {
            $tok = $tokens[$i];
            $delta = self::depthDelta($tok);
            if ($delta < 0 && $depth === 0) {
                return [$defaultKind, []];
            }
            if ($delta !== 0) {
                $depth += $delta;
                continue;
            }
            if ($depth === 0 && \is_array($tok) && $tok[0] === \T_STRING && ($tokens[$i + 1] ?? null) === ':') {
                $param = strtolower($tok[1]);
                if (\in_array($param, $namedParams, true)) {
                    return [$param === 'dsn' ? 'dsn' : $defaultKind, self::readExpression($tokens, $i + 2)];
                }
            }
        }

        return [$defaultKind, []];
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
            if ($depth === 0 && \in_array($tok, [',', ']', ')', ';', '}'], true)) {
                break;
            }
            $depth += self::depthDelta($tok);
            $expr[] = $tok;
            if (\count($expr) > 64) {
                return [];
            }
        }

        return $expr;
    }

    /**
     * Extracts a house-relative `var/...` path from a `sqlite:` DSN expression.
     *
     * @param list<array{int, string, int}|string> $expr
     */
    private static function extractDsn(array $expr): ?string
    {
        $expr = self::unwrapParens($expr);
        $count = \count($expr);
        if ($count === 1 && \is_array($expr[0]) && $expr[0][0] === \T_CONSTANT_ENCAPSED_STRING) {
            $value = self::unquoteLiteral($expr[0][1]);
            if ($value === null || !str_starts_with(strtolower($value), 'sqlite:')) {
                return null;
            }
            $path = substr($value, 7);

            return str_starts_with($path, 'var/') ? $path : null;
        }
        if ($count >= 5 && $expr[0] === '"' && $expr[$count - 1] === '"'
            && \is_array($expr[1]) && $expr[1][0] === \T_ENCAPSED_AND_WHITESPACE
            && strtolower(self::decodeDoubleQuoted($expr[1][1]) ?? '') === 'sqlite:') {
            return self::extractFromInterpolatedString(['"', ...\array_slice($expr, 2)]);
        }
        if ($count >= 3 && \is_array($expr[0]) && $expr[0][0] === \T_CONSTANT_ENCAPSED_STRING
            && $expr[1] === '.' && strtolower(self::unquoteLiteral($expr[0][1]) ?? '') === 'sqlite:') {
            return self::extractFromExpression(\array_slice($expr, 2));
        }

        return null;
    }

    /**
     * @param list<array{int, string, int}|string> $expr
     */
    private static function extractFromExpression(array $expr): ?string
    {
        $expr = self::unwrapParens($expr);
        $count = \count($expr);
        if ($count === 1 && \is_array($expr[0]) && $expr[0][0] === \T_CONSTANT_ENCAPSED_STRING) {
            $value = self::unquoteLiteral($expr[0][1]);

            return $value !== null && str_starts_with($value, 'var/') ? $value : null;
        }
        if ($count >= 4 && $expr[0] === '"' && $expr[$count - 1] === '"') {
            return self::extractFromInterpolatedString($expr);
        }

        $dotIndex = self::lastTopLevelDot($expr);
        if ($dotIndex !== $count - 2 || $dotIndex < 1) {
            return null;
        }
        $rhs = $expr[$dotIndex + 1];
        $suffix = \is_array($rhs) && $rhs[0] === \T_CONSTANT_ENCAPSED_STRING ? self::unquoteLiteral($rhs[1]) : null;

        return $suffix === null ? null : self::resolveConcatenation(\array_slice($expr, 0, $dotIndex), $suffix);
    }

    /**
     * @param list<array{int, string, int}|string> $expr
     *
     * @return list<array{int, string, int}|string>
     */
    private static function unwrapParens(array $expr): array
    {
        while (\count($expr) >= 3 && $expr[0] === '(' && $expr[\count($expr) - 1] === ')') {
            $depth = 0;
            for ($i = 0, $last = \count($expr) - 1; $i < $last; ++$i) {
                $depth += self::depthDelta($expr[$i]);
                if ($depth === 0) {
                    return $expr;
                }
            }
            $expr = \array_slice($expr, 1, -1);
        }

        return $expr;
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
            $delta = self::depthDelta($tok);
            if ($delta !== 0) {
                $depth += $delta;
            } elseif ($depth === 0 && $tok === '.') {
                $last = $index;
            }
        }

        return $last;
    }

    /**
     * @param array{int, string, int}|string $tok
     */
    private static function depthDelta(array|string $tok): int
    {
        if (\is_array($tok)) {
            return \in_array($tok[0], [\T_ATTRIBUTE, \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES], true) ? 1 : 0;
        }

        return match ($tok) {
            '(', '[', '{' => 1,
            ')', ']', '}' => -1,
            default => 0,
        };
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

        return $quote === '"' ? self::decodeDoubleQuoted($inner) : null;
    }

    private static function decodeDoubleQuoted(string $inner): ?string
    {
        if (str_contains($inner, "\0") || preg_match('/(?:^|[^\\\\])(?:\\\\\\\\)*\\\\(?:0|x00|u\{0+\})/i', $inner) === 1) {
            return null;
        }

        return preg_replace('/\\\\([\\\\"$])/', '$1', $inner);
    }
}
