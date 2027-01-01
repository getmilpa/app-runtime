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

use Milpa\ToolRuntime\ToolResult;
use Milpa\Agent\EffectObservation;
use Milpa\Agent\SessionEvent;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Config\SecretArguments;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;

/**
 * Keeps a receipt for each synchronous invocation and records the outcome and its compensating operation.
 *
 * @internal
 */
final class SessionToolReceipts
{
    /** @var array<int, array{tool: string, arguments: array<string, mixed>, recorded: bool, planned: bool, confirmation: ?ConsentGrant}> actual synchronous bridge attempts */
    private array $receiptAttempts = [];
    private int $nextReceiptAttempt = 0;

    public function __construct(
        private readonly SessionStore $sessions,
        private readonly Session $session,
        private readonly ?string $houseRoot = null,
        private readonly ?PrerequisiteGate $compuertaPrevia = null,
        private readonly ?SterileLoopGuard $vigiaDeBucle = null,
        private readonly ?TrialRouter $trialRouter = null,
    ) {
    }

    /** Identify an actual invocation, including repeated identical calls, without changing a recorder protocol.
     * @param array<string, mixed> $arguments
     * @param ?ConsentGrant        $confirmation the bridge's matching grant on its registry token retry only
     */
    public function beginCallReceipt(string $tool, array $arguments, bool $planned = false, ?ConsentGrant $confirmation = null): int
    {
        $id = ++$this->nextReceiptAttempt;
        $this->receiptAttempts[$id] = ['tool' => $tool, 'arguments' => $arguments, 'recorded' => false, 'planned' => $planned, 'confirmation' => $confirmation];

        return $id;
    }

    /** End the invocation even when a refusal or an exception leaves the bridge. */
    public function finishCallReceipt(int $id): void
    {
        unset($this->receiptAttempts[$id]);
    }

    /** Preserve a failure the gate returned before the normal recorder, without feeding loop or authority state. */
    public function recordUnrecordedFailure(int $id, string $reason): void
    {
        $attempt = $this->receiptAttempts[$id] ?? null;
        if ($attempt === null || $attempt['recorded']) {
            return;
        }
        try {
            [$arguments, $kept] = $this->withoutSecrets($attempt['tool'], $attempt['arguments'], $reason);
            $this->sessions->recordToolCall($this->session->id, $attempt['tool'], $arguments, $kept, false, false, mb_strlen($kept));
            $this->receiptAttempts[$id]['recorded'] = true;
        } catch (\Throwable) {
            // An observation must not replace the original refusal or claim that it was persisted.
        }
    }

    /**
     * Only the innermost bridge invocation can identify a registry confirmation retry.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function argumentsForJudgment(Operation $operation, string $tool, array $arguments): array
    {
        return CapabilityConsent::forJudgment($operation, $tool, $arguments, end($this->receiptAttempts));
    }

    /** @param array<string, mixed> $arguments */
    private function matchingAttempt(string $tool, array $arguments): ?int
    {
        foreach (array_reverse(array_keys($this->receiptAttempts)) as $id) {
            $attempt = $this->receiptAttempts[$id];
            if ($attempt['tool'] === $tool && $attempt['arguments'] === $arguments) {
                return $id;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $arguments */
    private function callReceiptRecorded(string $tool, array $arguments): void
    {
        $id = $this->matchingAttempt($tool, $arguments);
        if ($id !== null) {
            $this->receiptAttempts[$id]['recorded'] = true;
        }
    }

    /**
     * A call as the log keeps it: without the secrets of the house, and without the credential it was handed to declare,
     * which the house does not hold yet — or never will ({@see SecretArguments}).
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{0: array<string, mixed>, 1: string} its arguments, and what was answered
     */
    private function withoutSecrets(string $tool, array $arguments, string $said): array
    {
        $handed = SecretArguments::of($tool, $arguments);

        return [
            (array) SecretRedaction::inResult(SecretArguments::masked($tool, $arguments), $this->houseRoot, $handed),
            SecretRedaction::inText($said, $this->houseRoot, $handed),
        ];
    }

    /**
     * A CALL TO SOMETHING THE SESSION WAS NOT OFFERED IS KEPT (greenhouse decisions/0601; decided by Rod on
     * 2026-10-08). The loop answered it by itself and nothing reached this gate: no question was asked and nothing
     * ran. What is written is a refused call — the name that was called, its arguments, and why it was not on the
     * offer — so the session's log says the session tried.
     *
     * It is NOT counted as a call that was made: the loop guard is not told (an attempt that was turned away is no
     * failure of that call, and must not be held against it the day it is offered), nothing is asked of the trial
     * layer, and it is no mutation. The house's secrets are taken out of what is kept, as from any call.
     *
     * @param array<string, mixed> $arguments
     * @param string               $because   why it was not on the offer: `scope`, `withdrawn`, `precondition` or `unknown`
     */
    public function notOffered(string $tool, array $arguments, string $because, string $reason): void
    {
        $said = (string) json_encode(['ok' => false, 'not_offered' => true, 'because' => $because, 'error' => $reason], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        [$keptArguments, $kept] = $this->withoutSecrets($tool, $arguments, $said);
        $this->sessions->recordToolCall(
            $this->session->id,
            $tool,
            $keptArguments,
            $kept,
            false,
            false,
            mb_strlen($kept),
        );
        $this->callReceiptRecorded($tool, $arguments);
    }

    /**
     * Record a result against the live catalogue, looking up the approved digest only for a successful promotion.
     * A plan validates the contract without running a handler. A stall refusal leaves the loop guard untouched.
     *
     * @param array<string, mixed>         $arguments
     * @param callable(string): ?Operation $operationFor
     * @param callable(string): ?string    $approvedPromotion
     */
    public function recorded(
        string $tool,
        array $arguments,
        string $result,
        bool $ok,
        callable $operationFor,
        callable $approvedPromotion,
        bool $refusingForAStall = false,
        bool $mutated = true,
    ): void {
        $id = $this->matchingAttempt($tool, $arguments);
        if ($id !== null && $this->receiptAttempts[$id]['planned']) {
            // Planning validates a contract but runs no handler: no prerequisite, loop, trial, inverse or effect.
            if (!$this->esContabilidad($tool)) {
                [$safeArguments, $kept] = $this->withoutSecrets($tool, $arguments, $result);
                $this->sessions->recordToolCall($this->session->id, $tool, $safeArguments, $kept, $ok, false, mb_strlen($kept));
            }
            $this->callReceiptRecorded($tool, $arguments);
            return;
        }
        // La contabilidad NO se apunta como llamada. Su efecto ya está en el stream con su propio
        // evento —`plan_set`, `todo_changed`— y el reductor lo devuelve como estado, que es como llega
        // a la ventana. Registrarla además como turno diría lo mismo dos veces y le cobraría a la
        // ventana el doble justo en las sesiones largas, donde el espacio es lo que escasea.
        // LA COMPUERTA DE ORDEN SE ENTERA PRIMERO, antes del corte de abajo. Lo obligado casi siempre
        // es contabilidad, y si aprendiera después del `return` no vería nunca que se cumplió: la mesa
        // quedaría cerrada para siempre por el mismo hecho que venía a abrirla.
        $this->compuertaPrevia?->anota($tool, \Milpa\Agent\PrerequisiteCompletion::of([
            'ok' => $ok,
            'result' => $result,
            'awaitingConfirmation' => ToolResult::asksForConfirmation($result),
        ]));

        if ($this->esContabilidad($tool)) {
            return;
        }

        // SI LA LLAMADA MUTABA, lo sabe esta compuerta: tiene la operación delante. El stream no lo
        // guardaba, así que no distinguía mirar de mover — y sin esa distinción no se puede verificar
        // nada sobre las mutaciones, porque como mutaciones son invisibles.
        $operacion = $operationFor($tool);

        // El vigía ve TODO lo que se ejecutó, incluidas las llamadas de operaciones que esta app no
        // declara: un bucle estéril sobre una herramienta externa gasta el mismo presupuesto.
        $inputWitness = $this->trialRouter?->takeInputCall($this->session->id, $tool, $arguments);
        // A read refused because the session is stalled was told «not now»: the session keeps the refusal, and the
        // loop guard does not hold it against the call (greenhouse decisions/0601).
        if (!$refusingForAStall) {
            $workspaceMutated = $mutated
                && !ToolResult::asksForConfirmation($result)
                && ($operacion === null || $operacion->mutating)
                && SterileLoopGuard::mutatesWorkspace($tool, $arguments);
            $this->vigiaDeBucle?->anota($tool, $arguments, $result, $ok, $inputWitness, $workspaceMutated);
        }
        if ($operacion?->name === 'sandbox:promote' && $ok) {
            $this->recordPromotion($arguments, $result, $approvedPromotion);
        }
        $this->recordResult($operacion, $tool, $arguments, $result, $ok, $mutated);
    }

    /**
     * The trial is already gone by the time this event is stored. Use the digest approved by the gate.
     *
     * @param array<string, mixed>      $arguments
     * @param callable(string): ?string $approvedPromotion
     */
    private function recordPromotion(array $arguments, string $result, callable $approvedPromotion): void
    {
        $workspace = $arguments['workspace'] ?? null;
        if (!\is_string($workspace) || $workspace === '') {
            return;
        }
        $decoded = json_decode($result, true);
        if (!\is_array($decoded) || !\is_array($decoded['promoted'] ?? null) || ($decoded['ok'] ?? null) === false) {
            return;
        }

        $this->sessions->recordTrialPromotion($this->session->id, [
            'workspace' => $workspace,
            'paths' => array_values($decoded['promoted']),
            'diff_digest' => $approvedPromotion($workspace),
            'by' => 'agent',
        ]);
    }

    /** @param array<string, mixed> $arguments */
    private function recordResult(?Operation $operacion, string $tool, array $arguments, string $result, bool $ok, bool $mutated = true): void
    {
        // EL LOG GUARDA LO QUE LA HERRAMIENTA CONTESTÓ. El recorte vive en `Session::window()`,
        // que es el único consumidor con escasez de espacio.
        //
        // Aquí se cortaba antes, y así un solo `mb_substr` le servía a dos consumidores con
        // necesidades opuestas: la ventana lo quiere corto porque el contexto es lo que se acaba en
        // una sesión larga, y una superficie lo quiere entero para ARMAR la vista del dato. La
        // ventana obtenía lo suyo y la superficie pagaba la cuenta — medido sobre ganado:
        // `capabilities` contestó 2004 caracteres, el log guardó 600, el valor dejó de parsear y el
        // humano no vio tabla ninguna, en la misma sesión donde una llamada más chica sí la tuvo
        // (greenhouse evidence/0203).
        //
        // `resultChars` se sigue mandando: hoy iguala el largo guardado, y ese es el punto. Es el
        // mecanismo que declararía cualquier tope futuro —uno de disco, que es otra escasez y otro
        // tope— y no se quita porque haya dejado de tener algo que confesar (evidence/0202).
        //
        // …MINUS THE HOUSE'S SECRETS (greenhouse decisions/0589). The ledger is what a later leg re-voices, what a
        // surface paints and what `agent:result` hands back: a secret kept here travels from here. Measured on
        // published 0.211.1 (evidence/1130): the model was sent `[secret]` and this log kept the key. The
        // observers above saw the call as it was; what is WRITTEN is the redacted answer, and its length.
        [$keptArguments, $kept] = $this->withoutSecrets($tool, $arguments, $result);
        // A PROMOTION ASKED FOR AGAIN CHANGED NOTHING (greenhouse decisions/0586). The house answers «already
        // promoted» — ok, and nothing written — to a promotion of a trial it has already applied. The operation
        // mutates; THIS call did not. Kept as a mutation it read as a change of the house to everyone who counts
        // them from the stream: measured in a house that applies its trials, the closure said «the house changed»
        // after its last observation and the session never closed verified. The call is still kept — the session
        // did ask — as one that changed nothing.
        $said = $operacion instanceof Operation && $operacion->name === 'sandbox:promote' ? json_decode($result, true) : null;
        $nadaCambio = \is_array($said) && ($said[\Milpa\AppRuntime\Operations\TrialOperations::ALREADY_PROMOTED] ?? null) === true;
        $seqDeLaLlamada = $this->sessions->recordToolCall(
            $this->session->id,
            $tool,
            $keptArguments,
            $kept,
            $ok,
            $mutated && $operacion instanceof Operation && $operacion->mutating && !$nadaCambio,
            mb_strlen($kept),
            // PEDIR NO ES HABER HECHO, y esta compuerta tiene la respuesta delante.
            //
            // Una petición de confirmación y una escritura consumada vuelven las dos con éxito, así
            // que sobre una operación que muta se graban idénticas: `ok` y `mutating`, y las dos
            // cosas son ciertas en ambas. Quien cuente mutaciones desde el stream contaba DOS donde
            // hubo UNA — la cuenta que gobierna el consentimiento (greenhouse evidence/0200).
            //
            // SE LE PREGUNTA AL PROTOCOLO, no se relee aquí. `requires_confirmation` es suyo, y un
            // segundo lector discrepa con el primero el día que cualquiera de los dos cambie
            // (evidence/0141). El predicado además distingue una petición de un PLAN, que lleva la
            // misma llave anidada para decir qué requeriría confirmarse sin estar pidiéndolo.
            $pidioConfirmacion = ToolResult::asksForConfirmation($result),
            $this->effectObservationSeq($tool, $arguments),
        );
        $this->callReceiptRecorded($tool, $arguments);

        // LA RECETA PARA DESHACER, dejada donde quien deshaga va a buscarla.
        //
        // greenhouse decisions/0222: la promesa de reversa pedía que la ida EMITA la invocación de su
        // inversa como hecho registrado, para que se tome del LEDGER y no de la declaración. Este es el
        // único punto de la ruta que tiene a la vez la operación resuelta y la llamada recién grabada.
        //
        // NO SE COPIA NADA: el hecho cita el `seq` del `tool_called` de arriba, que ya guarda los
        // argumentos crudos. Copiarlos aquí sería el segundo inventario de la misma verdad que
        // `arguments_digest` fue escrito para evitar.
        //
        // Y PEDIR NO ES HABER HECHO: se gatea por `asksForConfirmation`, no por `ok`, porque una
        // llamada que sólo pidió permiso vuelve con éxito y no deshizo nada — la misma distinción que
        // la línea de arriba ya tuvo que hacer (evidence/0200, 0210).
        $inversa = $operacion instanceof Operation && $ok && !$pidioConfirmacion
            ? $operacion->effects?->rollbackOperation()
            : null;
        if ($inversa !== null) {
            $this->sessions->recordCompensation($this->session->id, [
                'of' => (new OperationId($operacion->name))->canonical,
                'operation' => $inversa->canonical,
                'call_seq' => $seqDeLaLlamada,
            ]);
        }
    }

    /** Link only this execution's observation, never an earlier call or tool-supplied payload.
     * @param array<string, mixed> $arguments
     */
    private function effectObservationSeq(string $tool, array $arguments): ?int
    {
        foreach (array_reverse($this->sessions->stream($this->session->id)) as $event) {
            if ($event->type === SessionEvent::ToolCalled->value) {
                return null;
            }
            if ($event->type === SessionEvent::EffectObserved->value) {
                return ($event->payload['tool'] ?? null) === $tool
                    && ($event->payload['argumentsDigest'] ?? null) === EffectObservation::argumentsDigest($arguments)
                    ? $event->seq : 0;
            }
        }
        return null;
    }

    /** Si esta herramienta es la contabilidad de la propia sesión — plan y pendientes. */
    private function esContabilidad(string $tool): bool
    {
        foreach (SessionBookkeeping::names() as $nombre) {
            if (McpProjector::toolName($nombre) === $tool) {
                return true;
            }
        }

        return false;
    }
}
