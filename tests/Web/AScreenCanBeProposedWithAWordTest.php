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

use Milpa\AppRuntime\Agent\ScreenDraftObservation;
use Milpa\AppRuntime\Web\ComponentWords;
use Milpa\AppRuntime\Web\PreviewEnvironment;
use Milpa\AppRuntime\Web\ScreenCompiler;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\AppRuntime\Web\ScreenPreviewRegistry;
use Milpa\Attributes\PluginMetadata;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Contracts\Component\ComponentRegistryInterface;
use Milpa\Live\Contracts\Rendering\ComponentRendererInterface;
use Milpa\Live\Contracts\Transport\StateTransferCodecInterface;
use Milpa\Live\Rendering\ComponentRendererRegistry;
use Milpa\Live\Transport\XhtmlStateTransferCodec;
use Milpa\Live\ValueObjects\ComponentContext;
use Milpa\Live\ValueObjects\ComponentContract;
use Milpa\Live\ValueObjects\InteractionRequest;
use Milpa\Live\ValueObjects\InteractionResult;
use Milpa\Live\ValueObjects\RenderRequest;
use Milpa\Live\ValueObjects\RenderResult;
use Milpa\Live\ValueObjects\RenderTarget;
use Milpa\Live\ValueObjects\StateSnapshot;
use Milpa\ToolRuntime\ToolResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A SCREEN CAN BE PROPOSED WITH A WORD OF THE HOUSE.
 *
 * `screen:types` offers the words of a house and `screen:draft` sends the caller there for its `type`, but it compared
 * the word itself with the types that have a preview: every word answered `preview_not_configured`, whatever it was
 * made of. A draft now proposes the tree a word stands for and remembers the word, so what is activated keeps
 * following it, and what is restored is the screen that was there: its word, its data and its route.
 *
 * @guards draft → review → preview → promote → rollback with a word, and that the preview shows each reader what the
 *         page will show them
 *
 * @refuses a word this house does not have, inputs it does not take, a name that is taken, and a word with any part —
 *          also one only some readers see — whose component has no preview
 */
final class AScreenCanBeProposedWithAWordTest extends TestCase
{
    use AHouseThatKnowsWords;

    private const REVIEWER = ['milpa:component:screen-review:*'];

    public function testAWordIsDraftedReviewedPreviewedPromotedAndRestored(): void
    {
        $this->learnClaim();
        $this->done('screen:declare', ['name' => 'claim-42', 'type' => 'claim', 'props' => ['title' => 'As it was'], 'route' => '/claims/42']);
        $before = $this->stored();

        $draft = $this->done('screen:draft', ['name' => 'claim-42', 'type' => 'claim', 'props' => ['title' => 'As proposed', 'open' => false]])['result'];

        self::assertSame($before, $this->stored(), 'a proposal changes nothing');
        self::assertSame('stack', $draft['definition']['type']);
        self::assertSame(['name' => 'claim', 'version' => 1, 'inputs' => ['title' => 'As proposed', 'open' => false]], $draft['definition']['word']);
        self::assertSame($before['claim-42']['word'], $draft['before']['word']);
        self::assertSame($draft['before'], $this->done('screen:review', [])['result']['screens'][0]['definition']);
        $review = $this->done('screen:review', ['revision' => $draft['id']])['result'];
        self::assertSame([true, false], [$review['fresh'], $review['restorable']]);
        self::assertStringContainsString($draft['id'], $this->page($draft['reviewAt'], self::REVIEWER));

        $preview = $this->page($draft['previewAt'], self::REVIEWER);
        self::assertStringContainsString('As proposed', $preview);
        self::assertStringNotContainsString('Still open', $preview);
        self::assertStringContainsString('As it was', $this->page('/claims/42'));

        self::assertSame('promotion', $this->done('screen:promote', ['revision' => $draft['id']])['result']['action']);
        self::assertStringContainsString('As proposed', $this->page('/claims/42'));
        self::assertSame($draft['definition']['word'], $this->stored()['claim-42']['word'], 'what is active still follows its word');
        self::assertTrue($this->done('screen:review', ['revision' => $draft['id']])['result']['restorable']);

        self::assertSame('rollback', $this->done('screen:rollback', ['revision' => $draft['id']])['result']['action']);
        self::assertEquals($before, $this->stored(), 'its word, its inputs and its route are back');
        self::assertStringContainsString('As it was', $this->page('/claims/42'));
    }

    public function testThePreviewShowsEachReaderWhatThePageWillShowThem(): void
    {
        $this->learnClaim();
        $draft = $this->done('screen:draft', ['name' => 'claim-42', 'type' => 'claim', 'props' => ['title' => 'Claim 42']])['result'];
        $auditor = [...self::REVIEWER, 'claims:audit'];

        $seen = [];
        foreach (['preview' => $draft['previewAt'], 'page' => '/live/page?component=claim-42'] as $where => $path) {
            $seen[$where] = [str_contains($this->page($path, self::REVIEWER), 'Audit trail'), str_contains($this->page($path, $auditor), 'Audit trail')];
            $where === 'page' ?: $this->done('screen:promote', ['revision' => $draft['id']]);
        }

        self::assertSame(['preview' => [false, true], 'page' => [false, true]], $seen);
        self::assertSame(401, $this->get($draft['previewAt'])->getStatusCode());
        self::assertSame(403, $this->get($draft['previewAt'], ['claims:audit'])->getStatusCode());
    }

    public function testAPartOnlyTheReaderSeesCanBeUsedInThePreview(): void
    {
        $this->plugins[] = PreviewsATally::class;
        $this->learnWithATally(['visibleWhen' => ['hasScope' => 'tally:see']]);
        $draft = $this->done('screen:draft', ['name' => 'counted', 'type' => 'counted', 'props' => ['title' => 'Votes']])['result'];
        $scopes = [...self::REVIEWER, 'tally:see', 'milpa:component:tally:*'];
        $html = $this->page($draft['previewAt'], $scopes);
        self::assertSame(1, preg_match('#id="milpa-live-boot"[^>]*>(.*?)</script>#s', $html, $boot));
        self::assertSame(1, preg_match('#data-tally data-milpa-state="[^"]*">(.*?)</script>#s', $html, $state), $html);
        $act = json_decode($boot[1], true) + ['state' => $state[1], 'action' => 'increment', 'payload' => []];

        $answered = $this->get($draft['previewAt'], $scopes, $act);

        self::assertSame(200, $answered->getStatusCode(), (string) $answered->getBody());
        self::assertSame(1, json_decode((string) $answered->getBody(), true)['data']['count']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function whatCannotBeProposed(): iterable
    {
        yield 'a word nobody taught' => [['type' => 'nobody', 'props' => []], 'unknown component type: nobody'];
        yield 'an input it does not take' => [['type' => 'pill', 'props' => ['label' => 'A', 'colour' => 'red']], 'colour'];
        yield 'without an input it needs' => [['type' => 'pill', 'props' => []], 'label'];
        yield 'an input of another type' => [['type' => 'pill', 'props' => ['label' => 7]], 'label'];
        yield 'the name of a component' => [['name' => 'badge', 'type' => 'pill', 'props' => ['label' => 'A']], 'invalid_name'];
        yield 'no name' => [['name' => 'Not a name', 'type' => 'pill', 'props' => ['label' => 'A']], 'invalid_name'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('whatCannotBeProposed')]
    public function testWhatCannotBeProposedIsRefusedAndLeavesNothing(array $input, string $why): void
    {
        $this->learnPill();

        $refused = $this->call('screen:draft', $input + ['name' => 'state']);

        self::assertFalse($refused['ok'], (string) json_encode($refused));
        self::assertStringContainsString($why, $refused['error']);
        self::assertSame([], $this->done('screen:review', [])['result']['drafts']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function partsWithoutAPreview(): iterable
    {
        yield 'seen by everyone' => [[]];
        yield 'seen by who holds a scope' => [['visibleWhen' => ['hasScope' => 'tally:see']]];
    }

    /** @param array<string, mixed> $when */
    #[DataProvider('partsWithoutAPreview')]
    public function testAWordWithAPartThatHasNoPreviewIsRefused(array $when): void
    {
        $this->plugins[] = HasATally::class;
        $this->learnWithATally($when);
        $counted = ['name' => 'counted', 'type' => 'counted', 'props' => ['title' => 'Votes']];

        self::assertSame(['ok' => false, 'error' => 'preview_not_configured'], $this->call('screen:draft', $counted));
        self::assertSame([], $this->done('screen:review', [])['result']['drafts']);

        $this->plugins = [$this->plugins[0], PreviewsATally::class];
        $this->done('screen:draft', $counted);
    }

    public function testAPartThisScreenNeverShowsDoesNotNeedAPreview(): void
    {
        $this->plugins[] = HasATally::class;
        $this->learnWithATally(['visibleWhen' => ['eq' => [['var' => 'title'], 'never']]]);

        $draft = $this->done('screen:draft', ['name' => 'counted', 'type' => 'counted', 'props' => ['title' => 'Votes']])['result'];

        self::assertStringContainsString('Votes', $this->page($draft['previewAt'], [...self::REVIEWER, '*']));
    }

    public function testAWordTaughtAgainLeavesItsDraftsBehind(): void
    {
        $this->learnPill();
        $input = ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready']];
        $first = $this->done('screen:draft', $input)['result'];
        $second = $this->done('screen:draft', $input)['result'];
        $this->done('screen:promote', ['revision' => $second['id']]);
        $active = $this->stored();

        $this->learnPill('danger');

        self::assertSame(409, $this->get($first['previewAt'], self::REVIEWER)->getStatusCode());
        self::assertSame(['ok' => false, 'error' => 'build_changed'], $this->call('screen:promote', ['revision' => $first['id']]));
        self::assertSame(['ok' => false, 'error' => 'build_changed'], $this->call('screen:rollback', ['revision' => $second['id']]));
        self::assertSame($active, $this->stored());
        self::assertSame(2, $this->done('screen:draft', $input)['result']['definition']['word']['version']);
    }

    public function testAScreenOfAWordIsRestoredWithItsWordAfterAnotherTypeReplacedIt(): void
    {
        $this->learnListing();
        $this->done('screen:declare', ['name' => 'orders', 'type' => 'listing', 'props' => ['caption' => 'Orders'], 'route' => '/orders',
            'columns' => [['key' => 'code', 'label' => 'Code']], 'rows' => [['code' => 'ORD-7']]]);
        $before = $this->stored();
        $draft = $this->done('screen:draft', ['name' => 'orders', 'type' => 'callout', 'props' => ['title' => 'Closed', 'body' => 'Back tomorrow']])['result'];
        self::assertArrayNotHasKey('word', $draft['definition'], 'a component is proposed as it always was');

        $this->done('screen:promote', ['revision' => $draft['id']]);
        self::assertStringContainsString('Back tomorrow', $this->page('/orders'));
        self::assertArrayNotHasKey('word', $this->stored()['orders']);

        $this->done('screen:rollback', ['revision' => $draft['id']]);
        self::assertEquals($before, $this->stored());
        self::assertStringContainsString('ORD-7', $this->page('/orders'));
    }

    public function testAScreenDeclaredAgainWithAnotherVersionOfItsWordIsAnotherBase(): void
    {
        $this->learnPill();
        $screen = ['name' => 'state', 'type' => 'badge', 'props' => ['label' => 'Ready', 'tone' => 'accent']];
        $this->done('screen:declare', $screen);
        $draft = $this->done('screen:draft', ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Done']])['result'];

        // The same tree, but now it is a word's.
        $this->done('screen:declare', ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready']]);

        self::assertFalse($this->done('screen:review', ['revision' => $draft['id']])['result']['fresh']);
        self::assertSame(['ok' => false, 'error' => 'base_changed'], $this->call('screen:promote', ['revision' => $draft['id']]));
    }

    public function testADraftWrittenBeforeWordsWereKeptStillWorks(): void
    {
        $this->done('screen:declare', ['name' => 'state', 'type' => 'badge', 'props' => ['label' => 'Ready'], 'route' => '/state']);
        $before = $this->stored();
        $record = ['kind' => 'draft', 'name' => 'state', 'before' => ['type' => 'badge', 'props' => ['label' => 'Ready', 'name' => 'state']],
            'definition' => ['type' => 'badge', 'props' => ['label' => 'Done', 'name' => 'state']],
            'build' => (new \Milpa\AppRuntime\Web\ScreenBuild($this->house))->fingerprint(), 'createdAt' => '2026-01-01T00:00:00+00:00', 'nonce' => str_repeat('a', 24)];
        $id = $this->write($record);

        self::assertSame($record + ['id' => $id], $this->done('screen:review', [])['result']['drafts'][0]);
        self::assertStringContainsString('Done', $this->page('/live/preview?revision=' . $id, self::REVIEWER));
        $this->done('screen:promote', ['revision' => $id]);
        self::assertStringContainsString('Done', $this->page('/state'));
        $this->done('screen:rollback', ['revision' => $id]);
        self::assertEquals($before, $this->stored());
    }

    /** @return iterable<string, array{mixed}> */
    public static function whatIsNotAWord(): iterable
    {
        yield 'nothing' => [null];
        yield 'a name' => ['pill'];
        yield 'without its version' => [['name' => 'pill', 'inputs' => []]];
        yield 'a version that is not a number' => [['name' => 'pill', 'version' => '1', 'inputs' => []]];
        yield 'without its name' => [['version' => 1, 'inputs' => []]];
        yield 'inputs that are not a map' => [['name' => 'pill', 'version' => 1, 'inputs' => 'label']];
        yield 'something else beside them' => [['name' => 'pill', 'version' => 1, 'inputs' => [], 'route' => '/mine']];
    }

    #[DataProvider('whatIsNotAWord')]
    public function testARevisionThatDoesNotSayItsWordWellIsRefused(mixed $word): void
    {
        $this->learnPill();
        $record = $this->done('screen:draft', ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready']])['result'];
        unset($record['id'], $record['reviewAt'], $record['previewAt']);
        self::assertTrue($this->call('screen:review', ['revision' => $this->write(['nonce' => 'control'] + $record)])['ok']);
        $record['definition']['word'] = $word;

        self::assertSame(['ok' => false, 'error' => 'revision_changed'], $this->call('screen:promote', ['revision' => $this->write($record)]));
        self::assertSame([], $this->stored());
    }

    public function testARevisionForTheNameOfAComponentIsNotActivated(): void
    {
        $this->learnPill();
        $record = $this->done('screen:draft', ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready']])['result'];
        unset($record['id'], $record['reviewAt'], $record['previewAt']);

        self::assertSame(['ok' => false, 'error' => 'invalid_name'], $this->call('screen:promote', ['revision' => $this->write(['name' => 'callout'] + $record)]));
        self::assertSame([], $this->stored());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function wordsThatStandForNothing(): iterable
    {
        yield 'a word this house does not have' => [['name' => 'nobody', 'version' => 1, 'inputs' => []], 'nobody'];
        yield 'a word without what it needs' => [['name' => 'pill', 'version' => 1], 'label'];
    }

    /** @param array<string, mixed> $word */
    #[DataProvider('wordsThatStandForNothing')]
    public function testARevisionWhoseWordStandsForNothingIsNeitherShownNorActivated(array $word, string $why): void
    {
        $this->learnPill();
        $record = $this->done('screen:draft', ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready']])['result'];
        unset($record['id'], $record['reviewAt'], $record['previewAt']);
        $record['definition']['word'] = $word;
        $id = $this->write($record);

        $preview = $this->get('/live/preview?revision=' . $id, self::REVIEWER);
        $promoted = $this->call('screen:promote', ['revision' => $id]);

        self::assertSame(409, $preview->getStatusCode(), (string) $preview->getBody());
        self::assertFalse($promoted['ok']);
        self::assertStringContainsString($why, $promoted['error']);
        self::assertSame([], $this->stored());
    }

    public function testAComponentOfTheHouseWinsOverAWordOfItsName(): void
    {
        $this->done('component:define', ['name' => 'tally', 'summary' => 'Taught before the component existed.', 'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'badge', 'props' => ['label' => '$label']]]);
        self::assertSame('badge', $this->done('screen:draft', ['name' => 'votes', 'type' => 'tally', 'props' => ['label' => 'A']])['result']['definition']['type']);

        $this->plugins[] = PreviewsATally::class;

        self::assertSame(['type' => 'tally', 'props' => ['label' => 'A', 'name' => 'votes']], $this->done('screen:draft', ['name' => 'votes', 'type' => 'tally', 'props' => ['label' => 'A']])['result']['definition']);
    }

    public function testTheReviewPageProposesWithTheWordThatWasWritten(): void
    {
        $this->learnPill();
        $draft = $this->done('screen:draft', ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready']])['result'];

        $html = $this->page($draft['reviewAt'], self::REVIEWER);

        self::assertMatchesRegularExpression('#<input[^>]* name="type" value="pill"#', $html);
        self::assertSame(1, preg_match('#<textarea[^>]* name="props">(.*?)</textarea>#s', $html, $props));
        self::assertSame(['label' => 'Ready'], json_decode(html_entity_decode($props[1], \ENT_QUOTES | \ENT_HTML5), true));
    }

    public function testADraftAnAgentWritesWithAWordIsObservedAsItsWork(): void
    {
        $this->learnPill();
        $drafts = fn (): ScreenDrafts => $this->boot()->container()->get(ScreenDrafts::class);
        $input = ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready']];

        $first = ScreenDraftObservation::prepare($drafts, $input);
        $written = ToolResult::success($this->done('screen:draft', $input));
        self::assertTrue($first->observe($written)->known);
        self::assertCount(1, $first->observe($written)->artifacts);

        $again = ScreenDraftObservation::prepare($drafts, $input);
        self::assertSame([true, []], [($seen = $again->observe(ToolResult::success($this->done('screen:draft', $input))))->known, $seen->artifacts], 'the same proposal is not new work');

        $other = ScreenDraftObservation::prepare($drafts, ['props' => ['label' => 'Not this one']] + $input);
        self::assertFalse($other->observe(ToolResult::success($this->done('screen:draft', $input)))->known, 'a record that is not what was asked for is nobody\'s work');
    }

    public function testNothingIsProposedWithAWordWhereThereAreNoWords(): void
    {
        $this->learnPill();
        $drafts = $this->boot()->container()->get(ScreenDrafts::class);
        self::assertSame(ComponentWords::forRoot($this->house)->compile('pill', ['label' => 'A'])['word'], $drafts->definitionFor('state', 'pill', ['label' => 'A'])['word']);

        $wordless = new ScreenDrafts(new \Milpa\AppRuntime\Web\ScreenStore($this->house . '/config/screens.json'), $this->house . '/var/screen-drafts', new ScreenCompiler(), static fn (): string => 'build');

        self::assertSame(['type' => 'pill', 'props' => ['label' => 'A', 'name' => 'state']], $wordless->definitionFor('state', 'pill', ['label' => 'A']));
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return string the id it is kept under
     */
    private function write(array $record): string
    {
        $id = ScreenDrafts::hash($record);
        is_dir($this->house . '/var/screen-drafts') || mkdir($this->house . '/var/screen-drafts', 0o700, true);
        file_put_contents($this->house . "/var/screen-drafts/{$id}.json", json_encode($record, \JSON_THROW_ON_ERROR));

        return $id;
    }

    /** @param array<string, mixed> $when when its tally is shown */
    private function learnWithATally(array $when): void
    {
        $this->done('component:define', ['name' => 'counted', 'summary' => 'A title and a tally.', 'inputs' => ['title' => ['type' => 'string']],
            'composition' => ['type' => 'stack', 'props' => ['children' => [
                ['type' => 'badge', 'props' => ['label' => '$title']],
                ['type' => 'tally', 'props' => ['label' => 'votes']] + $when,
            ]]]]);
    }
}

/** A component of the house, not of the library: it counts. */
final class Tally implements ComponentDefinitionInterface
{
    public static function contract(): ComponentContract
    {
        return new ComponentContract('tally', '1', propsSchema: ['label' => 'string', 'name' => 'string'], actions: ['increment' => []]);
    }

    public function mount(array $props, ComponentContext $context): StateSnapshot
    {
        return new StateSnapshot($context->componentId, 'tally', '1', ['count' => 0], ['principal' => $context->principal, 'route' => $context->route]);
    }

    public function handle(InteractionRequest $request): InteractionResult
    {
        $state = $request->state;

        return new InteractionResult(new StateSnapshot($state->componentId, $state->componentName, $state->version, ['count' => $state->data['count'] + 1], $state->meta));
    }
}

/** Writes the count and the state it is signed with. */
final readonly class TallyRenderer implements ComponentRendererInterface
{
    public function __construct(private StateTransferCodecInterface $codec)
    {
    }

    public function supportsTarget(RenderTarget $target): bool
    {
        return $target === RenderTarget::HTML;
    }

    public function render(ComponentDefinitionInterface $component, RenderRequest $request): RenderResult
    {
        $state = $request->state ?? $component->mount($request->props, $request->context);

        return new RenderResult('<b>' . $state->data['count'] . '</b><script type="application/milpa+xhtml" data-tally data-milpa-state="' . $state->componentId . '">' . $this->codec->encodeState($state) . '</script>', state: $state);
    }
}

/** Gives the house its tally, and no preview of it. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'HasATally', type: 'Service')]
class HasATally implements PluginInterface
{
    public function __construct(protected readonly DIContainerInterface $container)
    {
    }

    public function boot(): void
    {
        $this->container->get(ComponentRegistryInterface::class)->register('tally', new Tally());
        $this->container->get(ComponentRendererRegistry::class)->registerFor('tally', new TallyRenderer(new XhtmlStateTransferCodec()));
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }
}

/** The same tally, with a preview. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'PreviewsATally', type: 'Service')]
final class PreviewsATally extends HasATally
{
    public function boot(): void
    {
        parent::boot();
        $this->container->get(ScreenPreviewRegistry::class)->register('tally', static function (PreviewEnvironment $env): void {
            $env->components->register('tally', new Tally());
            $env->renderers->registerFor('tally', new TallyRenderer($env->codec));
        });
    }
}
