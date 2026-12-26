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

use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Framework\HttpTemplates;
use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\CompiledCode;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Command\RollbackContracts;
use Milpa\DevTools\Doctor\AppDoctor;
use Milpa\DevTools\Doctor\DoctorReport;

/**
 * `coa doctor`: the architectural state of this app, explained WITHOUT booting it.
 *
 * It only RENDERS: the diagnosis is produced by {@see AppDoctor} as a value, so that one computation serves a terminal,
 * a TUI and an agent and none of them parses what another one printed. It is no operation because an operation runs with
 * the kernel up, and the tool that explains why a house does not boot cannot need it to boot.
 */
final readonly class HouseDoctor
{
    /**
     * Hold the house, who asks a fresh process whether it boots, and what this machine contains of it.
     *
     * @param \Closure(array<string, mixed>): string $contained what holds the code an agent runs here, said in one line,
     *                                                          given the house's own declarations
     */
    public function __construct(private ConsoleHouse $house, private BootProbe $probe, private \Closure $contained)
    {
    }

    /** Print the diagnosis and give back the exit `coa update` reads as its boot check. */
    public function report(): int
    {
        $declared = $this->house->root . '/config/plugins.php';
        if (!is_file($declared)) {
            return ConsoleOutput::refused(['✗ no config/plugins.php — this app declares no plugins']);
        }

        /** @var list<string> $classes */
        $classes = require $declared;
        $report = (new AppDoctor())->diagnose($classes, $this->house->root);
        ConsoleOutput::line('coa doctor · ' . \count($classes) . ' plugin(s) declared');
        ConsoleOutput::line('');

        $app = @include $this->house->root . '/config/app.php';
        $app = \is_array($app) ? $app : [];
        $this->declarations($app, $classes);
        foreach ($report->unreadable as $unreadable) {
            ConsoleOutput::line('  ✗ ' . $unreadable);
        }
        $this->warnings($report);
        self::graph($report);
        $this->custody($app);

        // A GRAPH THAT CLOSES IS NOT A HOUSE THAT BOOTS (greenhouse evidence/1067): a 0.200.3 house moved to 0.201.0
        // died in a plugin's boot() while this said the graph closed, exit 0 — and `coa update` reads this exit as its
        // boot check, so it printed `boots: 1`. The same fresh process the recovery path asks.
        $why = $report->ok() ? $this->probe->whyNot($this->house->root) : null;
        if ($why !== null) {
            return ConsoleOutput::refused(['✗ this house does not boot: ' . $why]);
        }
        $this->promises();

        return $report->ok() ? 0 : 1;
    }

    /**
     * What the files of this house declare twice, and the origins nobody wrote.
     *
     * `.milpa/agent.json` wins over `config/app.php`, so a key declared in both stops having effect in the file a person
     * opens (greenhouse evidence/0145). And a house made before 0.201 declared its rpId alone, and boots on the origins
     * derived from it (greenhouse decisions/0533) — or on the ones the process serving it adds (0534).
     *
     * @param array<string, mixed> $app
     * @param list<string>         $classes
     */
    private function declarations(array $app, array $classes): void
    {
        $said = array_map(
            static fn (string $key): string => "  ! «{$key}» está en config/app.php Y en .milpa/agent.json — gana el segundo",
            MachineOverlay::divergencias($app, $this->house->root),
        );
        $passkey = \in_array(PasskeyPlugin::class, $classes, true) && \is_array($app['passkey'] ?? null) ? $app['passkey'] : null;
        $undeclared = $passkey === null ? null : PasskeyPlugin::undeclaredOrigins($passkey);
        if ($undeclared !== null) {
            $said[] = '  ! ' . $undeclared;
        }
        $served = $passkey === null ? null : PasskeyPlugin::servedOriginsNotice($passkey);
        if ($served !== null) {
            $said[] = '  · ' . $served;
        }
        self::paragraph($said);
    }

    /**
     * What the doctor warns of on disk, the template files the next update would leave behind (0672), the capabilities
     * installed but unwired (greenhouse decisions/0650) and the proposals nobody reviewed.
     */
    private function warnings(DoctorReport $report): void
    {
        $given = get_object_vars($report)['warnings'] ?? [];
        $warnings = [...\is_array($given) ? array_values(array_filter($given, 'is_string')) : [], ...HttpTemplates::warnings($this->house->root)];
        $vendor = $this->house->root . '/vendor';
        foreach (is_dir($vendor) ? Capabilities::declaredBy($vendor) : [] as $package => $manifest) {
            $unwired = Capabilities::unwired($this->house->root, $manifest, $package);
            if ($unwired !== []) {
                $warnings[] = \sprintf('Capability %s is installed but unwired: %s', $package, implode(', ', $unwired));
            }
        }
        $open = (new ProposalStore($this->house->root))->summary()['open'];
        if ($open > 0) {
            $warnings[] = \sprintf('%d open agent proposal(s) awaiting human review — run: %sproposals:list', $open, Capabilities::cli());
        }
        self::paragraph(array_map(static fn (string $warning): string => '  ! ' . $warning, $warnings));
    }

    /**
     * The graph of capabilities: who provides, who asks, what is missing and whether it closes.
     *
     * What the resolver teaches is printed as it comes — what happened, why, how it is fixed and which lesson it leads
     * to. The `recommendedActions` are what an agent can apply without interpreting anything.
     */
    private static function graph(DoctorReport $report): void
    {
        foreach ($report->plugins as $plugin) {
            $provides = $plugin['provides'] === [] ? '—' : implode(', ', $plugin['provides']);
            $requires = $plugin['requires'] === [] ? '—' : implode(', ', $plugin['requires']);
            ConsoleOutput::line(sprintf('  %-22s provee: %-24s pide: %s', $plugin['name'], $provides, $requires));
        }
        ConsoleOutput::line('');

        foreach ($report->missing as $missing) {
            $id = \is_string($missing['id'] ?? null) ? $missing['id'] : (string) json_encode($missing);
            ConsoleOutput::line("  ✗ nadie provee «{$id}»");
        }
        foreach ($report->errors as $error) {
            ConsoleOutput::line('');
            ConsoleOutput::line('  ' . (string) $error['code'] . ': ' . (string) $error['message']);
            ConsoleOutput::line('    why:   ' . (string) $error['why']);
            foreach ((array) $error['fixes'] as $fix) {
                ConsoleOutput::line('    fix:   ' . (string) $fix);
            }
            foreach ((array) $error['recommendedActions'] as $action) {
                ConsoleOutput::line('    action: ' . (string) json_encode($action));
            }
            $academy = ((array) $error['learn'])['academy'] ?? null;
            if (\is_array($academy) && \is_string($academy['es'] ?? null)) {
                ConsoleOutput::line('    learn: ' . $academy['es']);
            }
        }

        ConsoleOutput::line('');
        ConsoleOutput::line($report->ok() ? '✓ el grafo cierra' : '✗ esta app no va a arrancar así');
    }

    /**
     * What this house keeps a secret in, what contains what an agent runs, and what a house that lends has to know.
     *
     * None of it is a failure: this exit is `coa update`'s boot check.
     *
     * @param array<string, mixed> $app
     */
    private function custody(array $app): void
    {
        // A SECRET HAS ONE PLACE TO LIVE (greenhouse evidence/1161). Stopping a trial from copying the envelope does
        // not remove a copy a house already made: a trial opened before the update keeps it until it is decided. Name
        // each one, with the step that erases it, so no secret lingers unseen.
        foreach (SecretFiles::trialsHoldingASecret($this->house->root) as $trial) {
            ConsoleOutput::line("  ! trial «{$trial}» still holds a copy of a file this house keeps a secret in — "
                . 'discard it: ' . Capabilities::cli() . "sandbox:discard --workspace={$trial} --sign");
        }

        // WHAT CONTAINS WHAT AN AGENT RUNS HERE (greenhouse decisions/0607, annex; evidence/1181). Two things can: this
        // machine confines a trial, or the house runs inside something that holds it and says so. IN EVERY STATE
        // (greenhouse decisions/0612): a declared house is always said — «declared, not checked» — because the house
        // cannot check what it declares, and a doctor that says nothing reads as a house that is safe (evidence/1186).
        ConsoleOutput::line(($this->contained)($app));

        // WHAT A SERVER OF A HOUSE THAT LENDS RUNS IS NOT ASKED OF OPCACHE (greenhouse decisions/0615, the seventh
        // review; decided by Rod, 2026-10-13: a limit of whoever operates the house, said here). One line, to a house
        // that keeps a book of standing grants.
        if (StandingLedger::forRoot($this->house->root)->exists()) {
            ConsoleOutput::line(CompiledCode::saidToAHouseThatLends(\ini_get('opcache.validate_timestamps'), \ini_get('opcache.revalidate_freq')));
        }
    }

    /**
     * The guaranteed rollbacks whose inverse this app does not offer.
     *
     * `Reversibility::Guaranteed` buys less scrutiny, and a profile alone cannot see whether the name it declared
     * exists: only the table knows. It is asked here and not at the start because an app that promised what it cannot do
     * is not broken, it is in debt — and AFTER the verdict of the graph, wrapped, because the doctor exists for the very
     * case in which the kernel does not come up.
     *
     * Silent when everything resolves: a report that prints a heading to say «nothing» trains people to skip it. NOT
     * silent when the table could not be composed: owing nothing and not having been able to ask must not look alike.
     */
    private function promises(): void
    {
        try {
            $broken = RollbackContracts::findings($this->house->operations());
        } catch (\Throwable $unasked) {
            ConsoleOutput::line('');
            ConsoleOutput::line('  ? no se pudieron leer las promesas de reversa: ' . $unasked->getMessage());

            return;
        }
        if ($broken === []) {
            return;
        }

        ConsoleOutput::line('');
        ConsoleOutput::line('  promesas de reversa que esta app no puede cumplir:');
        foreach ($broken as $finding) {
            ConsoleOutput::line('  ✗ ' . $finding);
        }
    }

    /**
     * Print some lines and the blank one that closes them; nothing when there are none.
     *
     * @param list<string> $lines
     */
    private static function paragraph(array $lines): void
    {
        foreach ($lines === [] ? [] : [...$lines, ''] as $line) {
            ConsoleOutput::line($line);
        }
    }
}
