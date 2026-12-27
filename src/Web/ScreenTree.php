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
