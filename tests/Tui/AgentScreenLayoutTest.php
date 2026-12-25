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

use Milpa\Agent\Session;
use Milpa\AppRuntime\Tui\AgentActivity;
use Milpa\AppRuntime\Tui\AgentConversation;
use Milpa\AppRuntime\Tui\AgentScreenLayout;
use Milpa\AppRuntime\Tui\AgentSessionMenu;
use Milpa\AppRuntime\Tui\AgentTranscript;
use Milpa\Live\ValueObjects\Tui\TuiNode;
use PHPUnit\Framework\TestCase;

/**
 * Check the measurable regions of the terminal independently of its retained keyboard loop.
 */
final class AgentScreenLayoutTest extends TestCase
{
    public function testOnlyRealActivityAdvancesTheInFlightFrameAndTablesUseCommonColumns(): void
    {
        $activity = new AgentActivity();
        $paints = 0;
        $activity->paintWith(static function () use (&$paints): void {
            ++$paints;
        });
        $activity->observe(['kind' => 'board']);
        self::assertSame(0, $paints);
        self::assertFalse($activity->isBusy());
        $activity->observe(['kind' => 'activity', 'activity' => [
            'state' => 'tool', 'detail' => 'list', 'mutating' => true,
            'result' => '{"data":[{"id":1,"ok":true,"extra":2},{"id":2,"ok":false,"info":[]}]}',
        ]]);
        self::assertSame(1, $paints);
        self::assertTrue($activity->isBusy());
        $nodes = $activity->nodes('cost');
        self::assertSame(['tabla', 'estado-insignia', 'estado-barra'], array_column($nodes, 'id'));
        self::assertSame(5, $activity->tableHeight());
        self::assertSame(['id' => '1', 'ok' => 'sí'], $nodes[0]->props['rows'][0]);
        self::assertSame('warning', $nodes[1]->props['role']);
        self::assertSame('cost', $nodes[2]->props['right']);
        $activity->tick();
        self::assertNotSame($nodes[2]->props['indicator'], $activity->nodes(null)[2]->props['indicator']);
        $activity->finish();
        self::assertSame('○', $activity->nodes(null)[2]->props['indicator']);
        $activity->observe(['kind' => 'activity', 'activity' => ['state' => 'tool', 'result' => '[1,2]']]);
        self::assertSame(0, $activity->tableHeight());
        self::assertCount(2, $activity->nodes(null));
    }

    public function testThePickerReadsTheCatalogueAgainWhenTheSelectedSessionDisappears(): void
    {
        $rows = [['id' => 's1', 'goal' => 'build', 'state' => 'live', 'turns' => 1]];
        $menu = new AgentSessionMenu(24, [], static function () use (&$rows): array {
            return $rows;
        });
        foreach (range(1, 20) as $_) {
            $menu->tick();
        }
        $welcome = $menu->welcome('draft', 8, (new AgentActivity())->badge('estado'));
        $nodes = array_column($welcome->children, null, 'id');
        self::assertSame(13, $nodes['logo']->props['frame']);
        self::assertStringContainsString('draft', $nodes['prompt']->props['text']);
        $menu->open();
        self::assertTrue($menu->isOpen());
        self::assertArrayHasKey('sel:0', array_column($menu->picker()->children, null, 'id'));
        $rows = [];
        self::assertTrue($menu->handleKey('enter', static fn (): never => self::fail('A stale selection cannot be resumed.')));
        self::assertFalse($menu->isOpen());
    }

    public function testTheBoardPromptAndQuestionAreChargedBeforeTheTranscript(): void
    {
        $fold = static fn (): array => ['ok' => true, 'pending_question' => 'What next?'];
        $layout = new AgentScreenLayout(40, 30, $fold);
        $session = new Session('s', 'plan');
        $history = new AgentConversation();
        $header = $layout->header($session, $history);
        self::assertContains('tablero', array_column($header, 'id'));
        self::assertNotContains('tablero', array_column((new AgentScreenLayout(40, 10, $fold))->header($session, $history), 'id'));
        $question = [new TuiNode('q', 'text', props: ['text' => 'question'])];
        $prompt = $layout->prompt(str_repeat('draft ', 80), true);
        self::assertSame(6, $prompt->props['height']);
        $plain = $layout->transcriptHeight($header, [], $layout->prompt('', false), 0);
        self::assertSame($plain - 10, $layout->transcriptHeight($header, $question, $prompt, 4));
        $root = $layout->frame($header, [], $question, [], $prompt, true);
        $elastic = array_filter($root->children, static fn (TuiNode $node): bool => !isset($node->props['height']));
        self::assertSame(['empuje'], array_column($elastic, 'id'));
    }

    public function testTheViewportCountsBothHiddenEndsAndKeepsSystemLinesLiteral(): void
    {
        $transcript = new AgentTranscript(new AgentScreenLayout(80, 24));
        self::assertNull($transcript->scroll('up'));
        $turns = [['quien' => 'agente', 'voz' => 'sistema', 'texto' => "A_B\n2\n3\n4\n5"]];
        $bottom = $transcript->nodes($turns, [], 3);
        self::assertStringContainsString('↑ 2', $bottom[0]->props['text']);
        self::assertFalse($transcript->scroll('down'));
        self::assertTrue($transcript->scroll('up'));
        $middle = $transcript->nodes($turns, [], 3);
        self::assertStringContainsString('↑ 1', $middle[0]->props['text']);
        self::assertStringContainsString('↓ 1', $middle[0]->props['text']);
        self::assertTrue($transcript->scroll('home'));
        $top = $transcript->nodes($turns, [], 3);
        self::assertSame('■ A_B', $top[1]->props['text']);
        $transcript->follow();
        self::assertFalse($transcript->scroll('end'));
        $latest = $transcript->nodes([['quien' => 'agente', 'texto' => str_repeat("- line\n", 30)]], [], 4);
        self::assertSame('markdown', $latest[0]->type);
        self::assertTrue($latest[0]->props['scrollToBottom']);
        self::assertSame(4, $latest[0]->props['height']);
    }

    public function testThePreviewFallsThroughDisjointColumnsAndSurvivesTheReadySignal(): void
    {
        $activity = new AgentActivity();
        $activity->observe(['kind' => 'activity', 'activity' => [
            'state' => 'tool',
            'result' => '{"other":[{"a":1},{"b":2}],"rows":[{"name":"Blog"}]}',
        ]]);
        $activity->observe(['kind' => 'activity', 'activity' => ['state' => 'ready']]);
        $nodes = $activity->nodes(null);
        self::assertSame([['name' => 'Blog']], $nodes[0]->props['rows']);
        self::assertSame('ordenando la respuesta…', $nodes[2]->props['left']);
    }

    public function testPagingKeepsOneRowForContextAndClampsToNewHistory(): void
    {
        $transcript = new AgentTranscript(new AgentScreenLayout(50, 20));
        $turns = [['quien' => 'agente', 'voz' => 'sistema', 'texto' => "one\ntwo\nthree\nfour\nfive\nsix"]];
        $page = $transcript->nodes($turns, [], 3);
        self::assertTrue($transcript->scroll('pageup'));
        $previous = $transcript->nodes($turns, [], 3);
        self::assertSame($page[1]->id, $previous[3]->id);
        self::assertTrue($transcript->scroll('pagedown'));
        self::assertSame(array_column($page, 'id'), array_column($transcript->nodes($turns, [], 3), 'id'));
        self::assertFalse($transcript->scroll('pagedown'));
        self::assertTrue($transcript->scroll('pageup'));
        $short = $transcript->nodes([['quien' => 'agente', 'voz' => 'other', 'texto' => 'status']], [], 3);
        self::assertSame('  status', $short[0]->props['text']);
        self::assertFalse($transcript->scroll('up'));
    }
}
