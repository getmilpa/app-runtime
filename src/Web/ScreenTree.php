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

namespace Milpa\AppRuntime\Web;

use Milpa\Live\Expressions\BoundedPredicate;
use Milpa\Live\Expressions\InvalidPredicateException;

/** The tree grammar shared by declaration and rendering; no malformed child is silently discarded. */
final class ScreenTree
{
    public const CONTAINERS = ['dashboard-grid', 'dashboard-panel', 'dashboard-main', 'dashboard-shell', 'stack', 'disclosure'];

    /** What a part takes from whoever writes it. The house adds `word` to what it compiled. */
    private const PART = ['type', 'props', 'visibleWhen'];

    /**
     * Validate every node before the store receives a write. An empty type list leaves type lookup to the host.
     *
     * @param array<string, mixed> $props
     * @param list<string>         $types
     */
    public static function validate(string $type, array $props, array $types, string $path = ''): void
    {
        if ($types !== [] && ! \in_array($type, $types, true)) {
            throw new InvalidScreenTree($path . 'type', 'unknown component type: ' . $type);
        }
        foreach (self::children($type, $props, $path) as $index => $child) {
            self::judgeWhenItIsSeen($child, $path . 'props.children.' . $index . '.');
            self::validate($child['type'], $child['props'] ?? [], $types, $path . 'props.children.' . $index . '.');
        }
        if (array_key_exists('repeat', $props)) {
            RepeatExpander::validate($type, $props['repeat'], $types, $path);
        }
    }

    /**
     * Read only well-formed child declarations, preserving their order and location.
     *
     * @param array<string, mixed> $props
     *
     * @return list<array{type: string, props?: array<string, mixed>, visibleWhen?: mixed, word?: mixed}>
     */
    public static function children(string $type, array $props, string $path = ''): array
    {
        if (! array_key_exists('children', $props)) {
            return [];
        }
        $at = $path . 'props.children';
        if (! \in_array($type, self::CONTAINERS, true)) {
            throw new InvalidScreenTree($at, 'component does not compose children: ' . $type);
        }
        $children = $props['children'];
        if (! \is_array($children) || ! array_is_list($children)) {
            throw new InvalidScreenTree($at, 'children must be a list');
        }
        foreach ($children as $index => $child) {
            if (! \is_array($child)) {
                throw new InvalidScreenTree($at . '.' . $index, 'child must be an object');
            }
            if (! \is_string($child['type'] ?? null) || trim($child['type']) === '') {
                throw new InvalidScreenTree($at . '.' . $index . '.type', 'child must name a component type');
            }
            if (array_key_exists('props', $child) && (! \is_array($child['props']) || ($child['props'] !== [] && array_is_list($child['props'])))) {
                throw new InvalidScreenTree($at . '.' . $index . '.props', 'props must be an object');
            }
        }

        return $children;
    }

    /**
     * A part says when it is seen with a predicate, or is seen by everybody. Anything else would be painted for whoever
     * was meant not to see it.
     *
     * @param array<array-key, mixed> $child
     *
     * @throws InvalidScreenTree
     */
    public static function judgeWhenItIsSeen(array $child, string $at): void
    {
        if (!\array_key_exists('visibleWhen', $child)) {
            return;
        }
        try {
            BoundedPredicate::validate(\is_array($child['visibleWhen']) ? $child['visibleWhen'] : []);
        } catch (InvalidPredicateException $error) {
            throw new InvalidScreenTree($at . 'visibleWhen', $error->getMessage());
        }
    }

    /**
     * Refuse, in a part that somebody writes and in every part it has, a key that nothing reads and a `visibleWhen` among
     * the props: either one would show to everybody what was meant for some. It is asked where a tree is written and not
     * where a kept one is shown, so what a house already has goes on as it was (greenhouse decisions/0674, 0675).
     *
     * @param array<array-key, mixed>                $part     one whose shape was already judged
     * @param \Closure(string): array<string, mixed> $declares the props of a component, or the inputs of a word
     *
     * @throws InvalidScreenTree
     */
    public static function refuseWhatNothingReads(array $part, \Closure $declares, string $at = ''): void
    {
        foreach (array_keys($part) as $key) {
            if (!\in_array($key, self::PART, true)) {
                throw new InvalidScreenTree($at . $key, "a part has no key «{$key}»; it takes " . implode(', ', self::PART));
            }
        }
        $props = $part['props'] ?? [];
        foreach (array_keys($props) as $prop) {
            if (self::looksLikeVisibleWhen((string) $prop) && !\array_key_exists($prop, $declares($part['type']))) {
                throw new InvalidScreenTree($at . 'props.' . $prop, "«{$part['type']}» has no prop «{$prop}»; a part inside a container says visibleWhen beside its type and its props");
            }
        }
        if (!\in_array($part['type'], self::CONTAINERS, true)) {
            return;
        }
        foreach ($props['children'] ?? [] as $index => $child) {
            self::refuseWhatNothingReads($child, $declares, $at . 'props.children.' . $index . '.');
        }
        foreach (['template', 'empty'] as $which) {
            if (isset($props['repeat'][$which])) {
                self::refuseWhatNothingReads($props['repeat'][$which], $declares, $at . 'props.repeat.' . $which . '.');
            }
        }
    }

    /**
     * Refuse a whole screen, or a whole word, that says when it is seen: nothing reads it there.
     *
     * @param array<array-key, mixed> $input what a door was given
     *
     * @throws InvalidScreenTree
     */
    public static function refuseAWholeSeenBySome(array $input): void
    {
        foreach (array_keys($input) as $key) {
            if (self::looksLikeVisibleWhen((string) $key)) {
                throw new InvalidScreenTree((string) $key, "nothing reads «{$key}» here, and it would be shown to everybody; it is a part inside a container that says visibleWhen, beside its type and its props");
            }
        }
    }

    /** The name in any case, or up to two letters away from it: a separator, or a slip. */
    private static function looksLikeVisibleWhen(string $key): bool
    {
        return levenshtein(strtolower($key), 'visiblewhen') <= 2;
    }

    /**
     * Whether a part could be seen by some reader, whatever scopes they hold, with this data. It errs on the side of yes:
     * scopes that no reader would hold together are not told apart (greenhouse decisions/0675).
     *
     * @param array<array-key, mixed> $visibleWhen
     * @param array<string, mixed>    $data
     */
    public static function someReaderSees(array $visibleWhen, array $data): bool
    {
        BoundedPredicate::validate($visibleWhen);

        return self::couldBe(true, $visibleWhen, $data);
    }

    /**
     * @param array<array-key, mixed> $predicate a valid one
     * @param array<string, mixed>    $data
     */
    private static function couldBe(bool $answer, array $predicate, array $data): bool
    {
        $operator = (string) array_key_first($predicate);
        $argument = $predicate[$operator];
        if ($operator === 'hasScope') {
            return true;
        }
        if ($operator === 'not') {
            return self::couldBe(!$answer, array_is_list($argument) ? $argument[0] : $argument, $data);
        }
        if ($operator !== 'and' && $operator !== 'or') {
            return BoundedPredicate::evaluate($predicate, $data) === $answer;
        }
        $could = array_map(static fn (array $one): bool => self::couldBe($answer, $one, $data), $argument);

        // «and» is true when all are, and false when one is; «or» is the other way around.
        return ($operator === 'and') === $answer ? !\in_array(false, $could, true) : \in_array(true, $could, true);
    }
}
