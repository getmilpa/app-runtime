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

namespace Milpa\AppRuntime\Agent;

use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\AppRuntime\Support\ChildProcess;
use Milpa\AppRuntime\Support\PhpBinary;
use Milpa\AppRuntime\Support\ShellArgument;

/**
 * What makes the confinement TRUE and not merely claimed: it runs the trial's operation in a
 * namespace where the host root is read-only, the network is gone, and the pid space is its own.
 *
 * ── FAIL CLOSED ─────────────────────────────────────────────────────────────────────────────────
 *
 * greenhouse decisions/0069 §9: without an unprivileged user namespace there is no sandbox, and
 * without a sandbox there is NO TRIAL. The runner reports {@see available()} as false and the router
 * plans nothing — the call falls back to the declared ceiling and pauses, exactly as it did before
 * any of this existed. A runner that «copied and diffed and claimed» without the namespace would be
 * claiming a confinement it never imposed, which is the one thing this must never do.
 */
final class TrialRunner
{
    /** The namespaces every trial is confined by: its own network (none) and its own pids. */
    // `--unshare-ipc` (greenhouse CH, L-2): without it a confined process shares the host SysV/POSIX-shm IPC and
    // could attach to another process's shared-memory segment. `--new-session` (L-3): a new session so the child
    // keeps no controlling TTY of the launcher (a trial's child reads from pipes, not a tty, so this breaks nothing).
    private const NAMESPACES = ['--unshare-net', '--unshare-pid', '--unshare-ipc', '--new-session', '--die-with-parent'];

    // /DEV/NULL, AND NO OTHER DEVICE (greenhouse evidence/1060): bwrap binds read-only WITHOUT devices, so
    // under `--ro-bind / /` alone `/dev/null` is there and cannot be opened. git opens it at every start
    // (and refuses to run without it), a shell's `2>/dev/null` fails before running its command, and the
    // boot witness of 0515 could not start its child — every witnessed writer refused inside a leg. The
    // sink is bound back with its device; /dev/zero, /dev/tty and the rest stay closed.
    private const ROOT_MOUNTS = ['--ro-bind', '/', '/', '--dev-bind', '/dev/null', '/dev/null'];

    /**
     * Set in a trial's own environment (`--setenv`), so a boot check asked from INSIDE a trial does not build a SECOND
     * confinement. A user namespace nested in the trial's own is instant on a host but, in a container, neither works
     * nor fails — it waits, and the trial timed out (the 0.219.0 regression t-0104 measured, greenhouse evidence/1186).
     * The enclosing trial already confines (no network, the mask), so the inner check boots plain within it (0607).
     * The variable alone is never trusted: a process is in a trial when its room shows it ({@see trialClaim()}).
     */
    public const INSIDE_TRIAL_ENV = 'MILPA_TRIAL';

    /**
     * The namespace arguments that run here, probed once: false before the probe, null when none does.
     *
     * @var list<string>|false|null
     */
    private array|false|null $namespaces = false;

    /** Whether a fresh procfs mounts here (B5), probed once with the confining shape: null before the probe. */
    private ?bool $procMountable = null;

    /** The PHP a trial runs — found by {@see PhpBinary}, because under FrankenPHP `PHP_BINARY` is empty (0505). */
    private readonly string $php;

    /** The shell the launcher runs in, looked for once: `bash` where there is one, for it names any descriptor. */
    private ?string $launcherShell = null;

    public function __construct(
        private readonly string $bwrap = 'bwrap',
        private readonly int $timeoutSeconds = 60,
        ?string $php = null,
        private readonly ?TrialInputObserver $inputObserver = null,
    ) {
        $this->php = $php ?? PhpBinary::path();
    }

    /** Is there an unprivileged user namespace here for bwrap to use? Probed once, then remembered. */
    public function available(): bool
    {
        return $this->namespaces() !== null;
    }

    /**
     * Is bubblewrap here at all? The difference between «install it» and «it is here, and is refused a namespace»
     * (greenhouse evidence/1186: the image carries it, and under Docker's own profile it cannot confine). The tool
     * is looked for, never run: whether it CAN confine is {@see available()}'s to say, and is asked once.
     */
    public function installed(): bool
    {
        return $this->resolvable($this->bwrap);
    }

    /**
     * True when this very process runs INSIDE a trial — so a confinement asked here would nest in the trial's own
     * (never do that: {@see INSIDE_TRIAL_ENV}). The enclosing trial already confines whatever this process boots.
     *
     * KNOWN BY ITS ROOM, NOT BY WHAT IT IS TOLD (greenhouse decisions/0631): {@see trialClaim()}.
     */
    public static function insideTrial(): bool
    {
        return self::trialClaim() === true;
    }

    /**
     * Whether this process says it runs inside a trial, and whether its room shows it: null when nothing says so;
     * true when {@see INSIDE_TRIAL_ENV} says so AND the room is a trial's — the confinement's own mark is in place
     * ({@see MARK}: the null device the confinement places with a mount over a file of its home) and there is no route
     * off this host, over IPv4 or IPv6; false when the variable says so and the room does not. A false claim is never
     * trusted: every door that asks refuses instead of booting plain (decisions/0631).
     */
    public static function trialClaim(): ?bool
    {
        if (getenv(self::INSIDE_TRIAL_ENV) !== '1') {
            return null;
        }
        $home = getenv('HOME');
        $mark = \is_string($home) && $home !== '' ? @lstat($home . '/' . self::MARK) : false;
        $marked = $mark !== false && ($mark['mode'] & 0o170000) === 0o020000 && $mark['rdev'] === self::NULL_DEVICE;
        // A UDP "connect" sends nothing: it asks the kernel for a route, and a trial's network has none but loopback.
        $routed = false;
        foreach (['udp://192.0.2.1:9', 'udp://[2001:db8::1]:9'] as $address) {
            $socket = @stream_socket_client($address, $errno, $error, 1);
            if (\is_resource($socket)) {
                fclose($socket);
                $routed = true;
            }
        }

        return $marked && !$routed;
    }

    /** What a door says when the variable says «trial» and the room does not, before it refuses. */
    public const FALSE_CLAIM = 'MILPA_TRIAL=1 is set, but this process is not in a trial: its room shows no confinement '
        . '(the trial\'s mark is not in place, or it has a route off this host). Nothing was booted; unset MILPA_TRIAL — '
        . 'a trial sets it for itself (decisions/0631)';

    /**
     * The file of a trial's home the confinement binds the null device over: the trial's own mark. Under `var/`, which
     * no copy of a tree ever carries, so a check that copies the tree it runs in never meets it.
     */
    public const MARK = 'var/.milpa-trial';

    /** The device number of the null device (major 1, minor 3). */
    private const NULL_DEVICE = 0x103;

    /**
     * The confinement's own mark, for a trial whose home is `$home` ({@see trialClaim()}): an empty file made there if
     * it is not, with the null device bound over it. Comes last, after every bind of the home. Without a home that can
     * hold it, there is no mark, and the trial is not recognised as one — the safe direction.
     *
     * @return list<string>
     */
    private static function mark(string $home): array
    {
        $home = realpath($home);
        if ($home === false || is_link($home . '/var') || (!is_dir($home . '/var') && !@mkdir($home . '/var', 0o700))) {
            return [];
        }
        // The mark is made where the home really is, never through a link someone left in it.
        $path = $home . '/' . self::MARK;
        if (realpath(\dirname($path)) !== $home . '/var' || is_link($path) || (file_exists($path) && !is_file($path))) {
            return [];
        }
        if (!is_file($path)) {
            $made = @fopen($path, 'x');
            if ($made === false) {
                return [];
            }
            fclose($made);
        }

        return ['--ro-bind', '/dev/null', $path];
    }

    /**
     * The namespace arguments a confined process runs with here — the trial's and a confined request's alike —
     * or null when bubblewrap cannot confine anything on this kernel.
     *
     * ── ROOT IN A CONTAINER (greenhouse evidence/1092) ──────────────────────────────────────────────────
     *
     * The plain shape is asked first, and wherever it runs nothing changes: a host's unprivileged bubblewrap
     * already makes a user namespace on its own, and a setuid one must not be asked for one. Root WITHOUT
     * `CAP_SYS_ADMIN` — the house inside the Desktop's container — is refused the plain shape and never asks for
     * a user namespace by itself, because it already is uid 0; there `--unshare-user` is the one shape that
     * runs, with the same read-only root, no network and its own pids. Whichever shape answered is the one every
     * run uses: a confinement is never claimed in one shape and imposed in another.
     *
     * @return list<string>|null
     */
    public function namespaces(): ?array
    {
        if ($this->namespaces !== false) {
            return $this->namespaces;
        }
        if (! $this->resolvable($this->bwrap)) {
            return $this->namespaces = null;
        }
        foreach ([self::NAMESPACES, ['--unshare-user', ...self::NAMESPACES]] as $shape) {
            $probe = ChildProcess::run([$this->bwrap, ...$shape, '--ro-bind', '/', '/', '--', $this->php, '-r', 'exit(0);']);
            if ($probe !== null && $probe['exit'] === 0) {
                return $this->namespaces = $shape;
            }
        }

        return $this->namespaces = null;
    }

    /**
     * Can a fresh procfs be mounted here, under the shape this runner confines with? Probed once, then remembered —
     * like {@see namespaces()}, and with the same shape, so a confinement is not claimed with `/proc` private in one
     * place and imposed in another.
     *
     * `--proc /proc` (B5, {@see maskArgs()}) hides the host's other processes' command lines. It needs the pid
     * namespace — which the probed shape carries — AND the kernel's leave to mount a procfs over the read-only root.
     * On bare metal it mounts. In a default Docker container `/proc` is masked (the runtime's own read-only overlays
     * and masked paths) and bwrap cannot mount a fresh one: the mount fails and takes the whole confinement with it,
     * so NO trial booted in the `:dev` image (greenhouse CH, t-0110 C8). There `--proc` is skipped and the container's
     * own pid namespace does the hiding the flag would — the host's processes are already out of this `/proc`.
     *
     * False when nothing can be confined here at all (no namespace shape): there is no confinement to add `/proc` to.
     */
    public function procMountable(): bool
    {
        if ($this->procMountable !== null) {
            return $this->procMountable;
        }
        $namespaces = $this->namespaces();
        if ($namespaces === null) {
            return $this->procMountable = false;
        }
        $probe = ChildProcess::run([$this->bwrap, ...$namespaces, '--ro-bind', '/', '/', '--proc', '/proc', '--', $this->php, '-r', 'exit(0);']);

        return $this->procMountable = ($probe !== null && $probe['exit'] === 0);
    }

    /**
     * This runner with another ceiling of time per call — the same bubblewrap, the same PHP, and the namespaces it
     * already probed. For a call the house makes on its own account and will not wait a whole minute for
     * ({@see CapabilityExercise}): it is no session's authoring call, so nothing observes its inputs for one.
     */
    public function within(int $seconds): self
    {
        $runner = new self($this->bwrap, $seconds, $this->php);
        $runner->namespaces = $this->namespaces();
        $runner->procMountable = $this->procMountable();

        return $runner;
    }

    /**
     * The confinement this runner imposes, named so a recorded trial can state what it ran under.
     *
     * @return array{fs: string, net: string, pid: string}
     */
    public function bounds(): array
    {
        return TrialWorkspace::BOUNDS;
    }

    /**
     * The argv that confines a boot of a tree the house did NOT apply — the boot check of code nobody applied runs
     * as a trial (greenhouse decisions/0607, Rod's alternative A; evidence/1180): the namespaces a trial found here
     * (no network, its own pids), the root read-only, `/dev/null` bound back so git and a shell's `2>/dev/null`
     * work (evidence/1060), the tree bound so its own `var/` can be written while it boots, and THE MASK — the
     * secret files AND the keyring the house signs with — through the one place ({@see maskArgs}, placed AFTER the
     * writable bind so the bind cannot re-expose a secret the tree carries).
     *
     * Null when nothing can be confined here (no unprivileged namespace, e.g. macOS): the caller boots the candidate
     * UNCONFINED and must SAY so (0607: where there is no bwrap it runs unconfined; confining it there is another
     * slice). The applied house's boot is not confined by this and does not change.
     *
     * @return list<string>|null
     */
    public function confinement(string $tree, string $secretsRoot): ?array
    {
        $namespaces = $this->namespaces();
        if ($namespaces === null) {
            return null;
        }

        return [...$this->fromNothing(), ...$namespaces, ...self::environmentFloor($tree, $tree), ...self::ROOT_MOUNTS,
            '--bind', $tree, $tree, ...$this->maskArgs($secretsRoot), ...self::mark($tree),
            ...ConfinedPhpExtensions::mounts($this->php, $tree, $secretsRoot)];
    }

    /**
     * Run one operation of work IN THE HOUSE, confined to its state (greenhouse decisions/0588, rule 2).
     *
     * Not a trial: there is no copy. The child runs against the house itself with the same confinement a trial
     * has — the root read-only, no network, its own pids — and of the house only the paths of the operation's
     * state are bound for writing, with a scratch directory for its temporary files. A handler that writes
     * anywhere else gets the system's error.
     *
     * THE PATHS ARE JUDGED AGAIN HERE, ON THE REAL PATH. They were judged when the declaration was read; between
     * the two a link may have appeared, and a mount follows links. So each one must still be a place for state
     * ({@see HouseWork::notAPlaceForState()}, which walks the real path of the house for links) and must exist.
     *
     * @param string               $runner  the script the child runs: `<runner> <root> <operation> <json>`
     * @param array<string, mixed> $input
     * @param list<string>         $state   the paths the call may write, relative to the house root
     * @param string               $scratch a directory of this call's own, for temporary files
     *
     * @throws \RuntimeException when a path is not a place for state, does not exist or is reached through a link
     */
    public function work(string $root, string $runner, string $operation, array $input, array $state, string $scratch): TrialRun
    {
        $house = realpath($root);
        if ($house === false || $state === []) {
            throw new \RuntimeException('Work runs confined to a declared state, and none was given.');
        }
        $command = ['timeout', '-k', '2', (string) $this->timeoutSeconds, ...$this->fromNothing(),
            ...$this->namespaces() ?? self::NAMESPACES, ...self::environmentFloor($scratch, $scratch), ...self::ROOT_MOUNTS,
            ...TrialWriteBoundary::stateBinds($house, $state)];
        if (! is_dir($scratch) || is_link($scratch)) {
            throw new \RuntimeException('Work needs a scratch directory of its own.');
        }
        $cmd = $this->command([
            ...$command, '--bind', $scratch, $scratch,
            ...$this->maskArgs($house), ...self::mark($scratch),
            ...ConfinedPhpExtensions::mounts($this->php, $scratch, $house),
        ], $scratch, [$runner, $house, $operation, json_encode($input, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}']);
        [$exit, $stdout, $stderr] = $this->exec($cmd);

        return new TrialRun(
            exit: $exit,
            output: $this->lastJson($stdout),
            stdout: $stdout,
            stderr: $this->diagnostic($exit, $stdout, $stderr, 'call'),
            bounds: ['fs' => 'ro-root+rw-declared-state+rw-scratch', 'net' => 'unshared', 'pid' => 'unshared'],
            report: [],
        );
    }

    /**
     * Run one operation in the trial and read the result on the host side.
     *
     * @param array<string, mixed> $input
     * @param list<string>|null    $writePaths null retains the unrestricted trial; a list confines authoring
     */
    public function run(TrialWorkspace $workspace, string $operation, array $input, ?array $writePaths = null): TrialRun
    {
        $json = json_encode($input, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}';

        $temporary = self::temporary($workspace);

        $house = (string) realpath($workspace->root);
        $command = ['timeout', '-k', '2', (string) $this->timeoutSeconds, ...$this->fromNothing(),
            ...$this->namespaces() ?? self::NAMESPACES, ...self::environmentFloor($temporary, $temporary), ...self::ROOT_MOUNTS,
            ...TrialWriteBoundary::trialBinds($workspace, $writePaths),
            ...$this->maskArgs($house), ...self::mark($temporary),
            ...ConfinedPhpExtensions::mounts($this->php, $temporary, $house),
        ];
        $cmd = $this->command($command, $temporary, [$workspace->runnerPath(), $operation, $json]);

        $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $workspace->root, $workspace->copy, $operation, $input);
        try {
            $staging = TrialStagingAttribution::begin($workspace, $attempt, $writePaths);
        } catch (TrialStagingRefusal $refusal) {
            throw $refusal;
        } catch (\RuntimeException | \JsonException | \TypeError) {
            throw new TrialStagingRefusal(TrialStagingState::corrupt($workspace->id));
        }
        [$exit, $stdout, $stderr, $witness] = $this->executeTrial($cmd, $attempt);

        $run = new TrialRun(
            exit: $exit,
            output: $this->lastJson($stdout),
            stdout: $stdout,
            stderr: $this->diagnostic($exit, $stdout, $stderr, 'trial'),
            bounds: $writePaths === null ? $this->bounds() : TrialWriteBoundary::PLUGIN_BOUNDS,
            report: $workspace->diff(),
            inputWitness: $witness,
            stagingAttempt: $staging === null ? null : $attempt,
            stagingStep: $exit === 1 ? $staging?->step : null,
        );
        try {
            if ($staging === null || $staging->complete($run)) {
                return $run;
            }
        } catch (\RuntimeException | \JsonException | \TypeError) {
            // A missing host receipt vetoes this result even on a zero exit.
        }

        return new TrialRun($exit, $run->output, $stdout, $run->stderr, $run->bounds, $run->report, stagingLost: true);
    }

    /**
     * Keep the writable binds before the masks in both forms of confinement.
     * TMPDIR and MILPA_TRIAL come from environmentFloor().
     *
     * @param list<string> $mounts
     * @param list<string> $arguments
     */
    private function command(array $mounts, string $scratch, array $arguments): string
    {
        return implode(' ', array_map(ShellArgument::quote(...), [
            ...$mounts,
            '--', $this->php, '-d', 'sys_temp_dir=' . $scratch, ...$arguments,
        ]));
    }

    private function diagnostic(int $exit, string $stdout, string $stderr, string $kind): string
    {
        // Some PHP builds put the fatal on stdout. Report the cause without relaying
        // arbitrary application output, exception text, file paths or backtraces.
        if ($exit === 255 && trim($stderr) === '' && preg_match('/^(?:PHP )?(?:Fatal|Parse) error:/m', $stdout)) {
            $hint = preg_match('/^(?:PHP )?Fatal error: +Class [^\r\n]+ contains [0-9]+ abstract methods? /m', $stdout)
                ? ' A class is missing required methods. Inspect its declaration and interfaces with source:read.' : '';

            return "PHP fatal error during the {$kind} (exit 255)." . $hint;
        }

        // `timeout` exits 124 when it had to kill; say so, because a trial that ran out of time and
        // one that failed are different findings.
        return $exit === 124 || $exit === 137
            ? trim($stderr . "\ntimeout: the {$kind} exceeded {$this->timeoutSeconds}s and was killed") : $stderr;
    }

    /** Create the private scratch before building any mounts for the trial. */
    private static function temporary(TrialWorkspace $workspace): string
    {
        // Verifiers need temporary files, including their child processes. Keep those within the
        // existing writable copy, under var/ (excluded from promotion), never in the host's /tmp.
        $temporary = $workspace->copy . '/var/verification-tmp';
        // The copy is the trial's to write, and a link left there is not followed (greenhouse decisions/0631): the
        // temporary storage, and the mark made in it, are made where the copy really is.
        if (is_link($workspace->copy . '/var')) {
            throw new \RuntimeException('The trial\'s var/ is a link: its temporary storage is not made through it.');
        }
        if (is_link($temporary)) {
            unlink($temporary);
        }
        if (!is_dir($temporary) && !mkdir($temporary, 0o700, true) && !is_dir($temporary)) {
            throw new \RuntimeException('Could not prepare temporary storage for the trial.');
        }

        return $temporary;
    }

    /** @return array{int, string, string, ?TrialInputWitness} The exit, streams and any observed input. */
    private function executeTrial(string $cmd, TrialInputAttempt $attempt): array
    {
        if ($this->inputObserver === null || !in_array($attempt->operation, ['test', 'implement'], true)) {
            return [...$this->exec($cmd), null];
        }
        $type = $attempt->operation === 'test' ? TestInputWitness::class : AuthoringInputWitness::class;
        try {
            $this->inputObserver->before($attempt);
        } catch (\Throwable) {
            // An unavailable observer must never prevent or replay the trial.
            return [...$this->exec($cmd), $type::unknown($attempt)];
        }
        [$exit, $stdout, $stderr] = $this->exec($cmd);
        try {
            $witness = $type::fromObservation($attempt, $this->inputObserver->after($attempt, $exit));
        } catch (\Throwable) {
            $witness = $type::unknown($attempt);
        }
        return [$exit, $stdout, $stderr, $witness];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function exec(string $cmd): array
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes);
        if (! \is_resource($proc)) {
            return [127, '', 'could not start the trial process'];
        }
        // Drain both channels while the child runs. Reading either pipe to EOF first can
        // block the child on the other pipe, turning an ordinary warning into a timeout.
        $output = [1 => '', 2 => ''];
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        try {
            while ($pipes !== []) {
                $ready = $pipes;
                $write = $except = null;
                if (stream_select($ready, $write, $except, null) === false) {
                    throw new \RuntimeException('Could not wait for trial output.');
                }
                foreach ($pipes as $channel => $pipe) {
                    if (!in_array($pipe, $ready, true)) {
                        continue;
                    }
                    $chunk = fread($pipe, 65536);
                    if ($chunk === false) {
                        throw new \RuntimeException('Could not read trial output.');
                    }
                    $output[$channel] .= $chunk;
                    if (feof($pipe)) {
                        fclose($pipe);
                        unset($pipes[$channel]);
                    }
                }
            }
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            // The existing timeout process still owns the deadline, even if both pipes close.
            $exit = proc_close($proc);
        }

        return [$exit, $output[1], $output[2]];
    }

    /** @return array<string, mixed>|null */
    private function lastJson(string $stdout): ?array
    {
        foreach (array_reverse(array_filter(array_map('trim', explode("\n", $stdout)))) as $line) {
            $decoded = json_decode($line, true);
            if (\is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function resolvable(string $bin): bool
    {
        if (str_contains($bin, '/')) {
            return is_file($bin) && is_executable($bin);
        }
        exec('command -v ' . ShellArgument::quote($bin) . ' 2>/dev/null', $_, $code);

        return $code === 0;
    }

    /**
     * The `--ro-bind /dev/null` arguments that mask every file the house keeps a secret in from a confined
     * process, so `--ro-bind / /` no longer lets a call read the real envelope or a copy a trial or boot
     * candidate kept (greenhouse evidence/1161). The list is the real files {@see SecretFiles::existingUnder()}
     * finds — the envelope, the environment family, Composer's credentials, and any REAL copy below; a copy a
     * house LINKED (a boot candidate links its secrets) resolves to one of these, so masking the target covers
     * the link, and bwrap will not mount onto a symlink in any case. This is the ONE place a confinement's mask
     * is built: every caller that binds a tree writable appends it AFTER that bind, so a writable mount cannot
     * re-expose a real copy it carries. `HouseRouteObserver` shares it through here (the guard holds the list of
     * who confines).
     *
     * @return list<string>
     */
    public function maskArgs(string $root): array
    {
        $args = [];
        // THE BOOK OF STANDING GRANTS AND ITS HEAD ARE MASKED TOO (greenhouse decisions/0615, «Lo que la tercera
        // revisión encontró»; decided by Rod 2026-10-12). Mode 600 keeps them from other users of the machine and not
        // from the processes the house itself starts for a seat: under `--ro-bind / /` a rehearsal and a run of work
        // read every signed grant, every call a seat made and every argument it carried. The house reads its book in
        // its own process, before and after the confined one; nothing confined has a reason to.
        foreach ([...SecretFiles::existingUnder($root), ...StandingLedger::existingUnder($root)] as $file) {
            array_push($args, '--ro-bind', '/dev/null', $file);
        }
        // THE KEYRING THE HOUSE SIGNS WITH IS NOT A FILE OF THE HOUSE, AND IT IS MASKED TOO (greenhouse evidence/1178,
        // decided by Rod 2026-10-09). Under `--ro-bind / /` the keyring gpg reads and the agent's sockets are reachable
        // from a confined process: 1178 measured that a plugin's `boot()` or an operation's handler could read the
        // private key the Desktop keeps mounted and SIGN a governed act as the person who holds it. Each keyring
        // directory and each gpg-agent socket directory is overlaid with an empty tmpfs — a directory cannot be masked
        // with `--ro-bind /dev/null`, which mounts a file. Each is named by its REAL path (symlinks resolved) and
        // must exist: `--tmpfs` must create its mountpoint, which cannot be done inside `--ro-bind / /` (the tree is
        // read-only), so an absent or symlinked target is handled by {@see keyringDirectories()}, never passed raw.
        foreach (self::keyringDirectories() as $directory) {
            array_push($args, '--tmpfs', $directory);
        }
        // NOR ARE THE CREDENTIALS OF WHOEVER RUNS THE HOUSE ({@see HostCredentials}): under the same bind a confined
        // process read the account's SSH keys, the GitHub client's token and the git remote's address, and could carry
        // them out in the change a person promotes. Directories are overlaid as the keyring is, files as the envelope
        // is — the directories first, so a file inside one of them is masked in the overlay and not under it.
        foreach (HostCredentials::directories() as $directory) {
            array_push($args, '--tmpfs', $directory);
        }
        foreach (HostCredentials::files() as $file) {
            array_push($args, '--ro-bind', '/dev/null', $file);
        }
        // The repository's own configuration is overlaid WITH the device, as `/dev/null` itself is: git refuses to run
        // in a repository whose configuration it cannot open, and one that reads empty answers with its defaults.
        foreach (HostCredentials::repositoryConfigs($root) as $file) {
            array_push($args, '--dev-bind', '/dev/null', $file);
        }
        // HUECO B3 (greenhouse CH): the host's path AF_UNIX sockets are reachable from a confined process — the
        // root is bound read-only but `--unshare-net` does not cover a PATH socket (it is a filesystem object), so
        // a confined call could connect to `docker.sock` (= root, with the operator in the `docker` group), to the
        // ssh-agent (H-1, signs with the user's SSH keys), dbus, wayland, X11, pipewire or pulse. Each existing one
        // is overlaid with `/dev/null` so the path is no longer a socket: a connect to the `/dev/null` character
        // device is refused (ECONNREFUSED/111) — the connect fails regardless. Named by its real path; a leg needs
        // none of them.
        // MAINTENANCE: {@see hostSocketPaths()} and {@see environmentFloor()}'s whitelist are HAND-MAINTAINED lists
        // that must track the code AND the deployment — a non-standard `DOCKER_HOST` path, or an ssh-agent outside
        // the gnome default, is invisible to a path-pinned list and must be added here when the deployment uses it.
        foreach (self::hostSocketPaths() as $socket) {
            $real = realpath($socket);
            // Mask only a socket this user could actually open (connect = W_OK): that is the one worth closing, and
            // a socket whose parent directory the user cannot traverse (e.g. a root-only `/run/containerd`) both
            // cannot be reached anyway AND makes bwrap fail to bind. `is_writable` on the real path answers both.
            if ($real !== false && !is_dir($real) && @is_writable($real)) {
                array_push($args, '--ro-bind', '/dev/null', $real);
            }
        }
        // HUECO B5 (greenhouse CH): a fresh procfs so the confined process cannot read the command lines of the
        // host's other processes. `--unshare-pid` already hid their environ; `/proc` was still the host's because
        // `--ro-bind / /` carried it in. Mounted AFTER the root bind so it wins; needs the pid namespace, which the
        // probed shape already carries. CONDITIONAL (t-0110 C8): added only where a procfs CAN be mounted — on bare
        // metal. In a default container `/proc` is masked and bwrap cannot mount a fresh one; forcing it failed the
        // whole confinement and no trial booted in the `:dev` image. There it is skipped and the container's own pid
        // namespace already hides the host's processes, so B5's end holds without the flag ({@see procMountable()}).
        return $this->procMountable() ? [...$args, '--proc', '/proc'] : $args;
    }

    /**
     * HUECO B3: the class of host path AF_UNIX sockets a confined process must not reach. The daemon sockets whose
     * connect is authority on the host — Docker and Podman and containerd, the session and system message buses,
     * the display and audio servers — named by absolute path (the per-user ones under the real `XDG_RUNTIME_DIR`
     * / `/run/user/<uid>`). The mask is SPECIFIC: a socket not on this list stays reachable, by design.
     *
     * @return list<string>
     */
    private static function hostSocketPaths(): array
    {
        $uid = function_exists('posix_getuid') ? posix_getuid() : (int) (getenv('UID') ?: 0);
        $runtime = (string) (getenv('XDG_RUNTIME_DIR') ?: '/run/user/' . $uid);
        // THE SSH-AGENT (greenhouse CH, H-1): a socket whose connect signs with the user's private SSH keys (git
        // push, server login) — the exact class B3 closes. Read the LAUNCHER's SSH_AUTH_SOCK from the PARENT's
        // environment HERE, while the args are built, because `--clearenv` will have cleared it from the child; add
        // the well-known gnome-keyring defaults an attacker can hard-code even without the variable.
        $ssh = getenv('SSH_AUTH_SOCK');

        return [
            '/var/run/docker.sock', '/run/docker.sock',
            '/run/podman/podman.sock', $runtime . '/podman/podman.sock', '/run/containerd/containerd.sock',
            '/run/dbus/system_bus_socket', $runtime . '/bus', $runtime . '/systemd/private',
            $runtime . '/pipewire-0', $runtime . '/pulse/native',
            ...(is_string($ssh) && $ssh !== '' ? [$ssh] : []),
            $runtime . '/gcr/ssh', $runtime . '/keyring/ssh',
            // DISPLAY/COMPOSITOR by glob (L-1): the instance number varies — cover every `wayland-N` and X display `XN`,
            // not only `:0`.
            ...(glob($runtime . '/wayland-*') ?: []), ...(glob('/tmp/.X11-unix/X*') ?: []),
        ];
    }

    /**
     * What a confinement is started with: bubblewrap, from a process that carries nothing of its launcher.
     *
     * {@see environmentFloor()} gives the confined command a floor for an environment, and the namespaces give it
     * its own processes. bubblewrap's own first process lives inside the confinement too, so it is started with
     * nothing as well: by a shell that first closes every descriptor above standard error, points standard input
     * at nothing where it can, and empties the environment. The confined command and everything beside it start
     * from the floor and the three standard streams.
     *
     * IT REFUSES RATHER THAN GUESS. After closing, the shell lists its own descriptor table again — the shell
     * itself, never a child of it; a table it cannot list, or a descriptor that is
     * still open — a shell that cannot name a descriptor above 9, where no `bash` is found — ends the launch with
     * exit 126 and a line on standard error, and nothing runs. bubblewrap is resolved with the launcher's own
     * search path BEFORE the environment is emptied, so the program that confines is the one {@see installed()}
     * found.
     *
     * @return list<string> the head of every confined command: the launcher and the program it starts
     */
    private function fromNothing(): array
    {
        $shell = $this->launcherShell ??= ($this->resolvable('bash') ? 'bash' : 'sh');

        // `-p`: bash reads no start-up file, no shell options and no functions from the environment it is given.
        return [$shell, ...($shell === 'bash' ? ['-p'] : []), '-c', self::FROM_NOTHING, 'confine', $this->bwrap, ConfinedPhpExtensions::directives($this->php)];
    }

    /** The launcher {@see fromNothing()} runs: `$1` is bubblewrap, $2 holds only generated directives, then the arguments. */
    private const FROM_NOTHING = 'b=$(command -v -- "$1") || { echo "confine: $1 was not found" >&2; exit 127; }; shift; '
        . 'case $b in *=*) echo "confine: the path of the confining program holds an equals sign" >&2; exit 126;; esac; '
        . 'for f in /proc/self/fd/*; do n=${f##*/}; case $n in [0-2]) ;; [3-9]) eval "exec $n>&-";; *[!0-9]*) ;; *) [ -n "${BASH_VERSION:-}" ] && eval "exec $n>&-";; esac; done; '
        . 'for f in /proc/self/fd/*; do n=${f##*/}; case $n in [0-2]) ;; '
        . '*[!0-9]*) echo "confine: this process cannot read its own descriptors" >&2; exit 126;; '
        . '*) [ -e "$f" ] && { echo "confine: descriptor $n of the launcher could not be closed" >&2; exit 126; };; esac; done; '
        . '[ -r /dev/null ] && exec 0</dev/null; '
        . 'ini=$1; shift; [ -n "$ini" ] || exec env -i "$b" "$@"; '
        // Open a fresh descriptor only after checking the inherited table. Bubblewrap consumes it with --ro-bind-data.
        . 'exec env -i "$b" "$@" 3<<MILPA_INI' . "\n" . '$ini' . "\nMILPA_INI\n";

    /**
     * HUECO B4 (greenhouse CH): the exact environment a confined child is allowed to see. The confinement did not
     * clear the environment, so agent-authored code read by `getenv` whatever the process that opened the leg
     * carried — the model provider's `MILPA_AGENT_BASIC_AUTH` and any third-party `*_KEY`/`*_TOKEN`. A trial runner
     * and a `test` read nothing from the environment but a writable scratch and a working PATH; everything else is
     * cleared. Only a synthetic, read-only PHP scan path may be added by ConfinedPhpExtensions.
     * `$home`/`$tmp` are a writable directory of this call's own.
     *
     * @return list<string>
     */
    private static function environmentFloor(string $home, string $tmp): array
    {
        return [
            '--clearenv',
            '--setenv', 'PATH', '/usr/local/bin:/usr/bin:/bin',
            '--setenv', 'HOME', $home,
            '--setenv', 'TMPDIR', $tmp,
            '--setenv', 'LANG', 'C.UTF-8',
            '--setenv', 'LC_ALL', 'C.UTF-8',
            // `git status` rewrites the index only to be faster next time. In a trial that is a change nobody made, and a
            // promotion refuses it ({@see \Milpa\AppRuntime\Config\SecretFiles::isInsideRepository()}).
            '--setenv', 'GIT_OPTIONAL_LOCKS', '0',
            '--setenv', self::INSIDE_TRIAL_ENV, '1',
        ];
    }

    /** The smartcard daemon's socket directory the Desktop mounts into the house when it is present (0121). */
    public const PCSCD_SOCKET_DIR = '/run/pcscd';

    /**
     * The REAL directories a confined process must not reach because the house signs with what they hold — distinct,
     * existing, each resolved through symlinks (greenhouse evidence/1178): the keyring `GNUPGHOME` names, the default
     * `.gnupg` of each home ({@see HostCredentials::homes()}), the gpg-agent's runtime sockets under
     * `$XDG_RUNTIME_DIR/gnupg` and `/run/user/<uid>/gnupg`, and the smartcard daemon's socket directory the Desktop
     * mounts. Read from the environment the runner runs in, because that is what a confined child inherits.
     *
     * The REAL path, not the path as it came: a keyring reached through a symlink (a common `$HOME/.gnupg` pointing
     * elsewhere) would otherwise leave the real directory readable by its own path, and bwrap cannot mount a tmpfs
     * onto a symlink at all. `realpath()` resolves it and returns false for an absent or broken one, which is left
     * out — under a read-only root there is then nothing to hide, and masking it would make bwrap fail.
     *
     * @return list<string>
     */
    private static function keyringDirectories(): array
    {
        $gnupg = getenv('GNUPGHOME');
        $runtime = getenv('XDG_RUNTIME_DIR');
        $candidates = [
            ...(\is_string($gnupg) && $gnupg !== '' ? [$gnupg] : []),
            ...array_map(static fn (string $home): string => $home . '/.gnupg', HostCredentials::homes()),
            ...(\is_string($runtime) && $runtime !== '' ? [rtrim($runtime, '/') . '/gnupg'] : []),
            '/run/user/' . getmyuid() . '/gnupg',
            self::PCSCD_SOCKET_DIR,
        ];

        return array_values(array_unique(array_filter(array_map('realpath', $candidates), static fn ($real): bool => $real !== false && is_dir($real))));
    }
}
