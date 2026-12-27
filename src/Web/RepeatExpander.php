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

/**
 * Declarative, bounded list-repetition primitive for Dynamic UI v2 containers (greenhouse decisions/0675).
 *
 * Expands a container's `repeat` declaration (`{ template, items?, empty?, as? }`) into concrete
 * child component nodes before rendering, while keeping every expanded node under {@see RenderBudget}
 * and forbidding raw HTML markup keys (`html`, `*Html`). Without `items` it repeats the `rows` of the
 * container, a prop beside `repeat` and not a key of it.
 */
final class RepeatExpander
{
    /** Hard upper bound on items expanded by a single `repeat` declaration. */
    public const MAX_ITEMS = 200;

    /** What a `repeat` takes. Any other key would be read by nothing, and the list would look empty. */
    private const KEYS = ['items', 'template', 'empty', 'as'];

    private const ALIAS_PATTERN = '/\A[a-z][a-zA-Z0-9_]{0,30}\z/';

    /**
     * Validate a container's `repeat` declaration across all screen compilation doors.
     *
     * @param mixed        $repeat raw `props['repeat']` value
     * @param list<string> $types  allowed component types (empty leaves type lookup to host)
     *
     * @throws InvalidScreenTree
     */
    public static function validate(string $containerType, mixed $repeat, array $types, string $path = ''): void
    {
        $at = $path . 'props.repeat';
        if (!\in_array($containerType, ScreenTree::CONTAINERS, true)) {
            throw new InvalidScreenTree($at, 'component does not compose repeated children: ' . $containerType);
        }
        if (!\is_array($repeat) || ($repeat !== [] && array_is_list($repeat))) {
            throw new InvalidScreenTree($at, 'repeat must be an object');
        }
        foreach (array_keys($repeat) as $key) {
            if (!\in_array($key, self::KEYS, true)) {
                throw new InvalidScreenTree($at . '.' . $key, "repeat has no key «{$key}»; it takes " . implode(', ', self::KEYS));
            }
        }
        if (array_key_exists('as', $repeat)) {
            // `$index` is the position, and an item under that name would never be read.
            if (!\is_string($repeat['as']) || $repeat['as'] === 'index' || preg_match(self::ALIAS_PATTERN, $repeat['as']) !== 1) {
                throw new InvalidScreenTree($at . '.as', 'repeat.as must be a valid identifier other than index');
            }
        }
        if (array_key_exists('items', $repeat)) {
            if (!\is_array($repeat['items']) || !array_is_list($repeat['items'])) {
                throw new InvalidScreenTree($at . '.items', 'repeat.items must be a list');
            }
            if (\count($repeat['items']) > self::MAX_ITEMS) {
                throw new InvalidScreenTree($at . '.items', \sprintf('repeat.items exceeds the maximum of %d items', self::MAX_ITEMS));
            }
        }

        $template = $repeat['template'] ?? null;
        if (!\is_array($template) || !\is_string($template['type'] ?? null) || trim($template['type']) === '') {
            throw new InvalidScreenTree($at . '.template', 'repeat.template must be a child component object');
        }
        $templateProps = $template['props'] ?? [];
        if (!\is_array($templateProps) || ($templateProps !== [] && array_is_list($templateProps))) {
            throw new InvalidScreenTree($at . '.template.props', 'repeat.template.props must be an object');
        }
        self::refuseMarkupKeys($template, $at . '.template');
        ScreenTree::judgeWhenItIsSeen($template, $at . '.template.');
        ScreenTree::validate($template['type'], $templateProps, $types, $at . '.template.');

        if (array_key_exists('empty', $repeat) && $repeat['empty'] !== null) {
            $empty = $repeat['empty'];
            if (!\is_array($empty) || !\is_string($empty['type'] ?? null) || trim($empty['type']) === '') {
                throw new InvalidScreenTree($at . '.empty', 'repeat.empty must be a child component object');
            }
            $emptyProps = $empty['props'] ?? [];
            if (!\is_array($emptyProps) || ($emptyProps !== [] && array_is_list($emptyProps))) {
                throw new InvalidScreenTree($at . '.empty.props', 'repeat.empty.props must be an object');
            }
            self::refuseMarkupKeys($empty, $at . '.empty');
            ScreenTree::judgeWhenItIsSeen($empty, $at . '.empty.');
            ScreenTree::validate($empty['type'], $emptyProps, $types, $at . '.empty.');
        }
    }

    /**
     * Refuse, in everything a judged tree repeats, what would be declared and then not work: a repeated part is painted as
     * it is written, so no word is compiled there and no binding is read. A `source` that is a name is the component's own
     * prop, and stays (greenhouse decisions/0464, 0674).
     *
     * @param array<string, mixed> $props
     * @param list<string>         $words the types that are words of the house, and not components
     *
     * @throws InvalidScreenTree
     */
    public static function refuseWhatIsNeverDone(string $type, array $props, array $words, string $path = '', bool $repeated = false): void
    {
        if ($repeated && \in_array($type, $words, true)) {
            throw new InvalidScreenTree($path . 'type', "«{$type}» is a word of this house, and a word is not compiled where it is repeated; write there the components it is made of");
        }
        if ($repeated && \is_array($props['source'] ?? null)) {
            throw new InvalidScreenTree($path . 'props.source', 'nothing reads the source of a part that is repeated; put its values in repeat.items, or the part outside the repeat');
        }
        foreach (ScreenTree::children($type, $props, $path) as $index => $child) {
            self::refuseWhatIsNeverDone($child['type'], $child['props'] ?? [], $words, $path . 'props.children.' . $index . '.', $repeated);
        }
        foreach (['template', 'empty'] as $which) {
            if (isset($props['repeat'][$which])) {
                self::refuseWhatIsNeverDone($props['repeat'][$which]['type'], $props['repeat'][$which]['props'] ?? [], $words, $path . 'props.repeat.' . $which . '.', true);
            }
        }
    }

    /**
     * The components a `repeat` may paint, whatever its data turns out to be: what it repeats, and what stands in for an
     * empty list.
     *
     * @param array<string, mixed> $props container props
     *
     * @return list<array{type: string, props?: array<string, mixed>}>
     *
     * @throws InvalidScreenTree
     */
    public static function parts(string $containerType, array $props): array
    {
        if (!array_key_exists('repeat', $props)) {
            return [];
        }
        self::validate($containerType, $props['repeat'], []);

        return array_values(array_filter([$props['repeat']['template'], $props['repeat']['empty'] ?? null]));
    }

    /**
     * Expand a container's `repeat` declaration into concrete child nodes ready for {@see CompositeHtmlRenderer}.
     *
     * @param array<string, mixed> $props container props (may contain `repeat` and/or bound `rows`)
     *
     * @return list<array{type: string, props?: array<string, mixed>, visibleWhen?: mixed}>
     *
     * @throws InvalidScreenTree
     */
    public static function expand(string $containerType, array $props, string $path = ''): array
    {
        if (!array_key_exists('repeat', $props)) {
            return [];
        }

        self::validate($containerType, $props['repeat'], [], $path);
        /** @var array{items?: list<mixed>, template: array{type: string, props?: array<string, mixed>, visibleWhen?: mixed}, empty?: array{type: string, props?: array<string, mixed>, visibleWhen?: mixed}|null, as?: string} $repeat */
        $repeat = $props['repeat'];
        $alias = $repeat['as'] ?? 'item';
        $items = $repeat['items'] ?? (\is_array($props['rows'] ?? null) && array_is_list($props['rows']) ? $props['rows'] : []);

        if (\count($items) > self::MAX_ITEMS) {
            throw new InvalidScreenTree($path . 'props.repeat.items', \sprintf('repeat exceeds the maximum of %d items', self::MAX_ITEMS));
        }

        if ($items === []) {
            return isset($repeat['empty']) ? [$repeat['empty']] : [];
        }

        $expanded = [];
        foreach ($items as $index => $item) {
            /** @var array{type: string, props?: array<string, mixed>, visibleWhen?: mixed} $node */
            $node = self::interpolateValue($repeat['template'], $alias, $item, $index);
            $expanded[] = $node;
        }

        return $expanded;
    }

    /** Fill what a template says with an item. A `type` is never filled, at any depth: data does not choose a component. */
    private static function interpolateValue(mixed $value, string $alias, mixed $item, int $index): mixed
    {
        if (\is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = $k === 'type' ? $v : self::interpolateValue($v, $alias, $item, $index);
            }

            return $result;
        }

        if (!\is_string($value)) {
            return $value;
        }

        if ($value === '$index') {
            return $index;
        }
        if ($value === '$' . $alias) {
            return \is_scalar($item) ? $item : '';
        }

        $quotedAlias = preg_quote($alias, '/');
        if (preg_match('/\A\$' . $quotedAlias . '\.([a-zA-Z0-9_.-]+)\z/', $value, $exact) === 1) {
            $resolved = self::lookup($item, $exact[1]);

            return \is_scalar($resolved) ? $resolved : '';
        }

        return (string) preg_replace_callback(
            '/\$(' . $quotedAlias . '(?:\.[a-zA-Z0-9_.-]+)?|index)\b/',
            static function (array $match) use ($alias, $item, $index): string {
                $token = $match[1];
                if ($token === 'index') {
                    return (string) $index;
                }
                if ($token === $alias) {
                    return \is_scalar($item) ? (string) $item : '';
                }
                $field = substr($token, \strlen($alias) + 1);
                $resolved = self::lookup($item, $field);

                return \is_scalar($resolved) ? (string) $resolved : '';
            },
            $value,
        );
    }

    private static function lookup(mixed $item, string $path): mixed
    {
        $cursor = $item;
        foreach (explode('.', $path) as $segment) {
            if (!\is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /** @param array<array-key, mixed> $node */
    private static function refuseMarkupKeys(array $node, string $path): void
    {
        foreach ($node as $key => $value) {
            $at = $path . '.' . $key;
            if (\is_string($key) && preg_match('/html\z/i', $key) === 1) {
                throw new InvalidScreenTree($at, 'a repeat template composes components; it never carries raw markup');
            }
            if (\is_array($value)) {
                self::refuseMarkupKeys($value, $at);
            }
        }
    }
}
