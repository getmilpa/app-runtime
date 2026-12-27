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

use Milpa\AppRuntime\Web\HouseReading;
use Milpa\AppRuntime\Web\HouseReadings;
use Milpa\AppRuntime\Web\ReadingAudience;
use Milpa\Attributes\PluginMetadata;
use Milpa\Data\InMemoryRepository;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A SCREEN OF A WORD KEEPS WHAT THE SCREEN SAYS.
 *
 * A word says what a screen looks like. Where it is mounted and the data it is given are the screen's, and they were
 * dropped when the word was compiled: `screen:declare --type=<word> --route=/mine` answered `ok: true` and `/mine`
 * answered 404. The same happened to its `rows` and `columns`, and to the columns of a word bound to an entity, which
 * the page dropped on each request: «served», one public row, and an empty table.
 *
 * @guards the route, columns, rows and source of a screen declared with a word, stored and on its page
 *
 * @refuses rows or columns the word already gives, and a route that is taken or is no route — as for any type
 */
final class AScreenOfAWordKeepsWhatItSaysTest extends TestCase
{
    use AHouseThatKnowsWords;

    public function testAWordDeclaredWithARouteAnswersThere(): void
    {
        $this->learnClaim();
        self::assertSame(404, $this->get('/claims/42')->getStatusCode(), 'control: nothing answers there yet');

        $declared = $this->done('screen:declare', ['name' => 'claim-42', 'type' => 'claim', 'props' => ['title' => 'Claim 42'], 'route' => '/claims/42']);

        self::assertSame('/claims/42', $declared['route']);
        $html = $this->page('/claims/42');
        self::assertStringContainsString('Claim 42', $html);
        self::assertStringNotContainsString('Audit trail', $html);
        self::assertStringContainsString('Audit trail', $this->page('/claims/42', ['claims:audit']), 'still a word: judged for each reader');
        self::assertSame(['name' => 'claim', 'version' => 1, 'inputs' => ['title' => 'Claim 42', 'open' => true]], $this->stored()['claim-42']['word']);
        self::assertSame(['/claims/42', 'claim'], [$this->call('screen:list', [])['screens'][0]['route'], $this->call('screen:list', [])['screens'][0]['word']]);
    }

    public function testAWordTaughtAgainLeavesTheScreenMounted(): void
    {
        $this->learnPill();
        $screen = ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready'], 'route' => '/state'];
        $this->done('screen:declare', $screen);

        $this->learnPill('danger');

        $stale = $this->get('/state');
        self::assertSame(422, $stale->getStatusCode(), 'mounted, and it says why it is not shown: not a 404');
        self::assertStringContainsString('pill', (string) $stale->getBody());
        $this->done('screen:declare', $screen);
        self::assertStringContainsString('Ready', $this->page('/state'));
        self::assertSame([2, '/state'], [$this->stored()['state']['word']['version'], $this->stored()['state']['route']]);
    }

    public function testAWordFilledByAReadingKeepsItsRoute(): void
    {
        $this->plugins[] = LendsAState::class;
        $this->done('component:define', ['name' => 'notice', 'summary' => 'Something to know.', 'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'callout', 'props' => ['title' => 'State', 'body' => '$label']]]);

        $declared = $this->done('screen:declare', ['name' => 'state', 'type' => 'notice', 'source' => ['reading' => 'state', 'arguments' => []], 'route' => '/state']);

        self::assertSame('/state', $declared['route']);
        self::assertStringContainsString('read just now', $this->page('/state'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function routesNobodyMayTake(): iterable
    {
        yield 'no route' => ['state', 'starts with /'];
        yield 'taken' => ['/taken', 'already served by «taken»'];
        yield 'of another screen' => ['/other', '«other» is already mounted'];
    }

    #[DataProvider('routesNobodyMayTake')]
    public function testARouteAWordCannotHaveIsRefused(string $route, string $why): void
    {
        $this->plugins[] = AnswersAtTaken::class;
        $this->learnPill();
        $this->done('screen:declare', ['name' => 'other', 'type' => 'pill', 'props' => ['label' => 'Other'], 'route' => '/other']);

        $refused = $this->call('screen:declare', ['name' => 'state', 'type' => 'pill', 'props' => ['label' => 'Ready'], 'route' => $route]);

        self::assertSame([false, 'route'], [$refused['ok'], $refused['path'] ?? null], (string) json_encode($refused));
        self::assertStringContainsString($why, $refused['reason']);
        self::assertSame(['other'], array_keys($this->stored()));
    }

    public function testTheRowsAndColumnsOfAScreenReachItsPage(): void
    {
        $this->learnListing();

        $this->done('screen:declare', ['name' => 'orders', 'type' => 'listing', 'props' => ['caption' => 'Orders'],
            'columns' => [['key' => 'code', 'label' => 'Order code']], 'rows' => [['code' => 'ORD-7']]]);

        $html = $this->page('/live/page?component=orders');
        self::assertStringContainsString('Order code', $html);
        self::assertStringContainsString('ORD-7', $html);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function columnsOfABoundWord(): iterable
    {
        yield 'the ones it reads' => [[], 'Title'];
        yield 'the ones the caller labelled' => [['columns' => [['key' => 'title', 'label' => 'Headline']]], 'Headline'];
    }

    /** @param array<string, mixed> $columns */
    #[DataProvider('columnsOfABoundWord')]
    public function testAWordBoundToAnEntityShowsItsRows(array $columns, string $label): void
    {
        $this->plugins[] = KeepsNotes::class;
        $this->learnListing();

        $declared = $this->done('screen:declare', ['name' => 'notes', 'type' => 'listing', 'props' => ['caption' => 'Notes'],
            'source' => ['entity' => MountedPost::class, 'columns' => ['title']], 'route' => '/notes'] + $columns);

        self::assertSame(['public' => 1], $declared['rows']);
        $html = $this->page('/notes');
        self::assertStringContainsString('A public note', $html);
        self::assertStringContainsString($label, $html);
        self::assertStringNotContainsString('A private note', $html);
    }

    public function testWhatTheWordAlreadyGivesIsNotGivenTwice(): void
    {
        $this->done('component:define', ['name' => 'fixed', 'summary' => 'A fixed table.', 'inputs' => ['first' => ['type' => 'string']],
            'composition' => ['type' => 'data-table', 'props' => ['columns' => [['key' => 'a', 'label' => 'A']], 'rows' => [['a' => '$first']]]]]);

        foreach (['columns' => [['key' => 'b', 'label' => 'B']], 'rows' => [['a' => 'mine']]] as $key => $value) {
            $refused = $this->call('screen:declare', ['name' => 'table', 'type' => 'fixed', 'props' => ['first' => 'its own'], $key => $value]);
            self::assertSame([false, $key], [$refused['ok'], $refused['path'] ?? null], (string) json_encode($refused));
            self::assertStringContainsString('fixed', $refused['reason']);
        }
        self::assertSame([], $this->stored());
    }

    public function testRowsAndASourceAreStillRefusedTogether(): void
    {
        $this->plugins[] = KeepsNotes::class;
        $this->learnListing();

        $refused = $this->call('screen:declare', ['name' => 'notes', 'type' => 'listing', 'props' => ['caption' => 'Notes'],
            'rows' => [['title' => 'by hand']], 'source' => ['entity' => MountedPost::class, 'columns' => ['title']]]);

        self::assertSame([false, 'rows'], [$refused['ok'], $refused['path'] ?? null]);
    }

    public function testAKeySaidAsNothingIsAKeyNotSaid(): void
    {
        $this->plugins[] = KeepsNotes::class;
        $this->done('component:define', ['name' => 'all-notes', 'summary' => 'Every public note.', 'inputs' => ['caption' => ['type' => 'string']],
            'composition' => ['type' => 'data-table', 'props' => ['caption' => '$caption', 'columns' => [['key' => 'title', 'label' => 'Note']],
                'source' => ['entity' => MountedPost::class, 'columns' => ['title']]]]]);

        $this->done('screen:declare', ['name' => 'notes', 'type' => 'all-notes', 'props' => ['caption' => 'Notes'], 'route' => null, 'columns' => null, 'rows' => null, 'source' => null]);

        self::assertStringContainsString('A public note', $this->page('/live/page?component=notes'), 'the source of the word is not undone by a null');
        self::assertArrayNotHasKey('route', $this->stored()['notes']);
    }
}

/** A plugin that only has to be there. */
abstract class APluginOfTheHouse implements PluginInterface
{
    public function __construct(protected readonly DIContainerInterface $container)
    {
    }

    public function boot(): void
    {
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

/** Lends the reading `state`, which fills a `label` for anyone. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'LendsAState', type: 'Service')]
final class LendsAState extends APluginOfTheHouse implements HouseReading
{
    public function boot(): void
    {
        HouseReadings::in($this->container)->register($this);
    }

    public function name(): string
    {
        return 'state';
    }

    public function summary(): string
    {
        return 'the state of the house';
    }

    public function arguments(): array
    {
        return [];
    }

    public function fills(): array
    {
        return ['label'];
    }

    public function audience(): ReadingAudience
    {
        return ReadingAudience::public();
    }

    public function read(array $arguments): array
    {
        return ['label' => 'read just now'];
    }
}

/** Answers GET /taken. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'AnswersAtTaken', type: 'Service')]
final class AnswersAtTaken extends APluginOfTheHouse implements RouteProviderInterface
{
    /** @return list<Route> */
    public function routes(): array
    {
        return [new Route('/taken', HttpMethod::GET, 'taken', [], new HandlerReference(self::class, 'boot'))];
    }
}

/** Keeps one public note and a private one. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'KeepsNotes', type: 'Service')]
final class KeepsNotes extends APluginOfTheHouse
{
    public function boot(): void
    {
        $notes = new InMemoryRepository(MountedPost::class);
        $notes->save(MountedPost::fromArray(['id' => 1, 'title' => 'A public note', 'body' => '', 'published' => true]));
        $notes->save(MountedPost::fromArray(['id' => 2, 'title' => 'A private note', 'body' => '', 'published' => false]));
        $this->container->registerService(MountedPost::class . 'Repository', $notes);
    }
}
