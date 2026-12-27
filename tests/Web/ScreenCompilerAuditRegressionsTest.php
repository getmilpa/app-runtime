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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Web\ComponentWords;
use Milpa\AppRuntime\Web\DeclaredScreensPageProvider;
use Milpa\AppRuntime\Web\InvalidScreenTree;
use Milpa\AppRuntime\Web\ScreenCompiler;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\AppRuntime\Web\ScreenStore;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for the independent audit of ScreenCompiler (greenhouse decisions/0675):
 * - Constructor backwards compatibility for ScreenDrafts and DeclaredScreensPageProvider.
 * - Forged nested words (with omitted inputs or props) refused on load/admit/promote.
 * - RenderBudget enforced on on-disk literal revisions before promotion.
 * - Disk-edited config/components.json carrying HTML markup keys refused on compilation.
 */
final class ScreenCompilerAuditRegressionsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-screen-audit-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o777, true);
        mkdir($this->root . '/drafts', 0o777, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->root);
    }

    public function testScreenDraftsAndDeclaredScreensPageProviderKeepLegacyConstructorCompatibility(): void
    {
        $store = new ScreenStore($this->root . '/config/screens.json');
        $called = 0;
        $drafts = new ScreenDrafts(
            $store,
            $this->root . '/drafts',
            static function (array $definition) use (&$called): void {
                $called++;
            },
            static fn (): string => 'build-v1',
        );

        $draft = $drafts->draft('home', 'data-table', ['columns' => [['key' => 'id', 'label' => 'ID']], 'rows' => []]);
        self::assertSame(1, $called);
        $drafts->promote($draft['id']);
        self::assertSame(2, $called);

        $words = ComponentWords::forRoot($this->root);
        $providerWithWords = new DeclaredScreensPageProvider($store, null, $words);
        $providerWithNull = new DeclaredScreensPageProvider($store, null, null);
        self::assertSame('data-table', $providerWithWords->definitionFor('home', [])['type'] ?? null);
        self::assertSame('data-table', $providerWithNull->definitionFor('home', [])['type'] ?? null);
    }

    public function testForgedNestedWordWithOmittedInputsOrPropsIsRefusedOnPromote(): void
    {
        $words = ComponentWords::forRoot($this->root);
        $words->define([
            'name' => 'pill',
            'summary' => 'Status pill',
            'inputs' => ['label' => ['type' => 'string']],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$label'],
            ],
        ], ['dashboard-panel', 'badge']);

        $store = new ScreenStore($this->root . '/config/screens.json');
        $compiler = new ScreenCompiler(words: $words, types: ['dashboard-panel', 'badge']);
        $drafts = new ScreenDrafts($store, $this->root . '/drafts', $compiler, static fn (): string => 'build-v1');

        foreach ([
            'omitted_inputs' => ['type' => 'badge', 'props' => ['label' => 'fake'], 'word' => ['name' => 'pill', 'version' => 999]],
            'omitted_props' => ['type' => 'badge', 'word' => ['name' => 'pill', 'version' => 999]],
        ] as $case => $forgedChild) {
            $record = [
                'kind' => 'draft',
                'name' => 'forged-' . str_replace('_', '-', $case),
                'before' => null,
                'definition' => [
                    'type' => 'dashboard-panel',
                    'props' => ['title' => 'Panel', 'children' => [$forgedChild]],
                ],
                'build' => 'build-v1',
                'createdAt' => gmdate(DATE_ATOM),
                'nonce' => bin2hex(random_bytes(8)),
            ];
            $id = ScreenDrafts::hash($record);
            file_put_contents($this->root . '/drafts/' . $id . '.json', json_encode($record, JSON_THROW_ON_ERROR));

            try {
                $drafts->promote($id);
                self::fail("Expected forged nested word ({$case}) to be refused on promote.");
            } catch (InvalidScreenTree|\DomainException $refused) {
                self::assertNotSame('', $refused->getMessage());
            }
        }
    }

    public function testOversizedOnDiskLiteralDraftIsRefusedByRenderBudgetBeforePromote(): void
    {
        $store = new ScreenStore($this->root . '/config/screens.json');
        $compiler = new ScreenCompiler(types: ['dashboard-panel', 'badge']);
        $drafts = new ScreenDrafts($store, $this->root . '/drafts', $compiler, static fn (): string => 'build-v1');

        // Build a 20-level deep literal tree exceeding RenderBudget::MAX_DEPTH (16).
        $node = ['type' => 'badge', 'props' => ['label' => 'leaf']];
        for ($i = 0; $i < 20; $i++) {
            $node = ['type' => 'dashboard-panel', 'props' => ['title' => "L{$i}", 'children' => [$node]]];
        }
        $record = [
            'kind' => 'draft',
            'name' => 'too-deep',
            'before' => null,
            'definition' => $node,
            'build' => 'build-v1',
            'createdAt' => gmdate(DATE_ATOM),
            'nonce' => bin2hex(random_bytes(8)),
        ];
        $id = ScreenDrafts::hash($record);
        file_put_contents($this->root . '/drafts/' . $id . '.json', json_encode($record, JSON_THROW_ON_ERROR));

        $this->expectException(InvalidScreenTree::class);
        $drafts->promote($id);
    }

    public function testDiskEditedWordWithMarkupKeyIsRefusedOnCompile(): void
    {
        $file = $this->root . '/config/components.json';
        file_put_contents($file, json_encode([
            'tampered' => [
                'name' => 'tampered',
                'summary' => 'Hand-edited on disk',
                'inputs' => [],
                'composition' => [
                    'type' => 'badge',
                    'props' => ['innerHtml' => '<script>alert(1)</script>'],
                ],
                'version' => 1,
            ],
        ], JSON_THROW_ON_ERROR));

        $words = ComponentWords::forRoot($this->root);
        $compiler = new ScreenCompiler(words: $words, types: ['badge', 'tampered']);

        $this->expectException(InvalidScreenTree::class);
        $this->expectExceptionMessage('markup');
        $compiler->compile('bad', 'tampered', []);
    }
}
