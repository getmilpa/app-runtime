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

use Milpa\Agent\Principal;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Operations\TrialPromotionPlan;
use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
use Milpa\Command\Effect\ProfileComposition;
use Milpa\Command\Operation;

/**
 * Binds a promotion to the exact trial contents a person approved and remembers the admitted digest.
 *
 * @internal
 */
final class SessionPromotionConsent
{
    /**
     * The digest a person said yes to, per workspace this gate admitted a promotion of (greenhouse decisions/0628):
     * the promotion collapses its trial, so the record reads it from here.
     *
     * @var array<string, string>
     */
    private array $promotionDigests = [];

    public function __construct(
        private readonly SessionStore $sessions,
        private readonly Session $session,
        private readonly SessionGateQuestions $questions,
        private readonly ?TrialRouter $trialRouter = null,
        private readonly ?string $houseRoot = null,
    ) {
    }

    /**
     * The digest of what this gate admitted for the promotion of a trial, in the call it just judged, or null when it
     * admitted none (greenhouse decisions/0628; the first independent review, L2). The promotion compares the diff it
     * is about to copy against it, so the bytes a person said yes to are the bytes that land, also when the trial
     * changes between this gate and the copy.
     */
    public function approvedPromotion(string $workspace): ?string
    {
        return $this->promotionDigests[$workspace] ?? null;
    }

    /**
     * Read-only pre-check for prose-initiated promotion prompts: true only when the trial exists, has a non-empty diff,
     * is in an automatically promotable staging state (greenhouse decisions/0655), and is not already approved.
     */
    public function promotableFromAnswer(string $workspace): bool
    {
        $root = $this->validRoot($workspace);
        $trial = $root === null ? null : TrialWorkspace::open($root, $workspace);
        if ($trial === null) {
            return false;
        }
        try {
            $diff = $trial->diff();
            if ($diff === []) {
                return false;
            }
            $staging = $this->stagingState($trial, $diff);

            return $staging->promotable() && !$staging->manualOnly()
                && isset(TrialPromotionPlan::resolve($trial, $diff)['merges'])
                && !$this->alreadyApproved($workspace, WhatAPromotionLands::digestOf($diff));
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Whether a person said yes to exactly what this promotion lands, and the question when nobody did
     * (greenhouse decisions/0628).
     *
     * ── WHY A PERSON, IN EVERY MODE ──────────────────────────────────────────────────────────────────────────────
     *
     * A promoted trial boots in the live house with the house's secrets (decisions/0606 §3): applying is the
     * governed act. In `auto` the agent wrote the code, judged it and applied it, and nobody saw it — measured
     * (evidence/1216): one grant to write the plugin, and the agent promoted its own code three to six times per run.
     * Rod chose (decisions/0628, answer b) that promoting what an agent wrote takes a person's yes on its digest,
     * also in `auto`. The agent still writes, rehearses and proposes alone.
     *
     * ── WHAT THE YES COVERS ──────────────────────────────────────────────────────────────────────────────────────
     *
     * One trial, with the content it had when the person was shown it: the question carries
     * {@see WhatAPromotionLands::digest()}, and only a recorded yes whose fact names this workspace AND the digest the
     * trial has now admits the call. A trial that changed since is asked again, and so is another trial: a yes by
     * name, a launch grant or a yes to another digest admits nothing here. What the person reads rides beside the
     * arguments, never inside them.
     *
     * A trial that changes nothing passes on to the promotion, which refuses it: there is nothing to land and
     * nothing to ask. A trial this gate cannot open is refused here, because nothing can be shown for it.
     *
     * @param array<string, mixed> $arguments
     */
    public function judge(
        Operation $operacion,
        array $arguments,
        ?ProfileComposition $composicion,
        bool $askingFromAnswer = false,
    ): ?string {
        $workspace = $arguments['workspace'] ?? null;
        if (!$askingFromAnswer && \is_string($workspace)) {
            // What a yes admitted before is not carried into this call: each call is admitted, or not, by what it
            // would land now.
            unset($this->promotionDigests[$workspace]);
        }
        // A FOREIGN SESSION ARGUMENT IS REFUSED BEFORE ANYTHING LANDS (greenhouse decisions/0640, A2): the
        // promotion belongs to the session whose person consented to it, never to another session named by
        // an agent's argument. Naming this gate's own session is accepted and recorded by the gate.
        $namedSession = $arguments['session'] ?? null;
        if ($namedSession !== null && $namedSession !== '' && $namedSession !== $this->session->id) {
            $named = \is_string($namedSession) ? $namedSession : get_debug_type($namedSession);

            return "This promotion names session «{$named}», not this session «{$this->session->id}», so nothing was promoted. Omit `session` or name «{$this->session->id}».";
        }
        $root = $this->validRoot($workspace);
        if (!\is_string($workspace) || $root === null) {
            return 'This promotion names no trial the house can show a person, so it does not run. Promote a trial by the workspace its run returned.';
        }
        $trial = TrialWorkspace::open($root, $workspace);
        if ($trial === null) {
            // A trial already promoted is answered by the promotion itself, which writes nothing again (decisions/0586).
            return TrialWorkspace::promotedPaths($root, $workspace) !== null
                ? null
                : "There is no trial «{$workspace}» in this house, so there is nothing to promote.";
        }
        try {
            $diff = $trial->diff();
        } catch (\RuntimeException $error) {
            return "Trial «{$workspace}» cannot be promoted: {$error->getMessage()}";
        }
        $digest = WhatAPromotionLands::digestOf($diff);
        if ($diff === []) {
            // Nothing to land, nothing to ask. The empty diff is what is admitted: if the trial gains a change before
            // the promotion copies it, the promotion sees another digest and refuses ({@see approvedPromotion()}).
            if (!$askingFromAnswer) {
                $this->promotionDigests[$workspace] = $digest;
            }

            return null;
        }
        if ($askingFromAnswer) {
            // Unfinished `.milpa-part` staging and unpromotable staging states are manual-only (greenhouse decisions/0655):
            // prose mentioning their workspace never raises a house-initiated promotion prompt.
            $staging = $this->stagingState($trial, $diff);
            if (!$staging->promotable() || $staging->manualOnly()) {
                return "Trial «{$workspace}» is in staging state «{$staging->name}», so it is not offered for promotion from an answer.";
            }
        }
        try {
            $resolution = TrialPromotionPlan::resolve($trial, $diff);
        } catch (\RuntimeException $error) {
            return "Trial «{$workspace}» cannot be promoted: {$error->getMessage()}";
        }
        if (!isset($resolution['merges'])) {
            return self::staleRefusal($workspace, $resolution);
        }
        if ($this->alreadyApproved($workspace, $digest)) {
            if (!$askingFromAnswer) {
                $this->promotionDigests[$workspace] = $digest;
            }

            return null;
        }

        return $this->pauseForConsent($operacion, $arguments, $composicion, $trial, $digest, \count($diff), $askingFromAnswer);
    }

    private function validRoot(mixed $workspace): ?string
    {
        return \is_string($workspace) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $workspace) === 1
            ? ($this->trialRouter?->root() ?? $this->houseRoot)
            : null;
    }

    /**
     * @param array{ok: false, error: string, stale?: list<string>, conflicts?: array<string, list<string>>} $resolution
     */
    private static function staleRefusal(string $workspace, array $resolution): string
    {
        $details = $resolution['stale'] ?? [];
        foreach ($resolution['conflicts'] ?? [] as $path => $keys) {
            $details[] = $path . ' (' . implode(', ', $keys) . ')';
        }
        sort($details);
        $list = $details === [] ? 'the target moved since the trial' : implode(', ', $details);

        return "Trial «{$workspace}» cannot be promoted because the house moved since the trial ({$list}); this is a new proposal. Rehearse the change in a fresh trial; nothing was promoted.";
    }

    /** @param array<string, mixed> $arguments */
    private function pauseForConsent(Operation $operacion, array $arguments, ?ProfileComposition $composicion, TrialWorkspace $trial, string $digest, int $files, bool $askingFromAnswer): string
    {
        $asked = $this->questions->permission('sandbox:promote', $arguments);
        // ATTRIBUTION AND CONSEQUENCE OF NO (greenhouse decisions/0641, B + C): a question raised by
        // the house from prose says it is the house's, and every promotion question says that saying
        // no discards the trial (0071).
        $lead = $askingFromAnswer
            ? "The answer names trial «{$trial->id}», which is not promoted"
            : "The agent wants to promote trial «{$trial->id}» into the house";

        return $this->questions->pause($this->questions->withFact(
            // WHAT THE YES DOES, SAID (the first independent review of decisions/0628, L6): it covers these changes of
            // this trial, not the operation for the rest of the session.
            new \Milpa\Agent\PendingQuestion(
                id: $asked->id,
                question: "{$lead}: {$files} changed file(s), {$digest}. "
                    . 'Do you promote exactly these changes? If you say no, the trial is discarded.',
                options: $asked->options,
                why: $asked->why,
                expiresAt: $asked->expiresAt,
                reason: $asked->reason,
            ),
            'sandbox:promote',
            $arguments,
            $operacion->effectCeiling()->toArray(),
            $composicion?->effective->toArray(),
            $this->questions->promotionChanges('sandbox:promote', $arguments),
            'What it lands boots in the live house with the house\'s secrets, so a person says yes to these exact changes, in every mode.',
            [
                'digest' => $digest,
                'lands' => WhatAPromotionLands::forAPerson($trial, $this->houseRoot ?? $trial->root),
                'judged' => WhatAPromotionLands::judged($this->sessions->stream($this->session->id), $trial->id),
            ],
        ));
    }

    /**
     * @param array<string, array{status: string, sha256: ?string}> $diff
     */
    private function stagingState(TrialWorkspace $trial, array $diff): TrialStagingState
    {
        return TrialPromotionStagingGuard::state(
            $trial,
            $diff,
            fn (): ?TrialPromotionSession => TrialPromotionSession::select(null, ['session' => $this->session->id], fn (): SessionStore => $this->sessions),
        );
    }

    private function alreadyApproved(string $workspace, string $digest): bool
    {
        foreach ($this->session->decisions as $decision) {
            if (($decision['reason'] ?? null) !== 'permission'
                || ! AffirmativeAnswer::is($decision['answer'])
                || ! ($decision['by'] ?? null) instanceof Principal
                || ($decision['executor'] ?? null) === LaunchGrants::EXECUTOR
            ) {
                continue;
            }
            $hecho = json_decode(\is_string($decision['why'] ?? null) ? $decision['why'] : '', true);
            if (\is_array($hecho)
                && ($hecho['operation'] ?? null) === 'sandbox:promote'
                && (\is_array($hecho['arguments'] ?? null) ? ($hecho['arguments']['workspace'] ?? null) : null) === $workspace
                && ($hecho['digest'] ?? null) === $digest
            ) {
                return true;
            }
        }

        return false;
    }
}
