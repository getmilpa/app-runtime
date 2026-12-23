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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\StandingAsk;
use PHPUnit\Framework\Attributes\DataProvider;

/** Structured deliverables are distinct from formatting and examples. */
final class StandingAskObjectivesTest extends ClosureHistoryTestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('objectiveCases')]
    public function testStandingAskObjectiveDetection(string $text, array $expected, bool $multiple): void
    {
        $ask = StandingAsk::ofText($text);

        self::assertSame($expected, $ask->objectives());
        self::assertSame($multiple, $ask->hasMultipleObjectives());
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function objectiveCases(): iterable
    {
        yield 'single sentence with GET route' => [
            'Build a plugin named Blog that serves GET /blog listing only published posts.',
            [],
            false,
        ];
        yield 'four numbered items deduplicated across repeated turn' => [
            self::MULTI_GOAL . "\n" . self::MULTI_GOAL,
            [
                'SQL persistence with 4 tables and reversible migrations.',
                'Five domain operations with input validation and a bilingual CSRF HTML form.',
                'Role authorization, an idempotent job, OpenAPI drift check, health endpoint GET /ping, and a declarative view.',
                'Full automated test suite without hidden global state.',
            ],
            true,
        ];
        yield 'parenthesized numbers' => [
            "Deliver:\n1) Expose GET /ping\n2) Build the billing job",
            ['Expose GET /ping', 'Build the billing job'],
            true,
        ];
        yield 'bulleted list' => [
            "Requirements:\n- Serve GET /ping\n* Add CSRF form\n• Add OpenAPI spec",
            ['Serve GET /ping', 'Add CSRF form', 'Add OpenAPI spec'],
            true,
        ];
        yield 'single list item is not multi-objective' => [
            "Requirement:\n1. Serve GET /ping",
            ['Serve GET /ping'],
            false,
        ];
        yield 'plus bullets' => [
            "+ Serve GET /ping\n+ Generate reports", ['Serve GET /ping', 'Generate reports'], true,
        ];
        yield 'common indentation with children' => [
            "  1. Serve GET /ping\n     - status 200\n  2. Generate reports", ['Serve GET /ping', 'Generate reports'], true,
        ];
        yield 'literal path case matters' => [
            "1. Serve GET /ping\n2. Serve GET /PING", ['Serve GET /ping', 'Serve GET /PING'], true,
        ];
        yield from self::formattingCases();
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    private static function formattingCases(): iterable
    {
        yield 'fenced code block lines are ignored' => [
            "Serve GET /ping using:\n```yaml\n- item one\n- item two\n```",
            [],
            false,
        ];
        yield 'tilde fenced code block lines are ignored' => [
            "Serve GET /ping using:\n~~~yaml\n- item one\n- item two\n~~~",
            [],
            false,
        ];
        yield 'inline triple backtick span does not blind later objectives' => [
            "```GET /ping``` must return 200:\n1. Serve GET /ping\n2. Add CSRF form",
            ['Serve GET /ping', 'Add CSRF form'],
            true,
        ];
        yield 'indented sub-bullets are not counted as top-level objectives' => [
            "1. Serve GET /ping:\n  - HTTP 200\n  - no cookies",
            ['Serve GET /ping:'],
            false,
        ];
        yield 'a single parent and child may use the same marker' => [
            "- Serve GET /ping\n  - HTTP 200", ['Serve GET /ping'], false,
        ];
        yield 'one code fence can contain shorter fence lines' => [
            "~~~~\n~~~\n+ Example\n~~~~\n+ Serve GET /ping", ['Serve GET /ping'], false,
        ];
        yield 'spaced markdown thematic breaks are ignored' => [
            "1. Serve GET /ping\n* * *\n- - -",
            ['Serve GET /ping'],
            false,
        ];
        yield 'numbered markdown section headings count as objectives' => [
            "## 1. Migrations\nCreate tables.\n## 2. Health endpoint GET /ping\nReturn JSON.",
            ['Migrations', 'Health endpoint GET /ping'],
            true,
        ];
    }

    public function testEachUserTurnHasItsOwnListIndentation(): void
    {
        $this->store->start('s', 'Replace this goal');
        $this->store->setGoal('s', "  1. Serve GET /ping\n  2. Add a report");
        $this->store->recordTurn('s', 'user', "    + Bill the booking\n      + Line items");

        self::assertSame(['Serve GET /ping', 'Add a report', 'Bill the booking'], StandingAsk::in($this->store->stream('s'))->objectives());
    }

    /** @param list<string> $expected */
    #[DataProvider('changedGoals')]
    public function testListLevelsSurviveAStoredGoalChange(string $goal, array $expected, string $route = '/ping'): void
    {
        $this->store->start('s', 'Previous request');
        $this->store->setGoal('s', $goal);
        $ask = StandingAsk::in($this->store->stream('s'));
        self::assertSame($expected, $ask->objectives());
        self::assertSame(\count($expected) > 1, $ask->hasMultipleObjectives());

        // Serve the literal path written by the goal so only the objective count holds closure.
        self::assertSame(['GET ' . $route], $ask->explicitRoutes());
        $this->promote(['src/Plugins/Ping/Ping.php'], $this->wholeOperations(), [$this->served($route)]);
        $verdict = $this->verdict();
        self::assertSame(\count($expected) === 1, $verdict['verified']);
        self::assertSame(\count($expected) === 1, $this->betweenSteps()['verified']);
        if (\count($expected) > 1) {
            self::assertStringContainsString('lists 2 objectives', $verdict['reasons'][0]);
        }
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2?: string}> */
    public static function changedGoals(): iterable
    {
        $one = ['Serve GET /ping'];
        $two = ['Serve GET /ping', 'Build billing'];
        yield 'one child' => ["- Serve GET /ping\n  - HTTP 200", $one];
        yield 'two children' => ["- Serve GET /ping\n    - HTTP 200\n    - no cookies", $one];
        yield 'restart numbering below parent' => ["1. Serve GET /ping\n  1. Return 200", $one];
        yield 'continuation after a colon' => [
            "  1. Serve GET /ping:\n     - HTTP 200\n  2. Build billing",
            ['Serve GET /ping:', 'Build billing'],
            '/ping:',
        ];
        yield 'continuation after a label' => [
            "  1. Serve GET /ping with:\n     - HTTP 200\n  2. Build billing",
            ['Serve GET /ping with:', 'Build billing'],
        ];
        yield 'headings at the same depth' => ["  ## 1. Serve GET /ping\n  ## 2. Build billing", $two];
        yield 'tab before a child' => ["  1. Serve GET /ping\n\t- HTTP 200\n  2. Build billing", $two];
        yield 'mixed tabs stop at four' => ["Requirements:\n \t1. Serve GET /ping\n    2. Build billing\n\t  - HTTP 200", $two];
        yield 'mixed tabs stop at eight' => ["Requirements:\n     \t1. Serve GET /ping\n        2. Build billing", $two];
        yield 'nested heading' => ["  ## 1. Serve GET /ping\n    ### 2. HTTP 200", $one];
        yield 'separate section' => ["  ## 1. Serve GET /ping\n  ## 3. HTTP 200", $one];
        yield 'two digit continuation' => ["  ### 9) Serve GET /ping\r\n  ### 10) Build billing", $two];
        yield 'mixed child and numbered sibling' => ["  8) Serve GET /ping\n\t- HTTP 200\n  9) Build billing", $two];
        yield 'aligned bullets' => ["- Serve GET /ping\n  - HTTP 200\n- Build billing", $two];
        yield 'indented star children' => ["* Serve GET /ping\n  * HTTP 200\n  * no cookies", $one];
        yield 'different bullet child' => ["- Serve GET /ping\n  + HTTP 200", $one];
        yield 'plus parent label' => ["+ Serve GET /ping:\n  + HTTP 200", ['Serve GET /ping:'], '/ping:'];
        yield 'numbered after a fenced sample' => [
            "  1. Serve GET /ping\n  ~~~\n  2. ignored\n  ~~~\n  2. Build billing",
            $two,
        ];
        yield 'restart at a deeper level' => ["1. Serve GET /ping\n  1. HTTP 200\n  2. no cookies", $one];
        yield 'trimmed plus list' => ["  + Serve GET /ping\n  + Build billing", $two];
    }
}
