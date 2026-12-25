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

use Milpa\AppRuntime\Support\ContratoInstalado;
use Milpa\Agent\Session;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/**
 * Checks whether a request, a session record or a confirmed claim identifies the proposed target and arguments.
 *
 * @internal
 */
final readonly class SessionToolIntent
{
    public function __construct(
        private Session $session,
        private string $petition,
        private SessionWorkspaceEvidence $workspace,
    ) {
    }

    /**
     * Return the original value when the call needs a target confirmation.
     * Missing or malformed arguments remain the schema validator's responsibility.
     *
     * @param array<string, mixed> $arguments
     */
    public function unconfirmedTarget(Operation $operacion, array $arguments, ?string $deliveryTarget = null): ?string
    {
        // SE PREGUNTA SI EL CONTRATO EXISTE, no se asume. `namedTarget` nació en milpa/command 0.5 y
        // este `src/` viaja con `composer create-project`: puede convivir con un vendor que su dueño
        // no actualizó —lock viejo, update parcial que no resuelve— y ahí la propiedad no está.
        //
        // Encontrado en la máquina de Rod, y el daño fue desproporcionado: el warning de PHP se
        // escribe sobre la pantalla del TUI y la destruye, así que un desajuste de versiones se veía
        // como un stack trace encima de la conversación. Leer defensivamente cuesta una línea; el
        // pin declara la exigencia y esto la sobrevive cuando el pin no se cumplió todavía.
        $campo = $this->namedTarget($operacion);
        if ($campo === null || $this->petition === '') {
            return null;
        }

        $valor = $arguments[$campo] ?? null;
        if (!\is_string($valor) || trim($valor) === '') {
            return null;
        }

        // The structured target is exact, unlike the legacy free-text petition comparison.
        // Returning here resolves only intent; the caller still applies policy and scopes.
        if ($valor === $deliveryTarget) {
            return null;
        }

        // D-05 (greenhouse decisions/0187): the intent contract asks about the TARGET unless BOTH
        // (a) the call is non-grave AND (b) the operation CREATES its named target.
        //
        // Two questions were being conflated, and only one is a human's: «you did not name this» vs.
        // «you did not authorise the necessary component». WHICH class realises the plan —
        // `implement TareaService` materialising the component the objective implies — is the MODEL's
        // interpretive domain (product→human, interpretation→model, mechanics→house), so a
        // materialising op opts out. But WHICH existing plugin to disable, or note to delete, is
        // target SELECTION, not interpretation — Q-P19-K, the measured defect that CREATED this
        // contract («apaga el plugin viejo» → runs disabled different plugins) — so a SELECTING op
        // still names its target even when reversible. The `createsNamedTarget` flag draws that line;
        // it fails closed (default false → keep asking), so only an op that declares it materialises
        // is relaxed.
        //
        // Gravity gates it too: the admissibility table (decisions/0184) marks privileged authority,
        // egress and destructive/unknown reversibility NEVER, and those keep asking regardless of the
        // flag. Judged by the DECLARED ceiling — a descent only lowers, so this never asks LESS for a
        // grave op.
        if (
            IntentAdmissibility::tier($operacion->effectCeiling()) !== IntentAdmissibility::NEVER
            && $this->createsItsNamedTarget($operacion)
        ) {
            return null;
        }

        // A RESUME IS NOT A NEW PETITION (greenhouse decisions/0009). The prompt of a resumed
        // run is literally «sigue», which names nothing by construction — and the series' three
        // non-converters all died on «the petition does not name X» while the human's standing
        // errand named X in lowercase. The target is compared against the STANDING ask: this
        // run's prompt AND the session's goal. Still mechanical, still no model in the circuit;
        // a target named in neither keeps pausing — ADR-0044 lives.
        $standing = $this->petition . "\n" . (string) $this->session->goal;
        if (TargetNameMatcher::matches($standing, trim($valor))) {
            return null;
        }

        // WHAT THE SESSION ITSELF BROUGHT INTO THE HOUSE IS NOT A TARGET SOMEONE SELECTED (greenhouse decisions/0596).
        //
        // D-05 drew the line by the verb: `implement` creates and is not asked, `edit` selects what exists and is.
        // The record of the lab's houses drew it elsewhere — of 34 times a house asked a person to confirm an
        // `edit`, 28 were about a class that same session had brought into the house a moment before, and not one
        // about a class the record shows in the house from before the session. Each ended a leg (evidence/1137:
        // two runs of three; evidence/1128: both long runs). Correcting what one has just materialised is still
        // the model's interpretive domain; touching what was already there is selection, and keeps being asked.
        //
        // So for an operation that DECLARES it amends its named target, the target is named when THIS session's
        // record says where it came from. Read from facts the house wrote, with no model in the circuit, and
        // fail-closed like everything above: an operation that does not declare it, a grave one whatever it
        // declares, or a record that does not say, falls through to the question.
        if (
            IntentAdmissibility::tier($operacion->effectCeiling()) !== IntentAdmissibility::NEVER
            && $this->amendsItsNamedTarget($operacion)
            && $this->workspace->ownsNamedSource($operacion, $arguments, trim($valor))
        ) {
            return null;
        }

        // WHAT A PERSON OPENED KNOWINGLY, BY ITS NAME AND FOR THIS SESSION, IS NAMED FOR THIS SESSION.
        //
        // Decided by Rod, 2026-10-08 (greenhouse decisions/0602).
        //
        // Extending a capability that exists is bracketed by two acts of a person: the grant that reopens its works
        // —informed, the plugin's name repeated (decisions/0510)— and the admission that closes them (decisions/0590,
        // rule 10). Measured (evidence/1158): after that grant this contract asked whether to edit the class of the
        // very call just granted, and whether to `make` on the plugin whose name the person had just typed; one
        // extension took a grant, four answers and an admission, and the same changes sent with `implement` took one
        // answer. So for an authoring operation the target is named when THIS session's record says a person opened
        // the works of the plugin the call writes in, and they still stand. Fail-closed like everything above.
        if (
            IntentAdmissibility::tier($operacion->effectCeiling()) !== IntentAdmissibility::NEVER
            && $this->workspace->hasOpenedWorks($operacion, $arguments)
        ) {
            return null;
        }

        // A confirmed claim names the target on replay. Privileged operations still need permission.
        // For the built-in installer, ask for both decisions together and check both on resume.
        foreach ($this->confirmedClaimArguments($operacion) as $claim) {
            if (($claim[$campo] ?? null) === trim($valor)) {
                return null;
            }
        }

        return $valor;
    }

    /**
     * El argumento que esta operación exige nombrado, leído SIN asumir que el contrato existe.
     *
     * Recibe `object` y no `Operation` a propósito: el análisis estático ve el paquete instalado
     * AQUÍ, donde `namedTarget` siempre existe, y con el tipo estrecho concluiría —con razón, desde
     * su vista— que la comprobación sobra. En runtime no sobra: este `src/` viaja con
     * `composer create-project` y convive con el vendor que su dueño tenga.
     */
    public function namedTarget(object $operacion): ?string
    {
        return ContratoInstalado::cadena($operacion, 'namedTarget');
    }

    /**
     * Whether the operation declares it CREATES its named target (greenhouse decisions/0187, D-05).
     *
     * Read defensively for the same reason {@see namedTarget()} is: this `src/` travels with
     * `composer create-project` and can run against a `milpa/command` vendor that predates the flag.
     * Absent property → `false`, which is the fail-closed answer this gate wants anyway: keep asking.
     */
    private function createsItsNamedTarget(object $operacion): bool
    {
        return property_exists($operacion, 'createsNamedTarget') && $operacion->createsNamedTarget === true;
    }

    /**
     * Whether the operation declares it AMENDS its named target (greenhouse decisions/0596).
     *
     * Read defensively, as {@see createsItsNamedTarget()} is: an absent property is `false`, and `false` keeps asking.
     */
    private function amendsItsNamedTarget(object $operacion): bool
    {
        return property_exists($operacion, 'amendsNamedTarget') && $operacion->amendsNamedTarget === true;
    }

    /**
     * Whether this session carries a confirmed intent claim admissible for THIS exact call.
     *
     * The same fact-read the intent-contract cycle performs in {@see self::unconfirmedTarget()}:
     * the decision inherits `reason` and `why` from the question, so the claim is compared as code
     * and JSON — never the question's prose. A claim answered «no» never admits; a claim for another
     * operation never admits; a claim from another session cannot even appear, because these
     * decisions are THIS session's stream. Whether an exact claim is ENOUGH for this profile is
     * {@see IntentAdmissibility}'s table — and its unjudgeable answer is «ask».
     *
     * @param array<string, mixed> $arguments
     */
    public function admits(Operation $operacion, array $arguments, EffectProfile $techo): bool
    {
        foreach ($this->confirmedClaimArguments($operacion) as $confirmados) {
            if (IntentAdmissibility::admits($confirmados, $arguments, $techo)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the human confirmed EXACTLY this call — the strict start alone, no tier ruling.
     *
     * What the `high_tier_double_ceremony` signal observes (greenhouse decisions/0183): the
     * exactness is {@see IntentAdmissibility::exact()} itself, so the observation can never
     * disagree with the judgment about what «exact» means.
     *
     * @param array<string, mixed> $arguments
     */
    public function exact(Operation $operacion, array $arguments): bool
    {
        foreach ($this->confirmedClaimArguments($operacion) as $confirmados) {
            if (IntentAdmissibility::exact($confirmados, $arguments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every argument set this session holds a confirmed intent claim for, on THIS operation.
     *
     * The ONE fact-read behind both consumers above: the decision inherits `reason` and `why` from
     * the question, so the claim is read as code and JSON — never the question's prose. A claim
     * answered «no» never appears; a claim for another operation never appears; a claim from
     * another session cannot even appear, because these decisions are THIS session's stream.
     *
     * @return list<array<string, mixed>>
     */
    private function confirmedClaimArguments(Operation $operacion): array
    {
        $claims = [];
        foreach (ContratoInstalado::arreglo($this->session, 'decisions') as $decision) {
            if (($decision['reason'] ?? null) !== 'target_not_named') {
                continue;
            }
            $why = SessionGrants::affirmedFact($decision);
            if (($why['operation'] ?? null) !== $operacion->name) {
                continue;
            }
            if (!\is_array($why['arguments'] ?? null)) {
                continue;
            }
            $claims[] = $why['arguments'];
        }

        return $claims;
    }
}
