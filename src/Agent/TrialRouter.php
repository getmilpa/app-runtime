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

use Milpa\Agent\SessionStore;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\SubjectAttestation;
use Milpa\Command\Effect\TrialConfinement;
use Milpa\Command\Operation;

/**
 * THE ONE source that decides whether a call goes to trial (greenhouse decisions/0069 §10).
 *
 * The gate asks it to know whether to confine the call's profile; the executor asks it to know
 * whether to run the call in the sandbox. They get the SAME answer for the same call because the
 * plan is memoised by the call's argument digest while its copied inputs still match the host.
 *
 * ── WHAT IS ELIGIBLE ────────────────────────────────────────────────────────────────────────────
 *
 * Only a mutation whose blast radius stays inside a copy: it changes something (a read has nothing
 * to confine), it touches no third party (a disposable copy does not make an email disposable), it
 * asks no signature (a signed consent is never pre-empted by a trial), and it is not one of the
 * house's own operations — spawning, sessions, capabilities, the sandbox itself, founding, who the
 * house recognizes and what it has granted — which are the acts that MOVE the house rather than run
 * inside it.
 *
 * WHAT MOVES AUTHORITY IS NEVER REHEARSED (greenhouse decisions/0615, «Lo que la segunda revisión
 * encontró», 1). A copy carries the house's ledgers, so an act on one of them «succeeds» there: a
 * seat that stopped a standing grant on a leg was told it had, the line went to the copy's book, and
 * the house went on lending. Stopping a grant, like recognizing a key, happens in the house or not
 * at all.
 */
final class TrialRouter
{
    private const HOUSE_PREFIXES = ['agent:', 'session:', 'capabilities:', 'sandbox:', 'foundation:', 'identity:', 'standing:', 'proposal:'];

    // Screen revisions own their draft/compare-and-swap lifecycle. Rehearsing these operations in a
    // file copy loses the host baseline and leaves their var/ records outside the promotable diff
    // (Greenhouse 0330). This changes routing only; both consent and scope gates still adjudicate.
    private const HOUSE_OPERATIONS = ['screen:draft', 'screen:promote', 'screen:rollback'];

    // The most UNDECIDED trials kept on disk at once (decisions/0071). var/trials/ shares the disk the
    // session writes to, so it is bounded here — ~24 x 656 KB is a ~15 MB ceiling on trial copies,
    // far below anything that could starve the materialize confinedByTrial() depends on. Decided
    // (promoted) trials do not count: they have already collapsed to a tiny pre-image.
    public const KEEP = 24;

    /**
     * Authoring and Dynamic UI operations that may compose sequentially inside one open trial copy
     * before a single `sandbox:promote` (greenhouse evidence/1285, Sprint DX-2). When `workspace` is
     * omitted each call behaves identically to a standalone trial.
     */
    public const COMPOSABLE = [
        'make',
        'implement',
        'edit',
        'test',
        'plugins.register',
        'entity:seed',
        'http:expose',
        'http:unexpose',
        'http:openapi',
        'component:define',
        'screen:declare',
        'ui:theme:set',
    ];

    /** Canonical shape of an open trial workspace identifier materialized by {@see planFor()}. */
    public const WORKSPACE_PATTERN = '/^w[a-f0-9]{12,32}$/D';

    /** @var array<string, ?TrialPlan> memoised by operation name + argument digest */
    private array $plans = [];

    /** The house's work layer, when domain work runs in the house instead of a trial ({@see runsWorkInTheHouse()}). */
    private ?HouseWork $work = null;

    /** @var array<string, array{tool: string, arguments: array<string, mixed>, witness: ?TrialInputWitness, recorded: bool}> */
    private array $inputCalls = [];

    public function __construct(
        private readonly string $root,
        private readonly TrialRunner $runner,
        private readonly string $runnerPath,
        private readonly bool $confinedTesting = false,
        private readonly bool $failClosedWhenUnavailable = false,
    ) {
    }

    /**
     * Whether this router refuses un-confined mutating execution when host confinement is unavailable.
     */
    public function failsClosedWithoutConfinement(): bool
    {
        return $this->failClosedWhenUnavailable && !$this->runner->available();
    }

    /**
     * Returns a fail-closed refusal when `$operation` requires confinement that this host cannot provide.
     */
    public function confinementRefusal(Operation $operation): ?string
    {
        return $this->failsClosedWithoutConfinement() && $this->routesToTrial($operation)
            ? sprintf(
                'Confinement is required for mutating operation «%s», but host confinement (Bubblewrap) is unavailable; nothing ran.',
                $operation->name,
            )
            : null;
    }

    /**
     * Whether `$operation` and `$arguments` will resolve to a confined trial without materializing a copy yet.
     *
     * @param array<string, mixed> $arguments
     */
    public function willPlan(Operation $operation, array $arguments): bool
    {
        return $this->routesToTrial($operation) && ($this->runner->available()
            || (self::hasExplicitWorkspace($operation, $arguments)
                && \is_string($arguments['workspace'] ?? null) && $arguments['workspace'] !== 'new'));
    }

    /** Start a one-use observation window for this session call, clearing any stale result.
     * @param array<string, mixed> $arguments
     */
    public function beginInputCall(string $session, string $tool, array $arguments): void
    {
        $this->inputCalls[$session] = ['tool' => $tool, 'arguments' => $arguments, 'witness' => null, 'recorded' => false];
    }

    /** Only the native executor supplies this channel; payloads and session text do not.
     * @param array<string, mixed> $arguments
     */
    public function recordInputCall(string $session, string $tool, array $arguments, ?TrialInputWitness $witness): void
    {
        $call = $this->inputCalls[$session] ?? null;
        if ($call !== null && $call['tool'] === $tool && $call['arguments'] === $arguments) {
            $this->inputCalls[$session] = ['tool' => $tool, 'arguments' => $arguments, 'witness' => $call['recorded'] ? null : $witness, 'recorded' => true];
        }
    }

    /** Consume exactly once, including when the caller does not match the pending observation.
     * @param array<string, mixed> $arguments
     */
    public function takeInputCall(string $session, string $tool, array $arguments): ?TrialInputWitness
    {
        $call = $this->inputCalls[$session] ?? null;
        unset($this->inputCalls[$session]);

        return $call !== null && $call['tool'] === $tool && $call['arguments'] === $arguments ? $call['witness'] : null;
    }

    /** The observer reads the same workspace the route owns; this does not create one. */
    public function workspace(string $id): ?TrialWorkspace
    {
        return TrialWorkspace::open($this->root, $id);
    }

    /**
     * What a trial changed, as the host sees it — for a promotion pause to SHOW what would enter.
     *
     * The workspace, not the plan: a promotion names a trial that already ran, so the diff is read
     * from the copy on disk (greenhouse decisions/0069 — the human authorises what enters).
     *
     * @return array<string, string> path => added|modified|deleted, or [] if there is no such trial
     */
    public function diffForWorkspace(string $id): array
    {
        return TrialCallOutcome::stepDelta([], $this->workspace($id)?->diff() ?? []);
    }

    /**
     * The subject attestation for promoting the named trial — the workspace as producer, the digest of
     * the diff it classified as provenance (greenhouse decisions/0080) — or null when there is no such
     * trial or the workspace attests nothing (then the declared ceiling holds: the safe direction).
     */
    public function subjectAttestationFor(string $id): ?SubjectAttestation
    {
        $ws = $this->workspace($id);
        $subject = $ws?->attestedSubject();

        // The SAME digest sandbox:promote records on TrialPromoted, so the ceiling_composed receipt
        // and the promotion fact correlate by content, never by name.
        return $subject === null ? null
            : new SubjectAttestation($subject, 'trial-workspace', 'diff:' . hash('sha256', (string) json_encode($ws->diff(), \JSON_UNESCAPED_SLASHES)));
    }

    /**
     * The attestation THIS call carries, or null: only the promotion door carries a diff to attest.
     *
     * @param array<string, mixed> $arguments
     */
    public function attestationFor(Operation $operation, array $arguments): ?SubjectAttestation
    {
        $workspace = $arguments['workspace'] ?? null;

        return $operation->name === 'sandbox:promote' && \is_string($workspace) && $workspace !== ''
            ? $this->subjectAttestationFor($workspace) : null;
    }

    /** The runner this router plans against — the executor runs the trial through it. */
    public function runner(): TrialRunner
    {
        return $this->runner;
    }

    /** The host whose inputs this router confines; recorded proposals are resolved here. */
    public function root(): string
    {
        return $this->root;
    }

    /**
     * Say that work in the domain runs in the house (greenhouse decisions/0588): from here on no trial is planned
     * for a call the work layer has a plan for. A trial's copy is born without the domain's state, so rehearsing
     * work there answers against nothing. Authoring is planned as before.
     */
    public function runsWorkInTheHouse(HouseWork $work): void
    {
        $this->work = $work;
    }

    /** How this call runs in the house when it is work in the domain — or null: it is planned as a trial, or not at all. */
    public function workFor(Operation $operation): ?WorkPlan
    {
        return $this->work?->planFor($operation);
    }

    /** Whether this operation may be rehearsed in a trial at all — see the class docblock. */
    public function eligible(Operation $operation): bool
    {
        return $operation->mutating && !$operation->requiresConfirmation
            && !in_array($operation->name, self::HOUSE_OPERATIONS, true)
            && ($operation->effectCeiling()->externality === Externality::None || ($this->confinedTesting && $operation->name === 'test'))
            && array_filter(self::HOUSE_PREFIXES, static fn (string $prefix): bool => str_starts_with($operation->name, $prefix)) === [];
    }

    private function routesToTrial(Operation $operation): bool
    {
        return $this->eligible($operation) && $this->workFor($operation) === null;
    }

    /** Whether this operation may accept an optional `workspace` parameter to compose inside one open trial. */
    public function isComposable(Operation $operation): bool
    {
        return \in_array($operation->name, self::COMPOSABLE, true) && $this->routesToTrial($operation);
    }

    /**
     * Whether the caller explicitly passed a `workspace` argument on a composable operation.
     *
     * @param array<string, mixed> $arguments
     */
    public static function hasExplicitWorkspace(Operation $operation, array $arguments): bool
    {
        return \in_array($operation->name, self::COMPOSABLE, true) && isset($arguments['workspace']);
    }

    /**
     * A fresh multipart start selects a new workspace without modifying
     * the arguments that consent, receipts and confinement all digest.
     *
     * @param array<string, mixed> $arguments
     */
    public static function composes(Operation $operation, array $arguments): bool
    {
        return self::hasExplicitWorkspace($operation, $arguments)
            || ($operation->name === 'implement' && ($arguments['mode'] ?? null) === 'start');
    }

    /**
     * Strip the router-owned `workspace` selector before forwarding arguments to the inner operation handler.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public static function stripWorkspace(array $arguments): array
    {
        unset($arguments['workspace']);

        return $arguments;
    }

    /**
     * Canonical plugin name targeted by a composable authoring call, or null when the call does not name one.
     *
     * @param array<string, mixed> $arguments
     */
    public static function targetPlugin(Operation $operation, array $arguments): ?string
    {
        $candidate = match ($operation->name) {
            'make', 'implement', 'edit' => $arguments['plugin'] ?? null,
            'plugins.register' => \is_string($arguments['name'] ?? null)
                ? basename(str_replace('\\', '/', trim($arguments['name'], '\\')))
                : null,
            'test' => self::testPlugin($arguments),
            'entity:seed' => self::entityPlugin($arguments['entity'] ?? null),
            default => null,
        };

        return \is_string($candidate) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $candidate) === 1 ? $candidate : null;
    }

    /** @param array<string, mixed> $arguments */
    private static function testPlugin(array $arguments): mixed
    {
        return \is_string($arguments['path'] ?? null) && preg_match('~^tests/Plugins/([A-Za-z_][A-Za-z0-9_]*)(?:/|$)~D', $arguments['path'], $match) === 1
            ? $match[1]
            : ($arguments['plugin'] ?? null);
    }

    /** Extracts `<Plugin>` from a qualified entity selector (`<Plugin>/<Entity>` or `App\Plugins\<Plugin>\Entities\<Entity>`); bare `<Entity>` returns null. */
    private static function entityPlugin(mixed $entity): ?string
    {
        return \is_string($entity)
            && preg_match('/^(?:[\/\\\\]?App[\/\\\\]Plugins[\/\\\\]([A-Za-z_][A-Za-z0-9_]*)[\/\\\\]Entities|([A-Za-z_][A-Za-z0-9_]*))[\/\\\\][A-Za-z_][A-Za-z0-9_]*$/D', trim($entity), $match) === 1
            ? ($match[1] !== '' ? $match[1] : $match[2])
            : null;
    }

    /**
     * The single plugin this open workspace is already bound to in `authoring.json`, or null if unbound.
     */
    public static function boundPlugin(TrialWorkspace $workspace): ?string
    {
        $record = json_decode($workspace->hostFile('authoring.json')->read() ?? '', true);
        $plugin = \is_array($record) ? ($record['plugin'] ?? null) : null;

        return \is_string($plugin) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $plugin) === 1 ? $plugin : null;
    }

    /**
     * Fail-closed refusal when a composable call supplies an invalid, closed, stale, or cross-plugin `workspace`,
     * or when `make` omits `workspace` while this session already holds an open fresh trial for the target plugin.
     *
     * Returns `null` when `workspace` was omitted without an open conflicting trial or when the requested workspace is valid.
     *
     * @param array<string, mixed> $arguments
     */
    public function workspaceError(
        Operation $operation,
        array $arguments,
        ?string $targetPlugin = null,
        ?SessionStore $sessions = null,
        ?string $sessionId = null,
    ): ?string {
        if (!$this->isComposable($operation)) {
            return null;
        }
        $hasKey = array_key_exists('workspace', $arguments);
        if (!$hasKey) {
            $openRefusal = $operation->name === 'make' && $targetPlugin !== null
                ? OpenPluginTrials::refusalForOmittedWorkspace($this->root, $targetPlugin, $sessions, $sessionId)
                : null;
            if ($openRefusal !== null || !self::composes($operation, $arguments)) {
                return $openRefusal;
            }
        }

        $raw = $hasKey ? $arguments['workspace'] : 'new';

        return match (true) {
            !\is_string($raw) || trim($raw) === '' => 'Invalid workspace: pass "new" to open a composable trial or an open workspace id (w...). Nothing ran.',
            $raw !== 'new' && preg_match(self::WORKSPACE_PATTERN, $raw) !== 1 => "Invalid workspace «{$raw}»: pass \"new\" or an open workspace id (w...). Nothing ran.",
            !$this->runner->available() => 'Composable trials require an available confined trial runner. Nothing ran.',
            $raw === 'new' => null,
            default => $this->continuationError($raw, $targetPlugin),
        };
    }

    private function continuationError(string $raw, ?string $targetPlugin): ?string
    {
        $workspace = $this->workspace($raw);
        if ($workspace === null) {
            return TrialWorkspace::promotedPaths($this->root, $raw) !== null
                ? "Trial workspace «{$raw}» was already promoted and closed; pass workspace=\"new\" to start a fresh composable trial. Nothing ran."
                : "Trial workspace «{$raw}» does not exist or was discarded; pass workspace=\"new\" to start a fresh composable trial. Nothing ran.";
        }
        if (!$workspace->hasCurrentInputs()) {
            return "Trial workspace «{$raw}» is stale because the host changed since it was created; discard it or pass workspace=\"new\" to start a fresh trial. "
                . "Its files can still be read (source_read or source_page with workspace=\"{$raw}\"), to carry over what is needed. Nothing ran.";
        }
        $bound = self::boundPlugin($workspace);

        return $bound !== null && $targetPlugin !== null && $bound !== $targetPlugin
            ? "Trial workspace «{$raw}» is bound to plugin «{$bound}» and cannot be reused for plugin «{$targetPlugin}»; pass workspace=\"new\" for a separate plugin. Nothing ran." : null;
    }

    /**
     * The plan for THIS call, or `null` when it does not go to trial — because it is not eligible, or
     * because there is no sandbox to confine it (fail closed: no plan, and the gate pauses as today).
     *
     * @param array<string, mixed> $arguments
     */
    public function planFor(Operation $operation, array $arguments): ?TrialPlan
    {
        if (!$this->routesToTrial($operation) || $this->workspaceError($operation, $arguments, self::targetPlugin($operation, $arguments)) !== null) {
            return null;
        }

        $requested = self::composes($operation, $arguments) ? ($arguments['workspace'] ?? 'new') : null;
        if (\is_string($requested) && $requested !== 'new') {
            $workspace = $this->workspace($requested);

            return $workspace === null ? null : self::plan($operation, $workspace, self::digest($arguments), true);
        }

        return $this->freshPlan($operation, self::digest($arguments));
    }

    private function freshPlan(Operation $operation, string $digest): ?TrialPlan
    {
        $key = $operation->name . '#' . $digest;
        if (\array_key_exists($key, $this->plans)) {
            $cached = $this->plans[$key];
            if ($cached === null || (is_dir($cached->workspace->copy) && $cached->workspace->hasCurrentInputs())) {
                return $cached;
            }
            // Discard, promotion and the retention cap may remove a copy during this turn.
            // A confinement receipt cannot keep promising a workspace that no longer exists.
            // A changed host also needs a fresh copy, even if the cached trial had no diff.
            // Forget only the plan: a pending proposal keeps its baseline, bytes and promotion
            // conflict checks, under the existing KEEP retention bound (greenhouse 0347/0664).
            unset($this->plans[$key]);
        }

        if (! $this->runner->available()) {
            return $this->plans[$key] = null;
        }

        // The digest identifies the arguments; each materialization has its own receipt identity.
        // Reusing the digest as a directory would erase a previous promotion's retained pre-image.
        $workspace = TrialWorkspace::materialize($this->root, 'w' . bin2hex(random_bytes(8)), $this->runnerPath);
        // Bound the disk on every fresh trial — the newest KEEP undecided survive, the oldest go.
        TrialWorkspace::capUndecided($this->root, self::KEEP);

        return $this->plans[$key] = self::plan($operation, $workspace, $digest, false);
    }

    private static function plan(Operation $operation, TrialWorkspace $workspace, string $digest, bool $continued): TrialPlan
    {
        return new TrialPlan($workspace, new TrialConfinement(
            workspaceId: $workspace->id,
            argumentsDigest: $digest,
            bounds: TrialWorkspace::BOUNDS,
            because: $continued
                ? sprintf('a %s continues inside open trial %s before it may touch the house', $operation->name, $workspace->id)
                : sprintf('a %s runs in a disposable copy before it may touch the house', $operation->name),
        ));
    }

    /**
     * Bind a host witness to the same canonical argument digest as a trial plan.
     *
     * @param array<string, mixed> $arguments
     *
     * @internal
     */
    public static function digest(array $arguments): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (! \is_array($value)) {
                return $value;
            }
            ksort($value);

            return array_map($canonical, $value);
        };

        return hash('sha256', (string) json_encode($canonical($arguments), \JSON_UNESCAPED_SLASHES));
    }
}
