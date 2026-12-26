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

use Milpa\AppRuntime\Framework\HttpTemplates;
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
        $heard = self::heard('update', $typed);
        if (\is_string($heard)) {
            return ConsoleOutput::refused(['✗ ' . $heard]);
        }

        // THE FILES COMPOSER WILL NOT MOVE, said before it moves the rest (greenhouse decisions/0672). It is a warning: the
        // stage below knows which milpa/http would really land, and refuses the one this entry cannot answer with.
        foreach (HttpTemplates::warnings($this->root) as $warning) {
            ConsoleOutput::line('  ! ' . $warning);
        }

        // THE UPDATE BOOTS A STAGE BEFORE IT LANDS (greenhouse decisions/0527): no kernel is needed for that either.
        $staged = new StagedComposerRunner($this->root, new HouseBootWitness($this->root, $this->probe, unconfinedAccepted: $heard['accepted']));

        return self::report(Update::apply($this->root, $heard['dry'], $heard['packages'], $staged) + $staged->said());
    }

    /**
     * `coa repair <package> [--dry-run] [--accept-unconfined=<risk>]`.
     *
     * @param list<string> $typed
     */
    public function repair(array $typed): int
    {
        $heard = self::heard('repair', $typed);
        if (\is_string($heard)) {
            return ConsoleOutput::refused(['✗ ' . $heard]);
        }
        // By its flag, or by position, as the rest of this CLI takes what is required.
        $package = $heard['named'] !== '' ? $heard['named'] : $heard['packages'][0] ?? '';
        if ($package === '') {
            return ConsoleOutput::refused(['usage: php bin/coa repair <package>   — the one `coa doctor` names in its `action`']);
        }

        // As recovery (decisions/0527): what a repair installs is what a house that may not boot is missing.
        $staged = new StagedComposerRunner($this->root, new HouseBootWitness($this->root, $this->probe, unconfinedAccepted: $heard['accepted']), recovery: true);

        return self::fields(Repair::apply($this->root, $package, $heard['dry'], null, $staged) + $staged->said());
    }

    /**
     * What was typed after `update` or `repair`, or why it is not heard and nothing runs.
     *
     * A FLAG NOBODY DECLARED WAS DROPPED, SO `coa update --dryrun` UPDATED: whoever asked to see the change got the
     * change. These two take no schema through {@see RunnerInput}, so the rule is said here too, over the flags their
     * own help lists ({@see ConsoleCommands}). A word names a package, `vendor/name`: `dry-run` with no dashes is a
     * rehearsal somebody asked for, and `lock` is a word of Composer's own that this command never offered.
     *
     * @param list<string> $typed
     *
     * @return array{packages: list<string>, named: string, dry: bool, accepted: ?string}|string
     */
    private static function heard(string $command, array $typed): array|string
    {
        [$accepted, $misspelled] = UnconfinedAcceptance::in($typed);
        if ($misspelled !== null) {
            return $misspelled;
        }
        $flags = array_column(ConsoleCommands::all()[$command]['flags'], 'name');
        $packages = [];
        $named = '';
        $dry = false;
        for ($i = 0, $count = \count($typed); $i < $count; ++$i) {
            [$name, $value] = explode('=', $typed[$i], 2) + [1 => null];
            if (!str_starts_with($typed[$i], '-')) {
                if (!str_contains($typed[$i], '/')) {
                    return '«' . RunnerInput::shown($typed[$i]) . '» names no package: one is written vendor/name. Nothing ran.';
                }
                $packages[] = $typed[$i];
            } elseif (!\in_array($name, $flags, true)) {
                return "«{$command}» has no flag {$name}. Nothing ran. Its flags: " . implode(', ', $flags) . '.';
            } elseif ($name === '--dry-run') {
                if ($value !== null) {
                    return '--dry-run takes no value: it is there or it is not. Nothing ran.';
                }
                $dry = true;
            } elseif ($name === '--package') {
                $value ??= str_starts_with($typed[$i + 1] ?? '-', '-') ? null : $typed[++$i];
                if ($value === null) {
                    return '--package needs a value and got none. Nothing ran. Write --package=<package>.';
                }
                $named = $value;
            }
        }

        return ['packages' => $packages, 'named' => $named, 'dry' => $dry, 'accepted' => $accepted];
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
