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

namespace Milpa\AppRuntime\Operations;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AppliedTrials;
use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\RouteRegression;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Recipe\RecipePreview;
use Milpa\AppRuntime\Recipe\RecipeRefusal;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;

/**
 * Promotion is the ONLY door from a trial into the house (greenhouse decisions/0068, 0069 §12).
 *
 * ── WHY PROMOTE IS A MUTATION LIKE ANY OTHER, AND PAUSES ────────────────────────────────────────
 *
 * It declares a CONSERVATIVE ceiling — persistent, executable, manually recoverable — because it
 * writes the house's own files, possibly its code. That ceiling is higher than any trial's, so the
 * gate composes it from what ENTERS and pauses for consent, envelope and all (0067). The trial ran
 * without asking; adopting its consequences is precisely where the human is asked.
 *
 * In an agent's session the question is asked in every mode, and a yes covers one trial with the content it had
 * when the person was shown it (greenhouse decisions/0628, {@see \Milpa\AppRuntime\Agent\WhatAPromotionLands}): no
 * mode, and no yes by name for the session, lands code a person did not see.
 *
 * ── WHY A MOVED TARGET IS REFUSED, NOT MERGED ──────────────────────────────────────────────────
 *
 * If a path the trial touched has changed on the host since the copy, the target moved: the diff no
 * longer describes a change from what is there now. That is a NEW proposal (Rule 1, decisions/0065),
 * and the operation refuses rather than silently overwrite the newer host content.
 */
final class TrialOperations implements CommandProvider
{
    /**
     * The word a promotion answers with when its trial was already promoted: ok, and nothing written. Whoever keeps
     * that call reads it here — it is no change of the house ({@see \Milpa\AppRuntime\Agent\SessionToolGate::recorded()}).
     */
    public const ALREADY_PROMOTED = 'already_promoted';

    /**
     * The key of a call's context under which the agent's door hands the promotion a way to ask what digest a person
     * said yes to ({@see \Milpa\AppRuntime\Agent\SessionToolGate::approvedPromotion()}).
     */
    public const APPROVED_PROMOTION = 'promotion.approved';

    public function __construct(
        private readonly DIContainerInterface $container,
        private readonly ?SessionStore $sessions = null,
        private readonly ?string $root = null,
        private readonly ?HouseRouteObserver $observer = new HouseRouteObserver(),
        // Whether the house still boots after a promotion writes (greenhouse decisions/0506); null asks nothing.
        private readonly ?BootProbe $bootProbe = new BootProbe(),
        // Whether the house AS IT WOULD BE is booted before anything is written (decisions/0512); false is the
        // 0506 order — write, ask, roll back — kept as the positive control of the window it leaves.
        private readonly bool $probeBeforeWriting = true,
        // Whether the routes the promotion touches still answer, asked in the same copy before the write (decisions/0540);
        // null asks only the boot.
        private readonly ?RouteRegression $routes = new RouteRegression(),
    ) {
    }

    /**
     * The trial doors: `sandbox:promote` (the only way in), `sandbox:list`, `sandbox:discard`, and
     * `sandbox:undo` (the way back out — reverse a promotion from the pre-image it kept) — and `route:observe`,
     * the house asked what one of its routes answers, or what it would answer with a trial (decisions/0549).
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        $root = $this->root ?? $this->rootFromContainer();
        $sessions = $this->sessions ?? $this->sessionsFromContainer();
        $promotion = new TrialPromotionExecutor(
            $this->container,
            $root,
            $sessions,
            $this->observer,
            $this->bootProbe,
            $this->probeBeforeWriting,
            $this->routes,
        );

        return [
            self::workspaceChange(
                'sandbox:promote',
                'Adopt a trial\'s changes into the house — the only door in. Pauses for consent.',
                'Which trial to promote',
                'promotion',
                $promotion->execute(...),
            ),
            new Operation(
                name: 'sandbox:list',
                description: 'The open trials and what each one changed, and the previews `recipe:try` left.',
                handler: fn (array $input): array => $this->list($root),
                inputSchema: ['type' => 'object', 'properties' => []],
                mutating: false,
                // Read only ids, manifests, hashes and previews under var/trials (greenhouse decisions/0227).
                effects: EffectProfile::readOnly(),
            ),
            self::workspaceChange(
                'sandbox:discard',
                'Erase a trial and everything in it, or a preview `recipe:try` left.',
                'Which trial or preview to erase',
                'discard',
                fn (array $input): array => $this->discard($root, $sessions, $input),
            ),
            self::workspaceChange(
                'sandbox:undo',
                'Reverse a promotion from the pre-image it kept, returning the house. Pauses for consent.',
                'Which promoted trial to reverse',
                'undo',
                fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->undo($root, $input, $authority),
            ),
            $this->admission($root, true),
            $this->admission($root, false),
            new Operation(
                name: 'sandbox:admitted',
                description: 'Which operations this house applies on its own once their trial verifies, who admitted each and when — and which can be admitted (greenhouse decisions/0586)',
                handler: fn (array $input): array => self::whatTheHouseApplies($root),
                inputSchema: ['type' => 'object', 'properties' => []],
                surfaces: ['cli'],
                mutating: false,
                effects: EffectProfile::readOnly(),
            ),
            (new TrialRouteObservation($root, $this->observer ?? new HouseRouteObserver()))->operation(),
        ];
    }

    /** What each act on a trial asks for, what it leaves true, and where that is seen. */
    private const CONTRACTS = [
        'sandbox:promote' => [
            'before' => [
                'trial-open' => '`workspace` names a trial that is open',
                'person-agreed' => 'a person said yes to these very bytes: with a signature here, or in the session that asked',
                'house-has-not-moved' => 'no file the trial touched changed in the house since the copy was taken',
            ],
            'after' => ['changes-landed' => 'the house holds, in each path of the trial, the bytes of the trial'],
            'seen' => '`promoted` names every path that landed; what each one held before is kept for `sandbox:undo`',
        ],
        'sandbox:discard' => [
            'before' => ['trial-open' => '`workspace` names a trial that is open, or a preview that `recipe:try` left'],
            'after' => ['trial-gone' => '`sandbox:list` no longer shows it, and the house is as it was'],
            'seen' => '`discarded` names it, and `sandbox:list` does not',
        ],
        'sandbox:undo' => [
            'before' => [
                'promotion-kept' => '`workspace` names a trial that was promoted, and what it replaced is still kept',
                'house-has-not-moved' => 'every path it promoted still holds the bytes it promoted',
            ],
            'after' => ['house-as-it-was' => 'each path holds what it held before the promotion'],
            'seen' => '`undone` names every path put back',
        ],
    ];

    /**
     * Discard destroys only the trial's own data. Promotion and undo write executable
     * files and retain the manual way back (greenhouse decisions/0227).
     */
    private static function workspaceChange(string $name, string $description, string $which, string $action, \Closure $handler): Operation
    {
        $discard = $name === 'sandbox:discard';
        $contract = self::CONTRACTS[$name];

        return new Operation(
            name: $name,
            description: $description,
            handler: $handler,
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'workspace' => ['type' => 'string', 'description' => $which],
                    'session' => ['type' => 'string', 'description' => "The session to record the {$action} in"],
                ],
                'required' => ['workspace'],
            ],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: $discard ? Reversibility::Irreversible : Reversibility::ManualRecovery,
                authority: Authority::WriteAsUser,
                subject: $discard ? Subject::Data : Subject::Executable,
            ),
            preconditions: Conditions::of($contract['before']),
            postconditions: Conditions::of($contract['after']),
            observableEvidence: $contract['seen'],
        );
    }

    /**
     * A person signs each change to automatic application on the CLI (greenhouse decisions/0586).
     * Withdrawing the admission leaves earlier applications in place.
     */
    private function admission(string $root, bool $admit): Operation
    {
        return new Operation(
            name: $admit ? 'sandbox:admit' : 'sandbox:withdraw',
            description: $admit
                ? 'Admit an operation whose verified trial the house applies on its own — one at a time, or everything the house knows how to apply, over the digest of the list `sandbox:admitted` shows. A person\'s signed act (greenhouse decisions/0586)'
                : 'Withdraw an admission: from the next call the model applies that operation\'s trials again — a person\'s signed act (greenhouse decisions/0586)',
            handler: fn (array $input): array => $this->decideWhatTheHouseApplies($root, $input, $admit),
            inputSchema: $admit
                ? ['type' => 'object', 'properties' => self::ADMISSION_TARGET + [
                    'everything' => ['type' => 'string', 'description' => 'Instead of one operation: the digest `sandbox:admitted` shows as `everything`, to admit all the house knows how to apply — exactly the list that digest was taken of'],
                ]]
                : ['type' => 'object', 'properties' => self::ADMISSION_TARGET, 'required' => ['operation']],
            scopes: ['identity:enroll'],
            surfaces: ['cli'],
            mutating: true,
            requiresConfirmation: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::Privileged,
                subject: Subject::Configuration,
                // One admission is given back with the very arguments of its withdrawal; an admission of everything is
                // not withdrawn with its own, because `sandbox:withdraw` takes one operation at a time.
                rollbackContract: $admit ? '`sandbox:withdraw`, one operation at a time; what the house applied meanwhile stays applied' : 'sandbox:admit',
            ),
            preconditions: Conditions::of($admit ? [
                'operation-admissible' => 'the operation is one the house knows how to apply on its own',
                'signed-by-a-person' => 'the call carries the signature of who decides, over exactly these arguments',
                'not-admitted-yet' => 'it is not admitted already',
            ] : [
                'signed-by-a-person' => 'the call carries the signature of who decides, over exactly these arguments',
                'admitted-now' => 'the operation is admitted in this house',
            ]),
            postconditions: Conditions::of($admit
                ? ['on-the-list' => '`sandbox:admitted` shows it, with who admitted it and when']
                : ['off-the-list-and-remembered' => '`sandbox:admitted` shows it as withdrawn, with who withdrew it']),
            observableEvidence: '`admitted` is the whole list after the call, and `sandbox:admitted` reads it back',
        );
    }

    /** @return array<string, mixed> */
    private function list(string $root): array
    {
        $trials = [];
        foreach (TrialWorkspace::ids($root) as $id) {
            $ws = TrialWorkspace::open($root, $id);
            if ($ws !== null) {
                $trials[] = ['workspace' => $id, 'changes' => $ws->diff()];
            }
        }

        return ['ok' => true, 'trials' => $trials, 'previews' => array_map(static fn (RecipePreview $preview): array => $preview->summary(), RecipePreview::all($root))];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function discard(string $root, ?SessionStore $sessions, array $input): array
    {
        $id = \is_string($input['workspace'] ?? null) ? $input['workspace'] : '';
        $discarded = TrialWorkspace::open($root, $id) ?? RecipePreview::open($root, $id);
        if ($discarded === null) {
            return ['ok' => false, 'error' => "no trial «{$id}» to discard"];
        }
        try {
            $discarded->discard();
        } catch (RecipeRefusal $kept) {
            return ['ok' => false, 'error' => $kept->getMessage()];
        }

        if (is_string($input['session'] ?? null) && $input['session'] !== '') {
            $sessions?->recordTrialDiscard($input['session'], ['workspace' => $id]);
        }

        return ['ok' => true, 'discarded' => $id];
    }

    /**
     * Reverse a promotion, the way back out that makes its ManualRecovery real (0069).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function undo(string $root, array $input, ?ToolContext $authority = null): array
    {
        $id = \is_string($input['workspace'] ?? null) ? $input['workspace'] : '';
        if ($id === '') {
            return ['ok' => false, 'error' => 'no trial to undo'];
        }

        $tool = new \Milpa\ToolRuntime\ToolDefinition('sandbox_undo', '', [], static fn (): null => null, mutating: true);
        $verdict = (new PluginAuthoringPolicy($root))->authorize($authority ?? ToolContext::cli(), $tool, $input);
        // The way back boots in a copy first, as RECOVERY: never refused because the house is broken now,
        // refused only when it would break a house that boots (greenhouse decisions/0515).
        return $verdict->allowed
            ? TrialWorkspace::undo($root, $id, $this->bootProbe !== null ? new HouseBootWitness($root, $this->bootProbe) : null)
            : ['ok' => false, 'error' => (string) $verdict->reason];
    }

    private const ADMISSION_TARGET = [
        'operation' => ['type' => 'string', 'description' => 'The operation, by its name: plugins.register, entity:seed or make'],
        'what' => ['type' => 'string', 'description' => 'For make, the one thing it makes: page, plugin, operation or entity'],
    ];

    /**
     * Admit one operation in this house, or withdraw it — by the person whose signature covers exactly this call.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function decideWhatTheHouseApplies(string $root, array $input, bool $admit): array
    {
        if (\array_key_exists('everything', $input)) {
            return $admit
                ? $this->admitEverythingThePersonSaw($root, $input)
                : ['ok' => false, 'error' => 'sandbox:withdraw takes back one operation at a time: what the house applied meanwhile is not one thing — nothing was written'];
        }
        ['operation' => $raw, 'what' => $what] = $input + ['operation' => '', 'what' => null];
        $operation = \is_string($raw) ? trim($raw) : '';
        $options = $what === null ? [] : ['what' => $what];
        $key = AppliedTrials::key($operation, $options);
        // The name a person signs is the name on the list, whole: a `what` an operation does not take is not ignored.
        if ($key === null || ($what !== null && $key === $operation)) {
            return ['ok' => false, 'error' => \sprintf(
                '«%s» cannot be admitted: the house applies on its own the verified trial of %s, and of no other operation (greenhouse decisions/0586); nothing was written',
                trim($operation . (\is_string($what) ? ' what=' . $what : '')),
                implode(', ', AppliedTrials::admissible()),
            )];
        }

        return $this->applyDecision($root, $admit, ['operation' => $operation] + $options, $key);
    }

    /**
     * ONE SIGNED ACT ADMITS EVERYTHING THE PERSON SAW (greenhouse decisions/0586, amended on 2026-10-08: whoever
     * founds a house admits what it applies, with an explicit signed act — the house is still born with none).
     *
     * It stretches nobody's authority because it is the same act, the same scope and the same signature, over a
     * digest instead of a name: the digest of the list `sandbox:admitted` shows, with what each operation does.
     * Without that digest —none, a word, or the digest of a list that is no longer the one this house would admit—
     * nothing is written and the person is shown what the act would admit and what to sign. Each operation gets its
     * own entry, as if admitted by itself, and is withdrawn by itself.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function admitEverythingThePersonSaw(string $root, array $input): array
    {
        $shown = ['would_admit' => AppliedTrials::whatEachDoes(), 'everything' => AppliedTrials::digestOfEverything()];
        if (isset($input['operation']) || isset($input['what'])) {
            return ['ok' => false, 'error' => 'sandbox:admit admits one operation, or everything the house knows how to apply: not both in one act — nothing was written'] + $shown;
        }
        $seen = \is_string($input['everything']) ? trim($input['everything']) : '';
        if ($seen !== $shown['everything']) {
            return ['ok' => false, 'error' => \sprintf(
                'sandbox:admit --everything admits exactly the list a person saw, by its digest%s. This is what it would admit; sign that: sandbox:admit --everything=%s --sign — nothing was written',
                $seen === '' ? '' : ', and that digest is not of the list this house would admit now',
                $shown['everything'],
            )] + $shown;
        }

        return $this->applyDecision($root, true, ['everything' => $seen], null);
    }

    /**
     * Bind one signature to the exact request. A null key denotes the checked digest above.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function applyDecision(string $root, bool $admit, array $arguments, ?string $key): array
    {
        $name = $admit ? 'sandbox:admit' : 'sandbox:withdraw';
        $granted = $this->container->has(GrantedAuthorization::class) ? $this->container->get(GrantedAuthorization::class) : null;
        if (!$granted instanceof GrantedAuthorization) {
            return ['ok' => false, 'error' => "{$name} requires the signature that names WHO decides; re-run with --sign — nothing was written"];
        }
        if ($granted->authorization->operation !== $name || $granted->authorization->arguments != $arguments) {
            return ['ok' => false, 'error' => "the granted signature does not cover THIS {$name} — nothing was written"];
        }
        $who = 'key:' . $granted->signer->fingerprint;
        $list = AppliedTrials::forRoot($root);
        try {
            $at = (new \DateTimeImmutable())->format(\DATE_ATOM);
            $changed = match (true) {
                $key === null => $list->admitEverything($who, $at),
                $admit => $list->admit($key, $who, $at),
                default => $list->withdraw($key, $who, $at),
            };
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        return self::decisionReceipt($list, $key, $who, $changed, $admit);
    }

    /**
     * @param bool|list<string> $changed
     *
     * @return array<string, mixed>
     */
    private static function decisionReceipt(AppliedTrials $list, ?string $key, string $who, bool|array $changed, bool $admit): array
    {
        if (\is_array($changed)) {
            return $changed === []
                ? ['ok' => false, 'error' => 'everything the house knows how to apply is already admitted in this house; nothing was written']
                : [
                    'ok' => true,
                    'admitted_now' => $changed,
                    'admitted_by' => $who,
                    'admitted' => array_keys($list->admitted()),
                    'note' => 'From the next leg, in a session in auto, the house applies the verified trial of each of these on its own: it plays sandbox:promote for it through the governed door, as whoever runs the leg. Each is withdrawn by itself with sandbox:withdraw.',
                ];
        }

        return $changed ? [
            'ok' => true,
            'operation' => $key,
            ($admit ? 'admitted_by' : 'withdrawn_by') => $who,
            'admitted' => array_keys($list->admitted()),
            'note' => $admit
                ? "From the next leg, the house applies the verified trial of «{$key}» on its own: it plays sandbox:promote for it through the governed door, as whoever runs the leg. Withdraw it with sandbox:withdraw."
                : "From the next call, a trial of «{$key}» is applied by whoever asks for its promotion, as before. What the house already applied stays applied.",
        ] : ['ok' => false, 'error' => $admit
            ? "«{$key}» is already admitted in this house; nothing was written"
            : "«{$key}» is not admitted in this house; nothing was written"];

    }

    /**
     * What this house applies on its own, what it once did, and what can be admitted at all — with what each
     * of those does, and the digest one signed act admits them all over.
     *
     * @return array<string, mixed>
     */
    private static function whatTheHouseApplies(string $root): array
    {
        $list = AppliedTrials::forRoot($root);

        return [
            'ok' => true,
            'admissible' => AppliedTrials::admissible(),
            'what_each_does' => AppliedTrials::whatEachDoes(),
            'everything' => AppliedTrials::digestOfEverything(),
            'to_admit_everything' => 'sandbox:admit --everything=' . AppliedTrials::digestOfEverything() . ' --sign',
            'admitted' => $list->admitted(),
            'withdrawn' => array_filter($list->record(), static fn (array $entry): bool => isset($entry['withdrawn_by'])),
        ];
    }

    /** Where this app lives, from its kernel — the trials directory hangs under its var/. */
    private function rootFromContainer(): string
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;

        return $kernel instanceof Kernel
            ? $kernel->root()
            : \Milpa\AppRuntime\Support\AppRoot::of($this->container, 'TrialOperations');
    }

    /** The session store to record promotions and discards in, or null when this app keeps none. */
    private function sessionsFromContainer(): ?SessionStore
    {
        $store = $this->container->has(SessionStore::class) ? $this->container->get(SessionStore::class) : null;

        return $store instanceof SessionStore ? $store : null;
    }
}
