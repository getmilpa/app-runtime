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
use Milpa\AppRuntime\Support\ContratoInstalado;
use Milpa\AppRuntime\Operations\SessionArgumentOperation;
use Milpa\AppRuntime\Operations\SessionResultOperation;
use Milpa\Agent\PolicyDecision;
use Milpa\Agent\Principal;
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\EffectObservation;
use Milpa\Agent\SessionEvent;
use Milpa\Agent\Session;
use Milpa\Agent\SessionPolicy;
use Milpa\Agent\SessionStore;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\AppRuntime\Policy\PolicyProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\AxisReduction;
use Milpa\Command\Effect\CallSubject;
use Milpa\Command\Effect\ContextFacts;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\ProfileComposition;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;
use Milpa\Console\Consent;
use Milpa\Console\McpProjector;
use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;

/**
 * Une la política de la sesión con el bucle del agente (P16.4/P16.5).
 *
 * ── POR QUÉ ESTE ADAPTADOR VIVE EN LA APP Y NO EN UN PAQUETE ────────────────────────────────────
 *
 * Porque es lo único que conoce a los dos lados. `milpa/agent` decide —y no sabe qué es un modelo ni
 * una herramienta— y `milpa/ai-gateway` corre el bucle —y no sabe qué es una sesión ni un permiso—.
 * Ponerlo en cualquiera de los dos los ataría, y lo que hoy son dos paquetes que se pueden usar por
 * separado pasarían a ser uno con dos nombres. La app es donde las decisiones concretas se toman.
 *
 * ── NEGAR ES APENDAR ────────────────────────────────────────────────────────────────────────────
 *
 * Cuando la política dice que hay que preguntar, esto NO devuelve nomás una negativa: apenda la
 * pregunta en la sesión. Esa es la diferencia entre un agente que se detiene y uno que se detiene y
 * te espera — la sesión queda no-corrible hasta que alguien conteste, y la pregunta sobrevive al
 * proceso igual que todo lo demás. Una negativa que sólo existiera en el texto de la respuesta se
 * perdería en cuanto cerraras la terminal.
 */
final class SessionToolGate implements ToolCallGate, ToolCallRecorder, ExecutionRecorder
{
    /**
     * The `progress_stalled` fact's literal type, read here by NAME so this gate never loads its emitter:
     * {@see SessionProgressProbe} implements ai-gateway's ProgressProbe, and the governed door (recipes,
     * sequences) must run without that package (greenhouse decisions/0225). The probe cites this constant,
     * so the fact keeps one name in one place.
     */
    public const PROGRESS_STALLED = 'session.progress_stalled';

    /** @var null|list<\Milpa\Command\Consent\ConsentGrant> the yeses the ledger holds, derived once */
    private ?array $recordedGrants = null;

    /**
     * The digest a person said yes to, per workspace this gate admitted a promotion of (greenhouse decisions/0628):
     * the promotion collapses its trial, so the record reads it from here.
     *
     * @var array<string, string>
     */
    private array $promotionDigests = [];

    /** Cause of the last synchronous refusal, cleared before every new judgment. */
    private ?string $recoveryRefusedTool = null;

    /** True only while this gate records a read it refused because the session is stalled: a «not now», not a failure. */
    private bool $refusingForAStall = false;

    /** The tool this gate just refused by READING the house: a fact the model lifts, not a frontier (decisions/0591). */
    private ?string $foreknownRefusedTool = null;

    /**
     * SUMMARY: The marker every UNJUDGEABLE refusal carries, so audit can tell «I cannot judge this»
     * apart from «I know this is forbidden» — both block the call, but they are NOT the same fact
     * (greenhouse decisions/0078, H-GATE-1).
     *
     * It is a stable string and not a new enum ON PURPOSE. {@see ToolCallGate::refuse()} is a RELEASED
     * interface (`milpa/tool-runtime` >= 0.13, greenhouse decisions/0225) whose contract is `?string`; widening it to carry a typed reason
     * would break every published implementer. The refusal reason is already the channel a refusal
     * travels on — down to {@see \Milpa\ToolRuntime\Gate\ToolCallRefused} — so the minimal honest
     * signal is a recognizable prefix inside that `?string`, not a second shape. A recorder or an
     * auditor recognises the state with `str_contains($reason, self::UNJUDGEABLE)`.
     */
    public const UNJUDGEABLE = 'UNJUDGEABLE';

    /** @var array<int, array{tool: string, arguments: array<string, mixed>, recorded: bool, planned: bool}> actual synchronous bridge attempts */
    private array $receiptAttempts = [];
    private int $nextReceiptAttempt = 0;

    /** Only the closed producer bound to this gate can request an append witness.
     * @param array<string, mixed> $arguments
     */
    public function appendWitnessFor(string $tool, array $arguments, object $owner): ?JournalAppendWitness
    {
        $operation = $this->operationFor($tool);

        return $operation instanceof SessionDebtWriteOperation && $operation->belongsTo($this->sessions, $this->session->id)
            ? $operation->witness($owner, $arguments) : null;
    }

    /** Identify an actual invocation, including repeated identical calls, without changing a recorder protocol.
     * @param array<string, mixed> $arguments
     */
    public function beginCallReceipt(string $tool, array $arguments, bool $planned = false): int
    {
        $id = ++$this->nextReceiptAttempt;
        $this->receiptAttempts[$id] = ['tool' => $tool, 'arguments' => $arguments, 'recorded' => false, 'planned' => $planned];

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
            $kept = \Milpa\AppRuntime\Config\SecretRedaction::inText($reason, $this->houseRoot);
            $arguments = \Milpa\AppRuntime\Config\SecretRedaction::inResult($attempt['arguments'], $this->houseRoot);
            $this->sessions->recordToolCall($this->session->id, $attempt['tool'], $arguments, $kept, false, false, mb_strlen($kept));
            $this->receiptAttempts[$id]['recorded'] = true;
        } catch (\Throwable) {
            // An observation must not replace the original refusal or claim that it was persisted.
        }
    }

    /** Mark only the innermost matching invocation; nested identical calls keep separate receipts.
     * @param array<string, mixed> $arguments
     */
    private function callReceiptRecorded(string $tool, array $arguments): void
    {
        foreach (array_reverse(array_keys($this->receiptAttempts)) as $id) {
            if ($this->receiptAttempts[$id]['tool'] === $tool && $this->receiptAttempts[$id]['arguments'] === $arguments) {
                $this->receiptAttempts[$id]['recorded'] = true;
                return;
            }
        }
    }

    /** Whether the current promotion question is raised by the house from prose (0473/0641), not a model call. */
    private bool $askingFromAnswer = false;

    /** The bridge's captured host mode, never a claim inside the tool's result.
     * @param array<string, mixed> $arguments
     */
    private function callWasPlanned(string $tool, array $arguments): bool
    {
        foreach (array_reverse(array_keys($this->receiptAttempts)) as $id) {
            $attempt = $this->receiptAttempts[$id];
            if ($attempt['tool'] === $tool && $attempt['arguments'] === $arguments) {
                return $attempt['planned'];
            }
        }

        return false;
    }

    /**
     * @param list<Operation>        $operations        las de esta app — de ahí salen `mutating` y
     *                                                  `requiresConfirmation`, que son declaraciones de la
     *                                                  operación y no algo que esta compuerta pueda opinar
     * @param list<ContractProducer> $contractProducers los productores internos cuyos contratos la
     *                                                  compuerta resuelve cuando la app no declara la operación
     */
    public function __construct(
        private readonly SessionStore $sessions,
        private readonly Session $session,
        private array $operations,
        private readonly SessionPolicy $policy = new SessionPolicy(),
        // Cuánto tiempo tiene un humano para contestar antes de que la sesión se declare muerta.
        // `null` es sin plazo, que es lo que había; la decide el host en `agent.permissionWindow`
        // porque es una política de producto y no una constante de este archivo.
        private readonly ?\DateInterval $permissionWindow = null,
        // LA PETICIÓN, tal cual la escribió el humano. Es contra esto que se verifica el contrato de
        // intención (ADR-0044): sin la petición no hay contra qué comparar un objetivo, y una cadena
        // vacía —lo que había— simplemente desactiva la verificación, que es el comportamiento de
        // toda sesión anterior a que esto existiera.
        private readonly string $petition = '',
        // EL VIGÍA DEL BUCLE ESTÉRIL (Q-P19-R), o `null` para correr como antes. Va aquí y no en su
        // propia compuerta porque esta clase ya es las dos mitades que hacen falta: juzga la llamada
        // ANTES (`refuse`) y ve su resultado DESPUÉS (`recorded`). Una compuerta aparte tendría que
        // reconstruir la segunda mitad, y serían dos verdades sobre lo mismo.
        private readonly ?SterileLoopGuard $vigiaDeBucle = null,
        // WHAT PRODUCES THE AXES THE COMPOSED CEILING NEEDS (greenhouse decisions/0058). Both are
        // optional and default to «this app declares none»: with neither, composition still applies
        // certified mutation descents (a rehearsal), and authority simply never descends — the gate
        // behaves exactly as it did before it learned to read the composed ceiling.
        private readonly ?PolicyProvider $policyProvider = null,
        private readonly ?SessionIdentity $identity = null,
        // LA COMPUERTA DE ORDEN (Q-P20-I), o `null` para correr como antes. Va aquí por lo mismo que
        // el vigía: esta clase ya es las dos mitades —juzga antes, ve el resultado después— y una
        // compuerta aparte tendría que reconstruir la segunda.
        private readonly ?PrerequisiteGate $compuertaPrevia = null,
        // THE ARROW (greenhouse evidence/0009), or `null` to run as before. Unlike the ordering
        // gate it never learns from `recorded()`: it adjudicates durable STATE on every call —
        // executing the rite does not open it; producing the state the rite was meant to
        // demonstrate does.
        private readonly ?TransitionGate $arrow = null,
        // THE ONE source that decides whether THIS call goes to trial (greenhouse decisions/0069). With
        // it, a confinable mutation composes down to Ephemeral and runs without a pause when it fits
        // the trial ceiling; without it, or without a sandbox, the gate behaves exactly as before.
        private readonly ?TrialRouter $trialRouter = null,
        // THE AUTHORIZED PRODUCERS of tools that reach the gate through the registry's `$extra` and
        // never through `Operations::all()` — the session's notebook and delegation (greenhouse
        // decisions/0078). The gate consults them to RESOLVE a tool's contract when the app declares
        // no Operation for it, and then judges THAT contract. Empty by default: with no producers the
        // gate resolves only app Operations, exactly as before — and a tool neither an Operation nor a
        // producer claims is the one genuinely unjudgeable thing, which fails closed.
        private readonly array $contractProducers = [],
        // THE DEBT-SIGNAL SEAM (greenhouse decisions/0183 primitive #5), or `null` to observe
        // nothing. An OBSERVATION channel only: it carries no authority, changes no decision this
        // gate makes, and with no seam every path behaves byte-identically — which is the A/B
        // falsifier its own suite pins.
        private readonly ?DebtSignal $debtSignals = null,
        // THE HOUSE ROOT, so the ledger keeps what a tool answered WITHOUT the house's secrets (greenhouse
        // decisions/0589). `null` when it is not known: the overlay cannot be read then, and the credentials of
        // the environment are kept out all the same.
        private readonly ?string $houseRoot = null,
        // THE HOUSE'S WORK LAYER (greenhouse decisions/0588), or `null` to judge as before. Work in the domain runs
        // in the house, not in a disposable copy, so what a trial bought — «this can be thrown away» — is asked
        // here of the house: a mode that does not pause carries on alone only with what the house can undo.
        private readonly ?HouseWork $houseWork = null,
    ) {
    }

    /**
     * El motivo por el que esta llamada no procede, o `null` si procede.
     *
     * @param array<string, mixed> $arguments
     *
     * @throws \InvalidArgumentException for a recorded draft-name mismatch against a known caller target
     */
    public function refuse(string $tool, array $arguments): ?string
    {
        $this->recoveryRefusedTool = null;
        $this->foreknownRefusedTool = null;
        $this->trialRouter?->beginInputCall($this->session->id, $tool, $arguments);
        // LA EXENCIÓN POR NOMBRE SE RETIRÓ AQUÍ, y lo que la sustituye es la regla.
        //
        // Decía —con razón— que pedir permiso para anotar un plan es pedir permiso para ser legible.
        // Pero lo decía por LISTA DE NOMBRES, y una compuerta que se abre así deja de ser una regla y
        // se vuelve un directorio: el siguiente que necesite lo mismo pide que lo agreguen, y mientras
        // dos mecanismos sostienen el mismo caso nadie sabe cuál lo está sosteniendo.
        //
        // Desde que `SessionBookkeeping` declara su `EffectProfile` (greenhouse evidence/0189), la
        // política decide por el TECHO y las deja pasar sola. Verificado por ejecución antes de
        // quitarla, con el control que separa las dos explicaciones posibles:
        //
        //   clasificadas   + sin exención → el pendiente aterriza
        //   SIN clasificar + sin exención → no aterriza      ← la exención SÍ era lo que las pasaba
        //
        // Sin ese segundo caso esto habría sido quitar algo que ya sobraba y llamarlo arreglo.

        // LA OBLIGACIÓN DE ORDEN VA ANTES QUE TODO LO DEMÁS, y por eso queda debajo de la
        // contabilidad y encima de la operación: lo obligado suele SER contabilidad —«planea antes de
        // empezar»— así que la línea de arriba tiene que dejarlo pasar siempre, o la obligación se
        // volvería imposible de cumplir y la mesa no abriría nunca.
        $falta = $this->compuertaPrevia?->motivoParaEsperar($tool);
        if ($falta !== null) {
            return $falta;
        }

        // THE ARROW COMES AFTER THE OBLIGATION AND BEFORE POLICY: it is a fact with a teaching,
        // not a question — there is nothing a human must decide about a transition durable state
        // has not earned yet. The refusal says what is missing, and with which name.
        $closed = $this->arrow?->reasonToWait($tool);
        if ($closed !== null) {
            return $closed;
        }

        // RESOLVE THE OPERATIONAL CONTRACT of this call: an app Operation, or — for a tool the app
        // does not declare but an authorized internal producer does — that producer's declared
        // contract (greenhouse decisions/0078). {@see self::operationFor()} walks that ladder.
        $operacion = $this->operationFor($tool);
        if ($operacion === null) {
            // FAIL CLOSED (H-GATE-1). No Operation and no producer states this call's effect, so it is
            // genuinely UNJUDGEABLE. The old code returned `null` here — ALLOW — on the theory that «not
            // my operation; the scope gate will judge it». That justification is FALSE in the governed
            // path: `ConsentBridge::callTool` builds the context with `ToolContext::cli()` = `scopes:
            // ['*']`, so no scope gate really judges it, and an unjudgeable call would run with NO judge
            // (masked at evidence/0314 only by the registry's accidental «Tool not found»). The gate is
            // the judge, and the judge cannot abstain.
            //
            // The criterion is JUDGEABILITY, never scopes. «I cannot judge this» is a DIFFERENT fact
            // from «I know this is forbidden» — {@see self::UNJUDGEABLE} marks it so audit can tell them
            // apart without widening the released `?string` contract. No pause: a call nobody can
            // characterise offers a human nothing to decide, and a pause answered «yes» would run it
            // unjudged — the hole this closes.
            return self::UNJUDGEABLE . ": «{$tool}» resolves to no Operation of this app and no producer"
                . ' states its effect. Registering an executable tool does not grant authority in the'
                . ' governed path; a judgeable contract does.';
        }

        if (($operacion instanceof SessionDebtReadOperation || $operacion instanceof SessionDebtWriteOperation)
            && !$operacion->belongsTo($this->sessions, $this->session->id)) {
            return self::UNJUDGEABLE . ': the journal reader belongs to another store or session.';
        }

        // THE SESSION'S OWN NOTEBOOK IS NOT WORLD-GATED — S2 by profile (greenhouse decisions/0028,
        // evidence/0189). A resolved contract whose declared effect touches only the session's own log
        // — no externality, no authority, subject Data — and demands no confirmation is self-legibility,
        // not a world mutation: gating it would ask permission to be legible, the one thing the
        // authority declared non-negotiable. This reads the CONTRACT (the `EffectProfile`), never a
        // name — it is what `SessionBookkeeping`'s profile always meant, finally wired now that the gate
        // resolves it. Only such a contract passes; delegation (`WriteAsUser`, `Executable`,
        // `requiresConfirmation`) is not self-log, so it is judged by the policy below.
        if ($this->esBitacoraPropia($operacion)) {
            return null;
        }

        // A MODEL'S CALL TO A MUTATION TYPED BY `permission` STAYS CLOSED HERE (greenhouse decisions/0544 §2, 0545).
        // MCP and a finite terminal caller judge that permission with the host's resolver, and the boundary admits
        // what that judge admits; the agent's tools are projected the same way. Rod opens the model's call in its own
        // slice, judged at this door — until then it is refused by the contract, whatever the session granted.
        if ($operacion->mutating && $operacion->permission !== null) {
            return "«{$tool}» is a mutation typed by the permission «{$operacion->permission}». A model's call to it stays"
                . " refused at the agent's door until its own slice (greenhouse decisions/0544); MCP and the terminal"
                . ' judge it. Nothing ran.';
        }

        // EL CONTRATO DE INTENCIÓN VA ANTES DE LA POLÍTICA, y ningún modo lo exime (ADR-0044).
        //
        // `auto` exime pedir PERMISO; no exime entender qué se pidió — igual que la firma. Por eso
        // esta verificación no pasa por `SessionPolicy`: la política juzga una intención concreta, y
        // lo que aquí se decide es si ya existe una. El orden también importa para `ask`: preguntar
        // «¿autorizas X sobre Y?» presupone que Y es el objetivo correcto, que es justo lo que está
        // en duda.
        //
        // La verificación es MECÁNICA a propósito — ¿el valor aparece en la petición, sin distinguir
        // mayúsculas? — sin ningún modelo en el circuito: el piso es la autoridad no-persuadible y
        // así se queda. Sus falsos positivos («apaga el plugin de hola» no nombra HelloPlugin)
        // producen una pregunta contestable, no un bloqueo, y su tasa es lo que Q-P19-M mide.
        // A prior caller expectation names a screen recipient, not a permission (0428/0748).
        // Read its native provenance on each continuation. This binding belongs only to the
        // draft contract: neither activation revision ids nor other operations inherit it.
        $deliveryTarget = null;
        if ($operacion->name === 'screen:draft' && $this->contratoDeclaradoPor($operacion) === 'name'
            && IntentAdmissibility::tier($operacion->effectCeiling()) !== IntentAdmissibility::NEVER) {
            try {
                $expected = DeliveryExpectation::read($this->sessions->stream($this->session->id), $this->session->id);
                $deliveryTarget = $expected['expected']['screen']['name'] ?? null;
            } catch (\InvalidArgumentException|\UnexpectedValueException|\JsonException $error) {
                return self::UNJUDGEABLE . ': Invalid durable delivery expectation. ' . $error->getMessage();
            }
        }
        // A PERSON'S YES IS NOT SPENT ON A CALL THE HOUSE ALREADY REFUSES (greenhouse decisions/0571). Rod's
        // second live run: the house asked him to confirm an `edit`, he said yes, and the approved call died on
        // a refusal no answer could change (evidence/1099). What the house can know by reading — never by
        // running — it says now, before the intent contract and the policy get to ask anyone anything.
        $foreknown = $this->foreknownRefusal($operacion, $arguments);
        if ($foreknown !== null) {
            // IT IS THE FAILED RESULT OF THIS CALL, AND IT GOES BACK TO THE MODEL (greenhouse decisions/0591). A
            // refusal ends the leg so the model does not walk around a gate a person was going to decide; here
            // nobody decides anything — it is a fact about the house, and one call lifts it. Measured with the real
            // resident (evidence/1127): it ended the leg in two runs of three, and neither the call nor the sentence
            // was in the ledger, so the next leg began without knowing why the last one had stopped.
            $this->recorded($tool, $arguments, $foreknown, false);
            $this->foreknownRefusedTool = $tool;

            return $foreknown;
        }
        // The same of work whose state is not a place for state (greenhouse decisions/0588, rule 3): it never
        // runs, so nobody is asked about it.
        $work = $operacion->mutating ? $this->houseWork?->planFor($operacion) : null;
        if ($work !== null && $work->refused !== null) {
            return $work->refused;
        }
        $duda = $this->intentUnderdetermined($operacion, $arguments, $deliveryTarget);
        if ($duda !== null && $deliveryTarget === null) {
            return $this->pause($duda);
        }

        // NO REPETIR LO QUE YA FALLÓ DOS VECES IGUAL (Q-P19-R). Va después del contrato de intención
        // y antes de la política: no es una cuestión de autoridad —nadie está pidiendo permiso para
        // nada— sino de no gastar el presupuesto en una llamada cuyo resultado ya se conoce.
        //
        // NO PAUSA LA SESIÓN. Devuelve el motivo sin apendar pregunta: aquí no hay nada que un humano
        // deba decidir, y detener la vuelta por esto sería cobrarle al humano un descuido del modelo.
        // El bucle del agente sigue —`optionRemoved` en la excepción que arma quien nos llama— y el
        // modelo recibe el hecho con el error adentro, que es con lo que puede corregir.
        // WHILE THE SESSION IS STALLED, THE STALL ANSWERS A READ FIRST (greenhouse decisions/0601). The offer no longer
        // changes when a session stalls, so a stalled session can ask for a read. This guard's refusal ends the leg;
        // the stall's goes back to the model, as «not offered» used to. A read the stall is about to refuse is left
        // to it, further down — and what it refuses is never counted here as a failure of the call.
        $bucle = $this->vigiaDeBucle?->motivoParaNoRepetir($tool, $arguments);
        if ($bucle !== null && !\in_array($tool, $this->recoveryHiddenTools([$tool]), true)) {
            return $bucle;
        }

        // A known caller target makes this an argument error, not an unanswered human choice
        // (greenhouse 0767). Explicit current/standing/confirmed intent already returned null
        // from intentUnderdetermined. Reject without rewriting or executing the proposal; the
        // normal tool-error channel lets the caller correct it. A corrected call still passes
        // every authority check. Record failure here: the registry is never reached, and the
        // receipt must neither count as progress nor escape the identical-failure guard above.
        if ($duda !== null) {
            $error = 'delivery_target_mismatch: screen:draft.name does not match the caller delivery target. '
                . json_encode(['expected' => $deliveryTarget, 'received' => $arguments['name']], \JSON_THROW_ON_ERROR)
                . '. No draft was created. Correct the name to match the declared target; a different '
                . 'delivery requires a caller decision, not an invented target.';
            $this->recorded($tool, $arguments, $error, false);
            throw new \InvalidArgumentException($error);
        }

        // THE GATE DECIDES BY THE COMPOSED CEILING OF THIS CALL, not by the declared flag
        // (greenhouse decisions/0058). A rehearsal whose certified descent drops mutation to None is
        // not a mutation, so the session does not pause for it — while the same operation without the
        // rehearsal still does. Composition can only LOWER a ceiling, never raise it, so this can
        // only ever ask LESS, and only when a producer authorised the descent — never by a flag.
        // THE COMPOSITION IS COMPUTED ONCE AND HANDED TO THE POLICY (greenhouse decisions/0067): the
        // policy is the single judge, so it receives the composed profile and compares it against a
        // grant's envelope itself — this gate never compares. `null` when the operation does not
        // mutate: there is nothing to compose and nothing a read needs admitting under.
        $composicion = $this->componer($operacion, $arguments);

        // PROGRESS RECOVERY PRESCRIBES, IT DOES NOT ONLY DIAGNOSE (greenhouse decisions/0187, D-03).
        //
        // The ProgressReceipt (0452) detected a stall and worded the forced choice, but the
        // orchestrator's enforcement let ANY tool call through as «acting» — including one more read.
        // A stall is exactly «I have read enough and produced nothing»; more exploration is the one
        // move that cannot help. So while a stall stands unanswered by progress, this refuses a
        // NON-mutating call — the read/inspect/speculate family — and names the moves that remain:
        // materialize, verify, close, ask a human, or declare house debt. It is a non-pausing
        // refusal (the teaching, like the arrow and the obligation above), never a question: nothing
        // here is a human's to decide. A mutating call can recover and proceeds to the normal policy;
        // only recorded semantic progress clears the stall. Bookkeeping (the plan, the todos) already
        // passed as self-log above, so narrowing the plan under recovery is never blocked.
        if (
            ($composicion === null || $composicion->effective->mutation === Mutation::None)
            && $this->recoveryState() === true
            && !$this->readsOwnRecordedCall($operacion, $arguments)
        ) {
            $error = 'Progress recovery: the last window produced no evidence, no artifact and closed no '
                . 'todo, so more reading is not on the table. Do one of these now: materialize an '
                . 'artifact, recover recorded bytes with a reader available in the current tool offer, run a verification, close a todo with its evidence, ask the human a '
                . 'decision, or declare framework debt — or, when every todo is closed with evidence, give '
                . 'your final answer. Recorded progress clears this.';
            // Only this cause can report a currently hidden recovery option. Earlier obligation,
            // intent and sterile-loop refusals retain their classification even for a hidden read.
            // The failed call consumes its allowance without executing or creating progress.
            if (in_array($tool, $this->recoveryHiddenTools([$tool]), true)) {
                $this->refusingForAStall = true;
                try {
                    $this->recorded($tool, $arguments, $error, false);
                } finally {
                    $this->refusingForAStall = false;
                }
                $this->recoveryRefusedTool = $tool;
            }

            return $error;
        }

        // A PROMOTION LANDS CODE A PERSON SAYS YES TO (greenhouse decisions/0628). Asked before the mode decides, so no
        // mode carries it on alone, and a yes recorded by name for this session admits no other trial: the yes names
        // the bytes it was shown.
        if ($operacion->name === 'sandbox:promote') {
            return $this->aPersonsYesCoversWhatThisPromotionLands($operacion, $arguments, $composicion);
        }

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

        return match ($decision) {
            // ALLOWED BY NAME IS NOT YET ALLOWED FOR THIS CALL (greenhouse decisions/0226): when the yes that
            // admits this call was recorded for OTHER arguments, the human is asked again — for these.
            PolicyDecision::Allow => $this->aRecordedYesCoversTheseArguments($operacion, $arguments)
                && ! $this->nobodyConsentedToWhatTheOtherDoorDemands($operacion, $arguments, $composicion)
                && ! $this->outboundMutationWaitsOnAPerson($operacion, $composicion)
                && ! $this->workWaitsOnAPerson($work, $operacion, $arguments)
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
            PolicyDecision::RequireSignature => $this->pause(
                $this->policy->signatureQuestion($operacion->name, $arguments),
            ),
        };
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
    private function foreknownRefusal(Operation $operacion, array $arguments): ?string
    {
        $root = $this->trialRouter?->root();
        if ($root === null) {
            return null;
        }
        $workspaceError = $this->trialRouter->workspaceError($operacion, $arguments, TrialRouter::targetPlugin($operacion, $arguments));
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
     * La pregunta que el contrato de intención exige hacer, o `null` si la intención alcanza.
     *
     * Tres salidas en `null`, y las tres son deliberadas: la operación no declara contrato (casi
     * todas), no hay petición contra qué comparar (sesiones viejas), o el argumento declarado no
     * viene en la llamada — eso lo rechaza la validación de schema con su propio error, y duplicar
     * ese juicio aquí sería el segundo comparador que esta casa ya pagó cuatro veces (Q-P17).
     *
     * La pregunta lleva la operación y los argumentos ADENTRO — es la primera aplicación de la
     * restricción que Q-P19-K dejó: toda aprobación necesita tanta evidencia como una negativa, y
     * quien conteste «sí» tiene que poder saber exactamente qué está autorizando.
     *
     * @param array<string, mixed> $arguments
     */
    private function intentUnderdetermined(Operation $operacion, array $arguments, ?string $deliveryTarget = null): ?\Milpa\Agent\PendingQuestion
    {
        // SE PREGUNTA SI EL CONTRATO EXISTE, no se asume. `namedTarget` nació en milpa/command 0.5 y
        // este `src/` viaja con `composer create-project`: puede convivir con un vendor que su dueño
        // no actualizó —lock viejo, update parcial que no resuelve— y ahí la propiedad no está.
        //
        // Encontrado en la máquina de Rod, y el daño fue desproporcionado: el warning de PHP se
        // escribe sobre la pantalla del TUI y la destruye, así que un desajuste de versiones se veía
        // como un stack trace encima de la conversación. Leer defensivamente cuesta una línea; el
        // pin declara la exigencia y esto la sobrevive cuando el pin no se cumplió todavía.
        $campo = $this->contratoDeclaradoPor($operacion);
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
        if (mb_stripos($standing, trim($valor)) !== false || self::namesItsShortName($standing, trim($valor))) {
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
            && $this->theSessionsRecordSaysWhereItCameFrom($operacion, $arguments, trim($valor))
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
            && $this->aPersonOpenedTheWorksThisCallWritesIn($operacion, $arguments)
        ) {
            return null;
        }

        // ── EL CICLO SE CIERRA: Pregunta → Nueva intención ──────────────────────────────────────
        //
        // Si el humano YA confirmó esta operación sobre este objetivo —contestó «sí» a la pregunta
        // que este mismo contrato produjo— el objetivo está nombrado: por el humano, en el stream,
        // con principal. Sin esto, la re-propuesta tras la respuesta volvería a pausar la misma
        // llamada (la petición sigue sin nombrar al objetivo), y una pregunta que contestarla no
        // destraba nada es teatro con acta.
        //
        // Se lee del hecho, no de la prosa: la decisión hereda `reason` y `why` de la pregunta, así
        // que «¿ya se confirmó plugins.disable sobre HelloPlugin?» se contesta comparando código y
        // JSON — nunca el texto de la pregunta, que se redacta y cambia.
        foreach (ContratoInstalado::arreglo($this->session, 'decisions') as $decision) {
            if (($decision['reason'] ?? null) !== 'target_not_named') {
                continue;
            }
            if (! AffirmativeAnswer::is((string) $decision['answer'])) {
                continue;
            }
            $why = json_decode(\is_string($decision['why'] ?? null) ? $decision['why'] : '', true);
            if (!\is_array($why) || ($why['operation'] ?? null) !== $operacion->name) {
                continue;
            }
            $confirmado = \is_array($why['arguments'] ?? null) ? ($why['arguments'][$campo] ?? null) : null;
            if ($confirmado === trim($valor)) {
                return null;
            }
        }

        $keptArguments = \Milpa\AppRuntime\Config\SecretRedaction::inResult($arguments, $this->houseRoot);

        return new \Milpa\Agent\PendingQuestion(
            id: 'intent-' . substr(sha1($operacion->name . '|' . $valor), 0, 12),
            question: "The request does not name «{$valor}». Confirm {$operacion->name} on «{$valor}»?" . $this->whatAYesDoes(),
            options: AffirmativeAnswer::OPTIONS,
            why: json_encode(
                ['operation' => $operacion->name, 'arguments' => \is_array($keptArguments) ? $keptArguments : $arguments],
                \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            ) ?: null,
            expiresAt: $this->vence()?->format(\DateTimeInterface::ATOM),
            reason: 'target_not_named',
        );
    }

    /**
     * El argumento que esta operación exige nombrado, leído SIN asumir que el contrato existe.
     *
     * Recibe `object` y no `Operation` a propósito: el análisis estático ve el paquete instalado
     * AQUÍ, donde `namedTarget` siempre existe, y con el tipo estrecho concluiría —con razón, desde
     * su vista— que la comprobación sobra. En runtime no sobra: este `src/` viaja con
     * `composer create-project` y convive con el vendor que su dueño tenga.
     */
    /**
     * Whether a detected stall stands unanswered by semantic progress (greenhouse decisions/0338).
     *
     * Recovery opens when {@see SessionProgressProbe} appends a `progress_stalled` fact and closes
     * when the same receipt that detected it can prove growth after it: a successful mutation,
     * recorded evidence, or a completed todo. Failed writes, pending confirmation and mere reads
     * cannot clear it. Reuse that receipt instead of maintaining a second progress predicate.
     * Read from the session's own stream by the fact's literal type (the reader reads
     * the fact, never the emitter's class), and silent on a store that cannot answer — a recovery it
     * cannot prove is one it does not impose.
     */
    private function recoveryState(): ?bool
    {
        try {
            $stream = $this->sessions->stream($this->session->id);
        } catch (\Throwable) {
            return null;
        }

        $stalled = 0;
        $last = 0;
        foreach ($stream as $event) {
            $last = max($last, $event->seq);
            if ($event->type === self::PROGRESS_STALLED) {
                $stalled = max($stalled, $event->seq);
            }
        }

        return $stalled > 0
            && ProgressReceipt::of($stream, $stalled, $last)->progress !== ProgressReceipt::ADVANCING;
    }

    /**
     * Observe the same state as admission, and identify only visible readers with the native contract.
     *
     * @param list<string> $offered
     *
     * @return array{active: bool|null, result_readers: list<string>, argument_readers: list<string>}
     */
    public function recoveryContext(array $offered): array
    {
        return [
            'active' => $this->recoveryState(),
            'result_readers' => array_values(array_filter($offered, fn (string $tool): bool =>
                $this->operationFor($tool) instanceof SessionResultOperation)),
            'argument_readers' => array_values(array_filter($offered, fn (string $tool): bool =>
                $this->operationFor($tool) instanceof SessionArgumentOperation)),
        ];
    }

    /**
     * Recovering a value already recorded here is continuity, not another producer invocation.
     * This only exempts the recovery restriction; all earlier and later checks still apply.
     * The producer validates its value metadata, immutable cursors and the transport budget.
     *
     * @param array<string, mixed> $arguments
     */
    private function readsOwnRecordedCall(Operation $operation, array $arguments): bool
    {
        if ($operation instanceof SessionDebtReadOperation) {
            // The closed producer captures both identities; a coinciding class or name is not enough.
            return $operation->belongsTo($this->sessions, $this->session->id);
        }
        if (!$this->isRecordedReader($operation) || ($arguments['session'] ?? null) !== $this->session->id
            || !\is_int($arguments['seq'] ?? null) || $arguments['seq'] < 1) {
            return false;
        }
        try {
            $selected = array_values(array_filter(
                $this->sessions->stream($this->session->id),
                static fn ($event): bool => $event->seq === $arguments['seq'],
            ));
        } catch (\Throwable) {
            return false;
        }

        return \count($selected) === 1 && $selected[0]->type === 'session.tool_called';
    }

    /**
     * Reads certainly unavailable under the current recovery state (greenhouse decisions/0340).
     *
     * This is a pure catalogue projection, not a speculative call to refuse(): that path may ask
     * a question or compose an argument-dependent rehearsal. A declared mutation stays offered;
     * its actual arguments can still lower it to a read, which execution continues to refuse.
     * Resolve producer contracts and self-log treatment through the same sources as admission.
     * Unknown contracts retain their existing execution refusal; this only projects recovery.
     *
     * @param list<string> $tools names currently in the registry
     *
     * @return list<string>
     */
    public function recoveryHiddenTools(array $tools): array
    {
        if ($this->recoveryState() !== true) {
            return [];
        }

        return array_values(array_filter($tools, function (string $tool): bool {
            $operation = $this->operationFor($tool);

            return $operation !== null && ! $operation->mutating && ! $this->esBitacoraPropia($operation)
                && !$this->isRecordedReader($operation);
        }));
    }

    /** Classification for the bridge immediately after this gate refused the same call. */
    public function recoveryRefusalWasHidden(string $tool): bool
    {
        return $this->recoveryRefusedTool === $tool;
    }

    /**
     * Whether the refusal this gate just gave for the tool is one it read from the house (greenhouse
     * decisions/0591): nobody was asked and nobody decides, so the reason returns to the model like a failed call.
     */
    public function refusalWasForeknown(string $tool): bool
    {
        return $this->foreknownRefusedTool === $tool;
    }

    /** A declared reader contract, never an exemption based on a coinciding tool name. */
    private function isRecordedReader(Operation $operation): bool
    {
        return $operation instanceof SessionResultOperation || $operation instanceof SessionArgumentOperation
            || $operation instanceof SessionDebtReadOperation;
    }

    /**
     * Whether the standing ask names a qualified class by its short name (greenhouse decisions/0501).
     *
     * Nobody writes a namespace into a goal: «a plugin named Blog» is how a human names
     * `App\Plugins\Blog\Blog`, and `plugins.register` itself reduces a qualified value to that last
     * segment. So a value shaped like a qualified class name also counts as named when the ask names
     * its LAST segment as a whole identifier, ignoring case — the frontier's judge (decisions/0496 §3),
     * not a substring: this relaxation is new and shorter than the whole value, and as a substring
     * «blogging» would name `Blog`. Intermediate segments never name the class, and a bare value is
     * left to the whole-value comparison above. Named cost: the namespace is not compared, so «Blog»
     * names `Vendor\Other\Blog` too.
     */
    private static function namesItsShortName(string $standing, string $value): bool
    {
        if (preg_match('/\A\\\\?(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+([A-Za-z_][A-Za-z0-9_]*)\z/', $value, $match) !== 1) {
            return false;
        }

        return preg_match('/(?<![A-Za-z0-9_])' . preg_quote($match[1], '/') . '(?![A-Za-z0-9_])/iu', $standing) === 1;
    }

    private function contratoDeclaradoPor(object $operacion): ?string
    {
        return ContratoInstalado::cadena($operacion, 'namedTarget');
    }

    /**
     * Whether the operation declares it CREATES its named target (greenhouse decisions/0187, D-05).
     *
     * Read defensively for the same reason {@see contratoDeclaradoPor()} is: this `src/` travels with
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
     * Whether this session's own record says where the class a call names came from (greenhouse decisions/0596).
     *
     * Two ways, and either is enough: the session BROUGHT the class into the house and the house still holds what
     * the session left ({@see SessionBornFiles}); or the call REPAIRS a proposal of this session that the recorded
     * door binds ({@see RecordedEdit::repairsItsOwnProposal()}). With no house to read, or a DevTools that keeps its
     * lookup private, the record says nothing.
     *
     * @param array<string, mixed> $arguments
     */
    private function theSessionsRecordSaysWhereItCameFrom(Operation $operacion, array $arguments, string $class): bool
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
     * What a yes does, said in the question itself — where it is true (greenhouse decisions/0600).
     *
     * The house takes up the call a person said yes to ({@see AnsweredCall}): «the agent will run it» stopped being
     * what happens, so the question says who will. It is true of a session a SEAT runs — the one whose next leg the
     * house opens with the call. A session a person drives with their own key is not taken up, and neither is one
     * of a house this gate cannot read: there the question stays as it was. What asks for a signature never passes
     * here: it is not answered, it is signed.
     */
    private function whatAYesDoes(): string
    {
        if ($this->houseRoot === null) {
            return '';
        }

        return SeatFrontier::forRoot($this->houseRoot, $this->sessions)->seatOf($this->session->id) === null ? '' : ' If you say yes, the house runs it.';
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
    private function aPersonOpenedTheWorksThisCallWritesIn(Operation $operacion, array $arguments): bool
    {
        $root = $this->trialRouter?->root();
        $plugin = $arguments['plugin'] ?? null;
        if ($root === null || !\is_string($plugin) || !\in_array($operacion->name, PluginAuthoringPolicy::BUILD, true)) {
            return false;
        }

        return OpenedWorks::standFor($this->sessions->stream($this->session->id), $plugin, rtrim($root, '/'));
    }

    /** Cuándo vence la pregunta que se está por hacer, o `null` si el host no puso plazo. */
    private function vence(): ?\DateTimeImmutable
    {
        return $this->permissionWindow === null
            ? null
            : (new \DateTimeImmutable())->add($this->permissionWindow);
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
     */
    private function aRecordedYesCoversTheseArguments(Operation $operacion, array $arguments): bool
    {
        $requiresExactArguments = Consent::demanded($operacion)
            || ($operacion->mutating && self::crossesOutboundMutationPerimeter($operacion->effectCeiling()));
        if (! $requiresExactArguments || ! \in_array($operacion->name, $this->session->permissions, true)) {
            return true;
        }

        $recorded = false;
        // DERIVED ONCE PER GATE: the session is a readonly value and this gate never swaps it, so its decisions
        // cannot change under a live gate — the same one-time derivation the door hands the bridge.
        $this->recordedGrants ??= SessionGrants::of($this->session->decisions, $this->session->id, new \DateTimeImmutable(), $this->operations);
        foreach ($this->recordedGrants as $grant) {
            if (! $grant->operation->is($operacion->name)) {
                continue;
            }
            if ($grant->covers($operacion->name, $arguments)) {
                return true;
            }
            $recorded = true;
        }

        return ! $recorded;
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
     */
    private function workWaitsOnAPerson(?WorkPlan $work, Operation $operacion, array $arguments): bool
    {
        if ($work === null || $work->asks === null) {
            return false;
        }
        $this->recordedGrants ??= SessionGrants::of($this->session->decisions, $this->session->id, new \DateTimeImmutable(), $this->operations);
        foreach ($this->recordedGrants as $grant) {
            if ($grant->operation->is($operacion->name) && $grant->covers($operacion->name, $arguments)) {
                return false;
            }
        }

        return true;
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
        if ($this->aConfirmedIntentAdmits($operacion, $arguments, $techo)) {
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

        $pausa = $this->pause(
            $this->conElHechoAdentro(
                $this->policy->permissionQuestion($operacion->name, $arguments, $this->vence()),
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
                $this->cambiosDeUnaPromocion($operacion->name, $arguments),
                $because,
            ),
        );

        // THE DOUBLE CEREMONY, COUNTED WHERE IT HAPPENS (the plugins.register case of
        // evidence/0444): the human confirmed EXACTLY this call and the tier still rules NEVER, so
        // the perm: question above is deliberate policy — and deliberate policy is still friction
        // the Measuring Stick deserves to see. Observed AFTER the ask so the signal sits adjacent
        // to the question it counts; it prevents nothing and answers nothing.
        if (IntentAdmissibility::tier($techo) === IntentAdmissibility::NEVER
            && $this->anExactConfirmedClaimNames($operacion, $arguments)
        ) {
            $this->debtSignals?->emit(DebtSignal::HIGH_TIER_DOUBLE_CEREMONY, [
                'operation' => $operacion->name,
                'tier' => IntentAdmissibility::NEVER,
            ]);
        }

        return $pausa;
    }

    /**
     * Whether this session carries a confirmed intent claim admissible for THIS exact call.
     *
     * The same fact-read the intent-contract cycle performs in {@see self::intentUnderdetermined()}:
     * the decision inherits `reason` and `why` from the question, so the claim is compared as code
     * and JSON — never the question's prose. A claim answered «no» never admits; a claim for another
     * operation never admits; a claim from another session cannot even appear, because these
     * decisions are THIS session's stream. Whether an exact claim is ENOUGH for this profile is
     * {@see IntentAdmissibility}'s table — and its unjudgeable answer is «ask».
     *
     * @param array<string, mixed> $arguments
     */
    private function aConfirmedIntentAdmits(Operation $operacion, array $arguments, EffectProfile $techo): bool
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
    private function anExactConfirmedClaimNames(Operation $operacion, array $arguments): bool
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
            if (! AffirmativeAnswer::is((string) ($decision['answer'] ?? ''))) {
                continue;
            }
            $why = json_decode(\is_string($decision['why'] ?? null) ? $decision['why'] : '', true);
            if (!\is_array($why) || ($why['operation'] ?? null) !== $operacion->name) {
                continue;
            }
            if (!\is_array($why['arguments'] ?? null)) {
                continue;
            }
            $claims[] = $why['arguments'];
        }

        return $claims;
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
     * @param string               $because   why it was not on the offer: `scope`, `withdrawn` or `unknown`
     */
    public function notOffered(string $tool, array $arguments, string $because, string $reason): void
    {
        $said = (string) json_encode(['ok' => false, 'not_offered' => true, 'because' => $because, 'error' => $reason], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $kept = \Milpa\AppRuntime\Config\SecretRedaction::inText($said, $this->houseRoot);
        $keptArguments = \Milpa\AppRuntime\Config\SecretRedaction::inResult($arguments, $this->houseRoot);
        $this->sessions->recordToolCall(
            $this->session->id,
            $tool,
            \is_array($keptArguments) ? $keptArguments : $arguments,
            $kept,
            false,
            false,
            mb_strlen($kept),
        );
        $this->callReceiptRecorded($tool, $arguments);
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
     * Apunta en la sesión que esta herramienta corrió y qué contestó.
     *
     * La compuerta ve la intención y esto ve el desenlace; hacen falta las dos. Sin el desenlace,
     * retomar una sesión sería retomarla sabiendo qué se iba a intentar y no si funcionó — y el agente
     * repetiría el trabajo que su yo anterior ya hizo, o el que ya falló.
     *
     * El resultado se recorta: un `make` que devuelve tres rutas absolutas no aporta más al retomar
     * que su primera línea, y sí ocupa la ventana que la compactación acaba de liberar.
     *
     * @param array<string, mixed> $arguments
     */
    public function recorded(string $tool, array $arguments, string $result, bool $ok): void
    {
        if ($this->callWasPlanned($tool, $arguments)) {
            // Planning validates a contract but runs no handler: no prerequisite, loop, trial, inverse or effect.
            if (!$this->esContabilidad($tool)) {
                $kept = \Milpa\AppRuntime\Config\SecretRedaction::inText($result, $this->houseRoot);
                $safeArguments = \Milpa\AppRuntime\Config\SecretRedaction::inResult($arguments, $this->houseRoot);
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

        // El vigía ve TODO lo que se ejecutó, incluidas las llamadas de operaciones que esta app no
        // declara: un bucle estéril sobre una herramienta externa gasta el mismo presupuesto.
        $inputWitness = $this->trialRouter?->takeInputCall($this->session->id, $tool, $arguments);
        // A read refused because the session is stalled was told «not now»: the session keeps the refusal, and the
        // loop guard does not hold it against the call (greenhouse decisions/0601).
        if (!$this->refusingForAStall) {
            $this->vigiaDeBucle?->anota($tool, $arguments, $result, $ok, $inputWitness);
        }

        // SI LA LLAMADA MUTABA, lo sabe esta compuerta: tiene la operación delante. El stream no lo
        // guardaba, así que no distinguía mirar de mover — y sin esa distinción no se puede verificar
        // nada sobre las mutaciones, porque como mutaciones son invisibles.
        $operacion = $this->operationFor($tool);

        // THE GATE IS THE SOLE WRITER OF `trial_promoted` ON THE AGENT DOOR (greenhouse decisions/0640, A2).
        // It records in ITS OWN session, with `by: agent` and the approved digest, whether or not the call
        // carried `session`: the handler does not write when the call carries the gate's approval, and a
        // foreign `session` was refused before anything ran.
        if ($ok
            && $operacion instanceof Operation
            && $operacion->name === 'sandbox:promote'
            && \is_string($arguments['workspace'] ?? null)
            && $arguments['workspace'] !== ''
        ) {
            $decodificado = json_decode($result, true);
            $rutas = \is_array($decodificado) && \is_array($decodificado['promoted'] ?? null)
                ? array_values($decodificado['promoted'])
                : null;
            if ($rutas !== null && ($decodificado['ok'] ?? null) !== false) {
                $this->sessions->recordTrialPromotion($this->session->id, [
                    'workspace' => $arguments['workspace'],
                    'paths' => $rutas,
                    // The digest of the content a person said yes to (decisions/0628), so the record names the bytes,
                    // not the list of paths.
                    'diff_digest' => $this->promotionDigests[$arguments['workspace']] ?? null,
                    'by' => 'agent',
                ]);
            }
        }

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
        $kept = \Milpa\AppRuntime\Config\SecretRedaction::inText($result, $this->houseRoot);
        $keptArguments = \Milpa\AppRuntime\Config\SecretRedaction::inResult($arguments, $this->houseRoot);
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
            \is_array($keptArguments) ? $keptArguments : $arguments,
            $kept,
            $ok,
            $operacion instanceof Operation && $operacion->mutating && !$nadaCambio,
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

    /**
     * Writes down that an operation was materialised — a different question from the one above.
     *
     * {@see self::recorded()} is told about a CALL after it returned, and everything it receives
     * describes the call: what it was, what it got back, whether it failed. This one is told about a
     * FACT, and carries the two identities that fact needs to be auditable a year from now.
     *
     * This class only writes them; it neither observes the executor nor decides the authority. Both
     * arrive already established from the frame that was present when the effect happened, because a
     * gate that filled in an identity here would be filling it in AFTER the act — which is the defect
     * this event exists to remove (greenhouse decisions/0037).
     */
    public function executed(
        string $operation,
        ?Principal $executedBy,
        string $executorSource,
        ?array $authorizedBy,
        string $argumentsDigest,
        ?array $landed = null,
    ): void {
        // WHERE IT RAN AND WHAT IT LEFT rides the same fact (greenhouse decisions/0588), when the store keeps it.
        // An older store keeps the fact it always kept: the house never ran work in itself over one ({@see
        // HouseWork::canBeRecordedBy()}), so nothing is lost here.
        $this->sessions->recordExecution(
            $this->session->id,
            $operation,
            $executedBy,
            $executorSource,
            $authorizedBy,
            $argumentsDigest,
            ...($landed !== null && HouseWork::canBeRecordedBy($this->sessions) ? [$landed] : []),
        );
    }

    /** Apenda la pregunta —la sesión queda esperando— y devuelve lo que se le dice a quien preguntó. */
    /** Lo que un humano necesita leer de un hecho que trae más de lo que le importa. */
    private static function conQué(?string $why): string
    {
        $hecho = json_decode((string) $why, true);
        if (! \is_array($hecho) || ! \array_key_exists('arguments', $hecho)) {
            return (string) $why;
        }

        return json_encode($hecho['arguments'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)
            ?: (string) $why;
    }

    /**
     * La misma pregunta, con la operación y los argumentos guardados como dato — y, desde los sobres
     * (decisions/0067), el techo declarado y lo que esta llamada compuso.
     *
     * @param array<string, mixed>       $arguments
     * @param array<string, mixed>|null  $base      el techo DECLARADO de la operación (`EffectProfile::toArray()`)
     * @param array<string, mixed>|null  $composed  lo que ESTA llamada compuso, para apretar desde un hecho visto
     * @param array<string, string>|null $cambios   el diff que una promoción aplicaría (path => added|modified|deleted)
     * @param array<string, mixed>|null  $promotion lo que una promoción aterriza, para la persona (decisions/0628)
     */
    private function conElHechoAdentro(
        \Milpa\Agent\PendingQuestion $pregunta,
        string $operacion,
        array $arguments,
        ?array $base = null,
        ?array $composed = null,
        ?array $cambios = null,
        ?string $because = null,
        ?array $promotion = null,
    ): \Milpa\Agent\PendingQuestion {
        $keptArguments = \Milpa\AppRuntime\Config\SecretRedaction::inResult($arguments, $this->houseRoot);
        $hecho = ['operation' => $operacion, 'arguments' => \is_array($keptArguments) ? $keptArguments : $arguments];
        // What a promotion lands, beside the arguments like `cambios` (greenhouse decisions/0628): the digest the
        // yes is bound to, each changed file as the person reads it, and what the house recorded of the trial.
        if ($promotion !== null) {
            $hecho += $promotion;
        }
        if ($base !== null) {
            $hecho['base'] = $base;
        }
        if ($composed !== null) {
            $hecho['composed'] = $composed;
        }
        // The diff rides ALONGSIDE the arguments, never inside them: the grant reads `arguments`
        // (decisions/0031), so `cambios` is display for the human and cannot pollute what is granted.
        if ($cambios !== null && $cambios !== []) {
            $hecho['cambios'] = $cambios;
        }
        // Why the house asks about work a mode would have carried on with (greenhouse decisions/0588): beside
        // the arguments, for the person, never inside them.
        if ($because !== null) {
            $hecho['because'] = $because;
        }

        return new \Milpa\Agent\PendingQuestion(
            id: $pregunta->id,
            // …AND WHAT A YES DOES (greenhouse decisions/0600): the house runs the call, so the question says so.
            question: $pregunta->question . $this->whatAYesDoes(),
            // THIS GATE READS THE ANSWER, SO THIS GATE SAYS WHICH ONES IT OFFERS (greenhouse decisions/0518):
            // a permission question offers `yes`/`no` whatever milpa/agent release drafted it — agent ≤0.51.1
            // still drafts «sí» — so the wire does not depend on the order two packages are released in.
            options: $pregunta->reason === 'permission' ? AffirmativeAnswer::OPTIONS : $pregunta->options,
            why: json_encode($hecho, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: $pregunta->why,
            expiresAt: $pregunta->expiresAt,
            reason: $pregunta->reason,
        );
    }

    private function pause(\Milpa\Agent\PendingQuestion $pregunta): string
    {
        $redactedQuestion = \Milpa\AppRuntime\Config\SecretRedaction::inText($pregunta->question, $this->houseRoot);
        $redactedWhy = $pregunta->why !== null
            ? \Milpa\AppRuntime\Config\SecretRedaction::inText($pregunta->why, $this->houseRoot)
            : null;
        if ($redactedQuestion !== $pregunta->question || $redactedWhy !== $pregunta->why) {
            $pregunta = new \Milpa\Agent\PendingQuestion(
                id: $pregunta->id,
                question: $redactedQuestion,
                options: $pregunta->options,
                why: $redactedWhy,
                expiresAt: $pregunta->expiresAt,
                reason: $pregunta->reason,
            );
        }

        $this->sessions->ask($this->session->id, $pregunta);

        $linea = $pregunta->question;
        if ($pregunta->why !== null) {
            // LA PROYECCIÓN LEE EL ÁTOMO, no lo escupe. `why` guarda el hecho —operación y
            // argumentos— para que nadie tenga que reconstruirlo del texto; lo que el humano
            // necesita ver es CON QUÉ, no el sobre en el que viaja. Volcar el JSON entero convertía
            // una pregunta legible en un dump, que es la proyección comiéndose al átomo.
            $linea .= "\n  con: " . self::conQué($pregunta->why);
        }
        // AQUÍ NO SE DICE CÓMO CONTESTAR, y antes sí: la línea `contesta con: coa agent:answer …`
        // viajaba dentro del texto de la pausa, así que aparecía TAMBIÉN dentro del TUI — una
        // instrucción de shell en una superficie donde se contesta con Enter, mandando a la gente
        // fuera de la pantalla donde ya le estaban preguntando.
        //
        // La pregunta y sus opciones son del dominio; **cómo se contesta es de cada superficie**. La
        // CLI lo pone en su `hint`, que es el campo que existe para eso; el TUI pinta su widget.
        return $linea;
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

    /**
     * La operación detrás de un nombre de herramienta.
     *
     * La traducción la hace {@see McpProjector::toolName()} y no una regla escrita aquí: si un día
     * cambia cómo se nombran las herramientas, esta compuerta dejaría de encontrar sus operaciones y
     * las dejaría pasar TODAS en silencio. Preguntarle al proyector es lo que impide que una
     * convención duplicada se desincronice sin ruido.
     */
    /**
     * Does THIS call really change the world, once its ceiling is composed (greenhouse decisions/0058)?
     *
     * It STARTS from the declared flag and only ever LOWERS it: a declared read stays a read
     * (composition can only descend, never raise, so a read never becomes a mutation). An operation
     * with no EffectProfile carries the conservative maximum — Unknown on every axis — which does NOT
     * turn its honest `mutating: false` into a mutation, but does make it ASK once (GOV-05, greenhouse
     * decisions/0227): what is unclassified is not safe, and {@see self::refuse()} hands the policy the
     * same `Consent::demanded()` the other door projects. A declared mutation becomes a read only when a certified
     * rehearsal descends it to None. The certificate produces the observed axes; the app's policy and
     * the session's OWNER produce authority, but a mutation descent needs only a valid signed
     * certificate, so this works even before an owner exists.
     *
     * @param array<string, mixed> $arguments
     */
    private function componer(Operation $operacion, array $arguments): ?ProfileComposition
    {
        if (! $operacion->mutating) {
            return null;
        }

        // THE FOURTH PRODUCER (greenhouse decisions/0080): for a promotion, the workspace that owns the
        // diff attests what the change is made of, and composition may lower `subject` to it — so a
        // grant a human tightened to `subject ≤ configuration` can finally admit a configuration-only
        // promotion while a code diff still pauses. Null for everything that is not a promotion, and
        // for a promotion the workspace cannot vouch for: then the declared ceiling holds.
        $subject = new CallSubject(
            $operacion->name,
            $operacion->handlerDigest(),
            $this->policyProvider?->authorityPolicy(),
            $this->hechosDelDuenio(),
            $this->trialRouter?->planFor($operacion, $arguments)?->confinement,
            subjectAttestation: $this->trialRouter?->attestationFor($operacion, $arguments),
        );
        $composicion = $operacion->effectCeiling()->composeForCall($arguments, $subject);

        // WHEN THE COMPOSITION LOWERED THE CEILING, THE RECEIPT BECOMES A FACT (greenhouse
        // decisions/0059). Only when a descent actually reduced something: a call that changed no
        // axis is not a line worth keeping. The receipt is what the human audits later — why the
        // agent did not have to ask — read from the stream, cited, not reconstructed.
        if ($composicion->reductions !== []) {
            $this->sessions->recordCeilingComposition($this->session->id, [
                'operation' => $operacion->name,
                'reductions' => array_map(static fn (AxisReduction $r): array => [
                    'axis' => $r->axis,
                    'from' => $r->from,
                    'to' => $r->to,
                    'producer' => $r->producer,
                    'provenance' => $r->provenance,
                ], $composicion->reductions),
            ]);
        }

        return $composicion;
    }

    /**
     * The verified facts of the session's owner, admitted live — or null when it has no owner.
     *
     * greenhouse decisions/0056: what the session stores is the signed assertion, and the grade is
     * produced by re-verifying it here, each time. Without an owner there are no facts, and authority
     * does not descend — the gate behaves exactly as it did before this existed.
     */
    /**
     * The question a final answer put in prose, asked by the house (greenhouse decisions/0473).
     *
     * Measured on the resident: after a served trial it sometimes ends its turn asking «shall I promote
     * workspace w…?» in words — knowing, in the same sentence, that the call itself would pause for
     * consent. A note explaining that did not move the rate. The question already exists in the house, so
     * the house asks it: when the answer NAMES a trial that is still alive (neither promoted nor discarded)
     * and that this session saw in a result, the gate is asked exactly what the model described —
     * `sandbox_promote {workspace}` — and answers the way it always does. Nothing new decides: when the
     * gate would not pause (the session already granted it, or the mode does not ask) nothing happens,
     * and the house never promotes on its own.
     *
     * @return string|null the pause line when a question was raised
     */
    public function askWhatTheAnswerNames(string $answer): ?string
    {
        if ($this->trialRouter === null || ! preg_match_all('/\bw[0-9a-f]{12,20}\b/', $answer, $named)) {
            return null;
        }
        $session = $this->sessions->load($this->session->id);
        if ($session === null || $session->question !== null) {
            return null;
        }
        // DO NOT ASK FOR A TOOL THIS SESSION DOES NOT OFFER (greenhouse decisions/0641, A).
        // When the operator withdrew `sandbox_promote` (or the catalogue omits it), raising 0473
        // asks a person to answer a question whose yes cannot run and whose no discards the trial.
        if ($this->operationFor('sandbox_promote') === null
            || \in_array('sandbox_promote', $session->removedOptions, true)
            || \in_array('sandbox:promote', $session->removedOptions, true)
        ) {
            return null;
        }
        foreach (array_unique($named[0]) as $workspace) {
            if ($this->trialRouter->workspace($workspace) === null || ! self::sawInAResult($session, $workspace)) {
                continue;
            }

            // ASKED means the question is now pending — not merely that the gate said something. A gate
            // that cannot judge the promotion (no such operation here) answers with a refusal, and a
            // refusal is not a question the human can answer.
            $this->askingFromAnswer = true;
            try {
                $line = $this->refuse('sandbox_promote', ['workspace' => $workspace]);
            } finally {
                $this->askingFromAnswer = false;
            }

            return $this->sessions->load($this->session->id)?->question?->id === 'perm:sandbox:promote' ? $line : null;
        }

        return null;
    }

    /** Whether a tool result this session recorded names the workspace — a trial it produced or was shown. */
    private static function sawInAResult(Session $session, string $workspace): bool
    {
        foreach ($session->turns as $turn) {
            if ($turn['role'] === 'tool' && str_contains($turn['content'], $workspace)) {
                return true;
            }
        }

        return false;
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
    private function aPersonsYesCoversWhatThisPromotionLands(Operation $operacion, array $arguments, ?ProfileComposition $composicion): ?string
    {
        $workspace = $arguments['workspace'] ?? null;
        if (\is_string($workspace)) {
            // What a yes admitted before is not carried into this call: each call is admitted, or not, by what it
            // would land now.
            unset($this->promotionDigests[$workspace]);
        }
        // A FOREIGN SESSION ARGUMENT IS REFUSED BEFORE ANYTHING LANDS (greenhouse decisions/0640, A2): the
        // promotion belongs to the session whose person consented to it, never to another session named by
        // an agent's argument. Naming this gate's own session is accepted and recorded by the gate.
        if (\array_key_exists('session', $arguments) && $arguments['session'] !== null && $arguments['session'] !== '') {
            if (! \is_string($arguments['session']) || $arguments['session'] !== $this->session->id) {
                $named = \is_string($arguments['session']) ? $arguments['session'] : get_debug_type($arguments['session']);

                return "This promotion names session «{$named}», not this session «{$this->session->id}», so nothing was promoted. Omit `session` or name «{$this->session->id}».";
            }
        }
        $root = $this->trialRouter?->root() ?? $this->houseRoot;
        if (! \is_string($workspace) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $workspace) !== 1 || $root === null) {
            return 'This promotion names no trial the house can show a person, so it does not run. Promote a trial by the workspace its run returned.';
        }
        $trial = TrialWorkspace::open($root, $workspace);
        if ($trial === null) {
            // A trial already promoted is answered by the promotion itself, which writes nothing again (decisions/0586).
            return TrialWorkspace::promotedPaths($root, $workspace) !== null
                ? null
                : "There is no trial «{$workspace}» in this house, so there is nothing to promote.";
        }
        $digest = WhatAPromotionLands::digest($trial);
        if ($trial->diff() === []) {
            // Nothing to land, nothing to ask. The empty diff is what is admitted: if the trial gains a change before
            // the promotion copies it, the promotion sees another digest and refuses ({@see approvedPromotion()}).
            $this->promotionDigests[$workspace] = $digest;

            return null;
        }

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
                $this->promotionDigests[$workspace] = $digest;

                return null;
            }
        }

        $asked = $this->policy->permissionQuestion('sandbox:promote', $arguments, $this->vence());
        $files = \count($trial->diff());
        // ATTRIBUTION AND CONSEQUENCE OF NO (greenhouse decisions/0641, B + C): a question raised by
        // the house from prose says it is the house's, and every promotion question says that saying
        // no discards the trial (0071).
        $lead = $this->askingFromAnswer
            ? "The answer names trial «{$workspace}», which is not promoted"
            : "The agent wants to promote trial «{$workspace}» into the house";

        return $this->pause($this->conElHechoAdentro(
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
            $this->cambiosDeUnaPromocion('sandbox:promote', $arguments),
            'What it lands boots in the live house with the house\'s secrets, so a person says yes to these exact changes, in every mode.',
            [
                'digest' => $digest,
                'lands' => WhatAPromotionLands::forAPerson($trial, $this->houseRoot ?? $root),
                'judged' => WhatAPromotionLands::judged($this->sessions->stream($this->session->id), $workspace),
            ],
        ));
    }

    /**
     * The diff a promotion would apply, or `null` when this pause is not a promotion.
     *
     * Read live from the trial named in the arguments (greenhouse decisions/0069): the human sees
     * what enters at the moment of authorising it, and the house — not the model — puts it there.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, string>|null
     */
    private function cambiosDeUnaPromocion(string $operation, array $arguments): ?array
    {
        if ($operation !== 'sandbox:promote' || $this->trialRouter === null) {
            return null;
        }
        $workspace = $arguments['workspace'] ?? null;
        if (! \is_string($workspace) || $workspace === '') {
            return null;
        }

        $cambios = $this->trialRouter->diffForWorkspace($workspace);

        return $cambios === [] ? null : $cambios;
    }

    private function hechosDelDuenio(): ?ContextFacts
    {
        $asercion = $this->session->ownershipAssertion();
        if ($asercion === null || $this->identity === null) {
            return null;
        }

        return $this->identity->admit($asercion, $this->session->id);
    }

    /**
     * The app grew under this gate: a step switched a capability on and the catalogue has more operations now.
     *
     * The door hands the fresh fold in (greenhouse decisions/0226): a gate that kept judging against the
     * catalogue it was born with would call the operation it just made possible UNJUDGEABLE.
     *
     * @param list<Operation> $operations
     */
    public function sees(array $operations): void
    {
        $this->operations = $operations;
    }

    /**
     * The operational contract of a tool: an app Operation, else a producer-declared one.
     *
     * The name stays `operationFor` while its meaning widened (greenhouse decisions/0078): it no
     * longer «finds an app Operation», it RESOLVES THE CONTRACT this call is judged by. Step 1 is the
     * app's own catalogue. Step 2 asks each authorized producer — the notebook, delegation — for the
     * contract IT declares, so a tool that never reaches `Operations::all()` is still judged by what
     * its producer states rather than allowed by its name. Neither step matching is the one genuinely
     * unjudgeable case, and the caller fails closed on it.
     */
    private function operationFor(string $tool): ?Operation
    {
        foreach ($this->operations as $operacion) {
            if (McpProjector::toolName($operacion->name) === $tool) {
                return $operacion;
            }
        }

        foreach ($this->contractProducers as $productor) {
            $contrato = $productor->contractFor($tool);
            if ($contrato !== null) {
                return $contrato;
            }
        }

        return null;
    }

    /**
     * Does this contract touch only the session's own log — a self-legibility effect, not a world one?
     *
     * True when the declared profile has no externality, no authority, and subject Data, and the
     * operation asks for no confirmation: an append to the session's own bookkeeping (greenhouse
     * evidence/0189). It is read from the CONTRACT and not from a tool name, so any producer whose
     * profile is a benign self-log inherits the treatment and delegation — which carries `WriteAsUser`
     * and `requiresConfirmation` — never does. Read defensively, like the rest of this gate: this
     * `src/` travels with `composer create-project` and can meet a vendor whose `EffectProfile` predates
     * an axis; an unreadable one is simply «not a benign self-log», which is the safe answer.
     */
    private function esBitacoraPropia(Operation $operacion): bool
    {
        if ($operacion->requiresConfirmation) {
            return false;
        }

        $perfil = $operacion->effectCeiling();

        return $perfil->externality === Externality::None
            && $perfil->authority === Authority::None
            && $perfil->subject === Subject::Data;
    }
}
