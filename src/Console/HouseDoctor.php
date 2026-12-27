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
use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\ReadinessState;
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
 *
 * TWO QUESTIONS, TWO EXITS. Alone it answers whether the house boots, and `coa update` reads that exit. With `--ci` it
 * also answers whether the house serves ({@see HttpTemplates::serviceIssues()}): a house can boot and answer 404 on every
 * route. Advice fails neither. With `--json` both answers are in one document, and the exit is still the one asked for.
 *
 * @phpstan-import-type ServiceIssue from HttpTemplates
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

    /**
     * Print the diagnosis and give back its exit: the one `coa update` reads as its boot check, or the one of `--ci`.
     *
     * @param list<string> $typed what was written after `doctor`
     */
    public function report(array $typed = []): int
    {
        $json = \in_array('--json', $typed, true);
        $declared = $this->house->root . '/config/plugins.php';
        $slip = self::slip($typed) ?? (is_file($declared) ? null : 'no config/plugins.php — this app declares no plugins');
        if ($slip !== null) {
            return ConsoleOutput::refused([$json ? self::encoded(['ok' => false, 'ci_ok' => false, 'error' => $slip]) : '✗ ' . $slip]);
        }

        $ci = \in_array('--ci', $typed, true);

        return $json ? $this->document($declared, $ci) : $this->told($declared, $ci);
    }

    /**
     * Why what was typed is not heard and nothing is diagnosed, or null: a flag that was dropped would pass for one that was obeyed.
     *
     * @param list<string> $typed
     */
    private static function slip(array $typed): ?string
    {
        $flags = array_column(ConsoleCommands::all()['doctor']['flags'], 'name');
        foreach ($typed as $word) {
            $name = explode('=', $word, 2)[0];
            $why = match (true) {
                \in_array($word, $flags, true) => null,
                \in_array($name, $flags, true) => "{$name} takes no value: it is there or it is not. Nothing ran.",
                str_starts_with($word, '-') => "«doctor» has no flag {$name}. Nothing ran. Its flags: " . implode(', ', $flags) . '.',
                default => '«doctor» takes no words and got «' . RunnerInput::shown($word) . '». Nothing ran. Its flags: ' . implode(', ', $flags) . '.',
            };
            if ($why !== null) {
                return $why;
            }
        }

        return null;
    }

    /** The diagnosis for a person, each part as soon as it is known: the last ones start processes, and one may not come back. */
    private function told(string $declared, bool $ci): int
    {
        /** @var list<string> $classes */
        $classes = require $declared;
        $report = (new AppDoctor())->diagnose($classes, $this->house->root);
        ConsoleOutput::line('coa doctor · ' . \count($classes) . ' plugin(s) declared');
        ConsoleOutput::line('');

        $app = $this->app();
        self::paragraph($this->declarations($app, $classes));
        foreach ($report->unreadable as $unreadable) {
            ConsoleOutput::line('  ✗ ' . $unreadable);
        }
        $issues = $this->serviceIssues($report);
        $warnings = $this->warnings($report, $issues);
        self::paragraph([...$warnings, ...$this->hints($warnings)]);
        self::graph($report);
        array_map(ConsoleOutput::line(...), $this->custody($app));

        // A GRAPH THAT CLOSES IS NOT A HOUSE THAT BOOTS (greenhouse evidence/1067): a 0.200.3 house moved to 0.201.0
        // died in a plugin's boot() while this said the graph closed, exit 0 — and `coa update` reads this exit as its
        // boot check, so it printed `boots: 1`. The same fresh process the recovery path asks.
        $why = $report->ok() ? $this->probe->whyNot($this->house->root) : null;
        if ($issues !== []) {
            ConsoleOutput::line('');
            ConsoleOutput::line('  what leaves this house without service:');
            foreach ($issues as $issue) {
                ConsoleOutput::line("  ✗ {$issue['message']}. {$issue['action']}");
            }
            if (!$ci) {
                ConsoleOutput::line('  run with --ci to fail on service unavailability');
            }
        }
        if ($why !== null) {
            return ConsoleOutput::refused(['✗ this house does not boot: ' . $why]);
        }
        $this->promises();
        $this->whatWorks();

        return $report->ok() && !($ci && $issues !== []) ? 0 : 1;
    }

    /**
     * The same diagnosis for a machine: one JSON document on one line, whatever the exit.
     *
     * `boots` is null when the graph already said no and nobody was asked, and `rollback_debt` and `readiness` when they
     * could not be read: none is a `false` or a zero. What the files of the house print while they are read is not the document.
     */
    private function document(string $declared, bool $ci): int
    {
        ob_start();
        try {
            /** @var list<string> $classes */
            $classes = require $declared;
            $report = (new AppDoctor())->diagnose($classes, $this->house->root);
            $app = $this->app();
            $issues = $this->serviceIssues($report);
            $said = [...$this->declarations($app, $classes), ...$this->warnings($report, $issues), ...$this->custody($app)];
            $why = $report->ok() ? $this->probe->whyNot($this->house->root) : null;
            $boots = $report->ok() ? $why === null : null;
            $debt = $boots === true ? $this->debt() : null;
            $readiness = $boots === true ? $this->readiness() : null;
            if ($debt instanceof \Throwable) {
                $said[] = '  ! no se pudieron leer las promesas de reversa: ' . $debt->getMessage();
            }
            if ($readiness instanceof \Throwable) {
                $said[] = '  ! what works in this house could not be read: ' . $readiness->getMessage();
            }
            $marked = static fn (string $mark): array => array_values(array_map(
                static fn (string $line): string => substr($line, \strlen($mark)),
                array_filter($said, static fn (string $line): bool => str_starts_with($line, $mark)),
            ));
            $document = self::encoded([
                'ok' => $boots === true,
                'ci_ok' => $boots === true && $issues === [],
                'boots' => $boots,
                'boot_error' => $why,
                'plugins' => $report->plugins,
                'unreadable' => $report->unreadable,
                'missing' => $report->missing,
                'errors' => $report->errors,
                'service_issues' => $issues,
                'warnings' => $marked('  ! '),
                'notes' => $marked('  · '),
                'adoption' => HttpTemplates::adoption($this->house->root),
                'rollback_debt' => \is_array($debt) ? $debt : null,
                'readiness' => $readiness instanceof HouseReadiness ? $readiness->toArray() : null,
            ]);
        } finally {
            ob_end_clean();
        }
        ConsoleOutput::line($document);

        return $boots === true && !($ci && $issues !== []) ? 0 : 1;
    }

    /** @param array<string, mixed> $document */
    private static function encoded(array $document): string
    {
        return json_encode($document, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> what `config/app.php` declares */
    private function app(): array
    {
        $app = @include $this->house->root . '/config/app.php';

        return \is_array($app) ? $app : [];
    }

    /**
     * What leaves this house without service: what this runtime sees, and what a milpa/devtools that gives rows adds.
     *
     * Of one cause in one file, the row of this runtime: it reads the birth record, so its step is the one that works here.
     *
     * @return list<ServiceIssue>
     */
    private function serviceIssues(DoctorReport $report): array
    {
        $issues = [];
        foreach ([...HttpTemplates::serviceIssues($this->house->root), ...self::given($report)] as $issue) {
            $issues[$issue['code'] . ' ' . $issue['file']] ??= $issue;
        }

        return array_values($issues);
    }

    /** @return list<ServiceIssue> the rows of the doctor of the tools: none from a milpa/devtools older than them */
    private static function given(DoctorReport $report): array
    {
        $rows = [];
        $given = get_object_vars($report)['serviceIssues'] ?? [];
        foreach (\is_array($given) ? $given : [] as $row) {
            [$code, $file, $message, $action] = [$row['code'] ?? null, $row['file'] ?? null, $row['message'] ?? null, $row['action'] ?? null];
            if (\is_string($code) && \is_string($file) && \is_string($message) && \is_string($action)) {
                $rows[] = ['code' => $code, 'severity' => 'unavailable', 'file' => $file, 'message' => $message, 'action' => $action];
            }
        }

        return $rows;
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
     *
     * @return list<string>
     */
    private function declarations(array $app, array $classes): array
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

        return $said;
    }

    /**
     * What the doctor warns of on disk, the template files the next update would leave behind (0672), the capabilities
     * installed but unwired (greenhouse decisions/0650) and the proposals nobody reviewed.
     *
     * The doctor of the tools also warns of an entry that answers 404. That is said as what it is, a service issue.
     *
     * @param list<ServiceIssue> $issues
     *
     * @return list<string>
     */
    private function warnings(DoctorReport $report, array $issues): array
    {
        $given = get_object_vars($report)['warnings'] ?? [];
        $given = \is_array($given) ? array_filter($given, 'is_string') : [];
        foreach ([...$issues, ...self::given($report)] as $issue) {
            $given = array_filter($given, static fn (string $warning): bool => !str_starts_with($warning, $issue['message']));
        }
        $warnings = [...array_values($given), ...HttpTemplates::warnings($this->house->root)];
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

        return array_map(static fn (string $warning): string => '  ! ' . $warning, $warnings);
    }

    /**
     * What this house has and does not use, for whoever wants to: no failure, and silent when there is nothing to do.
     *
     * @param list<string> $said the warnings already printed, because `coa update` gives one of these as a warning too
     *
     * @return list<string>
     */
    private function hints(array $said): array
    {
        $hints = [];
        foreach (HttpTemplates::adoption($this->house->root) as $row) {
            $hint = $row['message'] . '. ' . $row['action'];
            if ($row['action'] !== null && !\in_array('  ! ' . $hint, $said, true)) {
                $hints[] = '  · ' . $hint;
            }
        }

        return $hints;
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
     *
     * @return list<string>
     */
    private function custody(array $app): array
    {
        $said = [];
        // A SECRET HAS ONE PLACE TO LIVE (greenhouse evidence/1161). Stopping a trial from copying the envelope does
        // not remove a copy a house already made: a trial opened before the update keeps it until it is decided. Name
        // each one, with the step that erases it, so no secret lingers unseen.
        foreach (SecretFiles::trialsHoldingASecret($this->house->root) as $trial) {
            $said[] = "  ! trial «{$trial}» still holds a copy of a file this house keeps a secret in — "
                . 'discard it: ' . Capabilities::cli() . "sandbox:discard --workspace={$trial} --sign";
        }

        // WHAT CONTAINS WHAT AN AGENT RUNS HERE (greenhouse decisions/0607, annex; evidence/1181). Two things can: this
        // machine confines a trial, or the house runs inside something that holds it and says so. IN EVERY STATE
        // (greenhouse decisions/0612): a declared house is always said — «declared, not checked» — because the house
        // cannot check what it declares, and a doctor that says nothing reads as a house that is safe (evidence/1186).
        $said[] = ($this->contained)($app);

        // WHAT A SERVER OF A HOUSE THAT LENDS RUNS IS NOT ASKED OF OPCACHE (greenhouse decisions/0615, the seventh
        // review; decided by Rod, 2026-10-13: a limit of whoever operates the house, said here). One line, to a house
        // that keeps a book of standing grants.
        if (StandingLedger::forRoot($this->house->root)->exists()) {
            $said[] = CompiledCode::saidToAHouseThatLends(\ini_get('opcache.validate_timestamps'), \ini_get('opcache.revalidate_freq'));
        }

        return $said;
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
        $broken = $this->debt();
        if ($broken instanceof \Throwable) {
            ConsoleOutput::line('');
            ConsoleOutput::line('  ? no se pudieron leer las promesas de reversa: ' . $broken->getMessage());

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
     * What this house lists and cannot do now, with what mends it (greenhouse decisions/0674).
     *
     * Like the promises: a house that lacks something is not broken, so it fails nothing, it is asked once the house is
     * known to boot, and it is silent when everything can work — but not when nobody could tell.
     */
    private function whatWorks(): void
    {
        $readiness = $this->readiness();
        if ($readiness instanceof \Throwable) {
            ConsoleOutput::line('');
            ConsoleOutput::line('  ? what works in this house could not be read: ' . $readiness->getMessage());

            return;
        }
        $said = [];
        foreach ([ReadinessState::Inoperative, ReadinessState::Unknown] as $state) {
            foreach ($readiness->causes($state) as $cause) {
                $said[] = '  ! ' . implode(', ', $cause['operations']) . ' — ' . $state->value;
                $said[] = "      {$cause['condition']}: {$cause['reason']}";
                if ($cause['remedy'] !== null) {
                    $said[] = '      remedy: ' . $cause['remedy'];
                }
            }
        }
        if ($said === []) {
            return;
        }
        $count = array_map(static fn (ReadinessState $state): string => \count($readiness->in($state)) . ' ' . $state->value, ReadinessState::cases());
        array_map(ConsoleOutput::line(...), ['', '  what this house lists: ' . implode(' · ', $count), ...$said]);
    }

    /** What each command of this house can do now, or why nobody could tell. */
    private function readiness(): HouseReadiness|\Throwable
    {
        try {
            return $this->house->readiness();
        } catch (\Throwable $unasked) {
            return $unasked;
        }
    }

    /** @return list<string>|\Throwable the promises nobody here can keep, or why the table could not be read */
    private function debt(): array|\Throwable
    {
        try {
            return RollbackContracts::findings($this->house->operations());
        } catch (\Throwable $unasked) {
            return $unasked;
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
