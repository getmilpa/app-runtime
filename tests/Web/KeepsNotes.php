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

use Milpa\Attributes\PluginMetadata;
use Milpa\Data\InMemoryRepository;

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
