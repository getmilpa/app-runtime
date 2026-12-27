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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Web\ComponentFiles;
use Milpa\AppRuntime\Web\Controllers\LiveAssetsController;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\PreviewEnvironment;
use Milpa\AppRuntime\Web\ScreenComponents;
use Milpa\AppRuntime\Web\ScreenPreviewRegistry;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\Container\DIContainer;
use Milpa\Live\Assets\ComponentAssetOrchestrator;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Rendering\ComponentRendererRegistry;
use Milpa\Live\Runtime\InMemoryComponentRegistry;
use Milpa\Live\ValueObjects\ComponentContext;
use Milpa\Live\ValueObjects\ComponentContract;
use Milpa\Live\ValueObjects\ComponentPresentation;
use Milpa\Live\ValueObjects\InteractionRequest;
use Milpa\Live\ValueObjects\InteractionResult;
use Milpa\Live\ValueObjects\StateSnapshot;
use Milpa\Runtime\Config;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/** A page names a component's file; this is what answers it, and what does not get an answer (greenhouse decisions/0675). */
final class ComponentFilesTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->paths);
    }

    /** Whatever a component is called, the file `PageAssets` links is the file this answers. */
    public function testEveryNameAPageCanLinkIsAnswered(): void
    {
        foreach (['card', 'data-card', 'My_Card', 'acme.card', 'Acme/Card2'] as $component) {
            $contract = $this->contract($component, '.a{color:red}', 'window.a = 1;');
            $files = $this->files([$this->contract('other', '.o{}'), $contract]);
            $linked = (new ComponentAssetOrchestrator())->collect([$contract])->files();

            self::assertCount(2, $linked, $component);
            foreach ($linked as $name => $file) {
                self::assertSame($file, $files->file($name), $component . ' links ' . $name);
            }
        }
    }

    /** Two wires may each have a component of one name: the content in the name says whose file it is. */
    public function testTheWireWhoseFileHasThatExactNameAnswers(): void
    {
        $live = $this->contract('card', '.live{}');
        $preview = $this->contract('card', '.preview{}');
        $files = $this->files([$live], [$preview]);

        foreach ([$live, $preview] as $contract) {
            $name = (string) array_key_first((new ComponentAssetOrchestrator())->collect([$contract])->files());
            self::assertStringContainsString($contract === $live ? '.live' : '.preview', (string) ($files->file($name)['body'] ?? null));
        }
    }

    public function testNothingElseIsAnswered(): void
    {
        $contract = $this->contract('card', '.a{}');
        $files = $this->files([$contract]);
        $name = (string) array_key_first((new ComponentAssetOrchestrator())->collect([$contract])->files());
        self::assertNotNull($files->file($name), 'control: the file is there');

        foreach (['card.css', 'card.000000000000.css', str_replace('.css', '.js', $name), 'other' . substr($name, 4), $name . "\n", '../' . $name, strtoupper($name), ''] as $asked) {
            self::assertNull($files->file($asked), json_encode($asked, \JSON_THROW_ON_ERROR));
        }
    }

    /** The routes over it: a file never changes under its name, and a controller handed nothing answers nothing. */
    public function testTheControllerAnswersWhatItWasHanded(): void
    {
        $contract = $this->contract('card', '.a{}');
        $name = (string) array_key_first((new ComponentAssetOrchestrator())->collect([$contract])->files());
        $asked = new ServerRequest('GET', '/live/components/' . $name);

        $served = (new LiveAssetsController(files: $this->files([$contract])))->component($asked);
        self::assertSame([200, 'text/css; charset=utf-8', 'public, max-age=31536000, immutable'], [$served->getStatusCode(), $served->getHeaderLine('Content-Type'), $served->getHeaderLine('Cache-Control')]);

        self::assertSame(404, (new LiveAssetsController())->component($asked)->getStatusCode());
        self::assertSame(404, (new LiveAssetsController())->theme($asked)->getStatusCode());
    }

    /** A house with many components reads each contract once, the one a file name points at before the others. */
    public function testTheLikeliestContractComesFirstAndOnce(): void
    {
        $root = sys_get_temp_dir() . '/component-files-' . bin2hex(random_bytes(6));
        $registry = new InMemoryComponentRegistry();
        foreach (['card', 'tally', 'table'] as $name) {
            $registry->register($name, new PreviewOnly());
        }
        $components = new ScreenComponents($registry, new ComponentRendererRegistry(), new ScreenStore($root . '/screens.json'));

        self::assertCount(3, [...$components->contracts('tally')]);
        self::assertCount(3, [...$components->contracts('nobody')], 'a name the house does not have changes nothing');
    }

    /** The live wire answers for a component the host registered under another word, and the preview wire for its own. */
    public function testTheHouseAnswersForEveryWireItHas(): void
    {
        $name = (string) array_key_first((new ComponentAssetOrchestrator())->collect([PreviewOnly::contract()])->files());
        self::assertStringStartsWith('tally.', $name);
        foreach (['registered under another word' => ['total' => PreviewOnly::class], 'registered for previews only' => []] as $case => $components) {
            $root = sys_get_temp_dir() . '/component-files-' . bin2hex(random_bytes(6));
            $container = new DIContainer();
            $container->registerService(Config::class, new Config(['live' => ['secret' => str_repeat('k', 32), 'nonce_path' => $root . '/nonces.json', 'components' => $components]]));
            (new LivePlugin($container))->boot();
            $ask = static fn (): int => $container->get(LiveAssetsController::class)->component(new ServerRequest('GET', '/live/components/' . $name))->getStatusCode();
            if ($components === []) {
                self::assertSame(404, $ask(), 'control: nothing declares it yet');
                $container->get(ScreenPreviewRegistry::class)->register('tally', static function (PreviewEnvironment $env): void {
                    $env->components->register('tally', new PreviewOnly());
                });
            }
            self::assertSame(200, $ask(), $case);
            array_map(unlink(...), glob($root . '/*') ?: []);
            rmdir($root);
        }
    }

    /** A preview's component may exist nowhere else; asking for its contract mounts nothing. */
    public function testAPreviewsContractIsReadWithoutBuildingAPreview(): void
    {
        $previews = new ScreenPreviewRegistry();
        $previews->register('tally', static function (PreviewEnvironment $env): void {
            $env->components->register('tally', new PreviewOnly());
        });
        $previews->register('lost', static function (PreviewEnvironment $env): void {
        });
        $previews->register('costly', static fn (PreviewEnvironment $env) => throw new \LogicException('nobody asked for this one'));

        self::assertSame(['tally'], array_map(static fn (ComponentContract $contract): string => $contract->name, [...$previews->contracts('tally')]));
        self::assertSame([], [...$previews->contracts('lost')], 'a factory that registers nothing under its name');
        self::assertSame([], [...$previews->contracts('unknown')]);
    }

    /** @param list<ComponentContract> ...$wires */
    private function files(array ...$wires): ComponentFiles
    {
        return new ComponentFiles(new ComponentAssetOrchestrator(), ...array_map(static fn (array $wire): \Closure => static fn (): array => $wire, $wires));
    }

    private function contract(string $name, string $css, string $js = ''): ComponentContract
    {
        $write = function (string $body, string $extension): string {
            $this->paths[] = $path = sys_get_temp_dir() . '/component-files-' . bin2hex(random_bytes(6)) . '.' . $extension;
            file_put_contents($path, $body);

            return $path;
        };

        return new ComponentContract($name, '1', presentation: new ComponentPresentation(styles: $write($css, 'css'), script: $js === '' ? null : $write($js, 'js')));
    }
}

final class PreviewOnly implements ComponentDefinitionInterface
{
    public static function contract(): ComponentContract
    {
        return new ComponentContract('tally', '1', presentation: new ComponentPresentation(styles: \dirname(__DIR__, 2) . '/resources/web/live-page.css'));
    }

    public function mount(array $props, ComponentContext $context): StateSnapshot
    {
        throw new \LogicException('reading a contract mounts nothing');
    }

    public function handle(InteractionRequest $request): InteractionResult
    {
        throw new \LogicException('reading a contract runs nothing');
    }
}
