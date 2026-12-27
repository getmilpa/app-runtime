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
use Milpa\AppRuntime\Web\InvalidScreenTree;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\ScreenTree;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `visibleWhen` is what keeps a part from whoever is not meant to see it, and it works in one place: in the part, beside
 * its type and its props. Written with another name or anywhere else nothing read it, and the part was shown to
 * everybody with no word about it (greenhouse decisions/0674, 0675). So the doors where a tree is written refuse it, by
 * path. A screen that is kept is not judged again until somebody declares it.
 */
final class OnlyAPartSaysWhenItIsSeenTest extends TestCase
{
    private const NOBODY = ['hasScope' => 'nobody:has'];

    private const BADGE = ['type' => 'badge', 'props' => ['label' => 'x']];

    private const SECRET = ['type' => 'badge', 'props' => ['label' => 'only for some']];

    private string $root;

    private DIContainer $house;

    private LivePlugin $live;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-seen-' . bin2hex(random_bytes(5));
        mkdir($this->root, 0o775, true);
        $this->boot();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[DataProvider('doors')]
    public function testAPartHasNoOtherKey(string $door): void
    {
        foreach (['visiblewhen', 'visible_when', 'VisibleWhen', 'visibleWhen ', 'visible', 'children', 'id', 'word', '0'] as $key) {
            foreach (self::places(self::SECRET + [$key => self::NOBODY]) as $place => $props) {
                [$path, $reason] = $this->refusal($door, $props);
                self::assertSame($place . $key, $path);
                self::assertStringContainsString($key === 'word' && str_contains($reason, 'by hand') ? 'not written by hand' : "a part has no key «{$key}»; it takes type, props, visibleWhen", $reason);
            }
        }
    }

    #[DataProvider('doors')]
    public function testItIsNotAProp(string $door): void
    {
        foreach (['visibleWhen', 'visiblewhen', 'visible_when', 'visible-when', 'visibleWehn'] as $key) {
            $wrong = ['type' => 'badge', 'props' => ['label' => 'only for some', $key => self::NOBODY]];
            foreach (self::places($wrong) as $place => $props) {
                [$path, $reason] = $this->refusal($door, $props);
                self::assertSame($place . 'props.' . $key, $path);
                self::assertStringContainsString('beside its type and its props', $reason);
            }
            // A container is a part too, and so is the root of what is written.
            self::assertSame('props.' . $key, $this->refusal($door, ['children' => [self::BADGE], $key => self::NOBODY])[0]);
        }
    }

    #[DataProvider('doors')]
    public function testWhereItBelongsItWorks(string $door): void
    {
        foreach (self::places(self::SECRET + ['visibleWhen' => self::NOBODY]) as $place => $props) {
            $answer = $this->ask($door, $props);
            self::assertTrue($answer['ok'], $door . ' ' . $place . ' ' . json_encode($answer));
            if ($door === 'screen:declare') {
                self::assertStringNotContainsString('only for some', $this->page(), $place);
            }
        }
        // Data is not a part: what it calls its fields is its own business.
        $data = [['label' => 'x', 'visiblewhen' => 'monday']];
        self::assertTrue($this->ask($door, ['repeat' => ['items' => $data, 'template' => ['type' => 'badge', 'props' => ['label' => '$item.visiblewhen']]]])['ok']);
        self::assertTrue($this->ask($door, ['children' => [['type' => 'data-table', 'props' => ['columns' => [['key' => 'label', 'label' => 'L']], 'rows' => $data]]]])['ok']);
    }

    /** A whole screen is shown to whoever opens it, and a whole word wherever it is used. */
    public function testTheWholeDoesNotSayIt(): void
    {
        $screen = ['name' => 'orders', 'type' => 'badge', 'props' => ['label' => 'only for some']];
        $word = ['name' => 'secret', 'summary' => 'Something', 'inputs' => ['label' => ['type' => 'string']], 'composition' => ['type' => 'badge', 'props' => ['label' => '$label']]];
        foreach (['visibleWhen', 'visiblewhen', 'visible_when'] as $key) {
            foreach (['screen:declare' => $screen, 'screen:draft' => $screen, 'component:define' => $word] as $door => $input) {
                self::assertTrue($this->call($door, $input)['ok'], 'control: ' . $door);
                $answer = $this->call($door, $input + [$key => self::NOBODY]);
                self::assertSame([false, $key], [$answer['ok'], $answer['path'] ?? null], $door);
                self::assertStringContainsString('a part inside a container', $answer['reason'] ?? $answer['error']);
            }
        }
        foreach (['visiblewhen', 'children', 'id'] as $key) {
            $word['composition'] = ['type' => 'badge', 'props' => ['label' => '$label'], $key => []];
            $answer = $this->call('component:define', $word);
            self::assertSame([false, 'composition.' . $key], [$answer['ok'], $answer['path'] ?? null]);
        }
    }

    public function testAKeptScreenGoesOnBeingShownUntilItIsDeclaredAgain(): void
    {
        $right = ['children' => [self::SECRET + ['visibleWhen' => ['not' => self::NOBODY]]]];
        self::assertTrue($this->ask('screen:declare', $right)['ok']);
        $this->rewrite(ScreenStore::DEFAULT_PATH, '"visibleWhen"', '"visiblewhen"');

        self::assertStringContainsString('only for some', $this->page(), 'as it was shown before this rule');
        $kept = json_decode((string) file_get_contents($this->root . '/' . ScreenStore::DEFAULT_PATH), true);
        $props = array_column($kept, null, 'name')['orders']['props'] ?? $kept['orders']['props'];
        unset($props['name']);
        self::assertSame('props.children.0.visiblewhen', $this->refusal('screen:declare', $props)[0]);
        self::assertStringContainsString('only for some', $this->page(), 'and what is refused changes nothing');
    }

    /** The defect of a kept word is said where a screen is written with it, and not to whoever teaches another word. */
    public function testAKeptWordIsNamedByTheScreenThatIsWrittenWithIt(): void
    {
        $inputs = ['label' => ['type' => 'string']];
        $define = fn (string $name, array $composition): array => $this->call('component:define', ['name' => $name, 'summary' => 'Something', 'inputs' => $inputs, 'composition' => $composition]);
        $pill = ['type' => 'badge', 'props' => ['label' => '$label']];
        self::assertTrue($define('pill', $pill)['ok']);
        self::assertTrue($define('secret', ['type' => 'stack', 'props' => ['children' => [['type' => 'pill', 'props' => ['label' => '$label'], 'visibleWhen' => ['not' => self::NOBODY]]]]])['ok']);
        self::assertTrue($define('outer', ['type' => 'stack', 'props' => ['children' => [['type' => 'secret', 'props' => ['label' => '$label']]]]])['ok']);
        $use = static fn (string $word): array => ['children' => [['type' => $word, 'props' => ['label' => 'only for some']]]];
        self::assertTrue($this->ask('screen:declare', $use('outer'))['ok'], 'control');
        $this->rewrite('config/components.json', '"visibleWhen"', '"visiblewhen"');

        self::assertStringContainsString('only for some', $this->page(), 'the screen that has it goes on being shown');
        foreach (['secret', 'outer'] as $word) {
            [$path, $reason] = $this->refusal('screen:declare', $use($word));
            self::assertSame('props.children.0.type', $path);
            self::assertStringContainsString('define the word «secret» again: composition.props.children.0.visiblewhen: a part has no key', $reason);
        }
        self::assertTrue($this->ask('screen:declare', $use('pill'))['ok'], 'control: a word that is not made of it');
        self::assertTrue($define('pill', $pill)['ok'], 'teaching a word again is not refused for another one');

        $this->rewrite('config/components.json', '"children":', '"children":["edited by hand"],"was":');
        self::assertStringContainsString('again: composition.props.children.0: child must be an object', $this->refusal('screen:declare', $use('secret'))[1]);
    }

    /** What a contract declares is a prop, whatever its name. */
    public function testADeclaredPropIsNotRefused(): void
    {
        $word = ['name' => 'opening', 'summary' => 'When it can be seen', 'inputs' => ['visible_when' => ['type' => 'string']], 'composition' => ['type' => 'badge', 'props' => ['label' => '$visible_when']]];
        self::assertTrue($this->call('component:define', $word)['ok']);
        $use = ['children' => [['type' => 'opening', 'props' => ['visible_when' => 'on mondays']]]];
        self::assertTrue($this->ask('screen:declare', $use)['ok']);
        self::assertStringContainsString('on mondays', $this->page());
        self::assertTrue($this->call('component:define', ['name' => 'two', 'summary' => 'Twice', 'inputs' => ['label' => ['type' => 'string']], 'composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'opening', 'props' => ['visible_when' => '$label']]]]]])['ok']);

        $part = ['type' => 'calendar', 'props' => ['visible_when' => 'on mondays']];
        ScreenTree::refuseWhatNothingReads($part, static fn (string $type): array => $type === 'calendar' ? ['visible_when' => []] : []);
        $this->expectException(InvalidScreenTree::class);
        ScreenTree::refuseWhatNothingReads($part, static fn (string $type): array => ['label' => []]);
    }

    /** @return iterable<string, array{string}> */
    public static function doors(): iterable
    {
        foreach (['screen:declare', 'screen:draft', 'component:define'] as $door) {
            yield $door => [$door];
        }
    }

    /**
     * Everywhere a part can be, by the path of the part.
     *
     * @param array<string, mixed> $part
     *
     * @return array<string, array<string, mixed>> the props of a stack
     */
    private static function places(array $part): array
    {
        $in = static fn (array $props): array => ['type' => 'stack', 'props' => $props];
        $children = ['children' => [self::BADGE, $part]];

        return [
            'props.children.1.' => $children,
            'props.children.0.props.children.1.' => ['children' => [$in($children)]],
            'props.repeat.template.' => ['repeat' => ['items' => [[]], 'template' => $part]],
            'props.repeat.empty.' => ['repeat' => ['template' => self::BADGE, 'empty' => $part]],
            'props.children.0.props.repeat.template.' => ['children' => [$in(['repeat' => ['items' => [[]], 'template' => $part]])]],
            'props.repeat.template.props.children.1.' => ['repeat' => ['items' => [[]], 'template' => $in($children)]],
            'props.repeat.empty.props.repeat.empty.' => ['repeat' => ['template' => self::BADGE, 'empty' => $in(['repeat' => ['template' => self::BADGE, 'empty' => $part]])]],
        ];
    }

    /**
     * @param array<string, mixed> $props of a stack
     *
     * @return array{string, string} the path in what was written, and why
     */
    private function refusal(string $door, array $props): array
    {
        $answer = $this->ask($door, $props);
        self::assertFalse($answer['ok'], $door . ' took ' . json_encode($props));
        $path = $answer['path'] ?? '';

        return [$door === 'component:define' ? (string) preg_replace('/\Acomposition\.props\.children\.1\./', '', $path) : $path, $answer['reason'] ?? $answer['error']];
    }

    /**
     * @param array<string, mixed> $props of a stack
     *
     * @return array<string, mixed>
     */
    private function ask(string $door, array $props): array
    {
        $stack = ['type' => 'stack', 'props' => $props];

        return $this->call($door, $door === 'component:define'
            ? ['name' => 'lines', 'summary' => 'Some lines', 'inputs' => ['label' => ['type' => 'string']], 'composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'badge', 'props' => ['label' => '$label']], $stack]]]]
            : ['name' => 'orders'] + $stack);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $input): array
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
        $answer = $this->house->get(LiveComponentPageController::class)->show((new ServerRequest('GET', '/live/page?component=orders'))->withQueryParams(['component' => 'orders']));
        self::assertSame(200, $answer->getStatusCode());

        return (string) $answer->getBody();
    }

    /** What a house kept before this rule. */
    private function rewrite(string $file, string $from, string $to): void
    {
        $kept = (string) file_get_contents($this->root . '/' . $file);
        self::assertStringContainsString($from, $kept);
        file_put_contents($this->root . '/' . $file, str_replace($from, $to, $kept));
        $this->boot();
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
