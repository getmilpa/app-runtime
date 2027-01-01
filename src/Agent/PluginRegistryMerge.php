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

namespace Milpa\AppRuntime\Agent;

/**
 * Fail-closed, tokenizer-only three-way merge for declarative `config/plugins.php` registries.
 *
 * Never executes, includes, or evaluates PHP files. Parses `base`, `proposed`, and `house` strictly with
 * `token_get_all()` and accepts only pure declarative plugin lists (`<?php`, optional `declare(strict_types=1);`,
 * optional top-level `use` imports, comments/whitespace, and a single `return [ ClassName::class, ... ];`).
 * Any dynamic expression, control structure, unrecognized token, missing membership delta, or post-merge
 * verification mismatch returns `null` so promotion falls back to ADR 0068 file-level refusal.
 *
 * @phpstan-type Token array{id: int|string, text: string, start: int, end: int}
 * @phpstan-type Import array{alias: string, fqcn: string, start: int, end: int}
 * @phpstan-type Entry array{fqcn: string, raw: string, usedAlias: ?string, start: int, end: int, commaEnd: ?int}
 * @phpstan-type Parsed array{
 *     fqcns: list<string>,
 *     imports: array<string, Import>,
 *     entries: list<Entry>,
 *     declareEnd: ?int,
 *     returnStart: int,
 *     arrayOpenEnd: int,
 *     arrayCloseStart: int
 * }
 *
 * @internal
 */
final class PluginRegistryMerge
{
    private const RESERVED_CLASS_NAMES = ['self', 'parent', 'static', 'null', 'true', 'false'];

    /**
     * Compute a per-FQCN three-way merge of `config/plugins.php`, or `null` to fail closed to file-level refusal.
     *
     * @return array{bytes: string, touched: list<string>, conflicts: list<string>, houseSha: ?string}|null
     */
    public static function merge(string $basePath, string $proposedPath, string $housePath, bool $baseExisted): ?array
    {
        $inputs = self::loadInputs($basePath, $proposedPath, $housePath, $baseExisted);
        if ($inputs === null) {
            return null;
        }
        [$baseFqcns, $proposedFqcns, $houseBytes, $house] = $inputs;

        $added = array_values(array_diff($proposedFqcns, $baseFqcns));
        $removed = array_values(array_diff($baseFqcns, $proposedFqcns));
        $touched = [...$added, ...$removed];
        if ($touched === []) {
            return null;
        }

        $houseSha = hash('sha256', $houseBytes);
        $conflicts = self::detectConflicts($house['fqcns'], $added, $removed);
        if ($conflicts !== []) {
            return [
                'bytes' => '',
                'touched' => $touched,
                'conflicts' => $conflicts,
                'houseSha' => $houseSha,
            ];
        }

        $mergedBytes = self::applyDelta($houseBytes, $house, $added, $removed);
        if ($mergedBytes === null) {
            return null;
        }

        $removedLower = [];
        foreach ($removed as $fqcn) {
            $removedLower[strtolower($fqcn)] = true;
        }
        $surviving = array_values(array_filter(
            $house['fqcns'],
            static fn (string $fqcn): bool => !isset($removedLower[strtolower($fqcn)]),
        ));
        $expected = [...$surviving, ...$added];
        if (!self::verifyMerged($mergedBytes, $expected)) {
            return null;
        }

        return [
            'bytes' => $mergedBytes,
            'touched' => $touched,
            'conflicts' => [],
            'houseSha' => $houseSha,
        ];
    }

    /**
     * Read and strictly parse `base`, `proposed`, and `house` without following symlinks.
     *
     * @return array{0: list<string>, 1: list<string>, 2: string, 3: Parsed}|null
     */
    private static function loadInputs(string $basePath, string $proposedPath, string $housePath, bool $baseExisted): ?array
    {
        if (is_link($basePath) || is_link($proposedPath) || is_link($housePath)
            || is_link(\dirname($basePath)) || is_link(\dirname($proposedPath)) || is_link(\dirname($housePath))) {
            return null;
        }
        if (!is_file($proposedPath) || !is_file($housePath)) {
            return null;
        }
        if ($baseExisted && !is_file($basePath)) {
            return null;
        }

        $baseFqcns = [];
        if (is_file($basePath)) {
            $baseBytes = @file_get_contents($basePath);
            $baseParsed = \is_string($baseBytes) ? self::parse($baseBytes) : null;
            if ($baseParsed === null) {
                return null;
            }
            $baseFqcns = $baseParsed['fqcns'];
        }

        $proposedBytes = @file_get_contents($proposedPath);
        $houseBytes = @file_get_contents($housePath);
        if (!\is_string($proposedBytes) || !\is_string($houseBytes)) {
            return null;
        }
        $proposed = self::parse($proposedBytes);
        $house = self::parse($houseBytes);
        if ($proposed === null || $house === null) {
            return null;
        }

        return [$baseFqcns, $proposed['fqcns'], $houseBytes, $house];
    }

    /**
     * @param list<string> $houseFqcns
     * @param list<string> $added
     * @param list<string> $removed
     *
     * @return list<string>
     */
    private static function detectConflicts(array $houseFqcns, array $added, array $removed): array
    {
        $houseLower = [];
        foreach ($houseFqcns as $fqcn) {
            $houseLower[strtolower($fqcn)] = true;
        }

        $conflicts = [];
        foreach ($added as $fqcn) {
            if (isset($houseLower[strtolower($fqcn)])) {
                $conflicts[] = $fqcn;
            }
        }
        foreach ($removed as $fqcn) {
            if (!isset($houseLower[strtolower($fqcn)])) {
                $conflicts[] = $fqcn;
            }
        }

        return $conflicts;
    }

    /**
     * Strictly parse a declarative `config/plugins.php` file using `token_get_all()`.
     *
     * @return Parsed|null
     */
    private static function parse(string $source): ?array
    {
        $sig = self::tokenizeSignificant($source);
        if ($sig === null) {
            return null;
        }

        $count = \count($sig);
        $i = 1; // index 0 is validated T_OPEN_TAG
        $declareEnd = null;
        if ($i < $count && $sig[$i]['id'] === \T_DECLARE) {
            $declareEnd = self::parseDeclare($sig, $i);
            if ($declareEnd === null) {
                return null;
            }
        }

        $imports = self::parseImports($sig, $i);
        if ($imports === null) {
            return null;
        }

        if ($i >= $count || $sig[$i]['id'] !== \T_RETURN) {
            return null;
        }
        $returnStart = $sig[$i]['start'];
        ++$i;

        return self::parseReturnedArray($sig, $i, $imports, $declareEnd, $returnStart);
    }

    /**
     * Tokenize PHP source and return significant tokens with exact byte offsets, or `null` on forbidden tokens.
     *
     * @return non-empty-list<Token>|null
     */
    private static function tokenizeSignificant(string $source): ?array
    {
        try {
            $raw = token_get_all($source, \TOKEN_PARSE);
        } catch (\ParseError) {
            return null;
        }
        if ($raw === []) {
            return null;
        }

        $sig = [];
        $offset = 0;
        foreach ($raw as $index => $token) {
            $id = \is_array($token) ? $token[0] : $token;
            $text = \is_array($token) ? $token[1] : $token;
            $start = $offset;
            $offset += \strlen($text);

            if ($index === 0) {
                if ($id !== \T_OPEN_TAG || !str_starts_with($text, '<?php')) {
                    return null;
                }
                $sig[] = ['id' => $id, 'text' => $text, 'start' => $start, 'end' => $offset];
                continue;
            }
            if (\in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }
            if (\in_array($id, [\T_INLINE_HTML, \T_OPEN_TAG, \T_OPEN_TAG_WITH_ECHO, \T_CLOSE_TAG], true)) {
                return null;
            }
            $sig[] = ['id' => $id, 'text' => $text, 'start' => $start, 'end' => $offset];
        }

        return $sig !== [] ? $sig : null;
    }

    /**
     * Match an exact `declare(strict_types=1);` statement and advance `$i`.
     *
     * @param list<Token> $sig
     */
    private static function parseDeclare(array $sig, int &$i): ?int
    {
        if (!isset($sig[$i + 6])) {
            return null;
        }
        if ($sig[$i + 1]['id'] !== '('
            || $sig[$i + 2]['id'] !== \T_STRING || strtolower($sig[$i + 2]['text']) !== 'strict_types'
            || $sig[$i + 3]['id'] !== '='
            || $sig[$i + 4]['id'] !== \T_LNUMBER || $sig[$i + 4]['text'] !== '1'
            || $sig[$i + 5]['id'] !== ')'
            || $sig[$i + 6]['id'] !== ';') {
            return null;
        }
        $end = $sig[$i + 6]['end'];
        $i += 7;

        return $end;
    }

    /**
     * Parse zero or more top-level `use Foo\Bar;` / `use Foo\Bar as Baz;` imports and advance `$i`.
     *
     * @param list<Token> $sig
     *
     * @return array<string, Import>|null
     */
    private static function parseImports(array $sig, int &$i): ?array
    {
        $imports = [];
        $count = \count($sig);
        while ($i < $count && $sig[$i]['id'] === \T_USE) {
            $useStart = $sig[$i]['start'];
            ++$i;
            if ($i >= $count || !self::isClassNameToken($sig[$i]['id'])) {
                return null;
            }
            $fqcn = ltrim($sig[$i]['text'], '\\');
            if (!self::isValidClassName($fqcn)) {
                return null;
            }
            ++$i;

            $alias = self::shortName($fqcn);
            if ($i < $count && $sig[$i]['id'] === \T_AS) {
                ++$i;
                if ($i >= $count || $sig[$i]['id'] !== \T_STRING || !self::isValidIdentifier($sig[$i]['text'])) {
                    return null;
                }
                $alias = $sig[$i]['text'];
                ++$i;
            }
            if ($i >= $count || $sig[$i]['id'] !== ';') {
                return null;
            }
            $useEnd = $sig[$i]['end'];
            ++$i;

            $aliasKey = strtolower($alias);
            if (isset($imports[$aliasKey])) {
                return null;
            }
            $imports[$aliasKey] = [
                'alias' => $alias,
                'fqcn' => $fqcn,
                'start' => $useStart,
                'end' => $useEnd,
            ];
        }

        return $imports;
    }

    /**
     * Parse `[ ClassName::class, ... ];` and verify no trailing tokens follow `;`.
     *
     * @param list<Token>           $sig
     * @param array<string, Import> $imports
     *
     * @return Parsed|null
     */
    private static function parseReturnedArray(array $sig, int $i, array $imports, ?int $declareEnd, int $returnStart): ?array
    {
        $count = \count($sig);
        if ($i >= $count || $sig[$i]['id'] !== '[') {
            return null;
        }
        $arrayOpenEnd = $sig[$i]['end'];
        ++$i;

        $entries = [];
        $fqcns = [];
        $seenLower = [];
        while ($i < $count && $sig[$i]['id'] !== ']') {
            if (!isset($sig[$i + 2])
                || !self::isClassNameToken($sig[$i]['id'])
                || $sig[$i + 1]['id'] !== \T_DOUBLE_COLON
                || !\in_array($sig[$i + 2]['id'], [\T_STRING, \T_CLASS], true)
                || strcasecmp($sig[$i + 2]['text'], 'class') !== 0) {
                return null;
            }
            $resolved = self::resolveClassToken($sig[$i], $imports);
            if ($resolved === null) {
                return null;
            }
            [$fqcn, $usedAlias] = $resolved;
            $lower = strtolower($fqcn);
            if (isset($seenLower[$lower])) {
                return null;
            }
            $seenLower[$lower] = true;

            $entryStart = $sig[$i]['start'];
            $entryEnd = $sig[$i + 2]['end'];
            $i += 3;

            $commaEnd = null;
            if ($i < $count && $sig[$i]['id'] === ',') {
                $commaEnd = $sig[$i]['end'];
                ++$i;
            } elseif ($i >= $count || $sig[$i]['id'] !== ']') {
                return null;
            }

            $entries[] = [
                'fqcn' => $fqcn,
                'raw' => $sig[$i - ($commaEnd !== null ? 4 : 3)]['text'],
                'usedAlias' => $usedAlias,
                'start' => $entryStart,
                'end' => $entryEnd,
                'commaEnd' => $commaEnd,
            ];
            $fqcns[] = $fqcn;
        }

        if ($i + 1 >= $count || $sig[$i]['id'] !== ']' || $sig[$i + 1]['id'] !== ';' || $i + 2 !== $count) {
            return null;
        }

        return [
            'fqcns' => $fqcns,
            'imports' => $imports,
            'entries' => $entries,
            'declareEnd' => $declareEnd,
            'returnStart' => $returnStart,
            'arrayOpenEnd' => $arrayOpenEnd,
            'arrayCloseStart' => $sig[$i]['start'],
        ];
    }

    /**
     * Resolve a static class-name token to `[fqcn, usedAliasKey]`, or `null` if invalid/reserved.
     *
     * @param Token                 $token
     * @param array<string, Import> $imports
     *
     * @return array{0: string, 1: ?string}|null
     */
    private static function resolveClassToken(array $token, array $imports): ?array
    {
        $raw = $token['text'];
        if ($token['id'] === \T_NAME_FULLY_QUALIFIED) {
            $fqcn = substr($raw, 1);

            return self::isValidClassName($fqcn) ? [$fqcn, null] : null;
        }
        if (!self::isValidClassName($raw)) {
            return null;
        }
        $parts = explode('\\', $raw, 2);
        $aliasKey = strtolower($parts[0]);
        if (isset($imports[$aliasKey])) {
            $fqcn = $imports[$aliasKey]['fqcn'] . (isset($parts[1]) ? '\\' . $parts[1] : '');

            return self::isValidClassName($fqcn) ? [$fqcn, $aliasKey] : null;
        }

        return [$raw, null];
    }

    /**
     * Apply removals first, re-parse for exact offsets, then apply additions.
     *
     * @param Parsed       $house
     * @param list<string> $added
     * @param list<string> $removed
     */
    private static function applyDelta(string $houseBytes, array $house, array $added, array $removed): ?string
    {
        $currentBytes = $houseBytes;
        $currentHouse = $house;

        if ($removed !== []) {
            $currentBytes = self::applyRemovals($currentBytes, $currentHouse, $removed);
            if ($currentBytes === null) {
                return null;
            }
            $reparsed = self::parse($currentBytes);
            if ($reparsed === null) {
                return null;
            }
            $currentHouse = $reparsed;
        }

        return $added === [] ? $currentBytes : self::applyAdditions($currentBytes, $currentHouse, $added);
    }

    /**
     * Remove entries for `$removed` FQCNs and any `use` imports used exclusively by those removed entries.
     *
     * @param Parsed       $house
     * @param list<string> $removed
     */
    private static function applyRemovals(string $source, array $house, array $removed): ?string
    {
        $removedLower = [];
        foreach ($removed as $fqcn) {
            $removedLower[strtolower($fqcn)] = true;
        }

        $removedAliases = [];
        $survivingAliases = [];
        $spans = [];
        foreach ($house['entries'] as $entry) {
            $alias = $entry['usedAlias'];
            if (isset($removedLower[strtolower($entry['fqcn'])])) {
                $spans[] = self::lineOrTokenSpan($source, $entry['start'], $entry['commaEnd'] ?? $entry['end'], allowTrailingComment: true);
                if ($alias !== null) {
                    $removedAliases[$alias] = true;
                }
            } elseif ($alias !== null) {
                $survivingAliases[$alias] = true;
            }
        }

        foreach ($removedAliases as $alias => $_) {
            if (!isset($survivingAliases[$alias]) && isset($house['imports'][$alias])) {
                $import = $house['imports'][$alias];
                $spans[] = self::lineOrTokenSpan($source, $import['start'], $import['end'], allowTrailingComment: false);
            }
        }

        return self::spliceDeletions($source, $spans);
    }

    /**
     * Insert non-colliding `use` imports and append added `::class` entries before the closing `]`.
     *
     * @param Parsed       $house
     * @param list<string> $added
     */
    private static function applyAdditions(string $source, array $house, array $added): string
    {
        $occupied = [];
        foreach ($house['imports'] as $aliasKey => $_) {
            $occupied[$aliasKey] = true;
        }
        foreach ($house['entries'] as $entry) {
            $occupied[strtolower(self::shortName($entry['fqcn']))] = true;
            $firstSegment = explode('\\', ltrim($entry['raw'], '\\'), 2)[0];
            $occupied[strtolower($firstSegment)] = true;
        }

        $eol = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $useInsert = self::useInsertionPoint($source, $house, $eol);
        $newUses = [];
        $newEntries = [];
        foreach ($added as $fqcn) {
            $short = self::shortName($fqcn);
            $shortKey = strtolower($short);
            if ($useInsert !== null && str_contains($fqcn, '\\') && !isset($occupied[$shortKey])) {
                $newUses[] = "use {$fqcn};{$eol}";
                $newEntries[] = "    {$short}::class,{$eol}";
                $occupied[$shortKey] = true;
            } else {
                $newEntries[] = "    \\{$fqcn}::class,{$eol}";
            }
        }

        $splices = self::arrayAdditionSplices($source, $house, implode('', $newEntries), $eol);
        if ($useInsert !== null && $newUses !== []) {
            $splices[] = [
                'offset' => $useInsert['offset'],
                'text' => $useInsert['prefix'] . implode('', $newUses) . $useInsert['suffix'],
            ];
        }

        // Coalesce consecutive splices targeting the exact same byte offset in order before applying from back to front.
        $byOffset = [];
        foreach ($splices as $splice) {
            $offset = $splice['offset'];
            $byOffset[$offset] = ($byOffset[$offset] ?? '') . $splice['text'];
        }
        krsort($byOffset);
        $out = $source;
        foreach ($byOffset as $offset => $text) {
            $out = substr_replace($out, $text, $offset, 0);
        }

        return $out;
    }

    /**
     * Determine where new `use` lines fit in the file header (matching `LocalPluginRegistration`), or `null` for single-line headers.
     *
     * @param Parsed $house
     *
     * @return array{offset: int, prefix: string, suffix: string}|null
     */
    private static function useInsertionPoint(string $source, array $house, string $eol): ?array
    {
        if ($house['imports'] !== []) {
            $lastImport = end($house['imports']);
            $afterLine = self::lineEndAfter($source, $lastImport['end']);

            return $afterLine !== null ? ['offset' => $afterLine, 'prefix' => '', 'suffix' => ''] : null;
        }
        if ($house['declareEnd'] !== null) {
            $afterLine = self::lineEndAfter($source, $house['declareEnd']);
            if ($afterLine === null) {
                return null;
            }
            $hasBlankAfter = ($source[$afterLine] ?? '') === "\n" || substr($source, $afterLine, 2) === "\r\n";

            return ['offset' => $afterLine, 'prefix' => $eol, 'suffix' => $hasBlankAfter ? '' : $eol];
        }

        $returnLineStart = self::lineStartOf($source, $house['returnStart']);
        $returnPrefix = substr($source, $returnLineStart, $house['returnStart'] - $returnLineStart);
        if ($returnLineStart === 0 || preg_match('/^[ \t]*\z/', $returnPrefix) !== 1) {
            return null;
        }

        return ['offset' => $returnLineStart, 'prefix' => '', 'suffix' => $eol];
    }

    /**
     * Build offset splices to append formatted entries before the closing `]`, inserting a trailing comma if missing.
     *
     * @param Parsed $house
     *
     * @return list<array{offset: int, text: string}>
     */
    private static function arrayAdditionSplices(string $source, array $house, string $entryLines, string $eol): array
    {
        $splices = [];
        $closeStart = $house['arrayCloseStart'];
        $betweenOpenAndClose = substr($source, $house['arrayOpenEnd'], $closeStart - $house['arrayOpenEnd']);

        if ($house['entries'] === []) {
            if (!str_contains($betweenOpenAndClose, "\n")) {
                $splices[] = ['offset' => $closeStart, 'text' => $eol . $entryLines];
            } else {
                $insertAt = self::closeLineInsertionOffset($source, $closeStart);
                $prefix = $insertAt === $closeStart && ($source[$closeStart - 1] ?? '') !== "\n" ? $eol : '';
                $splices[] = ['offset' => $insertAt, 'text' => $prefix . $entryLines];
            }

            return $splices;
        }

        $lastEntry = $house['entries'][\count($house['entries']) - 1];
        if ($lastEntry['commaEnd'] === null) {
            $splices[] = ['offset' => $lastEntry['end'], 'text' => ','];
        }
        $afterLast = substr($source, $lastEntry['commaEnd'] ?? $lastEntry['end'], $closeStart - ($lastEntry['commaEnd'] ?? $lastEntry['end']));
        if (str_contains($afterLast, "\n")) {
            $insertAt = self::closeLineInsertionOffset($source, $closeStart);
            $prefix = $insertAt === $closeStart && ($source[$closeStart - 1] ?? '') !== "\n" ? $eol : '';
            $splices[] = ['offset' => $insertAt, 'text' => $prefix . $entryLines];
        } else {
            $splices[] = ['offset' => $closeStart, 'text' => $eol . $entryLines];
        }

        return $splices;
    }

    /**
     * If `]` sits alone on its line (preceded only by horizontal whitespace), insert at that line's start.
     */
    private static function closeLineInsertionOffset(string $source, int $closeStart): int
    {
        $lineStart = self::lineStartOf($source, $closeStart);
        $indent = substr($source, $lineStart, $closeStart - $lineStart);

        return preg_match('/^[ \t]*\z/', $indent) === 1 ? $lineStart : $closeStart;
    }

    /**
     * Compute the full-line deletion span when a token span owns its line, otherwise just the token span itself.
     *
     * @return array{0: int, 1: int}
     */
    private static function lineOrTokenSpan(string $source, int $start, int $end, bool $allowTrailingComment): array
    {
        $lineStart = self::lineStartOf($source, $start);
        $before = substr($source, $lineStart, $start - $lineStart);
        if (preg_match('/^[ \t]*\z/', $before) !== 1) {
            return [$start, $end];
        }
        $nlPos = strpos($source, "\n", $end);
        $lineEnd = $nlPos === false ? \strlen($source) : $nlPos + 1;
        $after = substr($source, $end, $lineEnd - $end);
        $trailingPattern = $allowTrailingComment
            ? '/^[ \t]*(?:\/\/[^\r\n]*)?\r?\n?\z/'
            : '/^[ \t]*\r?\n?\z/';

        return preg_match($trailingPattern, $after) === 1 ? [$lineStart, $lineEnd] : [$start, $end];
    }

    /**
     * Splice non-overlapping deletion spans out of `$source` in descending start-offset order.
     *
     * @param list<array{0: int, 1: int}> $spans
     */
    private static function spliceDeletions(string $source, array $spans): ?string
    {
        usort($spans, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        $prevStart = \strlen($source);
        $out = $source;
        foreach ($spans as [$start, $end]) {
            if ($end > $prevStart || $start > $end) {
                return null;
            }
            $out = substr_replace($out, '', $start, $end - $start);
            $prevStart = $start;
        }

        return $out;
    }

    /**
     * Re-parse merged bytes with the strict parser and verify exact FQCN set equality.
     *
     * @param list<string> $expected
     */
    private static function verifyMerged(string $mergedBytes, array $expected): bool
    {
        $reparsed = self::parse($mergedBytes);
        if ($reparsed === null) {
            return false;
        }
        $actual = $reparsed['fqcns'];
        sort($actual);
        sort($expected);

        return $actual === $expected;
    }

    private static function lineStartOf(string $source, int $offset): int
    {
        if ($offset <= 0) {
            return 0;
        }
        $prevNl = strrpos(substr($source, 0, $offset), "\n");

        return $prevNl === false ? 0 : $prevNl + 1;
    }

    private static function lineEndAfter(string $source, int $offset): ?int
    {
        $nlPos = strpos($source, "\n", $offset);
        if ($nlPos === false) {
            return null;
        }
        $rest = substr($source, $offset, $nlPos - $offset);

        return preg_match('/^[ \t]*\r?\z/', $rest) === 1 ? $nlPos + 1 : null;
    }

    private static function isClassNameToken(int|string $id): bool
    {
        return \in_array($id, [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true);
    }

    private static function isValidClassName(string $name): bool
    {
        if ($name === '' || preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*\z/', $name) !== 1) {
            return false;
        }
        foreach (explode('\\', $name) as $segment) {
            if (\in_array(strtolower($segment), self::RESERVED_CLASS_NAMES, true)) {
                return false;
            }
        }

        return true;
    }

    private static function isValidIdentifier(string $name): bool
    {
        return preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*\z/', $name) === 1
            && !\in_array(strtolower($name), self::RESERVED_CLASS_NAMES, true);
    }

    private static function shortName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos === false ? $fqcn : substr($fqcn, $pos + 1);
    }
}
