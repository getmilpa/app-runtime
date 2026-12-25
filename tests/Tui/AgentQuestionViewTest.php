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

namespace Milpa\AppRuntime\Tests\Tui;

use Milpa\AppRuntime\Tui\AgentQuestionView;
use PHPUnit\Framework\TestCase;

/**
 * Keep a promotion's literal content and the claim a person answers in sync.
 */
final class AgentQuestionViewTest extends TestCase
{
    public function testPromotionPartsHaveSeparatePlacesAndOnlyTheDeclaredCeilingCanBeTightened(): void
    {
        $view = new AgentQuestionView(70);
        $why = json_encode([
            'operation' => 'sandbox:promote',
            'arguments' => ['workspace' => 'w1'],
            'cambios' => ['src/test.php' => 'added'],
            'digest' => 'diff:abcd1234',
            'base' => ['mutation' => 'persistent', 'authority' => 'read'],
            'composed' => ['authority' => 'privileged'],
            'lands' => [['path' => 'src/test.php', 'status' => 'added', 'shown' => 'code']],
            'judged' => ['checks' => ['ok' => true, 'count' => 4]],
        ], JSON_THROW_ON_ERROR);

        $summary = AgentQuestionView::summary($why);
        self::assertStringStartsWith('cambia: src/test.php (nuevo)', $summary);
        self::assertStringContainsString('sandbox:promote', $summary);
        self::assertStringNotContainsString('diff:', $summary);
        self::assertStringNotContainsString('privileged', $summary);
        self::assertSame('authority=read · mutation=persistent', $view->ceiling($why));
        self::assertSame(['question' => 'perm', 'digest' => 'diff:abcd1234'], $view->claim('perm', $why));
        $lines = $view->lands($why);
        self::assertStringContainsString('diff:abcd1234', $lines[0]);
        self::assertSame('▸ src/test.php (new file)', $lines[1]);
        self::assertSame('│ code', $lines[2]);
        self::assertStringContainsString('checks ok: yes', $lines[3]);
        self::assertStringContainsString('checks count: 4', $lines[3]);
    }

    public function testEveryWrappedCodeRowIsQuotedAndControlCharactersAreVisible(): void
    {
        $view = new AgentQuestionView(16);
        $lines = $view->lands(json_encode(['lands' => [
            false,
            ['path' => "a\nb", 'status' => 'modified', 'shown' => "0123456789X\n\n\tZ\x1B"],
        ]], JSON_THROW_ON_ERROR));
        $code = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, '│')));
        self::assertSame(['│ 0123456789', '│↪X', '│ ', '│     Z␛'], $code);
        self::assertStringContainsString('a␊b', $lines[1]);
        self::assertSame('⟨U+202E⟩', AgentQuestionView::visible("\u{202E}"));
        self::assertSame('␡', AgentQuestionView::visible("\x7F"));
    }

    public function testOnlyAValidDisplayedDigestAllowsTypedPromotionAnswers(): void
    {
        $view = new AgentQuestionView(72);
        self::assertSame([], $view->claim(null, null));
        self::assertSame([], $view->lands('not JSON'));
        self::assertNull($view->ceiling(''));
        self::assertSame('', $view->digestPrefix('diff:bad'));
        self::assertStringContainsString('cannot be answered', $view->instructions([], 0, 'diff:bad', false));
        self::assertSame('type «yes abcd» or «no abcd», then Enter', $view->instructions([], 0, 'diff:abcdef', true));
        self::assertStringContainsString('sí, pero', $view->instructions([], 0, 'diff:abcdef', false));
        self::assertStringContainsString('▸ deny', $view->instructions(['allow', 'deny'], 1, null, false));
    }

    public function testOlderQuestionsAndUnfamiliarFileStatesRemainLegible(): void
    {
        $view = new AgentQuestionView(80);
        self::assertSame('sin argumentos', AgentQuestionView::summary(null));
        self::assertSame('plain reason', AgentQuestionView::summary('plain reason'));
        $why = json_encode([
            'cambios' => ['old.php' => 'deleted', 'moved.php' => 'renamed'],
            'lands' => [
                ['path' => 'old.php', 'status' => 'deleted'],
                ['path' => 'moved.php', 'status' => "new\nstatus"],
            ],
        ], JSON_THROW_ON_ERROR);
        self::assertSame('cambia: old.php (borrado), moved.php (renamed)', AgentQuestionView::summary($why));
        $lines = $view->lands($why);
        self::assertSame('▸ old.php (deleted)', $lines[1]);
        self::assertSame('▸ moved.php (new␊status)', $lines[2]);
    }
}
