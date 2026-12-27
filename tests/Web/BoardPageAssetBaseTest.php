<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Web\BoardPage;
use PHPUnit\Framework\TestCase;

/**
 * The board's look comes from @milpa/design. A fresh install wears the copy the house already carries, so the page
 * reads nothing from another origin: a strict policy allows no other, and an offline host has no other (greenhouse
 * decisions/0675, evidence/0368). An app may still name a copy of its own, and the override reaches every link.
 */
final class BoardPageAssetBaseTest extends TestCase
{
    public function testDefaultIsTheCopyTheHouseCarries(): void
    {
        $html = (new BoardPage())->render('s');
        foreach (['milpa-tokens.css', 'milpa-fonts.css', 'milpa-components.css'] as $sheet) {
            self::assertStringContainsString('href="/board/assets/' . $sheet, $html);
        }
        self::assertStringNotContainsString('://', $html, 'nothing comes from another origin');
    }

    public function testAnAppMayStillNameTheCdnPinnedByVersion(): void
    {
        $html = (new BoardPage())->render('s', assetBase: BoardPage::DESIGN_BASE);
        self::assertStringContainsString('https://unpkg.com/@milpa/design@0.9.0/dist/milpa-tokens.css', $html);
        self::assertStringNotContainsString('href="/board/assets/milpa-tokens.css', $html, 'one look, not two');
    }

    public function testAssetBaseOverrideReachesEveryStylesheet(): void
    {
        $html = (new BoardPage())->render('s', '/board/data', null, assetBase: '/vendor/milpa-design');
        self::assertStringContainsString('/vendor/milpa-design/dist/milpa-tokens.css', $html);
        self::assertStringContainsString('/vendor/milpa-design/primitives/milpa-primitives.css', $html);
        self::assertStringContainsString('/vendor/milpa-design/components/milpa-components.css', $html);
        self::assertStringNotContainsString('unpkg.com', $html);
    }
}
