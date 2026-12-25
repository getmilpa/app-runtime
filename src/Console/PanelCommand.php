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

namespace Milpa\AppRuntime\Console;

use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\Console\State\InspectableSections;
use Milpa\Console\Tui\ConsoleScreen;

/**
 * `coa panel`: the app's own panel, in the terminal — or as one document, for a program.
 *
 * It shows whatever exposes state, and `milpa/admin` exposes EVERY section of the panel — its own and every plugin's —
 * so a plugin that declared a section for the web gains this one without saying a word about a terminal. With nothing
 * installed that exposes state, the screen says so rather than pretending.
 */
final readonly class PanelCommand
{
    /** Hold the house whose sections are shown and the screen's host. */
    public function __construct(private ConsoleHouse $house, private ScreenHost $host)
    {
    }

    /**
     * Open the panel, on a section when one is named.
     *
     * THE TWO AUDIENCES, ONE ENGINE: the JSON an agent reads and the dashboard a person navigates come from the same
     * sections — building them twice is how the two end up answering differently about one app.
     *
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $json = \in_array('--json', $argv, true);
        $child = \in_array('--child', $argv, true);
        $asked = \is_string($argv[2] ?? null) && !str_starts_with($argv[2], '-') ? $argv[2] : null;
        if (!$json && !$child && $this->host->interactive()) {
            return $this->host->supervise('panel', static fn (?string $shown): array => ['panel', ...($shown !== null ? [$shown] : [])], $asked);
        }

        $definition = $child ? KernelDefinition::before($this->house->root) : null;
        $sections = new InspectableSections($this->house->kernel()->plugins());
        if ($json) {
            return self::document($sections);
        }
        $definition?->takeInIncluded();

        return $this->host->show(new ConsoleScreen($sections, ...$this->host->size(), initialSection: $asked), $definition);
    }

    /**
     * The panel as one document — every section, its title and its state: the same sections, in the same order, with
     * the state read the same way as the dashboard paints it.
     */
    private static function document(InspectableSections $sections): int
    {
        ConsoleOutput::line((string) json_encode(['sections' => array_map(
            static fn (array $section): array => ['id' => $section['id'], 'title' => $section['title'], 'state' => $section['provider']->state()],
            $sections->all(),
        )], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

        return 0;
    }
}
