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

use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Support\StagedComposerRunner;
use Milpa\DevTools\Doctor\Repair;
use Milpa\DevTools\Doctor\Update;

/**
 * `coa update` and `coa repair`: moving what is installed, without a kernel.
 *
 * An operation runs with the kernel up, and the case these two attend is exactly the one where it does not come up:
 * with a required capability and no provider, every operation dies of the same error. The decision itself lives beside
 * the doctor that recommends it ({@see Repair}), because two versions of «may this be repaired?» would disagree the day
 * it matters.
 */
final readonly class HouseUpkeep
{
    /** Hold where the app lives and who says whether the stage of what Composer would install boots. */
    public function __construct(private string $root, private BootProbe $probe)
    {
    }

    /**
     * `coa update [package…] [--dry-run] [--accept-unconfined=<risk>]`.
     *
     * @param list<string> $typed
     */
    public function update(array $typed): int
    {
        [$accepted, $misspelled] = UnconfinedAcceptance::in($typed);
        if ($misspelled !== null) {
            return ConsoleOutput::refused(['✗ ' . $misspelled]);
        }
        $packages = array_values(array_filter($typed, static fn (string $argument): bool => !str_starts_with($argument, '-')));

        // THE UPDATE BOOTS A STAGE BEFORE IT LANDS (greenhouse decisions/0527): no kernel is needed for that either.
        $staged = new StagedComposerRunner($this->root, new HouseBootWitness($this->root, $this->probe, unconfinedAccepted: $accepted));

        return self::report(Update::apply($this->root, \in_array('--dry-run', $typed, true), $packages, $staged) + $staged->said());
    }

    /**
     * `coa repair <package> [--dry-run] [--accept-unconfined=<risk>]`.
     *
     * @param list<string> $typed
     */
    public function repair(array $typed): int
    {
        [$accepted, $misspelled] = UnconfinedAcceptance::in($typed);
        if ($misspelled !== null) {
            return ConsoleOutput::refused(['✗ ' . $misspelled]);
        }
        $package = self::package($typed);
        if ($package === '') {
            return ConsoleOutput::refused(['usage: php bin/coa repair <package>   — the one `coa doctor` names in its `action`']);
        }

        // As recovery (decisions/0527): what a repair installs is what a house that may not boot is missing.
        $staged = new StagedComposerRunner($this->root, new HouseBootWitness($this->root, $this->probe, unconfinedAccepted: $accepted), recovery: true);

        return self::fields(Repair::apply($this->root, $package, \in_array('--dry-run', $typed, true), null, $staged) + $staged->said());
    }

    /**
     * The package to repair: by its flag, or by position, as the rest of this CLI takes what is required.
     *
     * @param list<string> $typed
     */
    private static function package(array $typed): string
    {
        $package = '';
        foreach ($typed as $argument) {
            if (str_starts_with($argument, '--package=')) {
                $package = substr($argument, \strlen('--package='));
            } elseif ($package === '' && !str_starts_with($argument, '-')) {
                $package = $argument;
            }
        }

        return $package;
    }

    /**
     * Print what an update did — or would do — and give back its exit.
     *
     * @param array<string, mixed> $result
     */
    private static function report(array $result): int
    {
        foreach ($result as $field => $value) {
            if ($field === 'would' && \is_array($value)) {
                ConsoleOutput::line('would:');
                foreach ($value as $line) {
                    ConsoleOutput::line('  ' . (string) $line);
                }
            } elseif ($field === 'changed' && \is_array($value)) {
                ConsoleOutput::line('changed:' . ($value === [] ? ' nada se movió' : ''));
                foreach ($value as $name => $pair) {
                    ConsoleOutput::line(sprintf('  %-26s %s → %s', $name, (string) ($pair['from'] ?? '—'), (string) ($pair['to'] ?? '—')));
                }
            } else {
                self::field($field, $value);
            }
        }

        return ($result['ok'] ?? false) === true ? 0 : 1;
    }

    /** @param array<string, mixed> $result */
    private static function fields(array $result): int
    {
        foreach ($result as $field => $value) {
            self::field($field, $value);
        }

        return ($result['ok'] ?? false) === true ? 0 : 1;
    }

    private static function field(string $field, mixed $value): void
    {
        ConsoleOutput::line(sprintf('%-12s %s', $field . ':', ConsoleOutput::value($value)));
    }
}
