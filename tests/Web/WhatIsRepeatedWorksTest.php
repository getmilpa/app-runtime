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

use Milpa\AppRuntime\Web\Controllers\LiveComponentPageController;
use Milpa\AppRuntime\Web\Controllers\LiveController;
use Milpa\AppRuntime\Web\InvalidScreenTree;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\RepeatExpander;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;

/**
 * What a `repeat` is declared with, works when it is served (greenhouse decisions/0674, 0675). A repeated part is painted
 * as it is written: nothing compiles a word there, and nothing reads a binding. So a declaration that needs either is
 * refused by path, at the door where it is made, and is not a page that answers 422 or stays empty.
 */
final class WhatIsRepeatedWorksTest extends TestCase
{
    private const BADGE = ['type' => 'badge', 'props' => ['label' => 'x']];

    private const WORD = ['type' => 'order-line', 'props' => ['label' => 'two boxes']];

    private string $root;

    private DIContainer $house;

    private LivePlugin $live;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-repeated-' . bin2hex(random_bytes(5));
        mkdir($this->root, 0o775, true);
        $this->boot();
        $this->define('order-line', self::composition(['type' => 'badge', 'props' => ['label' => '$label']]));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAWordIsRefusedWhereItIsRepeated(): void
    {
        foreach (self::places(self::WORD) as $place => $props) {
            $answer = $this->declare($props);
            self::assertSame([false, $place . 'type'], [$answer['ok'], $answer['path'] ?? null]);
            self::assertStringContainsString('«order-line» is a word of this house', $answer['reason']);
        }

        self::assertTrue($this->declare(['children' => [self::WORD]])['ok'], 'control: the same word, not repeated');
        self::assertStringContainsString('two boxes', $this->page(), 'control: and it is painted');
        self::assertTrue($this->declare(['children' => [self::WORD], 'repeat' => ['template' => self::BADGE]])['ok'], 'control: beside what is repeated');
    }

    public function testABindingIsRefusedWhereItIsRepeated(): void
    {
        foreach ([['reading' => 'orders'], ['entity' => 'Order', 'columns' => ['id']], ['$bind' => 'label'], []] as $source) {
            foreach (self::places(['type' => 'data-table', 'props' => ['source' => $source]]) as $place => $props) {
                $answer = $this->declare($props);
                self::assertSame([false, $place . 'props.source'], [$answer['ok'], $answer['path'] ?? null], (string) json_encode($source));
                self::assertStringContainsString('repeat.items', $answer['reason'], 'it says what to do');
            }
        }
    }

    /** A word is a declaration too, and the screens that use it come later. */
    public function testAWordCannotBeMadeOfARepeatThatWouldNotWork(): void
    {
        $wrong = [
            'type' => [self::WORD, ['type' => 'lines', 'props' => ['label' => 'x']]],
            'props.source' => [['type' => 'data-table', 'props' => ['source' => ['reading' => 'orders']]]],
            'props.label' => [['type' => 'badge', 'props' => []]],
        ];
        foreach ($wrong as $at => $parts) {
            foreach ($parts as $part) {
                foreach (self::places($part) as $place => $props) {
                    $answer = $this->define('lines', self::composition(['type' => 'stack', 'props' => $props]));
                    self::assertSame([false, 'composition.props.children.1.' . $place . $at], [$answer['ok'], $answer['path'] ?? null], $part['type']);
                }
            }
        }

        foreach ([self::WORD, ['type' => 'data-table', 'props' => ['source' => ['reading' => 'orders']]]] as $part) {
            $beside = ['children' => [$part], 'repeat' => ['template' => self::BADGE]];
            self::assertTrue($this->define('beside', self::composition(['type' => 'stack', 'props' => $beside]))['ok'], 'control: beside what is repeated');
        }

        $find = ['type' => 'autocomplete', 'props' => ['name' => 'city', 'source' => ['$bind' => 'label']]];
        self::assertTrue($this->define('finds', self::composition(['type' => 'stack', 'props' => ['repeat' => ['template' => $find]]]))['ok'], 'an input fills the name of a source');
        self::assertTrue($this->define('lines', self::composition(['type' => 'stack', 'props' => ['repeat' => ['items' => [['id' => 'first']], 'template' => ['type' => 'badge', 'props' => ['label' => '$item.id']]]]]))['ok'], 'control');
        self::assertTrue($this->declare(['label' => 'x'], 'lines')['ok'], 'control: used');
        self::assertStringContainsString('first', $this->page(), 'control: and it is painted');
    }

    /**
     * A key that nothing reads would show the text of an empty list over data that is there. `rows` is a prop of the
     * container, beside `repeat`, and the plausible place to get wrong.
     */
    public function testAKeyThatNothingReadsIsRefusedAtEveryDoor(): void
    {
        $row = ['type' => 'badge', 'props' => ['label' => '$item.id']];
        $rows = [['id' => 'first']];
        foreach (['rows', 'itmes', 'Items', 'items ', 'visibleWhen', 'type', '0'] as $key) {
            $repeat = ['template' => $row, 'empty' => self::BADGE, $key => $rows];
            $doors = [
                'screen:declare' => fn (array $props): array => $this->declare($props),
                'screen:draft' => fn (array $props): array => $this->ask('screen:draft', ['name' => 'orders', 'type' => 'stack', 'props' => $props]),
                'component:define' => fn (array $props): array => $this->define('lines', ['type' => 'stack', 'props' => ['children' => [$row, ['type' => 'stack', 'props' => $props]]]]),
            ];
            foreach ($doors as $door => $ask) {
                $at = $door === 'component:define' ? 'composition.props.children.1.' : '';
                foreach (['props.repeat.' => ['repeat' => $repeat], 'props.repeat.template.props.repeat.' => ['repeat' => ['template' => ['type' => 'stack', 'props' => ['repeat' => $repeat]]]]] as $place => $props) {
                    $answer = $ask($props);
                    self::assertSame([false, $at . $place . $key], [$answer['ok'], $answer['path'] ?? null], $door);
                    self::assertStringContainsString("«{$key}»; it takes items, template, empty, as", $answer['reason'] ?? $answer['error'], $door);
                }
            }
            foreach (['validate' => static fn () => RepeatExpander::validate('stack', $repeat, []), 'expand' => static fn () => RepeatExpander::expand('stack', ['repeat' => $repeat])] as $which => $call) {
                try {
                    $call();
                    self::fail($which . ' took ' . $key);
                } catch (InvalidScreenTree $error) {
                    self::assertSame('props.repeat.' . $key, $error->path);
                }
            }
        }

        $all = ['repeat' => ['items' => $rows, 'template' => ['type' => 'badge', 'props' => ['label' => '$line.id']], 'empty' => self::BADGE, 'as' => 'line']];
        self::assertTrue($this->ask('screen:draft', ['name' => 'orders', 'type' => 'stack', 'props' => $all])['ok'], 'control: a draft of the four it takes');
        self::assertTrue($this->declare($all)['ok'], 'control: a screen of the four it takes');
        self::assertStringContainsString('first', $this->page(), 'control: and it is painted');
    }

    /** What nobody declares is named, also inside; `repeat` itself, and the rows it reads, are not said to be ignored. */
    public function testOnlyWhatIsIgnoredIsNamed(): void
    {
        $row = ['type' => 'badge', 'props' => ['label' => '$item.id']];
        self::assertArrayNotHasKey('ignoredProps', $this->declare(['repeat' => ['items' => [['id' => 'first']], 'template' => $row, 'empty' => self::BADGE]]));

        self::assertArrayNotHasKey('ignoredProps', $this->declare(['rows' => [['id' => 'second']], 'repeat' => ['template' => $row]]));
        self::assertStringContainsString('second', $this->page(), 'control: the rows were read');

        self::assertSame(['rows'], $this->declare(['rows' => [['id' => 'second']], 'repeat' => ['items' => [['id' => 'first']], 'template' => $row]])['ignoredProps'] ?? null, 'the items win');
        self::assertStringNotContainsString('second', $this->page(), 'control: the rows were not read');
        self::assertSame(['rows'], $this->declare(['rows' => [['id' => 'second']]])['ignoredProps'] ?? null, 'nothing repeats them');

        $odd = ['type' => 'badge', 'props' => ['label' => 'x', 'nobody' => 1]];
        self::assertSame(['repeat.template.props.nobody', 'repeat.empty.props.nobody'], $this->declare(['repeat' => ['template' => $odd, 'empty' => $odd]])['ignoredProps'] ?? null);
    }

    /** A `source` that is a name is the component's own prop: the options an autocomplete searches are found, repeated or not. */
    public function testARepeatedAutocompleteFindsItsOptions(): void
    {
        $find = ['type' => 'autocomplete', 'props' => ['name' => 'city', 'source' => 'cities', 'options' => [['value' => 'mx', 'label' => 'Mexico']]]];
        $screens = [
            'control: a child' => ['children' => [$find]],
            'template' => ['repeat' => ['items' => [['id' => 1]], 'template' => $find]],
            'empty' => ['repeat' => ['template' => self::BADGE, 'empty' => $find]],
            'inside' => ['repeat' => ['items' => [['id' => 1]], 'template' => ['type' => 'stack', 'props' => ['children' => [$find]]]]],
        ];
        foreach ($screens as $which => $props) {
            self::assertTrue($this->declare($props)['ok'], $which);
            self::assertSame([['value' => 'mx', 'label' => 'Mexico']], $this->search('Mex'), $which);
        }
    }

    /** What is kept is read when the house starts, and a file somebody edited does not stop it. */
    public function testAHouseStartsWithAKeptRepeatThatIsNotOne(): void
    {
        self::assertTrue($this->declare(['children' => [self::BADGE]])['ok']);
        $file = $this->root . '/' . ScreenStore::DEFAULT_PATH;
        foreach (['text', 7, null, ['template' => 'text'], ['template' => ['type' => 'badge', 'props' => 'text']]] as $repeat) {
            $kept = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
            $kept['orders']['props'] = ['repeat' => $repeat];
            file_put_contents($file, json_encode($kept, \JSON_THROW_ON_ERROR));
            $this->boot();
            self::assertStringContainsString('live_screen_invalid', $this->page(), (string) json_encode($repeat));
        }
    }

    /**
     * Everywhere a part can be repeated, by the path of the part.
     *
     * @param array<string, mixed> $part
     *
     * @return array<string, array<string, mixed>> the props of a stack
     */
    private static function places(array $part): array
    {
        $repeat = ['repeat' => ['template' => $part]];
        $in = static fn (array $props): array => ['type' => 'stack', 'props' => $props];

        return [
            'props.repeat.template.' => $repeat,
            'props.repeat.empty.' => ['repeat' => ['template' => self::BADGE, 'empty' => $part]],
            'props.children.0.props.repeat.template.' => ['children' => [$in($repeat)]],
            'props.repeat.template.props.children.0.' => ['repeat' => ['template' => $in(['children' => [$part]])]],
            'props.repeat.template.props.repeat.empty.' => ['repeat' => ['template' => $in(['repeat' => ['template' => self::BADGE, 'empty' => $part]])]],
        ];
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    private static function composition(array $part): array
    {
        return ['type' => 'stack', 'props' => ['children' => [['type' => 'badge', 'props' => ['label' => '$label']], $part]]];
    }

    /**
     * @param array<string, mixed> $composition
     *
     * @return array<string, mixed>
     */
    private function define(string $name, array $composition): array
    {
        return $this->ask('component:define', ['name' => $name, 'summary' => 'The lines of an order', 'inputs' => ['label' => ['type' => 'string']], 'composition' => $composition]);
    }

    /**
     * @param array<string, mixed> $props
     *
     * @return array<string, mixed>
     */
    private function declare(array $props, string $type = 'stack'): array
    {
        return $this->ask('screen:declare', ['name' => 'orders', 'type' => $type, 'props' => $props]);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function ask(string $name, array $input): array
    {
        foreach ($this->live->operations() as $operation) {
            if ($operation->name === $name) {
                return ($operation->handler)($input);
            }
        }
        self::fail($name . ' is not there');
    }

    private function page(): string
    {
        $request = (new ServerRequest('GET', '/live/page?component=orders'))->withQueryParams(['component' => 'orders']);

        return (string) $this->house->get(LiveComponentPageController::class)->show($request)->getBody();
    }

    /** @return list<array<string, mixed>>|null what a search in the page brings, asked over the wire of a house that just started */
    private function search(string $query): ?array
    {
        $this->boot();
        $wire = $this->live->bootFor();
        self::assertNotNull($wire);
        $page = $this->page();
        preg_match('#data-milpa-state="orders-0-0">(.*?)</script>#s', $page, $state) || preg_match('#data-milpa-state="orders-0">(.*?)</script>#s', $page, $state);
        $answer = $this->house->get(LiveController::class)->handle((new ServerRequest('POST', '/live'))->withBody(Stream::create(json_encode([
            'action' => 'search', 'payload' => ['query' => $query], 'state' => html_entity_decode($state[1] ?? ''),
            'sessionId' => $wire->sessionId, 'csrfToken' => $wire->csrfToken,
        ], \JSON_THROW_ON_ERROR))));

        return json_decode((string) $answer->getBody(), true)['data']['items'] ?? null;
    }

    private function boot(): void
    {
        $this->house = new DIContainer();
        $kernel = Kernel::boot(['root' => $this->root, 'container' => $this->house, 'config' => ['live' => ['secret' => str_repeat('r', 32), 'anonymous' => true]], 'plugins' => [LivePlugin::class]]);
        $this->house->registerService(Kernel::class, $kernel);
        foreach ($kernel->plugins() as $plugin) {
            if ($plugin instanceof LivePlugin) {
                $this->live = $plugin;
            }
        }
    }
}
