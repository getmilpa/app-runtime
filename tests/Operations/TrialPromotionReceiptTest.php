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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Operations\TrialPromotionPlan;
use Milpa\AppRuntime\Operations\TrialPromotionReceipt;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use PHPUnit\Framework\TestCase;

final class TrialPromotionReceiptTest extends TestCase
{
    private string $root;
    private TrialWorkspace $workspace;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-promo-receipt-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Plugins/Panel', 0o700, true);
        mkdir($this->root . '/public', 0o700, true);
        mkdir($this->root . '/vendor', 0o700, true);
        file_put_contents($this->root . '/src/Plugins/Panel/Panel.php', "<?php\n");
        file_put_contents($this->root . '/public/index.php', "<?php\n");
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n");
        $this->workspace = TrialWorkspace::materialize($this->root, 'w1111222233334444', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    public function testDescribeSurfacesHtmlCspAndAccessibilityWarningsInPromotionNote(): void
    {
        $observer = $this->observerReturningHtml([
            'focusable_elements' => 2,
            'inline_styles' => 1,
            'inline_scripts' => 0,
            'duplicate_ids' => 1,
            'duplicate_id_samples' => ['panel-title'],
            'duplicate_landmarks' => 1,
            'duplicate_landmark_samples' => ['navigation:(unlabelled)'],
            'csp_blocks_inline_styles' => true,
            'csp_blocks_inline_scripts' => false,
            'csp_present' => true,
            'blocked_inline_style_elements' => 1,
        ]);

        $receipt = TrialPromotionReceipt::describe($this->plan(), $observer, ['unjudged' => []], []);

        self::assertTrue($receipt['ok']);
        self::assertStringContainsString('GET /panel answered HTTP 200.', (string) $receipt['note']);
        self::assertStringContainsString(
            'HTML check on /panel: 1 inline style blocked by Content-Security-Policy (move to an external stylesheet via DesignTokens::urls() / PublicPage or add a matching nonce).',
            (string) $receipt['note'],
        );
        self::assertStringContainsString('HTML check on /panel: 1 duplicate HTML id (`panel-title`)', (string) $receipt['note']);
        self::assertStringContainsString('HTML check on /panel: 1 duplicate ARIA landmark (navigation:(unlabelled))', (string) $receipt['note']);
    }

    public function testDescribeAddsNoExtraHtmlWarningWhenObservedHtmlIsClean(): void
    {
        $observer = $this->observerReturningHtml([
            'focusable_elements' => 4,
            'inline_styles' => 0,
            'inline_scripts' => 0,
            'duplicate_ids' => 0,
            'duplicate_landmarks' => 0,
            'csp_blocks_inline_styles' => false,
            'csp_blocks_inline_scripts' => false,
            'csp_present' => true,
        ]);

        $receipt = TrialPromotionReceipt::describe($this->plan(), $observer, ['unjudged' => []], []);

        self::assertTrue($receipt['ok']);
        self::assertStringEndsWith(
            'The house requested the routes this promotion declares, the way a browser does: GET /panel answered HTTP 200.',
            (string) $receipt['note'],
        );
        self::assertStringNotContainsString('HTML check on', (string) $receipt['note']);
    }

    private function plan(): TrialPromotionPlan
    {
        file_put_contents($this->workspace->copy . '/src/Plugins/Panel/Panel.php', "<?php\n// updated\n");
        $plan = TrialPromotionPlan::prepare($this->workspace, $this->workspace->diff(), null);
        self::assertInstanceOf(TrialPromotionPlan::class, $plan);

        return $plan;
    }

    /** @param array<string, mixed> $html */
    private function observerReturningHtml(array $html): HouseRouteObserver
    {
        $script = $this->root . '/observe-stub.php';
        $encodedHtml = var_export($html, true);
        file_put_contents($script, <<<PHP
<?php
declare(strict_types=1);
\$mark = '@@house-observe ';
\$mode = \$argv[1] ?? '';
if (\$mode === 'seed') {
    echo \$mark, json_encode(['seeded' => []], JSON_THROW_ON_ERROR), "\\n";
    exit(0);
}
if (\$mode === 'routes') {
    echo \$mark, json_encode(['routes' => [['path' => '/panel', 'name' => 'panel', 'plugin' => 'Panel']], 'capabilities' => []], JSON_THROW_ON_ERROR), "\\n";
    exit(0);
}
echo \$mark, json_encode([
    'status' => 200,
    'bytes' => 128,
    'sha256' => str_repeat('a', 64),
    'html' => {$encodedHtml},
], JSON_THROW_ON_ERROR), "\\n";
PHP);

        return new HouseRouteObserver(php: \PHP_BINARY, script: $script);
    }
}
