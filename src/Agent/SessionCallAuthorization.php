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

use Milpa\Agent\PolicyDecision;
use Milpa\Agent\Session;
use Milpa\Agent\SessionPolicy;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\ProfileComposition;
use Milpa\Command\Operation;
use Milpa\Console\Consent;
use Milpa\Console\McpProjector;

/**
 * Applies session permissions, exact call grants and confirmed intent to a composed tool call.
 *
 * @internal
 */
final class SessionCallAuthorization
{
    /** @var null|list<\Milpa\Command\Consent\ConsentGrant> the yeses the ledger holds, derived once */
    private ?array $recordedGrants = null;

    public function __construct(
        private readonly SessionStore $sessions,
        private readonly Session $session,
        private readonly SessionPolicy $policy,
        private readonly SessionGateQuestions $questions,
        private readonly SessionToolIntent $intent,
        private readonly ?DebtSignal $debtSignals = null,
    ) {
    }

    /**
     * Check an exact native capability confirmation against the same grants the call policy uses.
     *
     * @param array<string, mixed> $arguments
     * @param list<Operation>      $operations
     */
    public function capabilityConfirmed(array $arguments, array $operations): bool
    {
        return CapabilityConsent::confirmed($this->grants($operations), $arguments);
    }

    /**
     * Apply the session policy to the composed call, checking the arguments and any work constraints.
     *
     * @param array<string, mixed> $arguments
     * @param list<Operation>      $operations current catalogue when grants are first read
     */
    public function decide(
        Operation $operacion,
        array $arguments,
        ?ProfileComposition $composicion,
        ?WorkPlan $work,
        array $operations,
    ): ?string {
        $decision = $this->policy->decide(
            $this->session,
            $operacion->name,
            $composicion !== null && $composicion->effective->mutation !== Mutation::None,
            // A READ THE OTHER DOOR WILL NOT ADMIT WITHOUT A YES asks for it here (greenhouse decisions/0227):
            // SessionPolicy's read arm never asks, but McpProjector projects `Consent::demanded()` as
            // `requiresConfirmation` and the tool-runtime gate on `cli` then wants a covering grant — an
            // operation with no EffectProfile carries Unknown on every axis (GOV-05: unclassified is not
            // safe). So the session door asks first, once per call shape, and the recorded yes is the grant
            // the other door reads. A read whose declared profile does not demand consent (`readOnly()`, `#[Reads]`)
            // never enters here; one whose profile still leaves subject and authority Unknown does, by the same rule.
            $operacion->requiresConfirmation || (! $operacion->mutating && Consent::demanded($operacion)),
            // El techo se pide AQUÍ, por llamada, y no se guarda en el constructor: si el padre baja
            // a `ask` a media corrida del hijo, la siguiente herramienta ya lo siente. Un techo
            // cacheado se queda viejo exactamente cuando el humano acaba de decidir supervisar —
            // la clase de defecto que Q-P20-B midió (la foto contra el estado vigente).
            $this->sessions->ceilingFor($this->session->id),
            // For a mutation, the composed (possibly trial-lowered) ceiling. For a READ there is
            // nothing to compose, but a read can still carry externality — the egress axis — so the
            // declared ceiling is handed over instead of null, and the policy judges the crossing.
            composed: $composicion !== null ? $composicion->effective : $operacion->effectCeiling(),
            composition: $composicion,
        );

        // A YES ADMITS NO CALL THAT LOST A SECRET. The question is kept without it, the house does not play what is left
        // ({@see AnsweredCall}), and the model, which only ever read the mark, types that same call again.
        if ($decision !== PolicyDecision::RequireSignature && SecretRedaction::marks($arguments)
            && (\in_array($operacion->name, $this->session->permissions, true) || $this->intent->exact($operacion, $arguments))) {
            return 'This call did not run: its arguments carry «' . SecretRedaction::REDACTED . '», the mark this house leaves where'
                . ' it takes a secret out, and no yes covers that. Running it would write the mark, not the value. Propose the'
                . ' change without that value; a change that needs it is made by a person, outside this session.';
        }

        return match ($decision) {
            // ALLOWED BY NAME IS NOT YET ALLOWED FOR THIS CALL (greenhouse decisions/0226): when the yes that
            // admits this call was recorded for OTHER arguments, the human is asked again — for these.
            PolicyDecision::Allow => $this->aRecordedYesCoversTheseArguments($operacion, $arguments, $operations)
                && ! $this->nobodyConsentedToWhatTheOtherDoorDemands($operacion, $arguments, $composicion)
                && ! $this->outboundMutationWaitsOnAPerson($operacion, $composicion)
                && ! $this->workWaitsOnAPerson($work, $operacion, $arguments, $operations)
                ? null
                : $this->askUnlessAConfirmedIntentAdmits($operacion, $arguments, $composicion, $work?->asks),
            // EL «why» SE GUARDA ESTRUCTURADO, igual que el de la pregunta de intención (:254).
            // `SessionPolicy` lo escribe como el JSON pelón de los argumentos, y así el operativo
            // que después quiera saber QUÉ autorizó el humano tendría que sacar la operación del
            // TEXTO de la pregunta. Un consentimiento que sólo se puede reconstruir leyendo prosa no
            // es un hecho: es una redacción (greenhouse decisions/0031).
            // AND SINCE decisions/0184 THE ARM ASKS ONLY IF NO CONFIRMED INTENT CLAIM ALREADY
            // ANSWERS IT — the admissibility ruling lives in {@see self::askUnlessAConfirmedIntentAdmits()}.
            PolicyDecision::AskPermission => $this->askUnlessAConfirmedIntentAdmits($operacion, $arguments, $composicion),
            PolicyDecision::RequireSignature => $this->questions->pause(
                $this->policy->signatureQuestion($operacion->name, $arguments),
            ),
        };
    }

    /**
     * TWO DOORS, ONE FACT. The session allows an operation by NAME (`Session::allows`); the tool-runtime gate
     * admits a CALL by its exact arguments (`ConsentGrant::covers`), and the grant every door derives from
     * the ledger (`SessionGrants::of`) carries the arguments the human was shown. When a recorded yes is what
     * admits this call, this asks the other door's question first: does a recorded yes cover THESE arguments?
     * If none does, the human is asked again — for these — instead of the call falling to the other door as a
     * plain failure that no cursor records (greenhouse decisions/0226).
     *
     * A yes by name with NO fact behind it (a session older than the structured fact) has nothing to compare
     * against: nothing changes for it here, the other door judges it as it always did. Only a recorded yes FOR
     * OTHER ARGUMENTS asks again.
     *
     * @param array<string, mixed> $arguments
     * @param list<Operation>      $operations
     */
    private function aRecordedYesCoversTheseArguments(Operation $operacion, array $arguments, array $operations): bool
    {
        $requiresExactArguments = Consent::demanded($operacion)
            || ($operacion->mutating && self::crossesOutboundMutationPerimeter($operacion->effectCeiling()));
        if (! $requiresExactArguments || ! \in_array($operacion->name, $this->session->permissions, true)) {
            return true;
        }

        return SessionGrants::covers($this->grants($operations), $operacion->name, $arguments)
            ?? !CapabilityConsent::wasAsked($this->session, $operacion->name);
    }

    /**
     * @param list<Operation> $operations
     *
     * @return list<ConsentGrant> Derived once from this gate's immutable session.
     */
    private function grants(array $operations): array
    {
        return $this->recordedGrants ??= SessionGrants::of($this->session->decisions, $this->session->id, new \DateTimeImmutable(), $operations, $this->session);
    }

    /**
     * Whether a mode that does not pause let through a call the other door will refuse for want of a yes.
     *
     * ── TWO JUDGES, ONE DECLARATION (greenhouse decisions/0550) ─────────────────────────────────────────────────
     *
     * `auto` and `acknowledge` carry on alone — and the session's policy answers Allow for a mutation by the mode.
     * But the tool-runtime gate the call meets next asks {@see Consent::demanded()}: an operation that changes which
     * code runs with an authority the caller does not hold needs someone's yes, and a mode is nobody's. So the call
     * passed this door and died at the next one with «needs explicit consent … none was presented» — a sentence the
     * model cannot act on. Measured on fresh cattle: a resident in `auto` reached `recipe_apply`, was refused, and
     * the leg ended `progress_stalled` five steps later with nothing built; in `ask` the same call was asked once and
     * ran. `0227` closed this split for reads; this closes it for the calls the mode admitted.
     *
     * ONLY FOR THE CLASS NO GRANT CAN ADMIT. `0226` chose that an Allow the mode bought is judged by the other door,
     * not re-asked here, and for an act a launch grant can cover that still holds: the operator who wants it in
     * `auto` grants it at launch. What a grant can never cover — {@see LaunchGrants::onlyAPersonsYesAdmits()}: an
     * act that decides whom the house believes or reaches beyond it, `recipe:apply` among them — had no way to run in
     * `auto` at all, so here, and only here, the mode's Allow becomes the question `ask` would have asked.
     *
     * A call stays admitted when somebody already consented to the operation in this session (the arguments are
     * {@see aRecordedYesCoversTheseArguments()}'s question), or when a trial confines it: the trial router runs it
     * where its writes can be discarded and promotion is its own judged act.
     *
     * @param array<string, mixed> $arguments
     */
    private function nobodyConsentedToWhatTheOtherDoorDemands(
        Operation $operacion,
        array $arguments,
        ?ProfileComposition $composicion,
    ): bool {
        if ($composicion !== null && $composicion->confinedByTrial()) {
            return false;
        }

        return LaunchGrants::onlyAPersonsYesAdmits($operacion)
            && Consent::demanded($operacion, $arguments)
            && ! \in_array($operacion->name, $this->session->permissions, true);
    }

    /**
     * Whether this work call waits on a person: the house cannot undo it, or cannot confine it, and nobody said
     * yes to exactly this call (greenhouse decisions/0588, rules 2 and 7).
     *
     * A trial bought «this can be thrown away», and that is why a mode that does not pause could carry on alone.
     * Work runs in the house. So the same question is asked of the house: with a pre-image it keeps, or a reversal
     * the operation guarantees, the mode carries on as before; without either — or without a sandbox to confine
     * the call, or with a store on the network — a person is asked, and the yes covers the arguments they were
     * shown and no others. Once per call.
     *
     * @param array<string, mixed> $arguments
     * @param list<Operation>      $operations
     */
    private function workWaitsOnAPerson(?WorkPlan $work, Operation $operacion, array $arguments, array $operations): bool
    {
        if ($work === null || $work->asks === null) {
            return false;
        }

        return SessionGrants::covers($this->grants($operations), $operacion->name, $arguments) !== true;
    }

    /**
     * The perm: pause of the AskPermission arm — unless a confirmed intent claim already answers it.
     *
     * «La intención describe qué quiere el humano. La policy decide qué autoridad compra haberlo
     * dicho.» — the policy decides what authority saying it buys (Rod, greenhouse decisions/0184).
     * Measured at evidence/0444: the operator answered the INTENT question and the consent gate
     * still refused the very same call — two human ceremonies buying the same right. The confirmed
     * intent is a CLAIM, already structured in the session's decisions, and {@see IntentAdmissibility}
     * is the policy's ruling on whether that claim is admissible EVIDENCE for the consent this arm
     * was about to ask for — judged against the COMPOSED profile of this call when there is one, the
     * declared ceiling otherwise: the same profile the policy just judged, so the evidence is
     * weighed against the question that was actually asked.
     *
     * NOT A SECOND JUDGE: this runs only after {@see SessionPolicy::decide()} routed the call to
     * AskPermission. It can only ever answer that question with the human's own recorded yes — it
     * never widens, never decides Allow for anything the policy did not route here, and the
     * RequireSignature arm never consults it. The claim appends nothing to the session: no
     * PermissionGranted is minted; admissibility is re-judged where consent is judged, at judgment
     * time, from recorded facts — exactly like the grants the authority layer re-derives.
     *
     * AUDIT RESIDUE, PAID (the DebtSignal arc, greenhouse decisions/0183): an admitted skip now
     * leaves its mark as a `session.debt_signaled` OBSERVATION — zero authority, zero behavior —
     * never as the permission event this ruling does not license. And the deliberate double
     * ceremony of a NEVER-tier exact claim is counted the same way, right beside the perm:
     * question it doubles (the plugins.register case of evidence/0444).
     *
     * @param array<string, mixed> $arguments
     */
    private function askUnlessAConfirmedIntentAdmits(
        Operation $operacion,
        array $arguments,
        ?ProfileComposition $composicion,
        ?string $because = null,
    ): ?string {
        $techo = $composicion !== null ? $composicion->effective : $operacion->effectCeiling();
        if ($this->intent->admits($operacion, $arguments, $techo)) {
            // THE NAMED RESIDUE OF evidence/0445, PAID: the zero-authority skip becomes visible
            // as a SIGNAL, not as authority — the ConsentBridge digest travels, never the raw
            // arguments. Emitted right here, at the site that holds the proof: this frame just
            // resolved the admitting claim.
            $this->debtSignals?->emit(DebtSignal::ADMITTED_INTENT_SKIP, [
                'operation' => $operacion->name,
                'tier' => IntentAdmissibility::tier($techo),
                'argumentsDigest' => ConsentBridge::digest($arguments),
            ]);

            return null;
        }

        $pausa = $this->questions->pause(
            $this->questions->withFact(
                $this->questions->permission($operacion->name, $arguments),
                $operacion->name,
                $arguments,
                // THE DECLARED CEILING AND WHAT THIS CALL COMPOSED TO, as facts the system writes
                // at the pause (decisions/0067): `base` is what a structural counter is meet-ed
                // against — never taken from the human's payload — and `composed` is what the
                // human tightens from, shown rather than remembered.
                $operacion->effectCeiling()->toArray(),
                $composicion?->effective->toArray(),
                // WHAT WOULD ENTER, shown at the pause. Only a promotion carries it: the human
                // authorises a trial's consequences seeing the diff, not a workspace id
                // (greenhouse decisions/0069, 0068). Any other pause gets null and is unchanged.
                $this->questions->promotionChanges($operacion->name, $arguments),
                $because,
            ),
        );

        // THE DOUBLE CEREMONY, COUNTED WHERE IT HAPPENS (the plugins.register case of
        // evidence/0444): the human confirmed EXACTLY this call and the tier still rules NEVER, so
        // the perm: question above is deliberate policy — and deliberate policy is still friction
        // the Measuring Stick deserves to see. Observed AFTER the ask so the signal sits adjacent
        // to the question it counts; it prevents nothing and answers nothing.
        if (IntentAdmissibility::tier($techo) === IntentAdmissibility::NEVER
            && $this->intent->exact($operacion, $arguments)
        ) {
            $this->debtSignals?->emit(DebtSignal::HIGH_TIER_DOUBLE_CEREMONY, [
                'operation' => $operacion->name,
                'tier' => IntentAdmissibility::NEVER,
            ]);
        }

        return $pausa;
    }

    /**
     * Defense-in-depth companion to {@see SessionPolicy::decide()} when paired with an older
     * `milpa/agent` release: an outbound third-party or durable public/unknown mutation never
     * passes unattended under `auto`/`acknowledge` without an explicit grant in this session.
     */
    private function outboundMutationWaitsOnAPerson(Operation $operacion, ?ProfileComposition $composicion): bool
    {
        if (! $operacion->mutating || ($composicion !== null && $composicion->confinedByTrial())) {
            return false;
        }
        $effective = $composicion !== null ? $composicion->effective : $operacion->effectCeiling();

        return self::crossesOutboundMutationPerimeter($effective)
            && ! $this->session->allows($operacion->name, $effective);
    }

    /**
     * Whether a mutating call crosses the external house perimeter in a way where a session yes
     * must stay bound to the exact arguments shown to the human.
     */
    private static function crossesOutboundMutationPerimeter(EffectProfile $profile): bool
    {
        return match ($profile->externality) {
            Externality::ThirdParty => true,
            Externality::Public => $profile->mutation !== Mutation::Ephemeral,
            default => false,
        };
    }
}
