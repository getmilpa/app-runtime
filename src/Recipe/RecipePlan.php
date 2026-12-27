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

namespace Milpa\AppRuntime\Recipe;

use Milpa\AppRuntime\Agent\SequenceCursor;
use Milpa\AppRuntime\Agent\SequenceStep;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\CapabilityIndex;
use Milpa\AppRuntime\Support\CapabilityInstallPolicy;
use Milpa\AppRuntime\Support\Foundation;

/**
 * One reading of the recipe and the house. The digest commits to the exact source bytes
 * and the ordered actions. Display strings, shell prefixes and the session store play no part.
 *
 * @internal
 */
final readonly class RecipePlan
{
    /** @var list<SequenceStep> */
    public array $work;

    /** @var list<string> */
    public array $missing;

    /** @var array<string, mixed>|null */
    public ?array $found;

    /** @var array<string, mixed> */
    public array $report;

    /**
     * Read live Composer metadata even when an earlier operation loaded InstalledVersions.
     *
     * @param array<string, array<string, mixed>> $installed
     */
    public function __construct(Recipe $recipe, string $root, array $installed)
    {
        $verdict = Foundation::verdict($root);
        $frontier = (new RecipeExpander())->foundationFrontier($recipe, $verdict['verdict'], $verdict['foundation']['domain'] ?? null);
        $this->found = $frontier === 'proceed-unfounded' ? $recipe->foundation : null;
        $this->work = array_map(RecipeExpander::work(...), $recipe->work);
        $requirements = self::requirements($recipe, $root, $installed);
        $this->missing = array_column(array_filter($requirements, static fn (array $row): bool => $row['state'] !== 'installed'), 'package');

        $digest = 'sha256:' . SequenceCursor::digestOf([
            new SequenceStep('recipe:apply', [
                'recipe' => $recipe->name,
                'source_sha256' => $recipe->sourceHash,
                'foundation' => $verdict,
                'frontier' => $frontier,
                'capabilities' => $requirements,
                'installed' => array_intersect_key($installed, array_flip($recipe->capabilities)),
                'no_dev' => CapabilityInstallPolicy::isComposerNoDevActive()
                    || CapabilityInstallPolicy::isProductionOnlyVendor($root . '/vendor'),
            ]),
            ...$this->work,
        ]);
        $error = self::obstacle($frontier, $this->work);
        $founded = $verdict['verdict'] === 'founded';
        $this->report = [
            'ok' => $error === null,
            'recipe' => $recipe->name,
            'plan_digest' => $digest,
            'kind' => $recipe->kind,
            'delivery' => $recipe->delivery(),
            'founds' => $recipe->foundation === null ? null : [
                'domain' => $recipe->foundation['domain'],
                'objective' => $recipe->foundation['objective'],
                'already_founded' => $founded,
            ],
            'already_founded' => $founded,
            'capabilities' => array_map(static fn (array $row): array => $row + [
                'command' => $row['state'] === 'installed' ? '' : Capabilities::enableCommand() . $row['package'] . ' --sign',
            ], $requirements),
            'work' => array_column($recipe->work, 'op'),
            'needs' => $this->missing,
            'missing' => $this->missing,
            'ready' => $error === null && $this->missing === [] && $this->found === null,
            'next' => Capabilities::cli() . 'recipe:apply --recipe=' . $recipe->name . ' --plan=' . $digest . ' --sign',
        ] + self::warning($root, $this->work) + ($error === null ? [] : ['error' => $error]);
    }

    /**
     * What a second application meets, said before a signature is spent on it. It is a fact about this house and never
     * a verdict: a recipe can add to a plugin that is there. The digest does not carry it.
     *
     * @param list<SequenceStep> $work
     *
     * @return array{warning?: string}
     */
    private static function warning(string $root, array $work): array
    {
        $there = [];
        foreach ($work as $step) {
            $plugin = $step->arguments['plugin'] ?? null;
            if (\is_string($plugin) && preg_match('/\A[A-Z][A-Za-z0-9]*\z/', $plugin) === 1 && is_dir($root . '/src/Plugins/' . $plugin)) {
                $there[] = 'src/Plugins/' . $plugin;
            }
        }
        $there = array_unique($there);

        return $there === [] ? [] : ['warning' => implode(', ', $there) . (\count($there) === 1 ? ' is' : ' are')
            . ' already in this house. A step that would make a file it holds fails there, and leaves that file as it is.'];
    }

    /** @param list<SequenceStep> $work */
    private static function obstacle(string $frontier, array $work): ?string
    {
        return match (true) {
            !\in_array($frontier, ['proceed-unfounded', 'compatible'], true) => 'foundation_' . $frontier,
            array_intersect(array_column($work, 'operation'), ['recipe:apply', 'capabilities:enable', 'foundation:found']) !== [] => 'reserved_recipe_step',
            default => null,
        };
    }

    /**
     * An installed capability may still need its provider, plugin, relying party or PHPStan extension.
     * Preserve the first occurrence of each requirement in the recipe's order.
     *
     * @param array<string, array<string, mixed>> $installed
     *
     * @return list<array<string, mixed>>
     */
    private static function requirements(Recipe $recipe, string $root, array $installed): array
    {
        $index = CapabilityIndex::read($root);
        $requirements = [];
        foreach (array_unique($recipe->capabilities) as $package) {
            $manifest = Capabilities::contract($installed[$package] ?? []);
            $undeclared = $manifest === null ? [] : Capabilities::unwired($root, $manifest, $package);
            $dev = Capabilities::isDevOnly($package, $index);
            $requirements[] = [
                'package' => $package,
                'state' => $manifest === null ? 'missing' : ($undeclared === [] ? 'installed' : 'installed, not declared'),
                'dev' => $dev,
                'locked_dev' => $dev && $manifest === null && CapabilityInstallPolicy::lockedDevCapability($root, $package) !== null,
            ] + array_filter(['undeclared' => $undeclared]);
        }

        return $requirements;
    }

    /**
     * Check for drift before spending a signature and again at the point of use.
     *
     * @return array<string, mixed>|null
     */
    public function refusal(mixed $digest): ?array
    {
        if ($digest !== $this->report['plan_digest']) {
            return ['ok' => false, 'error' => 'plan_mismatch'] + $this->report;
        }

        return $this->report['ok'] ? null : $this->report;
    }
}
