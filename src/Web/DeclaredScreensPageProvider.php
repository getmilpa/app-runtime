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

use Milpa\AppRuntime\Auth\LivePrincipal;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The built-in {@see LivePageProvider} for runtime-declared screens (greenhouse decisions/0158): it
 * hands the props for any screen the agent authored through `screen:declare`, read straight from the
 * {@see ScreenStore}, and null for anything it did not declare (the page controller answers 404, never
 * a page with invented data — decisions/0092).
 *
 * {@see LivePlugin} registers it ONLY when the app has not registered its own `LivePageProvider`, so a
 * fresh app that enables the live door serves declared screens with zero wiring, while an app that owns
 * its data keeps ownership. Composing declared screens WITH an app's own provider (a provider chain) is
 * a deliberate residue, not this class's job.
 */
final class DeclaredScreensPageProvider implements LivePageProvider
{
    public function __construct(
        private readonly ScreenStore $store,
        /**
         * Resolves a container service by id, or null when absent — how a BOUND screen finds its
         * entity's repository (greenhouse decisions/0462). Null: a bound screen answers 422, never rows.
         *
         * @var \Closure(string): ?object|null
         */
        private readonly ?\Closure $service = null,
        /** The house's words — what a reading bound to a word's inputs is compiled through (decisions/0484). */
        private readonly ?ComponentWords $words = null,
    ) {
    }

    /**
     * The stored props for a runtime-declared screen, or null when `$component` was not declared.
     *
     * @return array<string, mixed>|null
     */
    public function propsFor(string $component, ServerRequestInterface $request): ?array
    {
        $screen = $this->store->screen($component);
        if ($screen === null) {
            return null;
        }

        $props = $this->recompileWordProps($component, $screen['props'], $request);
        $props = $this->resolveProps($props, $request);
        if (\is_array($props['children'] ?? null) && array_is_list($props['children'])) {
            $props['children'] = $this->resolveChildren($props['children'], $request);
        }

        return $props;
    }

    /**
     * Recompiles a screen declared from an ordinary house word against the current request principal's
     * scopes so child `visibleWhen: {"hasScope": ...}` predicates are evaluated per request rather than
     * dropped at declare time.
     *
     * @param array<string, mixed> $props
     *
     * @return array<string, mixed>
     */
    private function recompileWordProps(string $component, array $props, ServerRequestInterface $request): array
    {
        if ($this->words === null || ReadingSource::is($props['source'] ?? null)) {
            return $props;
        }
        $word = $this->store->wordBinding($component);
        if ($word === null || !\is_array($word['inputs'] ?? null)) {
            return $props;
        }

        $current = $this->words->word($word['name']);
        if ($current === null || (int) $current['version'] !== $word['version']) {
            throw new InvalidScreenTree('type', "the word «{$word['name']}» this screen was declared with has changed or is gone; declare the screen again");
        }

        $principal = LivePrincipal::fromRequest($request);
        $scopes = $principal !== null ? array_values($principal->scopes) : [];
        $compiled = $this->words->compile($word['name'], $word['inputs'], $scopes);

        return self::mergeOuterScreenProps($compiled['props'], $props);
    }

    /**
     * What the word gives now, and what the screen was declared with besides it: its name and its data.
     *
     * @param array<string, mixed> $recompiled
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    private static function mergeOuterScreenProps(array $recompiled, array $stored): array
    {
        foreach (['source', 'columns', 'rows', 'name'] as $preserved) {
            if (\array_key_exists($preserved, $stored) && !\array_key_exists($preserved, $recompiled)) {
                $recompiled[$preserved] = $stored[$preserved];
            }
        }

        return $recompiled;
    }

    /**
     * Resolves a single component node's declared `source` binding (reading, entity count, or public rows)
     * without touching string `source` props such as autocomplete data-source names.
     *
     * @param array<string, mixed> $props
     *
     * @return array<string, mixed>
     */
    private function resolveProps(array $props, ServerRequestInterface $request): array
    {
        // A binding is an OBJECT; a string `source` is the component's own prop (autocomplete's data
        // source name), passed through untouched (greenhouse decisions/0464).
        if (! \is_array($props['source'] ?? null)) {
            return $props;
        }

        // A BOUND screen (greenhouse decisions/0462): its rows are read NOW, through the entity's own
        // declared visibility, and the binding itself never reaches the component. Anything that cannot
        // be satisfied throws InvalidScreenTree — the page answers 422, never an empty or leaked table.
        $source = $props['source'];
        unset($props['source']);
        $service = $this->service ?? static fn (string $id): ?object => null;
        // A READING THE HOUSE LENDS (greenhouse decisions/0484): its audience is judged against this request's
        // principal BEFORE anything is read — a denied request raises ReadingDenied and carries no value.
        if (ReadingSource::is($source)) {
            $word = \is_array($source['word'] ?? null) ? $source['word'] : null;
            unset($source['word']);
            $readings = $service(HouseReadings::class);
            $principal = LivePrincipal::fromRequest($request);
            $values = ReadingSource::fill(
                $source,
                $readings instanceof HouseReadings ? $readings : null,
                $principal,
            );
            if ($word === null) {
                return [...$props, ...$values];
            }

            // Bound through a WORD: the word is compiled again with what was read, and it must still be the
            // word this screen was declared with — a word re-taught since is refused, never half-applied.
            $name = (string) ($word['name'] ?? '');
            $current = $this->words?->word($name);
            if ($current === null || (int) $current['version'] !== (int) ($word['version'] ?? 0)) {
                throw new InvalidScreenTree('type', "the word «{$name}» this screen was declared with has changed or is gone; declare the screen again");
            }
            $compiled = $this->words->compile(
                $name,
                [...(\is_array($word['inputs'] ?? null) ? $word['inputs'] : []), ...$values],
                $principal !== null ? array_values($principal->scopes) : [],
            );

            return [...$props, ...$compiled['props']];
        }
        // A COUNT fills the value (greenhouse decisions/0478): how many public rows there are, read now.
        if (($source['count'] ?? null) === true) {
            $props['value'] = (string) PublicSource::count($source, $service);

            return $props;
        }
        $props['rows'] = PublicSource::rows($source, $service);

        return $props;
    }

    /**
     * Recursively resolves `source` bindings inside container children so nested layouts (grid/panel/shell)
     * can compose bound metric cards, data tables, and content nodes (greenhouse decisions/0650).
     *
     * @param list<mixed> $children
     *
     * @return list<mixed>
     */
    private function resolveChildren(array $children, ServerRequestInterface $request): array
    {
        $resolved = [];
        foreach ($children as $child) {
            if (! \is_array($child)) {
                $resolved[] = $child;
                continue;
            }
            if (\is_array($child['props'] ?? null)) {
                $childProps = $this->resolveProps($child['props'], $request);
                if (\is_array($childProps['children'] ?? null) && array_is_list($childProps['children'])) {
                    $childProps['children'] = $this->resolveChildren($childProps['children'], $request);
                }
                $child['props'] = $childProps;
            }
            $resolved[] = $child;
        }

        return $resolved;
    }
}
