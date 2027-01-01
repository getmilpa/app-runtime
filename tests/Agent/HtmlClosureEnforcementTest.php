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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Evidence;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\ObservedInTheHouse;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

final class HtmlClosureEnforcementTest extends TestCase
{
    public function testStrictCspInlineStyleAndScriptViolationsHoldBothHouseAndTodoClosures(): void
    {
        $blockedStyle = [
            'focusable_elements' => 2,
            'inline_styles' => 2,
            'inline_scripts' => 0,
            'duplicate_ids' => 0,
            'duplicate_landmarks' => 0,
            'csp_blocks_inline_styles' => true,
            'csp_blocks_inline_scripts' => false,
        ];
        $blockedScript = [
            'focusable_elements' => 2,
            'inline_styles' => 0,
            'inline_scripts' => 1,
            'duplicate_ids' => 0,
            'duplicate_landmarks' => 0,
            'csp_blocks_inline_styles' => false,
            'csp_blocks_inline_scripts' => true,
        ];

        $houseStyle = $this->deriveWithHtml([$blockedStyle], withTodos: false);
        self::assertFalse($houseStyle['verified']);
        self::assertStringContainsString('2 inline styles blocked by Content-Security-Policy', implode('; ', $houseStyle['reasons']));

        $todoStyle = $this->deriveWithHtml([$blockedStyle], withTodos: true);
        self::assertFalse($todoStyle['verified'], 'todo-based closure must also hold on served HTML CSP violations');
        self::assertStringContainsString('2 inline styles blocked by Content-Security-Policy', implode('; ', $todoStyle['reasons']));

        $houseScript = $this->deriveWithHtml([$blockedScript], withTodos: false);
        self::assertFalse($houseScript['verified']);
        self::assertStringContainsString('1 inline script blocked by Content-Security-Policy', implode('; ', $houseScript['reasons']));
    }

    public function testDuplicateIdsAndDuplicateLandmarksHoldClosureAndClearWhenFixedAndReobserved(): void
    {
        $broken = [
            'focusable_elements' => 2,
            'inline_styles' => 0,
            'inline_scripts' => 0,
            'duplicate_ids' => 2,
            'duplicate_id_samples' => ['card-title', 'section-heading'],
            'duplicate_landmarks' => 1,
            'duplicate_landmark_samples' => ['region:"Overview"'],
            'csp_blocks_inline_styles' => false,
            'csp_blocks_inline_scripts' => false,
        ];
        $clean = [
            'focusable_elements' => 2,
            'inline_styles' => 0,
            'inline_scripts' => 0,
            'duplicate_ids' => 0,
            'duplicate_landmarks' => 0,
            'csp_blocks_inline_styles' => true,
            'csp_blocks_inline_scripts' => true,
        ];

        $held = $this->deriveWithHtml([$broken], withTodos: false);
        self::assertFalse($held['verified']);
        $reasons = implode('; ', $held['reasons']);
        self::assertStringContainsString('2 duplicate HTML ids (`card-title`, `section-heading`)', $reasons);
        self::assertStringContainsString('1 duplicate ARIA landmark (region:"Overview")', $reasons);

        $heldWithTodos = $this->deriveWithHtml([$broken], withTodos: true);
        self::assertFalse($heldWithTodos['verified']);
        self::assertStringContainsString('duplicate HTML ids', implode('; ', $heldWithTodos['reasons']));

        $fixed = $this->deriveWithHtml([$broken, $clean], withTodos: false);
        self::assertTrue($fixed['verified'], implode('; ', $fixed['reasons']));

        $fixedWithTodos = $this->deriveWithHtml([$broken, $clean], withTodos: true);
        self::assertTrue($fixedWithTodos['verified'], implode('; ', $fixedWithTodos['reasons']));
    }

    public function testInlineStylesAndScriptsWithoutBlockingCspAndLegacyReceiptsDoNotHoldClosure(): void
    {
        $advisoryOnly = [
            'focusable_elements' => 1,
            'inline_styles' => 3,
            'inline_scripts' => 2,
            'duplicate_ids' => 0,
            'duplicate_landmarks' => 0,
            'csp_blocks_inline_styles' => false,
            'csp_blocks_inline_scripts' => false,
        ];
        $legacyReceipt = [
            'focusable_elements' => 0,
            'inline_styles' => 2,
            'inline_scripts' => 1,
        ];

        $advisory = $this->deriveWithHtml([$advisoryOnly], withTodos: false);
        self::assertTrue($advisory['verified'], implode('; ', $advisory['reasons']));

        $legacy = $this->deriveWithHtml([$legacyReceipt], withTodos: false);
        self::assertTrue($legacy['verified'], implode('; ', $legacy['reasons']));
    }

    public function testTrialObservationAndNon200OrNonHtmlDoNotTriggerFalseHtmlViolations(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build the blog: serve GET /blog', AutonomyMode::Auto);
        $store->setTodo('s', new Todo('t1', 'Verify blog', TodoStatus::Pending));
        $store->completeTodo('s', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));

        // Trial observation with HTML violations must never block house closure.
        $store->recordToolCall('s', 'route_observe', ['path' => '/blog', 'workspace' => 'w1'], (string) json_encode([
            'ok' => true,
            'observed' => [[
                'predicate' => 'served',
                'route' => 'GET /blog',
                'subject' => '/blog',
                'status' => 200,
                'environment' => ['kind' => 'trial', 'workspace' => 'w1'],
                'html' => [
                    'focusable_elements' => 1,
                    'inline_styles' => 2,
                    'inline_scripts' => 1,
                    'duplicate_ids' => 2,
                    'duplicate_landmarks' => 1,
                    'csp_blocks_inline_styles' => true,
                    'csp_blocks_inline_scripts' => true,
                ],
            ]],
        ]));

        // Non-HTML and non-200 house observations carry no HTML violations.
        $store->recordToolCall('s', 'route_observe', ['path' => '/api/posts'], (string) json_encode([
            'ok' => true,
            'observed' => [[
                'predicate' => 'served',
                'route' => 'GET /api/posts',
                'subject' => '/api/posts',
                'status' => 200,
                'contentType' => 'application/json',
                'environment' => ['kind' => 'house'],
            ]],
        ]));
        $store->recordToolCall('s', 'route_observe', ['path' => '/missing'], (string) json_encode([
            'ok' => true,
            'observed' => [[
                'route' => 'GET /missing',
                'subject' => '/missing',
                'status' => 404,
                'environment' => ['kind' => 'house'],
            ]],
        ]));

        $session = $store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $store->facts('s'), $store->stream('s'));
        self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons']));
    }

    public function testObservedInTheHouseRefusesServedClaimWithHtmlViolation(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Serve GET /blog', AutonomyMode::Auto);
        $store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w1'], (string) json_encode([
            'ok' => true,
            'evidence' => ['predicate' => 'promoted', 'subject' => 'w1', 'environment' => ['kind' => 'house'], 'paths' => ['src/Plugins/Blog/Controller.php']],
            'observed' => [[
                'predicate' => 'served',
                'route' => 'GET /blog',
                'subject' => '/blog',
                'status' => 200,
                'environment' => ['kind' => 'house'],
                'servedAt' => '/blog',
                'bytes' => 42,
                'sha256' => hash('sha256', 'dup'),
                'html' => [
                    'focusable_elements' => 1,
                    'inline_styles' => 0,
                    'inline_scripts' => 0,
                    'duplicate_ids' => 1,
                    'duplicate_id_samples' => ['dup'],
                    'duplicate_landmarks' => 0,
                    'csp_blocks_inline_styles' => false,
                    'csp_blocks_inline_scripts' => false,
                ],
            ]],
        ]), mutating: true);

        $served = ObservedInTheHouse::served($store->stream('s'), $store->facts('s'), '/blog');
        self::assertNotNull($served);
        self::assertFalse($served['covers']);
        self::assertStringContainsString('1 duplicate HTML id (`dup`)', $served['reason']);
    }

    /**
     * @param list<array<string, mixed>> $htmlSequence
     *
     * @return array{verified: bool, reasons: list<string>, scope: string}
     */
    private function deriveWithHtml(array $htmlSequence, bool $withTodos): array
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build the blog: serve GET /blog', AutonomyMode::Auto);
        if ($withTodos) {
            $store->setTodo('s', new Todo('t1', 'Implement and verify blog route', TodoStatus::Pending));
        }

        foreach ($htmlSequence as $index => $html) {
            $store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w' . $index], (string) json_encode([
                'ok' => true,
                'evidence' => ['predicate' => 'promoted', 'subject' => 'w' . $index, 'environment' => ['kind' => 'house'], 'paths' => ['src/Plugins/Blog/Controller.php']],
                'observed' => [[
                    'predicate' => 'served',
                    'route' => 'GET /blog',
                    'subject' => '/blog',
                    'status' => 200,
                    'environment' => ['kind' => 'house'],
                    'servedAt' => '/blog',
                    'bytes' => 120 + $index,
                    'sha256' => hash('sha256', 'body-' . $index),
                    'contentType' => 'text/html',
                    'surface' => ['kind' => 'visual', 'screen' => null],
                    'html' => $html,
                ]],
            ]), mutating: true);
        }

        if ($withTodos) {
            $store->completeTodo('s', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));
        }

        $session = $store->load('s');
        self::assertNotNull($session);

        return ClosureVerdict::derive($session, $store->facts('s'), $store->stream('s'));
    }
}
