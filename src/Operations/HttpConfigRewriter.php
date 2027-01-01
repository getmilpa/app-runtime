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

namespace Milpa\AppRuntime\Operations;

/**
 * Token-preserving rewriter for top-level entries in `config/http.php`.
 *
 * Edits ONLY the targeted literal (`'expose' => [...]` or `'openapi' => <string|false>`),
 * keeping comments, docblocks, and sibling entries byte-for-byte intact and returning `null`
 * on any unrecognised or ambiguous file shape (fail-closed).
 *
 * @internal
 */
final class HttpConfigRewriter
{
    /**
     * Lexes `config/http.php` and updates or inserts ONLY the top-level `'openapi' => <string|false>`
     * entry, preserving comments, docblocks, `'expose'`, and `'middleware'` byte-for-byte.
     * Returns null on any unrecognised or ambiguous file shape (fail-closed).
     */
    public static function rewriteOpenApiSetting(string $source, string|false $target): ?string
    {
        $parsed = self::parseRootArray($source);
        if ($parsed === null) {
            return null;
        }
        ['tokens' => $tokens, 'offsets' => $offsets, 'open' => $rootOpen, 'close' => $rootClose] = $parsed;

        $valueIndices = self::topLevelValueIndices($tokens, $rootOpen, $rootClose, 'openapi');
        if ($valueIndices === null || \count($valueIndices) > 1) {
            return null;
        }

        $formatted = $target === false ? 'false' : var_export($target, true);
        if (\count($valueIndices) === 1) {
            $valIndex = $valueIndices[0];
            if (!\is_array($tokens[$valIndex])) {
                return null;
            }
            $valKind = $tokens[$valIndex][0];
            $valText = $tokens[$valIndex][1];
            if (
                $valKind !== \T_CONSTANT_ENCAPSED_STRING
                && !($valKind === \T_STRING && \in_array(strtolower($valText), ['false', 'null'], true))
            ) {
                return null;
            }

            $start = $offsets[$valIndex];
            $end = $start + \strlen($valText);

            return substr($source, 0, $start) . $formatted . substr($source, $end);
        }

        $beforeClose = substr($source, 0, $offsets[$rootClose]);
        $trimmedBefore = rtrim($beforeClose);
        $needsComma = $trimmedBefore !== '' && !str_ends_with($trimmedBefore, ',') && !str_ends_with($trimmedBefore, '[');
        $insertion = ($needsComma ? ',' : '') . "\n    'openapi' => {$formatted},\n";

        return $trimmedBefore . $insertion . substr($source, $offsets[$rootClose]);
    }

    /**
     * Lexes `config/http.php` and replaces ONLY the top-level `'expose' => [...]` array literal,
     * preserving comments, docblocks, and `'middleware' => [...]` byte-for-byte. Returns null on
     * any unrecognised or ambiguous file shape (fail-closed).
     *
     * @param list<string> $updated
     */
    public static function rewriteExposeList(string $source, array $updated): ?string
    {
        $parsed = self::parseRootArray($source);
        if ($parsed === null) {
            return null;
        }
        ['tokens' => $tokens, 'offsets' => $offsets, 'open' => $rootOpen, 'close' => $rootClose] = $parsed;

        $valueIndices = self::topLevelValueIndices($tokens, $rootOpen, $rootClose, 'expose');
        if ($valueIndices === null || \count($valueIndices) !== 1) {
            return null;
        }

        $listOpen = $valueIndices[0];
        if ($tokens[$listOpen] !== '[') {
            return null;
        }
        $listClose = self::matchingBracket($tokens, $listOpen);
        if ($listClose === null) {
            return null;
        }

        $start = $offsets[$listOpen];
        $end = $offsets[$listClose] + 1;
        $formatted = $updated === []
            ? '[]'
            : "[\n" . implode("\n", array_map(
                static fn (string $entry): string => '        ' . var_export($entry, true) . ',',
                $updated,
            )) . "\n    ]";

        return substr($source, 0, $start) . $formatted . substr($source, $end);
    }

    /**
     * Tokenizes `$source` and locates the top-level `return [ ... ]` bracket span.
     *
     * @return array{tokens: list<array{0: int, 1: string, 2: int}|string>, offsets: list<int>, open: int, close: int}|null
     */
    private static function parseRootArray(string $source): ?array
    {
        $tokens = token_get_all($source);
        $count = \count($tokens);
        $offsets = [];
        $cursor = 0;
        for ($i = 0; $i < $count; ++$i) {
            $offsets[] = $cursor;
            $text = \is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            $cursor += \strlen($text);
        }

        $returnIndex = null;
        for ($i = 0; $i < $count; ++$i) {
            if (\is_array($tokens[$i]) && $tokens[$i][0] === \T_RETURN) {
                $returnIndex = $i;
                break;
            }
        }
        if ($returnIndex === null) {
            return null;
        }

        $rootOpen = self::nextSignificant($tokens, $returnIndex + 1);
        if ($rootOpen === null || $tokens[$rootOpen] !== '[') {
            return null;
        }

        $rootClose = self::matchingBracket($tokens, $rootOpen);
        if ($rootClose === null) {
            return null;
        }

        return ['tokens' => $tokens, 'offsets' => $offsets, 'open' => $rootOpen, 'close' => $rootClose];
    }

    /**
     * Finds the first significant value token index for every top-level `$key => ...` entry inside the root array.
     * Returns null if a matching key is followed by `=>` with no value token.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return list<int>|null
     */
    private static function topLevelValueIndices(array $tokens, int $rootOpen, int $rootClose, string $key): ?array
    {
        $matches = [];
        $depth = 0;
        for ($i = $rootOpen; $i <= $rootClose; ++$i) {
            $tok = $tokens[$i];
            if ($tok === '[' || $tok === '(') {
                ++$depth;
                continue;
            }
            if ($tok === ']' || $tok === ')') {
                --$depth;
                if ($depth === 0) {
                    break;
                }
                continue;
            }

            if ($depth !== 1 || !\is_array($tok) || $tok[0] !== \T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            if (self::unquoteString($tok[1]) !== $key) {
                continue;
            }

            $arrow = self::nextSignificant($tokens, $i + 1);
            if ($arrow === null || !\is_array($tokens[$arrow]) || $tokens[$arrow][0] !== \T_DOUBLE_ARROW) {
                continue;
            }

            $valIndex = self::nextSignificant($tokens, $arrow + 1);
            if ($valIndex === null) {
                return null;
            }

            $matches[] = $valIndex;
        }

        return $matches;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private static function nextSignificant(array $tokens, int $from): ?int
    {
        $count = \count($tokens);
        for ($i = $from; $i < $count; ++$i) {
            if (\is_array($tokens[$i]) && \in_array($tokens[$i][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private static function matchingBracket(array $tokens, int $openIndex): ?int
    {
        $depth = 0;
        $count = \count($tokens);
        for ($i = $openIndex; $i < $count; ++$i) {
            if ($tokens[$i] === '[') {
                ++$depth;
            } elseif ($tokens[$i] === ']') {
                --$depth;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private static function unquoteString(string $literal): ?string
    {
        if (\strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        if (($quote !== "'" && $quote !== '"') || $literal[\strlen($literal) - 1] !== $quote) {
            return null;
        }

        return substr($literal, 1, -1);
    }
}
