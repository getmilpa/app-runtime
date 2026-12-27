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

use Milpa\AppRuntime\Web\DeclaredScreensPageProvider;
use Milpa\AppRuntime\Web\LivePageProvider;
use Milpa\AppRuntime\Web\ScreenBuild;
use Milpa\AppRuntime\Web\ScreenCompiler;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\AppRuntime\Web\ScreenStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ONE TREE, WHICHEVER DOOR IT CAME THROUGH (greenhouse decisions/0675, control 1).
 *
 * A screen is declared, drafted, previewed, promoted and served. Each of those doors compiled what it was given in its
 * own way, so a tree one of them took was a 422 behind another. The same corpus goes through the five, each asked as it
 * is asked in production: the operations by their handlers, the preview and the page by HTTP, every one with a kernel of
 * its own.
 *
 * @guards one digest of the compiled tree in the five doors, or one refusal: the same path and the same reason
 *
 * @refuses a door that answers another thing, which the control names
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(ScreenCompiler::class)]
final class FiveDoorsCompileOneTreeTest extends TestCase
{
    use AHouseThatKnowsWords;

    private const DOORS = ['declare', 'draft', 'preview', 'promote', 'page'];

    private const REVIEWER = ['milpa:component:screen-review:*'];

    /** @return iterable<string, array{string, array<string, mixed>, list<string>}> a type, its props and what its reader sees */
    public static function screens(): iterable
    {
        $claim = ['type' => 'claim', 'props' => ['title' => 'Claim 42']];
        $state = ['source' => ['reading' => 'state-now', 'arguments' => []]];
        yield 'a component' => ['stack', ['children' => [['type' => 'badge', 'props' => ['label' => 'Fixed']]]], ['Fixed']];
        yield 'a word' => ['claim', $claim['props'], ['Claim 42', 'Still open']];
        yield 'a word in a literal tree' => ['stack', ['children' => [['type' => 'badge', 'props' => ['label' => 'Fixed']], ['type' => 'stack', 'props' => ['children' => [$claim]]]]], ['Fixed', 'Claim 42', 'Still open']];
        yield 'a word in a literal tree, with its own data' => ['stack', ['children' => [['type' => 'listing', 'props' => ['caption' => 'Orders', 'columns' => [['key' => 'code', 'label' => 'Code']], 'rows' => [['code' => 'ORD-7']]]]]], ['Orders', 'ORD-7']];
        yield 'a word filled by a reading' => ['notice', $state, []];
        yield 'a word filled by a reading, in a literal tree' => ['stack', ['children' => [['type' => 'badge', 'props' => ['label' => 'Fixed']], ['type' => 'notice', 'props' => $state]]], ['Fixed']];
        yield 'a component filled by a reading' => ['badge', $state, []];
    }

    /**
     * @param array<string, mixed> $props
     * @param list<string>         $seen
     */
    #[DataProvider('screens')]
    public function testTheFiveDoorsCompileTheSameTree(string $type, array $props, array $seen): void
    {
        $this->learn();

        $answers = $this->askedOfEveryDoor($type, $props);

        self::assertSame([], self::disagreeing($answers), (string) json_encode($answers));
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $answers['page']['digest'] ?? '', (string) json_encode($answers['page']));
        self::assertSame(self::shown($this->page('/live/page?component=home', self::REVIEWER)) === self::shown($this->previewed), $seen !== [] && !str_contains((string) json_encode($props), 'state-now'), 'what is previewed is what is served, save for what is read');
        foreach ($seen as $text) {
            self::assertStringContainsString($text, $this->previewed);
            self::assertStringContainsString($text, $this->page('/live/page?component=home'));
        }
    }

    /** What a reading reads is of the page: no other door opens it. */
    public function testOnlyThePageReads(): void
    {
        $this->learn();
        file_put_contents($this->house . '/reads', '');

        foreach (['notice', 'badge'] as $type) {
            $draft = $this->done('screen:draft', ['name' => 'home', 'type' => $type, 'props' => ['source' => ['reading' => 'state-now', 'arguments' => []]]])['result'];
            self::assertStringNotContainsString('read just now', $this->page($draft['previewAt'], self::REVIEWER));
            $this->done('screen:promote', ['revision' => $draft['id']]);
            self::assertSame('', file_get_contents($this->house . '/reads'), $type);

            self::assertStringContainsString('read just now', $this->page('/live/page?component=home'));
            self::assertSame('.', file_get_contents($this->house . '/reads'));
            file_put_contents($this->house . '/reads', '');
        }
    }

    /**
     * What an author writes wrong, and the same mistake as it would be found on disk — the only way it reaches a door that
     * takes no tree.
     *
     * @return iterable<string, array{array{type: string, props: array<string, mixed>}, array<string, mixed>, string, string}>
     */
    public static function mistakes(): iterable
    {
        $fixed = ['type' => 'badge', 'props' => ['label' => 'Fixed']];
        $broken = static fn (array $inputs): array => ['type' => 'badge', 'props' => ['label' => 'Ready', 'tone' => 'accent'], 'word' => ['name' => 'pill', 'version' => 1, 'inputs' => $inputs]];
        $tree = static fn (array $part): array => ['type' => 'stack', 'props' => ['children' => [$fixed, $part]]];
        yield 'a word without what it needs' => [['type' => 'pill', 'props' => []], $broken([]), 'props.label', '«pill» needs «label» (string)'];
        yield 'a part that is a word without what it needs' => [$tree(['type' => 'pill', 'props' => []]), $tree($broken([])), 'props.children.1.props.label', '«pill» needs «label» (string)'];
        yield 'a part that is a word given another type' => [$tree(['type' => 'pill', 'props' => ['label' => 7]]), $tree($broken(['label' => 7])), 'props.children.1.props.label', '«label» must be string'];
        yield 'a part that is a word given what it does not take' => [$tree(['type' => 'pill', 'props' => ['label' => 'A', 'colour' => 'red']]), $tree($broken(['label' => 'A', 'colour' => 'red'])), 'props.children.1.props.colour', '«pill» has no input «colour»; its inputs are: label'];
        yield 'a part of a type nobody has' => [$tree(['type' => 'nobody', 'props' => []]), $tree(['type' => 'nobody', 'props' => []]), 'props.children.1.type', 'unknown component type: nobody'];
        yield 'a part that reads what nobody lends' => [$tree(['type' => 'notice', 'props' => ['source' => ['reading' => 'nothing', 'arguments' => []]]]),
            $tree(['type' => 'callout', 'props' => ['title' => 'State', 'body' => '', 'source' => ['reading' => 'nothing', 'arguments' => [], 'word' => ['name' => 'notice', 'version' => 1, 'inputs' => []]]], 'word' => ['name' => 'notice', 'version' => 1, 'inputs' => ['label' => '']]]),
            'props.children.1.props.source.reading', 'this house lends no reading named «nothing»; discover them with screen:readings'];
    }

    /**
     * @param array{type: string, props: array<string, mixed>} $written
     * @param array<string, mixed>                             $onDisk
     */
    #[DataProvider('mistakes')]
    public function testTheFiveDoorsRefuseWithTheSamePathAndReason(array $written, array $onDisk, string $path, string $reason): void
    {
        $this->learn();

        $answers = $this->askedOfEveryDoor($written['type'], $written['props'], $onDisk);

        self::assertSame(array_fill_keys(self::DOORS, ['path' => $path, 'reason' => $reason]), $answers);
        self::assertSame([], self::disagreeing($answers));
    }

    /**
     * A part whose component has no preview is compiled alike everywhere. The three doors of a proposal refuse it with one
     * answer, because nobody could review it; a house that serves its own component keeps serving it.
     */
    public function testAPartWithoutAPreviewIsRefusedAlikeByTheDoorsOfAProposal(): void
    {
        $this->learn();
        $props = ['children' => [['type' => 'ticking', 'props' => ['title' => 'Votes']]]];
        $this->done('screen:declare', ['name' => 'home', 'type' => 'stack', 'props' => $props]);

        $answers = $this->askedOfEveryDoor('stack', $props, $this->store()->definition('home'));

        $refused = ['path' => '', 'reason' => 'preview_not_configured'];
        self::assertSame(['draft' => $refused, 'preview' => $refused, 'promote' => $refused], array_intersect_key($answers, array_flip(['draft', 'preview', 'promote'])));
        self::assertSame($answers['declare'], $answers['page']);
        self::assertArrayHasKey('digest', $answers['page']);
    }

    /**
     * What a component needs and nobody gave is refused wherever somebody writes, looks or activates. The page paints
     * what is already kept: a screen that was served before contracts were judged is not taken from whoever opens it.
     */
    public function testAComponentWithoutWhatItNeedsIsRefusedBeforeItIsActive(): void
    {
        $tree = ['type' => 'stack', 'props' => ['children' => [['type' => 'badge', 'props' => []]], 'name' => 'home']];

        $answers = $this->askedOfEveryDoor($tree['type'], $tree['props'], $tree);

        $refused = ['path' => 'props.children.0.props.label', 'reason' => '«badge» needs «label»'];
        self::assertSame(['declare' => $refused, 'draft' => $refused, 'preview' => $refused, 'promote' => $refused, 'page' => $this->digest($tree)], $answers);
    }

    /** @return iterable<string, array{string}> */
    public static function doors(): iterable
    {
        foreach (self::DOORS as $door) {
            yield $door => [$door];
        }
    }

    /** The control: were one door alone to compile another tree, or to say no in other words, it is the one named. */
    #[DataProvider('doors')]
    public function testOneDoorThatAnswersAnotherThingIsNamed(string $door): void
    {
        $this->learn();
        $compiled = $this->askedOfEveryDoor('claim', ['title' => 'Claim 42']);
        $other = $this->askedOfEveryDoor('claim', ['title' => 'Claim 43']);
        self::assertSame([], self::disagreeing($compiled));
        self::assertSame([$door], self::disagreeing([$door => $other[$door]] + $compiled));

        [$written, $onDisk] = iterator_to_array(self::mistakes())['a part that is a word without what it needs'];
        $refused = $this->askedOfEveryDoor($written['type'], $written['props'], $onDisk);
        self::assertSame([$door], self::disagreeing([$door => ['path' => 'props.label'] + $refused[$door]] + $refused));
        self::assertSame([$door], self::disagreeing([$door => $compiled[$door]] + $refused));
    }

    /**
     * @param array<string, array<string, string>> $answers
     *
     * @return list<string> the doors that do not say what most of them say
     */
    private static function disagreeing(array $answers): array
    {
        self::assertEqualsCanonicalizing(self::DOORS, array_keys($answers));
        $said = array_map(static fn (array $answer): string => (string) json_encode($answer), $answers);
        $times = array_count_values($said);
        arsort($times);

        return array_keys(array_filter($said, static fn (string $one): bool => $one !== array_key_first($times)));
    }

    private string $previewed = '';

    /**
     * Ask the five doors for one screen. Without `$onDisk` each door is handed what the one before it produced; with it,
     * the doors that take no tree are handed that definition as if it had been written there.
     *
     * @param array<string, mixed>      $props
     * @param array<string, mixed>|null $onDisk
     *
     * @return array<string, array<string, string>>
     */
    private function askedOfEveryDoor(string $type, array $props, ?array $onDisk = null): array
    {
        $screen = ['name' => 'home', 'type' => $type, 'props' => $props];
        $answers = [];

        $declared = $this->call('screen:declare', $screen);
        $answers['declare'] = $declared['ok'] ? $this->digest($this->store()->definition('home')) : ['path' => $declared['path'], 'reason' => $declared['reason']];

        $drafted = $this->call('screen:draft', $screen);
        $answers['draft'] = $drafted['ok'] ? $this->digest($drafted['result']['definition']) : self::refusal($drafted);

        $revision = $onDisk === null ? $drafted['result']['id'] : $this->write($onDisk);
        $preview = $this->get('/live/preview?revision=' . $revision, self::REVIEWER);
        $this->previewed = (string) $preview->getBody();
        $drafts = $this->boot()->container()->get(ScreenDrafts::class);
        $answers['preview'] = $preview->getStatusCode() === 200 ? $this->digest($drafts->shownTo($drafts->load($revision), [])) : self::refusal(json_decode($this->previewed, true));

        $promoted = $this->call('screen:promote', ['revision' => $revision]);
        $answers['promote'] = $promoted['ok'] ? $this->digest($promoted['result']['after']) : self::refusal($promoted);

        if ($onDisk !== null) {
            is_file($this->house . '/' . ScreenStore::DEFAULT_PATH) || touch($this->house . '/' . ScreenStore::DEFAULT_PATH);
            file_put_contents($this->house . '/' . ScreenStore::DEFAULT_PATH, json_encode(['home' => $onDisk], \JSON_THROW_ON_ERROR));
        }
        $page = $this->get('/live/page?component=home');
        $provider = $this->boot()->container()->get(LivePageProvider::class);
        self::assertInstanceOf(DeclaredScreensPageProvider::class, $provider);
        $answers['page'] = $page->getStatusCode() === 200 ? $this->digest($provider->definitionFor('home', [])) : self::refusal(json_decode((string) $page->getBody(), true));

        return $answers;
    }

    /**
     * @param array<string, mixed>|null $definition
     *
     * @return array{digest: string}
     */
    private function digest(?array $definition): array
    {
        self::assertNotNull($definition);

        return ['digest' => ScreenDrafts::hash($definition)];
    }

    /**
     * @param array<string, mixed> $answer a page gives its reason beside a code; a proposal gives it as its error
     *
     * @return array{path: string, reason: string}
     */
    private static function refusal(array $answer): array
    {
        return ['path' => $answer['path'] ?? '', 'reason' => $answer['reason'] ?? $answer['error']];
    }

    /** What a person sees of a page: its body without the scripts that carry signatures. */
    private static function shown(string $html): string
    {
        self::assertSame(1, preg_match('#<body[^>]*>(.*)</body>#s', $html, $body));

        return trim((string) preg_replace('#<script\b.*?</script>#s', '', $body[1]));
    }

    private function store(): ScreenStore
    {
        return ScreenStore::fromConfig([], $this->house);
    }

    /** @param array<string, mixed> $definition */
    private function write(array $definition): string
    {
        $record = ['kind' => 'draft', 'name' => 'home', 'before' => $this->store()->definition('home'), 'definition' => $definition,
            'build' => (new ScreenBuild($this->house))->fingerprint(), 'createdAt' => '2026-01-01T00:00:00+00:00', 'nonce' => str_repeat('a', 24)];
        $id = ScreenDrafts::hash($record);
        is_dir($this->house . '/var/screen-drafts') || mkdir($this->house . '/var/screen-drafts', 0o700, true);
        file_put_contents($this->house . "/var/screen-drafts/{$id}.json", json_encode($record, \JSON_THROW_ON_ERROR));

        return $id;
    }

    private function learn(): void
    {
        $this->plugins[] = LendsItsStateAndTicks::class;
        file_put_contents($this->house . '/reads', '');
        $this->learnClaim();
        $this->learnListing();
        $this->done('component:define', ['name' => 'notice', 'summary' => 'Something to know.', 'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'callout', 'props' => ['title' => 'State', 'body' => '$label']]]);
        $this->done('component:define', ['name' => 'ticking', 'summary' => 'A title and what ticks.', 'inputs' => ['title' => ['type' => 'string']],
            'composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'badge', 'props' => ['label' => '$title']], ['type' => 'ticker', 'props' => []]]]]]);
    }
}
