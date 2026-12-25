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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\AppRuntime\Support\Foundation;
use Milpa\Attributes\PluginMetadata;
use Milpa\Interfaces\Tooling\ToolProviderInterface;
use Milpa\Plugin\Runtime\MetadataGraphResolver;
use Milpa\Resolver\Report\ResolutionReport;

/**
 * What a house knows about itself and its agent should read: its constitution, and what its BOOTED plugins declare.
 *
 * Read from the kernel and never from `config/plugins.php`: a plugin declared and vetoed brings no capability and no
 * tool, so a sentence about it would describe an app that does not exist.
 */
final readonly class HouseKnowledge
{
    /** Hold the way to the app. */
    public function __construct(private HouseAccess $house)
    {
    }

    /**
     * The constitution as the agent must read it — domain, objective and the boundaries nothing built here may cross —
     * or null when there is none to state (greenhouse decisions/0485).
     *
     * Without a kernel there is no house to speak for, so nothing is read. An invalid or indeterminate foundation is
     * never recited: a damaged constitution stated as law would be worse than none.
     */
    public function constitution(): ?string
    {
        if (($kernel = $this->house->kernel()) === null) {
            return null;
        }
        $verdict = Foundation::verdict($kernel->root());
        $foundation = $verdict['foundation'];
        if ($verdict['verdict'] !== 'founded' || !\is_array($foundation)) {
            return null;
        }

        $lines = ['This house is founded. Its constitution binds everything you build here:'];
        foreach (['domain' => 'Domain: ', 'objective' => 'Objective: '] as $key => $label) {
            $text = $foundation[$key] ?? null;
            if (\is_string($text) && trim($text) !== '') {
                $lines[] = $label . trim($text);
            }
        }
        $boundaries = array_values(array_filter(
            array_map(static fn (mixed $b): string => \is_string($b) ? trim($b) : '', (array) ($foundation['boundaries'] ?? [])),
            static fn (string $b): bool => $b !== '',
        ));
        if ($boundaries !== []) {
            $lines[] = "Boundaries — never cross them:\n- " . implode("\n- ", $boundaries);
        }

        return implode("\n", $lines);
    }

    /**
     * The `#[PluginMetadata]` of every booted plugin that carries one.
     *
     * @return list<PluginMetadata>
     */
    public function metadata(): array
    {
        $metadata = [];
        foreach ($this->house->kernel()?->plugins() ?? [] as $plugin) {
            foreach (\array_slice((new \ReflectionClass($plugin))->getAttributes(PluginMetadata::class), 0, 1) as $attribute) {
                $metadata[] = $attribute->newInstance();
            }
        }

        return $metadata;
    }

    /**
     * The capabilities these plugins declare they provide.
     *
     * Beside the report because the report does not hold them: requirements drive the resolution, so a capability nobody
     * asks for appears neither as resolved nor as missing (Q-P17-C).
     *
     * @param list<PluginMetadata> $metadata
     *
     * @return list<string>
     */
    public static function provided(array $metadata): array
    {
        $ids = [];
        foreach ($metadata as $plugin) {
            foreach ($plugin->provides as $entry) {
                $id = \is_string($entry) ? $entry : ($entry['id'] ?? null);
                if (\is_string($id) && $id !== '' && !\in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * The graph of these plugins as a report, or null when it cannot be known.
     *
     * Never throws: a prompt is the last thing that may bring a session down, and null says «I do not know» to a
     * projector that keeps quiet about it.
     *
     * @param \Closure(): list<PluginMetadata> $metadata
     */
    public static function architecture(\Closure $metadata): ?ResolutionReport
    {
        try {
            $plugins = array_map(static fn (PluginMetadata $plugin): array => [
                'name' => $plugin->name,
                'version' => $plugin->version,
                'type' => $plugin->type,
                'provides' => array_values($plugin->provides),
                'requires' => array_values($plugin->requires),
                'suggests' => array_values($plugin->suggests),
            ], $metadata());

            return $plugins === [] ? null : (new MetadataGraphResolver())->diagnose($plugins);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What each booted plugin wants the agent to know about its tools.
     *
     * @return list<string>
     */
    public function promptSections(): array
    {
        $sections = [];
        foreach ($this->house->kernel()?->plugins() ?? [] as $plugin) {
            foreach ($plugin instanceof ToolProviderInterface ? $plugin->getPromptSections() : [] as $section) {
                // `PluginsManager` interleaves empty strings as a separator; one that reached the prompt as a section
                // would leave a hole where the model expects content.
                if (trim($section) !== '') {
                    $sections[] = trim($section);
                }
            }
        }

        return $sections;
    }
}
