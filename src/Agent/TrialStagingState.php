<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;

/**
 * The staging gate and the resident see the same transitions (0661).
 * Write modes concern one resolved pair. Promotion concerns the entire diff.
 * Content, standing grants and personal consent are checked separately.
 *
 * @phpstan-type Report array<string, array{status: string, sha256: ?string}>
 * @phpstan-type Entries array<string, array<string, mixed>>
 * @phpstan-type Action array{tool: string, args: array<string, mixed>}
 *
 * @internal
 */
final readonly class TrialStagingState
{
    private const DRAFT = ['amend', 'append', 'finish', 'reset'];
    private const PROMOTE = 'sandbox:promote';
    private const DISCARD = 'sandbox:discard';
    private const APPLY = [self::PROMOTE, self::DISCARD];
    private const TABLE = [
        'active_composable' => ['writes' => self::DRAFT, 'workspace' => [self::DISCARD]],
        'active_standalone_part' => ['writes' => self::DRAFT, 'workspace' => self::APPLY],
        'cleaned' => ['writes' => [], 'workspace' => self::APPLY],
        'pending_corrupt' => ['writes' => [], 'workspace' => [self::DISCARD]],
        'clean_ready' => ['writes' => ['edit', 'implement', 'start', 'reset'], 'workspace' => self::APPLY],
    ];

    /**
     * @param Report                 $diff
     * @param Entries                $entries
     * @param array<string, ?string> $watch
     */
    private function __construct(
        public string $name,
        private string $id,
        private array $diff,
        private array $entries,
        public array $watch,
        private ?TrialStagingStep $base = null,
        private bool $discardSupported = false,
    ) {
    }

    /** Whether the installed `implement` producer admits `mode=discard`. */
    public static function supportsDiscard(): bool
    {
        if (!class_exists(ImplementHandler::class)) {
            return false;
        }
        $constant = (new \ReflectionClass(ImplementHandler::class))->getReflectionConstant('MODES');
        $modes = $constant !== false ? $constant->getValue() : null;

        return is_array($modes) && in_array('discard', $modes, true);
    }

    /**
     * Only the host's checked entries reach this constructor. A single
     * attributed part can travel manually even after an implicit start.
     *
     * @param Report                 $diff
     * @param Entries                $entries
     * @param array<string, ?string> $watch
     */
    public static function checked(string $id, array $diff, array $entries, array $watch = [], ?bool $discardSupported = null): self
    {
        $active = array_filter($entries, static fn (array $entry): bool => $entry['state'] === 'active');
        $name = match (true) {
            count($diff) === 1 && count($active) === 1 && array_key_first($diff) === array_key_first($active) => 'active_standalone_part',
            $active !== [] => 'active_composable',
            $entries !== [] => 'cleaned',
            default => 'clean_ready',
        };
        return new self($name, $id, $diff, $entries, $watch, discardSupported: $discardSupported ?? self::supportsDiscard());
    }

    /** An interrupted or unverifiable transition cannot be repaired in place. */
    public static function corrupt(string $id): self
    {
        return new self('pending_corrupt', $id, [], [], []);
    }

    /**
     * A previously applied sibling can be repaired after a red finish. It
     * is an input to this trial, never a receipt or a change to apply.
     */
    public function select(?TrialStagingStep $target): self
    {
        return $this->name === 'clean_ready' && $target?->before !== null
            ? new self($this->name, $this->id, $this->diff, $this->entries, $this->watch, $target, $this->discardSupported) : $this;
    }

    /** Refuse before the child starts or the previous receipt is replaced. */
    public function requireWrite(TrialInputAttempt $attempt, ?TrialStagingStep $target): void
    {
        if ($this->name === 'pending_corrupt') {
            throw new TrialStagingRefusal($this);
        }
        if (!in_array($attempt->operation, ['implement', 'edit'], true)) {
            $this->requireIndependentMake($attempt);
            return;
        }
        if ($target === null && $this->entries !== []) {
            throw new TrialStagingRefusal($this, 'Select one qualified class in the bound plugin.');
        }
        $args = $attempt->arguments;
        $action = $attempt->operation === 'edit' ? 'edit' : ($args['mode'] ?? 'implement');
        $entry = $target === null ? null : ($this->entries[$target->part] ?? null);
        if (!$this->writable($entry, $target, $action, $args)) {
            throw new TrialStagingRefusal($this, self::unwritable($entry, $action) . ' The copy is intact.');
        }
    }

    /**
     * Sections already written are the one obstacle its author can clear in this
     * trial, so name them with their hash and both ways on (framework#276).
     *
     * @param array<string, mixed>|null $entry
     */
    private static function unwritable(?array $entry, mixed $action): string
    {
        return ($entry['state'] ?? null) === 'active' && self::named($entry) && !self::blank($entry) && in_array($action, ['start', 'implement', 'edit'], true)
            ? "An active staged draft already exists for {$entry['class']}. Patch it in place with mode=amend expected_sha256={$entry['staging_sha256']}, "
                . 'then call mode=finish. To start over, call mode=reset first.'
            : 'The selected pair cannot take that change.';
    }

    /**
     * A step on a draft needs its class and the hash of its sections. Without
     * either, neither a refusal nor the next steps can point at that draft.
     *
     * @param array<string, mixed>|null $entry
     */
    private static function named(?array $entry): bool
    {
        $class = $entry['class'] ?? null;
        $sha = $entry['staging_sha256'] ?? null;

        return is_string($class) && $class !== '' && is_string($sha) && preg_match('/^[0-9a-f]{64}$/D', $sha) === 1;
    }

    /** A new artifact can also merge into an already attributed plugin (0662). */
    private function requireIndependentMake(TrialInputAttempt $attempt): void
    {
        if ($attempt->operation !== 'make' || $this->entries === [] || ($attempt->arguments['dry_run'] ?? null) === true) {
            return;
        }

        try {
            // Ask the installed generator about this copy. Even a preview would
            // boot the house to discover mounted screens without the last callback.
            $roots = new RootResolver($attempt->copy);
            $make = new MakeHandler($roots, static fn (): null => null, static fn (): array => []);
            $plan = $make->handle(['dry_run' => true] + $attempt->arguments);
            if ($plan['ok'] === true && $this->independentWrites($roots->resolve(), $plan['files'])) {
                return;
            }
        } catch (\Throwable) {
            // An unavailable generator or an invalid path cannot authorize a write.
        }
        throw new TrialStagingRefusal($this, 'Cannot confirm that make leaves all staged files intact. Retry in workspace=new.');
    }

    /**
     * A test path can be relative to the copy, while a source path can be
     * absolute. The receipt keys both halves of a pair by the sibling path.
     *
     * @param array<array-key, mixed> $files
     */
    private function independentWrites(string $root, array $files): bool
    {
        if (!array_is_list($files)) {
            return false;
        }
        foreach ($files as $file) {
            $path = $file['path'] ?? '';
            $relative = str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
            CandidateTreeInspector::regularPath($root, $relative);
            if (($file['action'] ?? null) !== 'would-create'
                || isset($this->entries[$relative . '.milpa-part']) || isset($this->entries[$relative])) {
                return false;
            }
        }
        return true;
    }

    /**
     * An unchanged sibling in the original app is a standalone input under
     * 0655. The producer still checks its replacement and cleanup receipt.
     *
     * @param array<string, mixed>|null $entry
     * @param array<string, mixed>      $args
     */
    private function writable(?array $entry, ?TrialStagingStep $target, mixed $action, array $args): bool
    {
        if ($action === 'amend' && ($args['expected_sha256'] ?? null) !== $target?->before) {
            return false;
        }
        if ($entry === null && $target?->before !== null) {
            return in_array($action, $this->baseInput(), true);
        }
        $state = match ($entry['state'] ?? null) {
            'cleaned' => 'cleaned',
            'active' => $this->name,
            default => 'clean_ready',
        };
        $writes = in_array($state, ['active_composable', 'active_standalone_part'], true)
            ? $this->draftModes()
            : self::TABLE[$state]['writes'];
        return in_array($action, $writes, true)
            || ($action === 'start' && self::blank($entry));
    }

    /** @return list<string> */
    private function draftModes(): array
    {
        return $this->discardSupported ? [...self::DRAFT, 'discard'] : self::DRAFT;
    }

    /** @return list<string> */
    private function baseInput(): array
    {
        return ['implement', ...$this->draftModes()];
    }

    private function discardedOnly(): bool
    {
        return $this->entries !== []
            && array_filter($this->entries, static fn (array $entry): bool => ($entry['mode'] ?? null) !== 'discard') === [];
    }

    /**
     * The witness of a reset proves an exact copy of the live PHP. That draft
     * holds no written section, so a new start loses nothing. Any later step
     * records its own mode and closes this again.
     *
     * @param array<string, mixed>|null $entry
     */
    private static function blank(?array $entry): bool
    {
        return ($entry['mode'] ?? null) === 'reset';
    }

    /** No partial or mixed state can authorize an implicit application. */
    public function manualOnly(): bool
    {
        return self::TABLE[$this->name]['writes'] === self::DRAFT;
    }

    /** A workspace with nothing to apply cannot offer promotion. */
    public function promotable(): bool
    {
        return in_array(self::PROMOTE, $this->workspaceActions(), true);
    }

    /** @return list<string> */
    private function workspaceActions(): array
    {
        return $this->diff === [] ? [self::DISCARD] : self::TABLE[$this->name]['workspace'];
    }

    /** @return list<Action> */
    private function actions(): array
    {
        $rows = [];
        $workspace = ['workspace' => $this->id];
        $writes = match (true) {
            $this->base !== null => $this->baseInput(),
            $this->manualOnly() => [...$this->draftModes(), 'start'],
            default => self::TABLE[$this->name]['writes'],
        };
        foreach ($writes as $action) {
            $mode = in_array($action, ['edit', 'implement'], true) ? [] : ['mode' => $action];
            foreach ($this->targets($action) as $target) {
                $rows[] = ['tool' => $action === 'edit' ? 'edit' : 'implement', 'args' => $workspace + $mode + $target];
            }
        }
        foreach ($this->workspaceActions() as $tool) {
            $rows[] = ['tool' => $tool, 'args' => $workspace];
        }
        return $rows;
    }

    /** @return iterable<array<string, mixed>> */
    private function targets(string $action): iterable
    {
        if (!$this->manualOnly() && $this->base === null) {
            yield [];
            return;
        }
        $targets = $this->base === null ? $this->entries : [[
            'plugin' => $this->base->plugin, 'class' => $this->base->class, 'staging_sha256' => $this->base->before,
        ]];
        foreach ($targets as $entry) {
            if (self::named($entry) && ($action !== 'start' || self::blank($entry))) {
                yield ['plugin' => $entry['plugin'], 'class' => $entry['class']]
                    + ($action === 'amend' ? ['expected_sha256' => $entry['staging_sha256']] : []);
            }
        }
    }

    /**
     * Expose the checked state and its actions without a success or approval claim.
     *
     * @return array{staging_state: string, allowed_next: list<Action>}
     */
    public function feedback(): array
    {
        return ['staging_state' => $this->name, 'allowed_next' => $this->actions()];
    }

    /**
     * Project only actions admitted for this snapshot. Never add the diff
     * to tool arguments or pass it back as evidence of consent.
     *
     * @return array{staging_state: string, allowed_next: list<Action>, note: string, ...}
     */
    public function project(bool $composing = true): array
    {
        $actions = $this->actions();
        $data = ['staging_state' => $this->name, 'allowed_next' => $actions, 'note' => $this->note($actions, $composing)];
        foreach ($actions as $row) {
            if (in_array($row['tool'], [self::PROMOTE, self::DISCARD], true)) {
                $data[$row['tool'] === self::PROMOTE ? 'to_apply' : 'to_discard'] = ['operation' => $row['tool'], 'arguments' => $row['args']];
            }
        }
        return $data + ($this->promotable() ? ['diff' => $this->diff] : [])
            + ($composing && $this->manualOnly() ? ['composable' => true] : []);
    }

    /** @param list<Action> $actions */
    private function note(array $actions, bool $composing): string
    {
        $labels = array_unique(array_map(static fn (array $row): string => isset($row['args']['mode'])
            ? 'mode=' . $row['args']['mode'] . (isset($row['args']['expected_sha256']) ? ' expected_sha256=' . $row['args']['expected_sha256'] : '')
            : $row['tool'], $actions));
        $scope = 'workspace="' . $this->id . '"';
        $message = match ($this->name) {
            'pending_corrupt' => 'The trial has no intact .milpa-part staging evidence. Keep the copy for recovery and rebuild in workspace=new.',
            'cleaned' => ($this->discardedOnly() ? 'This staged draft was discarded and cleaned.' : 'This pair is verified and cleaned.')
                . ' If ready, request normal approval and confirm application before editing in workspace=new. Otherwise rebuild in workspace=new.',
            'active_standalone_part' => 'The accepted part exists only in this trial. PHP is unchanged and unverified. '
                . ($composing ? 'Prefer continuing in the same workspace.' : 'For a manual handoff check that its domain result succeeded.'),
            'active_composable' => 'Unfinished staging must be the only change for a manual handoff. Continue in the same workspace.',
            default => $this->promotable() ? 'This trial still holds pending changes. To apply the change, call ' . self::PROMOTE . ' only with approval.' : 'There is nothing to apply.',
        };
        return $message . ($this->manualOnly() ? ' To correct the draft, patch it in place with mode=amend and its expected_sha256.'
            . ' To add a section it does not have yet, use mode=append' . self::ceiling()
            . '. Then call mode=finish. mode=reset restores the draft from live PHP.'
            . ($this->discardSupported ? ' mode=discard removes the unfinished draft so this workspace can author another file or promote.' : '') : '')
            . ' Available for ' . $scope . ' — ' . implode(', ', $labels) . '.';
    }

    /** The installed producer owns the limit. A record can outlive it, and then no number is claimed. */
    private static function ceiling(): string
    {
        return class_exists(ImplementHandler::class) ? ' (' . ImplementHandler::MAX_INLINE_BYTES . ' bytes maximum)' : '';
    }
}
