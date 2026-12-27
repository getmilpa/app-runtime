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
use Milpa\AppRuntime\Web\InvalidScreenTree;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\ScreenOperations;
use Milpa\AppRuntime\Web\ScreenTree;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A word of the house used as a child of a literal tree is refused where it is declared (greenhouse decisions/0675).
 *
 * `screen:types` offers words beside components, so a tree that named one passed the check of types, was stored, and
 * its page answered 422: `ok: true` over a screen nobody could open. Words compile at the root of a screen, or inside
 * another word.
 *
 * @guards the refusal, its exact path and a way forward that works
 *
 * @refuses storing a screen whose page cannot be compiled
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(ScreenOperations::class)]
#[CoversClass(ScreenTree::class)]
final class AWordIsNotAChildOfALiteralTreeTest extends TestCase
{
    private string $root = '';

    private DIContainer $session;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-word-child-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o777, true);
        mkdir($this->root . '/var', 0o777, true);
        $this->session = $this->session();
        $defined = $this->call('component:define', [
            'name' => 'status-pill',
            'summary' => 'A state, in one badge.',
            'inputs' => ['label' => ['type' => 'string', 'required' => true]],
            'composition' => ['type' => 'badge', 'props' => ['label' => '$label']],
        ]);
        self::assertTrue($defined['ok'], json_encode($defined) ?: '');
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function trees(): iterable
    {
        $word = ['type' => 'status-pill', 'props' => ['label' => 'Ready']];
        $badge = ['type' => 'badge', 'props' => ['label' => 'Fixed']];
        yield 'an only child' => [['children' => [$word]], 'props.children.0.type'];
        yield 'after a component' => [['children' => [$badge, $word]], 'props.children.1.type'];
        yield 'two levels down' => [['children' => [$badge, ['type' => 'stack', 'props' => ['children' => [$badge, $badge, $word]]]]], 'props.children.1.props.children.2.type'];
    }

    /** @param array<string, mixed> $props */
    #[DataProvider('trees')]
    public function testItIsRefusedAtItsExactPathAndNothingIsStored(array $props, string $path): void
    {
        $refused = $this->call('screen:declare', ['name' => 'home', 'type' => 'stack', 'props' => $props]);

        self::assertFalse($refused['ok'], json_encode($refused) ?: '');
        self::assertSame('invalid screen tree', $refused['error']);
        self::assertSame($path, $refused['path']);
        self::assertStringContainsString('«status-pill» is a word of this house', $refused['reason']);
        self::assertStringContainsString('root of a screen', $refused['reason']);
        self::assertStringContainsString('component:define', $refused['reason']);
        self::assertSame([], $this->call('screen:list', [])['screens']);
    }

    /** A screen that was already served stays as it was. */
    public function testTheScreenThatWasThereIsPreserved(): void
    {
        $tree = ['children' => [['type' => 'badge', 'props' => ['label' => 'Fixed']]]];
        self::assertSame('served', $this->call('screen:declare', ['name' => 'home', 'type' => 'stack', 'props' => $tree])['evidence']['predicate'] ?? null);
        $before = $this->call('screen:list', []);

        $tree['children'][] = ['type' => 'status-pill', 'props' => ['label' => 'Ready']];
        self::assertFalse($this->call('screen:declare', ['name' => 'home', 'type' => 'stack', 'props' => $tree])['ok']);

        self::assertSame($before, $this->call('screen:list', []));
        self::assertSame(200, $this->call('screen:observe', ['name' => 'home'])['status'] ?? null);
    }

    /** The control, and the two ways the refusal names: the word as the root, and the word inside another word. */
    public function testBothWaysForwardAreServed(): void
    {
        $root = $this->call('screen:declare', ['name' => 'pill', 'type' => 'status-pill', 'props' => ['label' => 'Ready']]);
        self::assertSame('served', $root['evidence']['predicate'] ?? null, json_encode($root) ?: '');

        $composed = $this->call('component:define', [
            'name' => 'status-row',
            'summary' => 'A state beside a fixed badge.',
            'inputs' => ['label' => ['type' => 'string', 'required' => true]],
            'composition' => ['type' => 'stack', 'props' => ['children' => [
                ['type' => 'badge', 'props' => ['label' => 'Fixed']],
                ['type' => 'status-pill', 'props' => ['label' => '$label']],
            ]]],
        ]);
        self::assertTrue($composed['ok'], json_encode($composed) ?: '');
        $row = $this->call('screen:declare', ['name' => 'row', 'type' => 'status-row', 'props' => ['label' => 'Ready']]);
        self::assertSame('served', $row['evidence']['predicate'] ?? null, json_encode($row) ?: '');
    }

    /** The rule is of the place: at the root of a tree the same name is taken. */
    public function testTheRootOfATreeMayBeAWord(): void
    {
        ScreenTree::validate('status-pill', [], ['status-pill'], words: ['status-pill']);
        $this->expectExceptionObject(new InvalidScreenTree('props.children.0.type', '«status-pill» is a word of this house, and today a word is the '
            . 'root of a screen: declare the screen with type «status-pill», or compose it inside another word with component:define'));
        ScreenTree::validate('stack', ['children' => [['type' => 'status-pill']]], ['stack', 'status-pill'], words: ['status-pill']);
    }

    /** A registered component wins over a word that took its name, at any depth, as it does at the root. */
    public function testAComponentWithTheNameOfAWordIsAComponent(): void
    {
        $file = $this->root . '/' . ComponentWords::PATH;
        $words = (string) file_get_contents($file);
        file_put_contents($file, str_replace('status-pill', 'badge', $words));

        $declared = $this->call('screen:declare', ['name' => 'home', 'type' => 'stack', 'props' => ['children' => [['type' => 'badge', 'props' => ['label' => 'Fixed']]]]]);

        self::assertStringContainsString('badge', (string) file_get_contents($file), 'the word took the name of the component');
        self::assertTrue($declared['ok'], json_encode($declared) ?: '');
    }

    private function session(): DIContainer
    {
        $container = new DIContainer();
        $container->registerService(Config::class, new Config(['live' => ['secret' => str_repeat('k', 32)]]));
        $kernel = (new \ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        foreach (['root' => $this->root, 'commands' => [], 'bootedPluginNames' => [], 'plugins' => []] as $property => $value) {
            (new \ReflectionProperty(Kernel::class, $property))->setValue($kernel, $value);
        }
        $container->registerService(Kernel::class, $kernel);
        (new LivePlugin($container))->boot();

        return $container;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $input): array
    {
        foreach ((new LivePlugin($this->session))->operations() as $operation) {
            if ($operation->name === $name) {
                return ($operation->handler)($input);
            }
        }
        self::fail("{$name} is not offered");
    }
}
