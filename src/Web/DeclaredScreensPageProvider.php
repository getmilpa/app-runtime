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
    private readonly ScreenCompiler $compiler;

    public function __construct(
        private readonly ScreenStore $store,
        /**
         * Resolves a container service by id, or null when absent — how a BOUND screen finds its
         * entity's repository (greenhouse decisions/0462). Null: a bound screen answers 422, never rows.
         *
         * @var \Closure(string): ?object|null
         */
        private readonly ?\Closure $service = null,
        /** Compiles for each reader the words a screen was declared with (greenhouse decisions/0675). */
        ScreenCompiler|ComponentWords|null $compiler = null,
    ) {
        $this->compiler = $compiler instanceof ScreenCompiler ? $compiler : new ScreenCompiler(words: $compiler);
    }

    /**
     * The stored props for a runtime-declared screen, or null when `$component` was not declared.
     *
     * @return array<string, mixed>|null
     */
    public function propsFor(string $component, ServerRequestInterface $request): ?array
    {
        $principal = LivePrincipal::fromRequest($request);
        $definition = $this->definitionFor(
            $component,
            $principal !== null ? array_values($principal->scopes) : [],
            // THE HOUSE'S READING IS JUDGED BY WHO ASKS (greenhouse decisions/0484): a denied request raises ReadingDenied
            // before anything is read, and carries no value.
            fn (array $binding): array => ReadingSource::fill($binding, $this->readings(), $principal),
        );
        if ($definition === null) {
            return null;
        }

        $props = $this->resolveProps($definition['props'], $request);
        if (\is_array($props['children'] ?? null) && array_is_list($props['children'])) {
            $props['children'] = $this->resolveChildren($props['children'], $request);
        }

        return $props;
    }

    /**
     * The definition of a declared screen for a reader who holds these scopes, or null when nobody declared it. With no
     * `$read` nothing is read, and a stand-in takes the place of what a reading would fill.
     *
     * @param list<string>                                                   $scopes
     * @param (\Closure(array<array-key, mixed>): array<string, mixed>)|null $read
     *
     * @return array{type: string, props: array<string, mixed>, word?: array{name: string, version: int, inputs?: array<string, mixed>}}|null
     */
    public function definitionFor(string $component, array $scopes, ?\Closure $read = null): ?array
    {
        $definition = $this->store->definition($component);

        return $definition === null ? null : $this->compiler->forReader($definition, $scopes, $read);
    }

    private function readings(): ?HouseReadings
    {
        $readings = $this->service === null ? null : ($this->service)(HouseReadings::class);

        return $readings instanceof HouseReadings ? $readings : null;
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
        // A reading that fills a component; the one that fills a word was read when the word was compiled.
        if (ReadingSource::is($source)) {
            return [...$props, ...ReadingSource::fill($source, $this->readings(), LivePrincipal::fromRequest($request))];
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
