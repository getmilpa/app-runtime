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
 * The direct entries and insertion offsets of a returned provider or plugin list.
 * Reading the catalogue must never run a configuration file, even on a broken house.
 *
 * @internal
 */
final readonly class CapabilityList
{
    /** @param list<string> $classes */
    private function __construct(
        private string $source,
        private array $classes,
        private int $close,
        private ?int $comma,
    ) {
    }

    /** Read a direct array return. A syntax error or computed return offers no safe write position. */
    public static function read(string $source): ?self
    {
        try {
            // Interpolated text can itself consist of a single bracket or comma.
            $tokens = array_values(array_filter(
                \PhpToken::tokenize($source, \TOKEN_PARSE),
                static fn (\PhpToken $t): bool => !$t->isIgnorable() && !$t->is(\T_ENCAPSED_AND_WHITESPACE),
            ));
        } catch (\ParseError) {
            return null;
        }

        $imports = [];
        $namespace = '';
        foreach (self::surface($tokens, 0) as $i => $token) {
            if ($token->is(\T_NAMESPACE)) {
                $namespace = $tokens[$i + 1]->text . '\\';
                $imports = [];
            }
            if ($token->is(\T_USE) && !$tokens[$i + 1]->is(['(', \T_CONST, \T_FUNCTION])) {
                $imports += self::imports($tokens, $i + 1);
            }
            // Never pick one branch of a computed list, including a fallback after a conditional return.
            if ($token->is([\T_IF, \T_SWITCH, \T_TRY, \T_FOR, \T_FOREACH, \T_WHILE, \T_DO, \T_GOTO])) {
                return null;
            }
            if ($token->is(\T_RETURN)) {
                return self::returned($source, $tokens, $i + 1, $imports, $namespace);
            }
        }

        return null;
    }

    /**
     * Yield tokens at the starting depth. Preserve indices so a nested expression
     * remains a single candidate even when it contains commas or another return.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return \Generator<int, \PhpToken>
     */
    private static function surface(array $tokens, int $start): \Generator
    {
        $depth = 0;
        for ($i = $start; isset($tokens[$i]); ++$i) {
            $token = $tokens[$i];
            if ($depth === 0) {
                yield $i => $token;
            }
            $depth += match (true) {
                $token->is(['(', '[', '{', \T_ATTRIBUTE, \T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
                $token->is([')', ']', '}']) => -1,
                default => 0,
            };
        }
    }

    /**
     * @param list<\PhpToken> $tokens
     *
     * @return array<string, string> case-insensitive local names mapped to imported classes or namespaces
     */
    private static function imports(array $tokens, int $start): array
    {
        $imports = [];
        $prefix = '';
        for ($i = $start; !$tokens[$i]->is([';', \T_CLOSE_TAG]); ++$i) {
            $token = $tokens[$i];
            if ($tokens[$i + 1]->is(\T_NS_SEPARATOR)) {
                $prefix = $token->text . '\\';
            } elseif ($token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) && !$tokens[$i - 1]->is([\T_AS, \T_FUNCTION, \T_CONST])) {
                $name = $tokens[$i + 1]->is(\T_AS) ? $tokens[$i + 2]->text : basename(str_replace('\\', '/', $token->text));
                $imports[strtolower($name)] = ltrim($prefix . $token->text, '\\');
            }
        }

        return $imports;
    }

    /**
     * @param list<\PhpToken>       $tokens
     * @param array<string, string> $imports
     */
    private static function returned(string $source, array $tokens, int $start, array $imports, string $namespace): ?self
    {
        if (!$tokens[$start]->is(['[', \T_ARRAY])) {
            return null;
        }

        $from = $start + ($tokens[$start]->is(\T_ARRAY) ? 2 : 1);
        $classes = [];
        foreach (self::surface($tokens, $from) as $i => $token) {
            // TOKEN_PARSE also accepts empty positions in destructuring syntax.
            if ($from === $i && $token->is(',')) {
                return null;
            }
            if ($token->is([',', ']', ')'])) {
                $classes[] = self::entry(\array_slice($tokens, $from, $i - $from), $imports, $namespace);
                $from = $i + 1;
            }
            if ($token->is([']', ')'])) {
                $last = $tokens[$i - 1];

                return $tokens[$from]->is([';', \T_CLOSE_TAG]) ? new self(
                    $source,
                    array_values(array_filter($classes, 'is_string')),
                    $token->pos,
                    $last->is(['[', '(', ',']) ? null : $last->pos + \strlen($last->text),
                ) : null;
            }
        }

        return null;
    }

    /**
     * @param list<\PhpToken>       $tokens
     * @param array<string, string> $imports
     */
    private static function entry(array $tokens, array $imports, string $namespace): ?string
    {
        if (\count($tokens) === 1 && $tokens[0]->is(\T_CONSTANT_ENCAPSED_STRING)) {
            return self::literal($tokens[0]->text);
        }
        if (\count($tokens) !== 3 || !$tokens[0]->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])
            || !$tokens[1]->is(\T_DOUBLE_COLON) || strcasecmp($tokens[2]->text, 'class') !== 0) {
            return null;
        }

        $name = $tokens[0]->text;
        if ($tokens[0]->is(\T_NAME_FULLY_QUALIFIED)) {
            return substr($name, 1);
        }
        $first = explode('\\', $name, 2)[0];
        $alias = $imports[strtolower($first)] ?? null;

        return $alias === null ? $namespace . $name : $alias . substr($name, \strlen($first));
    }

    /** Keep namespace separators intact. Only a double-quoted string interprets control escapes. */
    private static function literal(string $text): string
    {
        $value = substr($text, 1, -1);
        $decoded = $text[0] === "'" ? str_replace('\\\\', '\\', $value) : (string) preg_replace_callback(
            '~\\\\(?:[\\\\nrtvef]|x[0-9a-fA-F]{1,2}|[0-7]{1,3})~',
            static fn (array $match): string => $match[0] === '\e' ? "\e" : stripcslashes($match[0]),
            $value,
        );

        return str_starts_with($decoded, '\\') ? substr($decoded, 1) : $decoded;
    }

    /**
     * Return the requested names absent from the list, in manifest order.
     *
     * @param list<string> $classes
     *
     * @return list<string>
     */
    public function missing(array $classes): array
    {
        return array_values(array_filter($classes, fn (string $name): bool => !\in_array(trim($name, " \\"), $this->classes, true)));
    }

    /**
     * Insert the comma at the previous value, before trailing comments.
     *
     * @param list<string> $classes
     */
    public function append(array $classes): string
    {
        $lines = implode('', array_map(static fn (string $class): string => "    \\{$class}::class,\n", $classes));
        $updated = substr_replace($this->source, $lines, $this->close, 0);

        return $this->comma === null ? $updated : substr_replace($updated, ',', $this->comma, 0);
    }
}
