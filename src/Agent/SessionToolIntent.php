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

        $plural = $campo . 's';
        $allowsPlural = $deliveryTarget === null && self::acceptsPluralTarget($operacion, $campo, $plural);
        $valor = $arguments[$campo] ?? null;
        $hasSingle = \is_string($valor) && trim($valor) !== '';
        $pluralItems = $allowsPlural ? self::nonEmptyListItems($arguments[$plural] ?? null) : [];

        if (!$hasSingle && $pluralItems === []) {
            return null;
        }

        $standing = $this->petition . "\n" . (string) $this->session->goal;
        $claims = $this->confirmedClaimArguments($operacion);

        if ($hasSingle && $pluralItems === []) {
            return $this->isTargetConfirmed($operacion, $arguments, $campo, $plural, $allowsPlural, $valor, trim($valor), $deliveryTarget, $standing, $claims)
                ? null
                : $valor;
        }

        $unconfirmed = [];
        if ($hasSingle && !$this->isTargetConfirmed($operacion, $arguments, $campo, $plural, $allowsPlural, $valor, trim($valor), $deliveryTarget, $standing, $claims)) {
            $unconfirmed[] = trim($valor);
        }
        foreach ($pluralItems as $item) {
            if (!$this->isTargetConfirmed($operacion, $arguments, $campo, $plural, $allowsPlural, $item, $item, $deliveryTarget, $standing, $claims)) {
                $unconfirmed[] = $item;
            }
        }

        $unconfirmed = array_values(array_unique($unconfirmed));

        return $unconfirmed === [] ? null : implode(', ', $unconfirmed);
    }

    /**
     * Whether `$operacion` declares `$plural` as an array alternative while singular `$campo` is optional.
     * Fails closed (`false`) when no schema is declared, `$plural` is not an array property, or `$campo` is required.
     */
    private static function acceptsPluralTarget(Operation $operacion, string $campo, string $plural): bool
    {
        $schema = $operacion->inputSchema;
        if ($schema === null) {
            return false;
        }
        $properties = $schema['properties'] ?? null;
        if (!\is_array($properties) || !\is_array($properties[$plural] ?? null)) {
            return false;
        }
        if (($properties[$plural]['type'] ?? null) !== 'array') {
            return false;
        }
        $required = \is_array($schema['required'] ?? null) ? $schema['required'] : [];

        return !\in_array($campo, $required, true);
    }

    /**
     * Checks whether a single target value is already named or confirmed by delivery target,
     * operation contract, standing ask, session ownership, opened works, or a confirmed claim.
     *
     * @param array<string, mixed>       $arguments
     * @param list<array<string, mixed>> $claims
     */
    private function isTargetConfirmed(
        Operation $operacion,
        array $arguments,
        string $campo,
        string $plural,
        bool $allowsPlural,
        string $rawValue,
        string $trimmedValue,
        ?string $deliveryTarget,
        string $standing,
        array $claims,
    ): bool {
        // The structured target is exact, unlike the legacy free-text petition comparison.
        // Returning here resolves only intent; the caller still applies policy and scopes.
        if ($deliveryTarget !== null && $rawValue === $deliveryTarget) {
            return true;
        }

        $nonGrave = IntentAdmissibility::tier($operacion->effectCeiling()) !== IntentAdmissibility::NEVER;

        // D-05 (greenhouse decisions/0187): the intent contract asks about the TARGET unless BOTH
        // (a) the call is non-grave AND (b) the operation CREATES its named target.
        // Gravity gates it too: the admissibility table (decisions/0184) marks privileged authority,
        // egress and destructive/unknown reversibility NEVER, and those keep asking regardless of the
        // flag. Judged by the DECLARED ceiling — a descent only lowers, so this never asks LESS for a
        // grave op.
        if ($nonGrave && $this->createsItsNamedTarget($operacion)) {
            return true;
        }

        // A RESUME IS NOT A NEW PETITION (greenhouse decisions/0009). The target is compared
        // against the STANDING ask: this run's prompt AND the session's goal. Still mechanical,
        // still no model in the circuit; a target named in neither keeps pausing — ADR-0044 lives.
        if (TargetNameMatcher::matches($standing, $trimmedValue)) {
            return true;
        }

        // WHAT THE SESSION ITSELF BROUGHT INTO THE HOUSE IS NOT A TARGET SOMEONE SELECTED (greenhouse decisions/0596).
        // Fail-closed: an operation that does not declare it, a grave one whatever it declares, or a
        // record that does not say, falls through to the question.
        if ($nonGrave && $this->amendsItsNamedTarget($operacion) && $this->workspace->ownsNamedSource($operacion, $arguments, $trimmedValue)) {
            return true;
        }

        // WHAT A PERSON OPENED KNOWINGLY, BY ITS NAME AND FOR THIS SESSION, IS NAMED FOR THIS SESSION
        // (greenhouse decisions/0602). Fail-closed like everything above.
        if ($nonGrave && $this->workspace->hasOpenedWorks($operacion, $arguments)) {
            return true;
        }

        // A confirmed claim names the target on replay (singular, or plural when the operation schema accepts plural).
        // Privileged operations still need permission. Adding an unconfirmed item to a confirmed batch stays unconfirmed.
        foreach ($claims as $claim) {
            if (\is_string($claim[$campo] ?? null) && trim($claim[$campo]) === $trimmedValue) {
                return true;
            }
            if ($allowsPlural && \in_array($trimmedValue, self::nonEmptyListItems($claim[$plural] ?? null), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts trimmed non-empty string items from a list argument, or `[]` when absent/malformed.
     *
     * @return list<string>
     */
    private static function nonEmptyListItems(mixed $raw): array
    {
        if (!\is_array($raw) || !array_is_list($raw) || $raw === []) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (\is_string($entry) && trim($entry) !== '') {
                $items[] = trim($entry);
            }
        }

        return $items;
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
