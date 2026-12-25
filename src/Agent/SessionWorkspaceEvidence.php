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

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionEvent;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\Command\Operation;
use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;

/**
 * Checks the proposed workspace, recorded scaffolds and work opened for this session before a call can run.
 *
 * @internal
 */
final readonly class SessionWorkspaceEvidence
{
    public function __construct(
        private SessionStore $sessions,
        private Session $session,
        private ?TrialRouter $trialRouter,
    ) {
    }

    /**
     * The refusal this call will meet whatever a person answers, read from the house and its own record.
     *
     * Two doors, each asked through its own judge so this is never a second opinion: the recorded-repair
     * door about a source in THIS session, and the landing gate about a class no scaffold declares. Without
     * a trial router there is no house root to read, and the gate behaves as before.
     *
     * @param array<string, mixed> $arguments
     */
    public function foreknownRefusal(Operation $operacion, array $arguments): ?string
    {
        $root = $this->trialRouter?->root();
        if ($root === null) {
            return null;
        }
        $workspaceError = $this->trialRouter->workspaceError(
            $operacion,
            $arguments,
            TrialRouter::targetPlugin($operacion, $arguments),
            $this->sessions,
            $this->session->id,
        );
        if ($workspaceError !== null) {
            return $workspaceError;
        }
        if (RecordedEdit::usesSource($operacion, $arguments)) {
            return (new RecordedEdit($root, $this->sessions))->refusal($arguments, $this->session->id);
        }
        $plugin = $arguments['plugin'] ?? null;
        $class = $arguments['class'] ?? null;
        // DevTools is optional here and older releases keep this lookup private: without it nothing is foreknown.
        $scaffold = self::installed(ImplementHandler::class, 'scaffold');
        $unscaffolded = self::installed(ImplementHandler::class, 'unscaffolded');
        if (!\in_array($operacion->handler, [[ImplementHandler::class, 'handle'], [EditHandler::class, 'handle']], true)
            || $scaffold === null || $unscaffolded === null
            || !\is_string($plugin) || !\is_string($class)
            || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $plugin) !== 1 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $class) !== 1) {
            return null;
        }
        // When composing inside an open trial workspace, look for the scaffold inside that trial's copy
        // rather than demanding premature promotion to the live host (greenhouse evidence/1285).
        if (TrialRouter::hasExplicitWorkspace($operacion, $arguments)
            && \is_string($arguments['workspace'] ?? null)
            && $arguments['workspace'] !== 'new') {
            $open = TrialWorkspace::open($root, $arguments['workspace']);
            if ($open !== null) {
                if (!is_dir($open->copy . '/src/Plugins/' . $plugin) || $scaffold($open->copy, $plugin, $class) !== null) {
                    return null;
                }

                return $unscaffolded($plugin, $class, $operacion->name === 'edit' ? 'editing' : 'filling')
                    . " in trial «{$open->id}». Nothing ran and nobody was asked.";
            }
        }
        if (
            // A plugin that does not exist yet is the frontier's to speak about (decisions/0496), not this door's.
            !is_dir($root . '/src/Plugins/' . $plugin)
            || $scaffold($root, $plugin, $class) !== null) {
            return null;
        }

        // THE SCAFFOLD MAY BE ONE PROMOTION AWAY (greenhouse decisions/0591). `make` writes in a trial like every
        // other author, so «scaffold it first with `make`» named the step the resident had just taken.
        $trial = $this->trialThatScaffolds($root, $scaffold, $plugin, $class);
        if ($trial !== null) {
            return \sprintf(
                'class «%s» in plugin «%s» is scaffolded in trial «%s», and that trial is not in the house yet — '
                . 'promote it first: sandbox:promote {"workspace":"%s"}; then send this call again. Nothing ran and nobody was asked.',
                $class,
                $plugin,
                $trial,
                $trial,
            );
        }

        return $unscaffolded($plugin, $class, $operacion->name === 'edit' ? 'editing' : 'filling')
            . '. Nothing ran and nobody was asked.';
    }

    /**
     * The newest trial of THIS session that still exists and declares the class — asked with the landing gate's
     * own lookup, over the trial's copy — or null.
     *
     * Only this session's trials: the sentence names a promotion, and it must be one the caller can be told to
     * make. A trial that was promoted or discarded has no copy left, so it is never named.
     *
     * @param callable(string, string, string): ?string $scaffold
     */
    private function trialThatScaffolds(string $root, callable $scaffold, string $plugin, string $class): ?string
    {
        $seen = [];
        foreach (array_reverse($this->sessions->stream($this->session->id)) as $event) {
            $workspace = $event->type === SessionEvent::TrialRunRecorded->value ? ($event->payload['workspace'] ?? null) : null;
            if (!\is_string($workspace) || isset($seen[$workspace])) {
                continue;
            }
            $seen[$workspace] = true;
            try {
                $trial = TrialWorkspace::open($root, $workspace);
            } catch (\Throwable) {
                continue;
            }
            if ($trial !== null && $scaffold($trial->copy, $plugin, $class) !== null) {
                return $workspace;
            }
        }

        return null;
    }

    /**
     * A static method of a package this `src/` only suggests, or `null` when the installed release lacks it.
     *
     * Plain strings on purpose: static analysis sees the vendor installed HERE and would rule the check
     * redundant, while this code travels to apps holding whatever release their owner has.
     */
    private static function installed(string $class, string $method): ?callable
    {
        $callable = [$class, $method];

        return \is_callable($callable) ? $callable : null;
    }

    /**
     * Whether this session's own record says where the class a call names came from (greenhouse decisions/0596).
     *
     * Two ways, and either is enough: the session BROUGHT the class into the house and the house still holds what
     * the session left ({@see SessionBornFiles}); or the call REPAIRS a proposal of this session that the recorded
     * door binds ({@see RecordedEdit::repairsItsOwnProposal()}). With no house to read, or a DevTools that keeps its
     * lookup private, the record says nothing.
     *
     * @param array<string, mixed> $arguments
     */
    public function ownsNamedSource(Operation $operacion, array $arguments, string $class): bool
    {
        $root = $this->trialRouter?->root();
        $scaffold = self::installed(ImplementHandler::class, 'scaffold');
        $plugin = $arguments['plugin'] ?? null;
        if ($root === null || $scaffold === null || !\is_string($plugin)) {
            return false;
        }
        $root = rtrim($root, '/');
        // The file is DERIVED, never received: the same lookup the landing gate uses, inside the plugin's own trees.
        // A name that is not a class of that plugin finds nothing, and what finds nothing was not brought.
        $file = $scaffold($root, $plugin, $class);
        if (\is_string($file)
            && SessionBornFiles::of($this->sessions->stream($this->session->id))->broughtAndLeftAsItIs(substr($file, \strlen($root) + 1), $file)) {
            return true;
        }
        // Composable trial parity (decisions/0596, evidence/1286): a class newly added inside an open trial
        // workspace that THIS session created did not exist in the house before this session, so editing it
        // inside that same trial is still refining what the session itself materialised (never target selection).
        if (TrialRouter::hasExplicitWorkspace($operacion, $arguments)
            && \is_string($arguments['workspace'] ?? null)
            && $arguments['workspace'] !== 'new') {
            $wsId = $arguments['workspace'];
            $open = TrialWorkspace::open($root, $wsId);
            if ($open !== null && $this->sessionRecordedTrial($wsId)) {
                $trialFile = $scaffold($open->copy, $plugin, $class);
                if (\is_string($trialFile)) {
                    $rel = substr($trialFile, \strlen($open->copy) + 1);
                    if (($open->diff()[$rel]['status'] ?? null) === 'added') {
                        return true;
                    }
                }
            }
        }

        return RecordedEdit::usesSource($operacion, $arguments)
            && (new RecordedEdit($root, $this->sessions))->repairsItsOwnProposal($arguments, $this->session->id);
    }

    /** Whether THIS session's own stream recorded at least one trial run inside `$workspace`. */
    private function sessionRecordedTrial(string $workspace): bool
    {
        foreach ($this->sessions->stream($this->session->id) as $event) {
            if ($event->type === SessionEvent::TrialRunRecorded->value && ($event->payload['workspace'] ?? null) === $workspace) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a person opened, for this session, the works of the plugin this call writes in (greenhouse
     * decisions/0602).
     *
     * Only an authoring operation — one the authoring policy bounds by a plugin's building permit — and only by the
     * plugin it names: what such a call can touch is that plugin's own trees and nothing else, which is the boundary
     * the grant opened. Whether the works were opened and still stand is {@see OpenedWorks}'s to read.
     *
     * @param array<string, mixed> $arguments
     */
    public function hasOpenedWorks(Operation $operacion, array $arguments): bool
    {
        $root = $this->trialRouter?->root();
        $plugin = $arguments['plugin'] ?? null;
        if ($root === null || !\is_string($plugin) || !\in_array($operacion->name, PluginAuthoringPolicy::BUILD, true)) {
            return false;
        }

        return OpenedWorks::standFor($this->sessions->stream($this->session->id), $plugin, rtrim($root, '/'));
    }
}
