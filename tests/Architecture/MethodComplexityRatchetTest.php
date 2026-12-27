<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Structural complexity ratchet: no single named method under `src/` may exceed
 * {@see self::MAX_COMPLEXITY} extended cyclomatic complexity.
 */
final class MethodComplexityRatchetTest extends TestCase
{
    public const int MAX_COMPLEXITY = 50;

    /** @var array<int, true> */
    private const array DECISION_TOKENS = [
        \T_IF => true,
        \T_ELSEIF => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_WHILE => true,
        \T_CASE => true,
        \T_CATCH => true,
        \T_BOOLEAN_AND => true,
        \T_BOOLEAN_OR => true,
        \T_LOGICAL_AND => true,
        \T_LOGICAL_OR => true,
        \T_COALESCE => true,
        \T_COALESCE_EQUAL => true,
    ];

    /** @var array<int, true> */
    private const array TRIVIA_TOKENS = [
        \T_WHITESPACE => true,
        \T_COMMENT => true,
        \T_DOC_COMMENT => true,
    ];

    /** @var list<int|string> */
    private const array NULLABLE_PREVIOUS_TOKENS = [
        '(',
        ',',
        ':',
        \T_PUBLIC,
        \T_PROTECTED,
        \T_PRIVATE,
        \T_READONLY,
        \T_STATIC,
        \T_VAR,
        \T_CONST,
    ];

    /** @var list<int> */
    private const array MATCH_MEMBER_PREVIOUS_TOKENS = [
        \T_DOUBLE_COLON,
        \T_OBJECT_OPERATOR,
        \T_NULLSAFE_OBJECT_OPERATOR,
        \T_FUNCTION,
        \T_CONST,
    ];

    public function testNoSourceMethodExceedsTheComplexityCeiling(): void
    {
        $srcDir = \dirname(__DIR__, 2) . '/src';
        self::assertDirectoryExists($srcDir);

        $violations = self::findViolations($srcDir, self::MAX_COMPLEXITY);
        self::assertSame(
            [],
            $violations,
            'Source methods exceeding ' . self::MAX_COMPLEXITY . " extended cyclomatic complexity:\n" . implode("\n", $violations),
        );
    }

    public function testRatchetAllowsBoundaryAndDetectsAnOverlyComplexMethod(): void
    {
        $tmpDir = sys_get_temp_dir() . '/milpa-app-runtime-cc-ratchet-' . bin2hex(random_bytes(6));
        mkdir($tmpDir . '/Nested', 0700, true);
        try {
            $atCeiling = $tmpDir . '/AtCeiling.php';
            // Base 1 + 49 `if` branches = CC 50; nullable `?string` inside a closure must not inflate CC.
            file_put_contents(
                $atCeiling,
                "<?php\nfinal class AtCeiling {\n    public function boundary(int \$x): int {\n"
                . "        \$fn = static fn (?string \$a, ?int \$b): ?string => \$a;\n"
                . "        \$map = ['a' => 1, 'b' => 2];\n"
                . str_repeat("        if (\$x === 1) { return 1; }\n", self::MAX_COMPLEXITY - 1)
                . "        return 0;\n    }\n}\n",
            );
            self::assertSame([], self::findViolations($tmpDir, self::MAX_COMPLEXITY));

            $overCeiling = $tmpDir . '/Nested/OverCeiling.php';
            // Base 1 + 50 `if` branches = CC 51.
            file_put_contents(
                $overCeiling,
                "<?php\nfinal class OverCeiling {\n    public function tooComplex(int \$x): int {\n"
                . str_repeat("        if (\$x === 1) { return 1; }\n", self::MAX_COMPLEXITY)
                . "        return 0;\n    }\n}\n",
            );
            $violations = self::findViolations($tmpDir, self::MAX_COMPLEXITY);
            self::assertCount(1, $violations);
            self::assertStringContainsString('Nested/OverCeiling.php', $violations[0]);
            self::assertStringContainsString('tooComplex', $violations[0]);
            self::assertStringContainsString('51 > 50', $violations[0]);
        } finally {
            @unlink($tmpDir . '/Nested/OverCeiling.php');
            @rmdir($tmpDir . '/Nested');
            @unlink($tmpDir . '/AtCeiling.php');
            @rmdir($tmpDir);
        }
    }

    public function testClosureNullableParametersAndReturnTypeDoNotInflateComplexity(): void
    {
        $tmpDir = sys_get_temp_dir() . '/milpa-app-runtime-cc-nullable-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        try {
            $file = $tmpDir . '/NullableClosure.php';
            // Base 1 + 48 `if` + 1 ternary = CC 50; 4 nullable `?Type` markers inside closures add 0.
            file_put_contents(
                $file,
                "<?php\nfinal class NullableClosure {\n    public function check(?string \$input): ?string {\n"
                . "        \$closure = static function (?string \$first, ?string \$second): ?string {\n"
                . "            return \$first ?? null;\n"
                . "        };\n"
                . "        \$arrow = static fn (?string \$v): ?string => \$v;\n"
                . str_repeat("        if (\$input === 'x') { return 'x'; }\n", self::MAX_COMPLEXITY - 3)
                . "        return \$input !== null ? \$closure(\$input, null) : \$arrow(null);\n    }\n}\n",
            );
            // Base 1 + 1 (??) + 47 (if) + 1 (ternary ?) = 50 -> passes.
            self::assertSame([], self::findViolations($tmpDir, self::MAX_COMPLEXITY));
        } finally {
            @unlink($tmpDir . '/NullableClosure.php');
            @rmdir($tmpDir);
        }
    }

    public function testMatchArmsCountTowardComplexityAndDetectOverflow(): void
    {
        $tmpDir = sys_get_temp_dir() . '/milpa-app-runtime-cc-match-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        try {
            $file = $tmpDir . '/MatchArms.php';
            // Base 1 + 49 match arms = CC 50 -> passes.
            $arms = '';
            for ($i = 1; $i < self::MAX_COMPLEXITY; $i++) {
                $arms .= "            {$i} => {$i},\n";
            }
            file_put_contents(
                $file,
                "<?php\nfinal class MatchArms {\n    public function map(int \$n): int {\n        return match (\$n) {\n{$arms}        };\n    }\n}\n",
            );
            self::assertSame([], self::findViolations($tmpDir, self::MAX_COMPLEXITY));

            // Base 1 + 50 match arms = CC 51 -> fails.
            file_put_contents(
                $file,
                "<?php\nfinal class MatchArms {\n    public function map(int \$n): int {\n        return match (\$n) {\n{$arms}            default => 0,\n        };\n    }\n}\n",
            );
            $violations = self::findViolations($tmpDir, self::MAX_COMPLEXITY);
            self::assertCount(1, $violations);
            self::assertStringContainsString('MatchArms.php', $violations[0]);
            self::assertStringContainsString('map', $violations[0]);
            self::assertStringContainsString('51 > 50', $violations[0]);
        } finally {
            @unlink($tmpDir . '/MatchArms.php');
            @rmdir($tmpDir);
        }
    }

    /**
     * @return list<string>
     */
    private static function findViolations(string $directory, int $ceiling): array
    {
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = ltrim(substr($file->getPathname(), \strlen($directory)), '/');
            foreach (self::measureMethods($file->getPathname()) as $method) {
                if ($method['complexity'] > $ceiling) {
                    $violations[] = \sprintf(
                        '%s::%s() (CC %d > %d)',
                        $relative,
                        $method['name'],
                        $method['complexity'],
                        $ceiling,
                    );
                }
            }
        }

        sort($violations);

        return $violations;
    }

    /**
     * @return list<array{name: string, complexity: int}>
     */
    private static function measureMethods(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            return [];
        }

        $tokens = token_get_all($contents);
        $count = \count($tokens);
        $methods = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token) || $token[0] !== \T_FUNCTION) {
                continue;
            }

            $nameIndex = self::skipTriviaAndReference($tokens, $i + 1, $count);
            if ($nameIndex >= $count || !\is_array($tokens[$nameIndex])) {
                continue;
            }

            $methodName = $tokens[$nameIndex][1];
            $bodyStart = self::findBodyStart($tokens, $nameIndex + 1, $count);
            if ($bodyStart === null) {
                continue;
            }

            [$complexity, $bodyEnd] = self::measureBody($tokens, $bodyStart + 1, $count);
            $methods[] = ['name' => $methodName, 'complexity' => $complexity];
            $i = $bodyEnd;
        }

        return $methods;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function skipTriviaAndReference(array $tokens, int $index, int $count): int
    {
        while ($index < $count) {
            $token = $tokens[$index];
            if ($token === '&' || (\is_array($token) && isset(self::TRIVIA_TOKENS[$token[0]]))) {
                $index++;
                continue;
            }
            break;
        }

        return $index;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function findBodyStart(array $tokens, int $index, int $count): ?int
    {
        $parenDepth = 0;
        while ($index < $count) {
            $token = $tokens[$index];
            if ($token === '(') {
                $parenDepth++;
            } elseif ($token === ')') {
                $parenDepth--;
            } elseif ($parenDepth === 0 && ($token === '{' || $token === ';')) {
                return $token === '{' ? $index : null;
            }
            $index++;
        }

        return null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return array{int, int} [complexity, closing brace token index]
     */
    private static function measureBody(array $tokens, int $index, int $count): array
    {
        $complexity = 1;
        $braceDepth = 1;
        $parenDepth = 0;
        /** @var list<int> $matchBraceDepths */
        $matchBraceDepths = [];
        /** @var list<array{paren: int, seenOpen: bool, ready: bool}> $pendingMatches */
        $pendingMatches = [];
        $previousSignificant = '{';

        while ($index < $count && $braceDepth > 0) {
            $token = $tokens[$index];
            if (\is_array($token) && isset(self::TRIVIA_TOKENS[$token[0]])) {
                $index++;
                continue;
            }

            $id = \is_array($token) ? $token[0] : $token;
            $readyMatch = $pendingMatches !== [] && $pendingMatches[array_key_last($pendingMatches)]['ready'];
            if ($readyMatch) {
                array_pop($pendingMatches);
            }

            if ($id === '{' || $id === \T_CURLY_OPEN || $id === \T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                if ($readyMatch && $id === '{') {
                    $matchBraceDepths[] = $braceDepth;
                }
            } elseif ($id === '}') {
                if ($matchBraceDepths !== [] && $matchBraceDepths[array_key_last($matchBraceDepths)] === $braceDepth) {
                    array_pop($matchBraceDepths);
                }
                $braceDepth--;
                if ($braceDepth === 0) {
                    return [$complexity, $index];
                }
            } elseif ($id === '(') {
                if ($pendingMatches !== [] && !$pendingMatches[array_key_last($pendingMatches)]['seenOpen']) {
                    $pendingMatches[array_key_last($pendingMatches)]['seenOpen'] = true;
                }
                $parenDepth++;
            } elseif ($id === ')') {
                $parenDepth--;
                if (
                    $pendingMatches !== []
                    && $pendingMatches[array_key_last($pendingMatches)]['seenOpen']
                    && $pendingMatches[array_key_last($pendingMatches)]['paren'] === $parenDepth
                ) {
                    $pendingMatches[array_key_last($pendingMatches)]['ready'] = true;
                }
            } elseif ($id === \T_MATCH && !\in_array($previousSignificant, self::MATCH_MEMBER_PREVIOUS_TOKENS, true)) {
                $pendingMatches[] = ['paren' => $parenDepth, 'seenOpen' => false, 'ready' => false];
            } elseif (\is_int($id) && isset(self::DECISION_TOKENS[$id])) {
                $complexity++;
            } elseif ($id === '?') {
                if (!\in_array($previousSignificant, self::NULLABLE_PREVIOUS_TOKENS, true)) {
                    $complexity++;
                }
            } elseif ($id === \T_DOUBLE_ARROW) {
                if ($matchBraceDepths !== [] && $matchBraceDepths[array_key_last($matchBraceDepths)] === $braceDepth) {
                    $complexity++;
                }
            }

            $previousSignificant = $id;
            $index++;
        }

        return [$complexity, $index];
    }
}
