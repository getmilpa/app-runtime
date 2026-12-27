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

use Milpa\AppRuntime\Support\AppRoot;
use Milpa\AppRuntime\Web\ComponentWords;
use Milpa\AppRuntime\Web\HouseReading;
use Milpa\AppRuntime\Web\HouseReadings;
use Milpa\AppRuntime\Web\ReadingAudience;
use Milpa\AppRuntime\Web\ScreenCompilation;
use Milpa\AppRuntime\Web\ScreenCompiler;
use Milpa\AppRuntime\Web\ScreenTree;
use Milpa\Attributes\PluginMetadata;
use Milpa\Live\Expressions\BoundedPredicate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A WORD IS USED WHERE A COMPONENT IS (greenhouse decisions/0675).
 *
 * `screen:types` offers words beside components, so a tree that names one inside `props.children` is a tree somebody was
 * told to write. It was stored and its page answered 422; then it was refused. Now that one place compiles screens, it is
 * compiled there as anywhere: with its version, its inputs and its data, for whoever reads it.
 *
 * @guards that a word below the root is what it is at the root — in its page, its reader, its data, its version and its
 *         drafts — and that a component still wins over a word of its name
 *
 * @refuses a word somebody wrote as compiled, data given twice, a tree with no end, and a part that nobody could review
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(ScreenCompiler::class)]
#[CoversClass(ScreenCompilation::class)]
#[CoversClass(ScreenTree::class)]
final class AWordInsideALiteralTreeTest extends TestCase
{
    use AHouseThatKnowsWords;

    private const FIXED = ['type' => 'badge', 'props' => ['label' => 'Fixed']];

    private const REVIEWER = ['milpa:component:screen-review:*'];

    public function testItIsServedToEachReaderAsItIsAtTheRoot(): void
    {
        $this->learnClaim();

        $declared = $this->declare(['type' => 'claim', 'props' => ['title' => 'Claim 42']]);

        self::assertTrue($declared['ok'], (string) json_encode($declared));
        self::assertSame('stack', $declared['type']);
        $kept = $this->stored()['home']['props']['children'];
        self::assertSame(self::FIXED, $kept[0]);
        self::assertSame(['stack', ['name' => 'claim', 'version' => 1, 'inputs' => ['title' => 'Claim 42', 'open' => true]]], [$kept[1]['type'], $kept[1]['word']]);
        self::assertStringNotContainsString('Audit trail', $this->page('/live/page?component=home'));
        self::assertStringContainsString('Audit trail', $this->page('/live/page?component=home', ['claims:audit']));
    }

    public function testTaughtAgainItIsNamedWhereItIsAndDeclaredAgainItIsServed(): void
    {
        $this->learnPill();
        $this->declare(['type' => 'pill', 'props' => ['label' => 'Ready']]);

        $taught = $this->done('component:define', ['name' => 'pill', 'summary' => 'A short state.', 'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'badge', 'props' => ['label' => '$label', 'tone' => 'danger']]]);

        self::assertSame(['home'], $taught['usedBy']['screens'], 'whoever teaches it again is told which screens have it');
        $stale = $this->get('/live/page?component=home');
        self::assertSame([422, 'props.children.1.type'], [$stale->getStatusCode(), json_decode((string) $stale->getBody(), true)['path']]);
        self::assertTrue($this->declare(['type' => 'pill', 'props' => ['label' => 'Ready']])['ok']);
        self::assertStringContainsString('Ready', $this->page('/live/page?component=home'));
    }

    public function testAnInputNobodyGaveIsStillNobodysWhenItIsCompiledAgain(): void
    {
        $this->done('component:define', ['name' => 'maybe', 'summary' => 'A title, and perhaps more.', 'inputs' => ['title' => ['type' => 'string'], 'more' => ['type' => 'string', 'required' => false]],
            'composition' => ['type' => 'stack', 'props' => ['children' => [
                ['type' => 'badge', 'props' => ['label' => '$title']],
                ['type' => 'badge', 'visibleWhen' => ['neq' => [['var' => 'more'], null]], 'props' => ['label' => '$more']],
            ]]]]);

        $this->declare(['type' => 'maybe', 'props' => ['title' => 'Only this']]);

        self::assertStringContainsString('Only this', $this->page('/live/page?component=home'));
    }

    public function testItTakesItsOwnRowsAndColumns(): void
    {
        $this->learnListing();
        $data = ['columns' => [['key' => 'code', 'label' => 'Order code']], 'rows' => [['code' => 'ORD-7']]];

        $this->declare(['type' => 'listing', 'props' => ['caption' => 'Orders'] + $data]);

        $html = $this->page('/live/page?component=home');
        foreach (['Orders', 'Order code', 'ORD-7'] as $text) {
            self::assertStringContainsString($text, $html);
        }
    }

    public function testItIsBoundToAnEntityWithTheColumnsItReads(): void
    {
        $this->plugins[] = KeepsNotes::class;
        $this->learnListing();

        $this->declare(['type' => 'listing', 'props' => ['caption' => 'Notes', 'source' => ['entity' => MountedPost::class, 'columns' => ['title']]]]);

        $html = $this->page('/live/page?component=home');
        self::assertStringContainsString('A public note', $html);
        self::assertStringContainsString('Title', $html);
        self::assertStringNotContainsString('A private note', $html);
        $draft = $this->draft(['type' => 'listing', 'props' => ['caption' => 'Notes', 'source' => ['entity' => MountedPost::class, 'columns' => ['title']]]]);
        self::assertStringNotContainsString('A public note', $this->page($draft['previewAt'], self::REVIEWER), 'a preview opens no data');
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refused(): iterable
    {
        $rows = [['a' => 'mine']];
        yield 'columns it already gives' => [['type' => 'fixed', 'props' => ['first' => 'its own', 'columns' => [['key' => 'b', 'label' => 'B']]]], 'props.columns', '«fixed» already gives its own columns'];
        yield 'rows it already gives' => [['type' => 'fixed', 'props' => ['first' => 'its own', 'rows' => $rows]], 'props.rows', '«fixed» already gives its own rows'];
        yield 'rows and a source' => [['type' => 'listing', 'props' => ['caption' => 'Notes', 'rows' => $rows, 'source' => ['entity' => MountedPost::class, 'columns' => ['title']]]],
            'props.rows', 'a bound screen reads its rows from its source; declare either rows or source'];
        yield 'an entity it cannot show' => [['type' => 'pill', 'props' => ['label' => 'A', 'source' => ['entity' => MountedPost::class, 'columns' => ['title']]]],
            'props.source', '«badge» declares no rows prop, so it cannot bind to an entity'];
        yield 'an entity nobody has' => [['type' => 'listing', 'props' => ['caption' => 'Notes', 'source' => ['entity' => 'Nobody', 'columns' => ['title']]]], 'props.source.entity', ''];
        yield 'an input read and given' => [['type' => 'pill', 'props' => ['label' => 'A', 'source' => ['reading' => 'members-only', 'arguments' => []]]],
            'props.label', '«label» is read from «members-only»; declare either the value or its source'];
        yield 'a reading it has no input for' => [['type' => 'listing', 'props' => ['caption' => 'A', 'source' => ['reading' => 'members-only', 'arguments' => []]]],
            'props.source.reading', '«members-only» fills «label», which «listing» has no input for; its inputs are: caption'];
        yield 'a word written as compiled' => [['type' => 'badge', 'props' => ['label' => 'A'], 'word' => ['name' => 'pill', 'version' => 1, 'inputs' => ['label' => 'B']]],
            'word', 'a part names a word as its type, and the house writes which version it was compiled with; it is not written by hand'];
        yield 'a condition that is none' => [['type' => 'pill', 'props' => ['label' => 'A'], 'visibleWhen' => 'claims:audit'], 'visibleWhen', ''];
    }

    /** @param array<string, mixed> $part */
    #[DataProvider('refused')]
    public function testWhatItCannotBeIsRefusedWhereItIsAndNothingIsKept(array $part, string $path, string $reason): void
    {
        $this->plugins = [...$this->plugins, KeepsNotes::class, LendsToMembers::class];
        $this->learnPill();
        $this->learnListing();
        $this->learnFixed();

        $declared = $this->declare($part);
        $drafted = $this->call('screen:draft', ['name' => 'home', 'type' => 'stack', 'props' => ['children' => [self::FIXED, $part]]]);

        self::assertSame(['invalid screen tree', 'props.children.1.' . $path], [$declared['error'] ?? null, $declared['path'] ?? null], (string) json_encode($declared));
        self::assertStringContainsString($reason, $declared['reason']);
        self::assertSame([$declared['path'], $declared['reason']], [$drafted['path'] ?? null, $drafted['error'] ?? null]);
        self::assertSame([], $this->stored());
        self::assertSame([], $this->done('screen:review', [])['result']['drafts']);
    }

    /** The word of a whole screen is written by the house too: one that comes in the call is nobody's. */
    public function testAWordSaidBesideAComponentIsNotKept(): void
    {
        $this->learnPill();

        $this->done('screen:declare', self::FIXED + ['name' => 'home', 'word' => ['name' => 'pill', 'version' => 1, 'inputs' => ['label' => 'Another']]]);

        self::assertArrayNotHasKey('word', $this->stored()['home']);
        self::assertStringContainsString('Fixed', $this->page('/live/page?component=home'));
    }

    public function testPropsAndASourceThatAreNoObjectsAreRefused(): void
    {
        foreach (['props' => ['a', 'list'], 'source' => 'a string'] as $key => $value) {
            $refused = $this->call('screen:declare', [$key => $value, 'name' => 'home', 'type' => 'data-table']);

            self::assertSame(['invalid screen tree', $key], [$refused['error'], $refused['path'] ?? null]);
        }
        self::assertSame([], $this->stored());
    }

    /** A screen whose word is another now can still be proposed again from what it was given. */
    public function testTheReviewOffersWhatWasWrittenOfAWordThatChanged(): void
    {
        $this->learnListing();
        $part = ['type' => 'listing', 'props' => ['caption' => 'Orders', 'rows' => [['code' => 'ORD-7']]]];
        $this->declare($part);
        $this->done('component:define', ['name' => 'listing', 'summary' => 'Another table.', 'inputs' => ['caption' => ['type' => 'string']],
            'composition' => ['type' => 'data-table', 'props' => ['caption' => '$caption', 'columns' => [['key' => 'code', 'label' => 'Code']]]]]);

        self::assertSame($part, $this->form('/live/review')[1]['children'][1]);
    }

    /** Whoever may not read is told so, and not what else is wrong; nothing is read for them. */
    public function testWhatFillsItIsReadForWhoMayReadIt(): void
    {
        $this->plugins[] = LendsToMembers::class;
        file_put_contents($this->house . '/reads', '');
        $this->learnPill();
        $this->declare(['type' => 'pill', 'props' => ['source' => ['reading' => 'members-only', 'arguments' => []]]]);
        self::assertSame('', file_get_contents($this->house . '/reads'), 'declaring reads nothing');

        self::assertSame(401, $this->get('/live/page?component=home')->getStatusCode());
        self::assertSame('', file_get_contents($this->house . '/reads'));
        self::assertStringContainsString('for members', $this->page('/live/page?component=home', []));
        self::assertSame('.', file_get_contents($this->house . '/reads'));

        $this->learnPill('danger');
        self::assertSame(401, $this->get('/live/page?component=home')->getStatusCode(), 'nor that the word is another now');
        self::assertSame(422, $this->get('/live/page?component=home', [])->getStatusCode());
    }

    public function testAComponentWinsOverAWordOfItsName(): void
    {
        $this->learnPill();
        $file = $this->house . '/' . ComponentWords::PATH;
        file_put_contents($file, str_replace('"pill"', '"badge"', (string) file_get_contents($file)));

        $this->declare(self::FIXED);

        self::assertArrayHasKey('badge', json_decode((string) file_get_contents($file), true), 'the word took the name of the component');
        self::assertSame([self::FIXED, self::FIXED], $this->stored()['home']['props']['children']);
    }

    /** A tree is spent from one budget, whatever part of it words expand. */
    public function testAllItsWordsAreSpentFromOneBudget(): void
    {
        $this->done('component:define', ['name' => 'wide', 'summary' => 'Many badges.', 'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'stack', 'props' => ['children' => array_fill(0, 300, ['type' => 'badge', 'props' => ['label' => '$label']])]]]);
        $wide = ['type' => 'wide', 'props' => ['label' => 'A']];

        self::assertTrue($this->declare($wide)['ok'], 'control: one fits');
        $before = $this->stored();
        $refused = $this->declare(...array_fill(0, 9, $wide));

        self::assertSame([false, 'invalid screen tree'], [$refused['ok'], $refused['error'] ?? null], (string) json_encode($refused));
        self::assertStringStartsWith('props.children.', $refused['path']);
        self::assertSame($before, $this->stored());
    }

    /** What is declared is never too deep for its page. */
    public function testATreeIsAsDeepAsItsPageCanPaint(): void
    {
        $this->learnPill();
        $part = ['type' => 'pill', 'props' => ['label' => 'At the bottom']];
        $served = 0;
        while ($this->declare($part)['ok']) {
            self::assertStringContainsString('At the bottom', $this->page('/live/page?component=home'));
            self::assertLessThan(20, ++$served);
            $part = ['type' => 'stack', 'props' => ['children' => [$part]]];
        }

        self::assertGreaterThan(10, $served);
        $refused = $this->declare($part);
        self::assertSame(['invalid screen tree', 'props.children.1.props.children.0.'], [$refused['error'], substr($refused['path'], 0, 34)], (string) json_encode($refused));
    }

    /** `component:define` refuses a cycle. The file of words is a file, and somebody may have written one there. */
    public function testWordsMadeOfEachOtherAreRefused(): void
    {
        $this->learnPill();
        $file = $this->house . '/' . ComponentWords::PATH;
        $words = json_decode((string) file_get_contents($file), true);
        $words['pill']['composition'] = ['type' => 'stack', 'props' => ['children' => [['type' => 'pill', 'props' => ['label' => '$label']]]]];
        file_put_contents($file, json_encode($words));

        $refused = $this->declare(['type' => 'pill', 'props' => ['label' => 'A']]);

        self::assertSame([false, 'props.children.1.type'], [$refused['ok'], $refused['path'] ?? null], (string) json_encode($refused));
        self::assertSame([], $this->stored());
    }

    /**
     * Seen by who holds one scope and not another, a part is seen neither by who holds none nor by who holds all: it was
     * never asked for a preview.
     *
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function conditions(): iterable
    {
        $see = ['hasScope' => 'tally:see'];
        $hide = ['hasScope' => 'tally:hide'];
        yield 'one scope and not another' => [['and' => [$see, ['not' => $hide]]], true];
        yield 'not either of two' => [['not' => ['or' => [$see, $hide]]], true];
        yield 'a scope, or never' => [['or' => [['eq' => [['var' => 'title'], 'never']], $see]], true];
        yield 'a scope, and never' => [['and' => [$see, ['eq' => [['var' => 'title'], 'never']]]], false];
        yield 'not a scope or always' => [['not' => ['or' => [$see, ['eq' => [['var' => 'title'], 'Votes']]]]], false];
    }

    /** @param array<string, mixed> $when */
    #[DataProvider('conditions')]
    public function testAPartSomeReaderCouldSeeNeedsAPreview(array $when, bool $couldBeSeen): void
    {
        $this->plugins[] = LendsItsStateAndTicks::class;
        $this->done('component:define', ['name' => 'counted', 'summary' => 'A title and what ticks.', 'inputs' => ['title' => ['type' => 'string']],
            'composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'badge', 'props' => ['label' => '$title']], ['type' => 'ticker', 'visibleWhen' => $when, 'props' => []]]]]]);
        self::assertSame($couldBeSeen, ScreenTree::someReaderSees($when, ['title' => 'Votes']));
        $seen = array_filter([[], ['tally:see'], ['tally:hide'], ['tally:see', 'tally:hide']], static fn (array $scopes): bool => BoundedPredicate::evaluate($when, ['title' => 'Votes'], $scopes));
        self::assertSame($couldBeSeen, $seen !== [], 'and it is what each reader sees');

        $drafted = $this->call('screen:draft', ['name' => 'home', 'type' => 'stack', 'props' => ['children' => [['type' => 'counted', 'props' => ['title' => 'Votes']]]]]);

        self::assertSame($couldBeSeen ? ['ok' => false, 'error' => 'preview_not_configured'] : true, $couldBeSeen ? $drafted : $drafted['ok']);
    }

    public function testItIsProposedReviewedAsItWasWrittenPromotedAndRestored(): void
    {
        $this->learnClaim();
        $this->learnListing();
        $this->declare(['type' => 'claim', 'props' => ['title' => 'As it was']]);
        $before = $this->stored();
        $written = ['type' => 'listing', 'props' => ['caption' => 'As proposed', 'columns' => [['key' => 'code', 'label' => 'Code']], 'rows' => [['code' => 'ORD-7']]]];

        $draft = $this->draft($written);

        self::assertSame($before, $this->stored());
        self::assertStringContainsString('ORD-7', $this->page($draft['previewAt'], self::REVIEWER));
        self::assertSame(['stack', ['children' => [self::FIXED, $written], 'name' => 'home']], $this->form($draft['reviewAt']));
        self::assertSame(['stack', ['children' => [self::FIXED, ['type' => 'claim', 'props' => ['title' => 'As it was', 'open' => true]]], 'name' => 'home']], $this->form('/live/review'));

        $this->done('screen:promote', ['revision' => $draft['id']]);
        self::assertStringContainsString('ORD-7', $this->page('/live/page?component=home'));
        $this->done('screen:rollback', ['revision' => $draft['id']]);
        self::assertEquals($before, $this->stored());
        self::assertStringContainsString('Audit trail', $this->page('/live/page?component=home', ['claims:audit']));
    }

    /** What the review form writes is what the same door takes: proposing it again gives the same tree. */
    public function testWhatTheReviewWritesIsTakenAgain(): void
    {
        $this->plugins[] = LendsToMembers::class;
        $this->learnPill();
        $this->learnFixed();
        foreach ([['type' => 'pill', 'props' => ['source' => ['reading' => 'members-only', 'arguments' => []]]], ['type' => 'fixed', 'props' => ['first' => 'its own']]] as $part) {
            $draft = $this->draft($part);

            [$type, $props] = $this->form($draft['reviewAt']);
            self::assertSame($part, $props['children'][1]);
            $again = $this->done('screen:draft', ['name' => 'home', 'type' => $type, 'props' => $props])['result'];

            self::assertSame($draft['definition'], $again['definition']);
        }
    }

    /** A revision is only what its words say: a tree that says another thing is not shown as the word it names. */
    public function testARevisionWhoseTreeIsNotTheOneOfItsWordIsNotActivated(): void
    {
        $this->learnPill();
        $compiler = new ScreenCompiler(words: ComponentWords::forRoot($this->house));
        $definition = $compiler->compile('home', 'stack', ['children' => [['type' => 'pill', 'props' => ['label' => 'Ready']]]])['definition'];
        $compiler->admit('home', $definition);

        $definition['props']['children'][0]['props']['label'] = 'Another';

        $this->expectExceptionMessage('revision_changed');
        $compiler->admit('home', $definition);
    }

    /** What a house without words, or an entry of the first versions, keeps is served as it says. */
    public function testWhatCannotBeCompiledAgainIsWhatItSays(): void
    {
        $this->learnPill();
        $old = ['type' => 'stack', 'props' => ['children' => [['type' => 'badge', 'props' => ['label' => 'Ready'], 'word' => ['name' => 'pill', 'version' => 7]]]]];
        $gone = ['type' => 'badge', 'props' => ['label' => 'Ready'], 'word' => ['name' => 'gone', 'version' => 1, 'inputs' => []]];

        self::assertSame($old, (new ScreenCompiler(words: ComponentWords::forRoot($this->house)))->forReader($old, []));
        self::assertSame($gone, (new ScreenCompiler())->forReader($gone, []));
    }

    /** `fixed`: a table that brings its own columns and rows. */
    private function learnFixed(): void
    {
        $this->done('component:define', ['name' => 'fixed', 'summary' => 'A fixed table.', 'inputs' => ['first' => ['type' => 'string']],
            'composition' => ['type' => 'data-table', 'props' => ['columns' => [['key' => 'a', 'label' => 'A']], 'rows' => [['a' => '$first']]]]]);
    }

    /**
     * @param array<string, mixed> ...$parts
     *
     * @return array<string, mixed>
     */
    private function declare(array ...$parts): array
    {
        return $this->call('screen:declare', ['name' => 'home', 'type' => 'stack', 'props' => ['children' => [self::FIXED, ...array_values($parts)]]]);
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    private function draft(array $part): array
    {
        return $this->done('screen:draft', ['name' => 'home', 'type' => 'stack', 'props' => ['children' => [self::FIXED, $part]]])['result'];
    }

    /** @return array{string, array<string, mixed>} the type and the props the form of the review page offers */
    private function form(string $path): array
    {
        $html = $this->page($path, self::REVIEWER);
        self::assertSame(1, preg_match('#name="type" value="([^"]*)"#', $html, $type));
        self::assertSame(1, preg_match('#name="props">(.*?)</textarea>#s', $html, $props));

        return [$type[1], json_decode(html_entity_decode($props[1], \ENT_QUOTES), true, 512, \JSON_THROW_ON_ERROR)];
    }
}

/** Lends `members-only`, which fills a `label` for who is signed in, and counts each time it is read. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'LendsToMembers', type: 'Service')]
final class LendsToMembers extends APluginOfTheHouse implements HouseReading
{
    public function boot(): void
    {
        HouseReadings::in($this->container)->register($this);
    }

    public function name(): string
    {
        return 'members-only';
    }

    public function summary(): string
    {
        return 'what members are told';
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
        return ReadingAudience::members();
    }

    public function read(array $arguments): array
    {
        file_put_contents(AppRoot::of($this->container, 'test') . '/reads', '.', \FILE_APPEND);

        return ['label' => 'for members'];
    }
}
