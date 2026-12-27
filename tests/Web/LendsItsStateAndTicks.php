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
use Milpa\AppRuntime\Web\HouseReading;
use Milpa\AppRuntime\Web\HouseReadings;
use Milpa\AppRuntime\Web\ReadingAudience;
use Milpa\Attributes\PluginMetadata;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Contracts\Component\ComponentRegistryInterface;
use Milpa\Live\Contracts\Rendering\ComponentRendererInterface;
use Milpa\Live\Rendering\ComponentRendererRegistry;
use Milpa\Live\ValueObjects\ComponentContext;
use Milpa\Live\ValueObjects\ComponentContract;
use Milpa\Live\ValueObjects\InteractionRequest;
use Milpa\Live\ValueObjects\InteractionResult;
use Milpa\Live\ValueObjects\RenderRequest;
use Milpa\Live\ValueObjects\RenderResult;
use Milpa\Live\ValueObjects\RenderTarget;
use Milpa\Live\ValueObjects\StateSnapshot;

/** Lends the reading `state-now`, and has a component of its own, `ticker`, with no preview. */
#[PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'LendsItsStateAndTicks', type: 'Service')]
final class LendsItsStateAndTicks extends APluginOfTheHouse implements HouseReading, ComponentDefinitionInterface, ComponentRendererInterface
{
    public function boot(): void
    {
        HouseReadings::in($this->container)->register($this);
        $this->container->get(ComponentRegistryInterface::class)->register('ticker', $this);
        $this->container->get(ComponentRendererRegistry::class)->registerFor('ticker', $this);
    }

    public function name(): string
    {
        return 'state-now';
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
        file_put_contents(AppRoot::of($this->container, 'test') . '/reads', '.', \FILE_APPEND);

        return ['label' => 'read just now'];
    }

    public static function contract(): ComponentContract
    {
        return new ComponentContract('ticker', '1');
    }

    public function mount(array $props, ComponentContext $context): StateSnapshot
    {
        return new StateSnapshot($context->componentId, 'ticker', '1', [], []);
    }

    public function handle(InteractionRequest $request): InteractionResult
    {
        return new InteractionResult($request->state);
    }

    public function supportsTarget(RenderTarget $target): bool
    {
        return $target === RenderTarget::HTML;
    }

    public function render(ComponentDefinitionInterface $component, RenderRequest $request): RenderResult
    {
        return new RenderResult('<i>tick</i>');
    }
}
