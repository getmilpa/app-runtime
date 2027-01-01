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

use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\AiGateway\OptionTable;
use Milpa\Console\McpProjector;
use Milpa\AppRuntime\Auth\PresentedToken;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\ReadinessState;
use Milpa\Auth\AuthContext;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * The caller closing the round trip it was always responsible for.
 *
 * `ai-gateway` says so in its own README: when a tool result requires confirmation the loop stops and
 * returns that outcome, and «the caller (a chat handler, a CLI, a bot) is responsible for the
 * confirm/cancel round trip on the next user turn». Nobody ever wrote that caller. So a human would
 * grant consent through the governed path, the grant would be stored, and the next turn would print
 * «type CONFIRMAR» — a word no line of code receives. Typing it returned the same sentence forever
 * and the operation never ran (greenhouse evidence/0183).
 *
 * Two durable proofs of the same human intention already existed:
 *
 *   ConsentGrant    principal · operation · exact arguments
 *   confirm_token   operation · exact arguments · one-use · expiry
 *
 * They are NOT the same object and are not merged here. **A grant carries authority; a token carries
 * safe continuity of one concrete call.** One answers who authorised what; the other answers which
 * pending attempt may continue, and once. Asking a human for a second yes adds no authority — it
 * makes them repeat a decision the system already recorded with more precision than the tool needs
 * (greenhouse decisions/0031).
 *
 * So this class does not confirm on anybody's behalf. The human already confirmed; this carries that
 * decision to the mechanism that was waiting for exactly it.
 *
 * Four invariants hold here, and the fourth is the one that keeps the other three honest:
 *
 *   Exactness      a grant consumes a token only if it covers this operation AND these arguments
 *   Single use     a grant never makes a token reusable; the store still consumes it once
 *   Expiry         a live grant cannot revive a dead attempt — authority existed, the attempt did not
 *   Attribution    the chain principal → grant → token → call survives the run
 *
 * @internal to app-runtime — surfaces get the projection, never this
 */
final class ConsentBridge extends GatedToolCalls implements GovernedExecutor
{
    /** The model loop's option table, when a model is on the other side; `null` for a door a human opens. */
    private readonly ?OptionTable $table;

    /** @var list<ConsentGrant> */
    private array $grants;

    private string $channel;

    /** @var list<array{principal: ?string, operation: string, tool: string, arguments: array<string, mixed>, confirm_token: string, provenance: string, session: ?string}> */
    private array $chain = [];

    /** How the one line begins that a leg's prompt says of what it is not offered (greenhouse decisions/0601). */
    public const NOT_OFFERED = 'Not offered to this session, because whoever runs it holds no scope they declare: ';

    private ToolRegistry $catalogue;

    private ?ExecutionRecorder $executions;

    private ObservedExecutor $executor;

    private ?DebtSignal $debtSignals;

    /**
     * The session's own gate, which admits a promotion by its digest: the gate itself, or — when a second judge wraps
     * it — the recorder, which is that same gate before it was wrapped (the third independent review of greenhouse
     * decisions/0628, L-A).
     */
    private ?SessionToolGate $sessionGate;

    private ?ToolContext $installedContext = null;

    /** Preserve the caller context around a nested invocation and its temporary observation object. */
    public function setContext(ToolContext $context): void
    {
        $this->installedContext = $context;
        parent::setContext($context);
    }


    /**
     * @param list<ConsentGrant> $grants every yes this session has already collected — not the last
     *                                   one. Passing them one at a time overwrote the context and
     *                                   only the most recent survived, so with two authorisations one
     *                                   was lost in silence (tool-runtime v0.10.1).
     */
    public function __construct(
        ToolRegistry $registry,
        array $grants = [],
        private readonly ?ToolCallGate $gate = null,
        private readonly ?ToolCallRecorder $recorder = null,
        ?OptionTable $table = null,
        string $channel = 'cli',
        ?ExecutionRecorder $executions = null,
        ?ObservedExecutor $executor = null,
        // THE DEBT-SIGNAL SEAM (greenhouse decisions/0183 primitive #5), or `null` to observe
        // nothing. An OBSERVATION channel only: it carries no authority and reshapes nothing this
        // bridge carries — with the seam absent every path behaves byte-identically.
        ?DebtSignal $debtSignals = null,
        // THE IDENTITY THIS CALLER PRESENTED, or null when it presented none. Null keeps the wildcard
        // the default already carried — see the comment in callTool() and {@see PresentedToken}.
        private readonly ?AuthContext $identity = null,
        // THE APP MAY GROW MID-SEQUENCE (greenhouse decisions/0226): a step that switches a capability on adds
        // operations the registry and the gate were not born with. The door hands in what to do before a
        // call it does not know yet — re-fold the catalogue, project the new tools, tell the gate.
        private readonly ?\Closure $grown = null,
        // A request's explicit authority wins over the local token fallback, including empty scopes.
        private readonly ?ToolContext $authority = null,
        // THE HOUSE ROOT, so a tool result is stripped of the house's own secret VALUES before it becomes a
        // model-visible message (greenhouse decisions/0569). Null → no redaction (the bridge does not know the
        // house); the governed executor always resolves it. {@see SecretRedaction} says how a secret is known.
        private readonly ?string $root = null,
        // THE SEAT'S FRONTIER, ASKED ABOUT ONE CALL (greenhouse evidence/1113): the scope a person can grant for
        // a call this caller was just refused, or null. With it, a refusal only a person can lift ends the leg
        // at this door instead of going back to the model; without it, nothing changes.
        private readonly ?\Closure $waitsOnAPerson = null,
        // WHAT THE HOUSE SAW OF THE WORK CALL IT JUST RAN (greenhouse decisions/0588): where it ran, and what its
        // state was and is — asked of the layer that ran it, with the call, or null when there is none to ask.
        // The receipt never reads this out of a result: what a tool answers is data.
        private readonly ?\Closure $landed = null,
        // WHO BUILT A VERB MAY REHEARSE IT (greenhouse decisions/0605, R2): for a call this caller was just refused
        // and only a person can lift, what the house says AFTER the refusal when the session that makes it wrote
        // that verb — what the call answered in a rehearsal — or null: this session may not rehearse it, or the
        // house cannot. With an answer the leg goes on; the refusal itself is untouched. Null: nothing changes.
        private readonly ?\Closure $rehearses = null,
        // Only the agent's door opens onto a conversation. A finite sequence also uses this bridge.
        private readonly bool $chat = false,
        // WHAT COULD WORK IN THIS HOUSE WHEN THE LEG STARTED (greenhouse decisions/0674), by tool name. Read once, by
        // whoever opens the door, so the offer does not move while the leg runs. Null: nobody asked, nothing is hidden.
        private readonly ?HouseReadiness $readiness = null,
    ) {
        // THE DOOR DOES NOT NEED THE MODEL GATEWAY (greenhouse decisions/0225): gate, registry and recorder
        // are milpa/tool-runtime's. The option table is the model loop's own concern and stays optional —
        // resolved lazily, so without milpa/ai-gateway this class still declares and a recipe still runs.
        parent::__construct($registry, $gate, $recorder);
        $this->table = $table;
        $this->grants = $grants;
        $this->channel = $channel;
        $this->catalogue = $registry;
        $this->executions = $executions;
        // THE EXECUTOR IS RECEIVED, NEVER FETCHED. This class does not ask the environment who is
        // running: whoever composed it observed that once, when the run began, and handed it over.
        // Reading it here would move the observation closer to the write and further from the act,
        // and the whole point is that a durable fact does not change author according to who reads it.
        $this->executor = $executor ?? ObservedExecutor::unknown();
        $this->debtSignals = $debtSignals;
        $this->sessionGate = $gate instanceof SessionToolGate ? $gate : ($recorder instanceof SessionToolGate ? $recorder : null);
    }

    /**
     * Describe the tools currently offered to this caller, including the chat-specific input contract.
     *
     * @return list<array<string, mixed>>
     */
    public function getToolSummaries(): array
    {
        $tools = parent::getToolSummaries();
        $tools = $this->chat ? ChatProviderDeclaration::catalogue($tools) : $tools;
        // Keep tool order deterministic across hot-reloads and resumed legs so prompt/KV caches
        // never bust from registration-order drift (same ordering invariant as CatalogueView).
        usort($tools, static fn (array $a, array $b): int => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        return $tools;
    }

    /**
     * Run a tool, and — if it comes back asking for a confirmation the human already gave — continue
     * the attempt that was waiting for exactly that authority.
     *
     * Everything else travels untouched: a plain result, a refusal, a failure. A bridge that reshapes
     * what it carries is not a bridge.
     *
     * @param array<string, mixed> $args
     */
    public function callTool(string $name, array $args): mixed
    {
        // THE DOOR TRANSLATES, THE PRODUCER NEVER DOES. `GovernedSequenceRunner` drives this method
        // with an OPERATION name (colon form, e.g. `foundation:found`) — that is `SequenceStep`'s
        // own contract. But the registry this bridge resolves against only knows TOOL names, the
        // projection `McpProjector::toolName()` computes from an operation (greenhouse
        // evidence/0314): every char outside `[a-zA-Z0-9_-]` becomes `_`, so `foundation:found`
        // becomes `foundation_found`. Left untranslated, a colon-named operation resolved to
        // nothing — `Tool not found: foundation:found` — for every operation except the rare one
        // whose spelling already happens to match its own projection.
        //
        // Canonicalizing HERE, at the one governed door, is a no-op for a name already in tool
        // form: the projection only rewrites characters that do not belong to it, so a name with
        // none — every tool name the agent's `ask()` loop already calls with, because the catalogue
        // that loop reads is built from the SAME projection — comes back unchanged. Nothing past
        // this line ever sees the un-canonicalized spelling again.
        $name = McpProjector::toolName($name);
        if ($this->chat && ChatProviderDeclaration::refuses($name, $args)) {
            // A stale catalogue or an opening move can still submit the old shape. Keep one
            // refusal with no arguments, before a gate, receipt or token sees the input.
            $this->recorder?->recorded($name, [], ChatProviderDeclaration::REFUSAL, false);

            throw new ToolCallRefused(ChatProviderDeclaration::REFUSAL, optionRemoved: true);
        }

        // ONE SHAPE FOR EVERY DOOR (greenhouse decisions/0226): the ledger holds the call as JSON — the pause
        // fact, the paused sequence — and PHP's encoder erases a zero fraction (1.0 → 1). Every door that
        // compares this call against a recorded yes compares it in that shape, or a float the model writes
        // as 1.0 never matches and the human is asked forever.
        $encoded = json_encode($args, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if (\is_string($encoded)) {
            $decoded = json_decode($encoded, true);
            $args = \is_array($decoded) ? $decoded : $args;
        }

        $witnessOwner = new \stdClass();
        $appendWitness = $this->sessionGate?->appendWitnessFor($name, $args, $witnessOwner);
        $previousContext = $this->installedContext;
        try {
            return $this->callWithinContext($name, $args, $appendWitness, $witnessOwner);
        } finally {
            $appendWitness?->expire($witnessOwner);
            $this->setContext($previousContext ?? ToolContext::cli());
            $this->installedContext = $previousContext;
        }
    }

    /** The normal governed call, with an optional host-only observation scoped to this invocation.
     * @param array<string, mixed> $args
     */
    private function callWithinContext(string $name, array $args, ?JournalAppendWitness $appendWitness, object $witnessOwner): mixed
    {
        ($this->grown)?->__invoke($name);

        // THE SAME EXACTNESS, ONE LAYER EARLIER. `PolicyGate` decides on a `ConsentGrant` too, and it
        // compares that grant against `consent.arguments` — the arguments of the call being judged.
        // A context set once per run cannot carry those: they change with every call. Setting it here
        // is what lets the authority layer ask the same question this class asks, instead of asking a
        // weaker one and calling it agreement.
        //
        // Before this, `consent.arguments` was never populated at all, so a grant with no arguments
        // covered anything the operation name matched. That was not a rule with a hole — it was a
        // rule that had never been given anything to compare.
        // SE PARTE DEL CONTEXTO POR DEFECTO, Y ESO NO ES UN DETALLE — fue una regresión.
        //
        // Cuando nadie pone contexto, `ToolRegistry::call()` usa `ToolContext::cli()`, que otorga
        // `scopes: ['*']`. La primera versión de este puente construía uno DESDE CERO para poder
        // cargar el consentimiento, y con eso le quitaba en silencio TODOS los scopes a TODAS las
        // herramientas: `plugins_simulate`, `plugins_list` y sus hermanas empezaron a fallar con
        // «Missing required scope», publicado en v0.29.0 y vivo hasta v0.32.0.
        //
        // *Poner un contexto donde no había uno no es agregar información: es reemplazar un default
        // que sí decía algo.* Lo que este puente tiene que hacer es AÑADIR el consentimiento, no
        // redefinir quién llama.
        //
        // 🚨 Y LOS SCOPES AHORA SÍ PUEDEN SER DE ALGUIEN. El juez nunca faltó: `ToolRegistry::call()`
        // corre `PolicyGate::authorize()` en este mismo camino, y el «Missing required scope» de arriba
        // es prueba de que refuta de verdad. Lo que faltaba era a quién juzgar. Si este llamador
        // presentó un token acuñado, sus scopes son los del token; si no presentó nada, se queda el
        // comodín del default — que es la decisión de Rod (2026-09-11) y lo único que impide repetir la
        // regresión de v0.29.0 (greenhouse decisions/0311).
        $baseContext = $this->installedContext;
        $planned = $baseContext !== null && $baseContext->isPlanMode();
        $extra = $baseContext->extra ?? [];
        unset($extra[JournalAppendWitness::CONTEXT_KEY]);
        $this->setContext(new ToolContext(
            principal: $baseContext !== null ? $baseContext->principal : $this->principalOfTheCaller(),
            channel: $baseContext->channel ?? $this->channel,
            scopes: $baseContext->scopes ?? $this->scopesOfTheCaller(),
            request_id: $baseContext?->request_id,
            ip: $baseContext?->ip,
            userAgent: $baseContext?->userAgent,
            mode: $baseContext->mode ?? 'execute',
            resultBudget: $baseContext?->resultBudget,
            extra: [
                ...$extra,
                'consent.grants' => CapabilityConsent::forCall($this->grants, $name, $args),
                'consent.arguments' => $args,
                ...($appendWitness === null ? [] : [JournalAppendWitness::CONTEXT_KEY => $appendWitness]),
                // WHAT A PERSON SAID YES TO, ASKED WHEN THE PROMOTION COPIES (greenhouse decisions/0628; the first
                // independent review, L2). The gate judges this call before the handler runs, so the handler is
                // handed a way to ask what the gate admitted, not the answer of a gate that has not run yet.
                ...($name === 'sandbox_promote' && $this->sessionGate !== null
                    ? [TrialOperations::APPROVED_PROMOTION => $this->sessionGate->approvedPromotion(...)]
                    : []),
            ],
        ));

        try {
            $result = $this->callWithReceipt($name, $args);
        } catch (\Throwable $rechazo) {
            // AN ATTEMPT IS NOT A FACT — but a work call that failed after its state changed is not only an attempt
            // (greenhouse decisions/0588, rule 5): the house saw it, so the receipt says what it left.
            $landed = ($this->landed)?->__invoke($name, $args);
            if (\is_array($landed) && ($landed['changed'] ?? null) === true) {
                $this->declareIfEffect($name, $args, $this->grantThatCovers($name, $args), $landed, $appendWitness, $witnessOwner, $planned);
            }
            // THE DENIAL TRAVELS UNTOUCHED — a bridge that reshapes what it carries is not a
            // bridge, and an observation carries no authority to soften one. Before it goes, the
            // one fragility this frame can PROVE is written down: refused for consent while a
            // grant for the SAME operation sits in this session, its argument constraints just not
            // covering this call (the measured TareasPlugin case, greenhouse evidence/0444).
            $this->signalIfConsentScopeWasFragile($rechazo, $name, $args);

            // …EXCEPT A SECRET OF THE HOUSE (greenhouse decisions/0589). A failure's text is what a tool answered
            // too, and it goes to the model like a result: a suite that dies printing its environment carried the
            // endpoint's key there. Only a text that holds one is told again, without it; every other denial is
            // the very object that was thrown.
            $told = SecretRedaction::inText($rechazo->getMessage(), $this->root);
            if ($told !== $rechazo->getMessage()) {
                $rechazo = $rechazo instanceof ToolCallRefused ? new ToolCallRefused($told) : new \RuntimeException($told);
            }

            // A REFUSAL ONLY A PERSON CAN LIFT ENDS THE LEG HERE (greenhouse evidence/1113). A missing scope went
            // back to the model like any error; the house then called the leg stalled, cut its catalogue and asked
            // the model once more, which could only say that it waits (evidence/1109: 21,557 tokens, 28 s). Nothing
            // the model does moves a grant. The sentence is untouched; only its type says the leg stops, which is
            // what the loop does with every other refusal of a gate. What the frontier does not offer — an invented
            // name, a session nobody enrolled, any other failure — still goes back to the model.
            if ($this->onlyAPersonLiftsIt($rechazo, $name, $args)) {
                // …UNLESS THE SESSION THAT WROTE THE VERB MAY REHEARSE IT (greenhouse decisions/0605, R2). Measured
                // (evidence/1166): four sessions called a verb they had just built and the house ended their leg
                // here. The refusal stays what it is, word for word — it is what was recorded, inside the gate, and
                // what a person admits over — and the model is handed, after it, what the call answered in a copy
                // that is discarded. It goes back as any failure does, so the leg goes on.
                $rehearsed = $this->rehearsalOf($name, $args);
                if ($rehearsed !== null) {
                    throw new \RuntimeException($rechazo->getMessage() . $rehearsed);
                }

                throw new ToolCallRefused($rechazo->getMessage());
            }

            throw $rechazo;
        }

        // Only a pending confirmation is this class's business. Everything else — a plain result, a
        // refusal, a failure — travels untouched, because a bridge that reshapes what it carries is
        // not a bridge.
        if (! \is_array($result) || ($result['requires_confirmation'] ?? false) !== true) {
            // IT RAN WITHOUT A TOKEN, AND ITS AUTHORITY IS STILL ASKED FOR (greenhouse decisions/0041).
            //
            // This used to declare `null` here on the grounds that an operation demanding no token was
            // an effect nobody authorised. `evidence/0230` measured the price of that reasoning: 12 of
            // 13 mutating operations filed their effect saying no authority covered it — including
            // `foundation.found`, which writes the app's constitution — and the ONLY one that kept its
            // author was the one declaring nothing about its effects. The incentive was backwards: a
            // more precise declaration of effects bought less traceability.
            //
            // The token was never the authority. It binds an attempt — this operation, these
            // arguments, once, before it expires (`decisions/0031`, untouched). The authority is the
            // grant, and the grant is just as durable whichever path the effect profile chose.
            $this->declareIfEffect($name, $args, $this->grantThatCovers($name, $args), appendWitness: $appendWitness, witnessOwner: $witnessOwner, planned: $planned);
            $this->growAfterCapabilityEnable($name, $args, $result);

            return $this->redactForModel($result);
        }

        $token = $result['confirm_token'] ?? null;
        if (! \is_string($token) || $token === '') {
            return $result;
        }

        // EXACTNESS. `covers()` compares operation identity and every argument the human was shown.
        // A grant for config_set(a, true) cannot continue an attempt at config_set(a, false), even
        // when operation, principal and session all match — that is the case this whole design was
        // frozen around.
        $grant = $this->grantThatCovers($name, $args);
        if ($grant === null) {
            // THE TOKEN IS LEFT UNTOUCHED. Not consumed, not refreshed, not remembered: whoever is
            // still owed a question keeps being owed it.
            return $result;
        }

        try {
            // The token names this very call, so it goes back through the ordinary path — gate first,
            // store second. Reaching into the store directly would be this class deciding it is
            // trusted, which is the shape of the defect it exists to remove.
            $executed = $this->callWithReceipt($name, ['confirm_token' => $token] + $args, $grant);
        } catch (\Throwable $murió) {
            // EXPIRY, and single use, both land here. The store refuses a token it has already
            // consumed or that ran out of time, and refusing is correct: the authority is still
            // valid, this particular attempt is not. The pending result travels on so the next turn
            // can mint a fresh attempt under the same standing yes.
            //
            // ONLY THOSE TWO LAND HERE AS A PAUSE. Anything else that dies past the token — the tool's own
            // failure, which the registry folds into an error result and the gate re-throws with the tool's
            // message — is a FAILURE, not a pending confirmation: dressed as the pending sentinel it would
            // persist a resumable cursor that re-runs the failing handler on every resume and never says
            // what broke (found by the adversarial review of decisions/0226). The store refuses a dead token
            // with one stable sentence, and that sentence is all that reaches this frame.
            if (! str_contains($murió->getMessage(), 'Invalid or expired confirmation token')) {
                throw $murió;
            }

            return $result;
        }

        // ATTRIBUTION, recorded only when something actually ran. A chain written before the
        // execution succeeded would claim a call that never happened.
        $this->chain[] = [
            'principal' => $grant->principal,
            'operation' => $grant->operation->canonical,
            'tool' => $name,
            'arguments' => $args,
            'confirm_token' => $token,
            'provenance' => $grant->provenance,
            'session' => $grant->session,
        ];

        $this->declareIfEffect($name, $args, $grant, appendWitness: $appendWitness, witnessOwner: $witnessOwner, planned: $planned);
        $this->growAfterCapabilityEnable($name, $args, $executed);

        return $this->redactForModel($executed);
    }

    /**
     * Re-fold the live catalogue immediately after a real `capabilities:enable` lands so the very
     * next `getToolSummaries()` exposes newly registered tools without waiting for a restart
     * (greenhouse decisions/0226, evidence/1317). Dry runs and failed enables never touch the offer.
     *
     * @param array<string, mixed> $args
     */
    private function growAfterCapabilityEnable(string $name, array $args, mixed $outcome): void
    {
        if ($this->grown === null || $name !== 'capabilities_enable') {
            return;
        }
        if (($args['dry_run'] ?? false) === true || !\is_array($outcome) || ($outcome['ok'] ?? false) !== true) {
            return;
        }

        ($this->grown)('');
    }

    /** Every actual gated invocation, including confirmation, has its own receipt boundary.
     * @param array<string, mixed> $args
     */
    private function callWithReceipt(string $name, array $args, ?ConsentGrant $confirmation = null): mixed
    {
        $attempt = $this->sessionGate?->beginCallReceipt($name, $args, $this->installedContext?->isPlanMode() ?? false, $confirmation);
        try {
            return parent::callTool($name, $args);
        } catch (\Throwable $error) {
            if ($attempt !== null) {
                $this->sessionGate->recordUnrecordedFailure($attempt, $error->getMessage());
            }
            throw $error;
        } finally {
            if ($attempt !== null) {
                $this->sessionGate->finishCallReceipt($attempt);
            }
        }
    }

    /**
     * What the house says after a refusal when this session may rehearse the call — or null. A rehearsal that cannot
     * be asked for is no rehearsal: the refusal ends the leg as it always did.
     *
     * @param array<string, mixed> $args
     */
    private function rehearsalOf(string $tool, array $args): ?string
    {
        if ($this->rehearses === null) {
            return null;
        }
        try {
            $said = ($this->rehearses)($tool, $args, $this->principalOfTheCaller());
        } catch (\Throwable) {
            return null;
        }

        return \is_string($said) && $said !== '' ? $said : null;
    }

    /**
     * Whether this refusal is one the seat's frontier offers to a person, for the scope the refusal itself names.
     *
     * The frontier is the one judge (greenhouse decisions/0496, 0510); it is asked, the text is only checked to be
     * about that same scope. A frontier that cannot be asked is no frontier, and a refusal that already ends the leg
     * is not judged again.
     *
     * @param array<string, mixed> $args
     */
    private function onlyAPersonLiftsIt(\Throwable $rechazo, string $tool, array $args): bool
    {
        if ($this->waitsOnAPerson === null || $rechazo instanceof ToolCallRefused) {
            return false;
        }
        try {
            $permission = ($this->waitsOnAPerson)($tool, $args);
        } catch (\Throwable) {
            return false;
        }

        return \is_string($permission) && $permission !== '' && str_contains($rechazo->getMessage(), "'" . $permission . "'");
    }

    /**
     * The house's own secret values, out of a tool result before it becomes a model-visible message
     * (greenhouse decisions/0569). Without the house root the overlay cannot be read — the governed executor
     * always supplies it — and the credentials of the environment are kept out all the same (decisions/0589).
     * {@see SecretRedaction} decides what a secret is, and fails closed.
     */
    private function redactForModel(mixed $result): mixed
    {
        return SecretRedaction::inResult($result, $this->root);
    }

    /**
     * Writes down that an effect happened — and only when one did.
     *
     * READING IS NOT AN EFFECT. A record of every call is a record of nothing: the value of this fact
     * comes from meaning that something changed, so a tool the catalogue does not call mutating leaves
     * nothing behind.
     *
     * And an ATTEMPT IS NOT A FACT. Both callers below sit after something actually ran; the call that
     * merely minted a token never reaches either, which is the difference `session.tool_called` cannot
     * express — it reports success for asking, so counting effects from it counts two where there was
     * one (greenhouse evidence/0210).
     *
     * @param array<string, mixed>      $args
     * @param array<string, mixed>|null $landed what the house saw of a work call, when the caller already asked
     */
    private function declareIfEffect(string $tool, array $args, ?ConsentGrant $grant, ?array $landed = null, ?JournalAppendWitness $appendWitness = null, ?object $witnessOwner = null, bool $planned = false): void
    {
        if ($planned) {
            return;
        }
        if ($appendWitness !== null && ($witnessOwner === null || !$appendWitness->consume($witnessOwner))) {
            return;
        }
        if ($this->executions === null || $this->catalogue->getDefinition($tool)?->mutating !== true) {
            return;
        }

        $this->executions->executed(
            // THE IDENTITY, NOT THE SPELLING. `config_set`, `config:set` and `config.set` are three
            // projections of one operation; the surfaces may keep their spelling, the durable fact
            // may not (greenhouse evidence/0208, decisions/0037).
            (new OperationId($tool))->canonical,
            $this->executor->principal,
            $this->executor->source,
            $grant === null ? null : [
                'principal' => $grant->principal,
                'provenance' => $grant->provenance,
                'session' => $grant->session,
            ],
            self::digest($args),
            $landed ?? ($this->landed)?->__invoke($tool, $args),
        );
    }

    /**
     * A reference to the arguments, not a second copy of them.
     *
     * The arguments the human was shown already travel structured in `session.question_asked.why`;
     * writing them again here would be a second inventory of the same truth. Keys are sorted so the
     * same call gives the same digest regardless of the order a caller happened to build them in —
     * otherwise two identical acts would look like two different ones.
     *
     * @param array<string, mixed> $args
     */
    /**
     * The canonical digest of a call's arguments — key-order-stable, so the same call always hashes
     * the same. Public because it is the ONE recipe: a tightened grant (greenhouse decisions/0067)
     * records the exact call it was given over with this digest, and a second recipe elsewhere
     * would let the grant and the execution disagree about whether they are the same call.
     *
     * @param array<string, mixed> $args
     */
    public static function digest(array $args): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (! \is_array($value)) {
                return $value;
            }
            \ksort($value);

            return \array_map($canonical, $value);
        };

        return 'sha256:' . \hash('sha256', (string) \json_encode($canonical($args)));
    }

    /**
     * What is left out of the offer: what was withdrawn, what this caller's scopes can never call, and what was known
     * not to work here when the leg started (greenhouse decisions/0674). An operation nobody could tell about stays.
     *
     * THE OFFER DOES NOT MOVE INSIDE A LEG (greenhouse decisions/0601, rule D). A stalled session used to be handed
     * a different list — the tools that mutate — until it progressed, and the list it had before when it did: every
     * entry and every exit changed the beginning of the request, and the model read the whole of it again
     * (evidence/1153). All this method combines is fixed while a leg runs: an option an operator or the house
     * withdrew, the scopes of whoever runs the leg, and one reading of the house. What the house has to tell a
     * stalled session it says, and the gate still refuses the read ({@see SessionToolGate::refuse()}); it no longer changes the tools.
     *
     * @return list<string>
     */
    protected function hidden(): array
    {
        return array_values(array_unique([
            ...$this->withdrawn(),
            ...$this->notOfferedToThisCaller(),
            ...($this->readiness?->in(ReadinessState::Inoperative) ?? []),
        ]));
    }

    /** What this leg would be offered if this house had what it lacks — and only that. */
    public function cannotWorkHere(): HouseReadiness
    {
        return $this->readiness?->only(fn (string $tool): bool => $this->whyNotOffered($tool) === 'precondition') ?? new HouseReadiness([]);
    }

    /**
     * The tools none of whose declared scopes this caller holds, in the catalogue's order (greenhouse
     * decisions/0601, rule A).
     *
     * A session received the whole contract of operations its seat could never call, on every call to its model,
     * and the door refused them when they were called. THE OFFER ASKS THE DOOR'S OWN FIRST QUESTION, AS THE CALLER —
     * the registry's gate, about the same principal and the same scopes {@see callTool()} hands it — so the two can
     * never disagree. A tool that declares no scope is offered to everyone, and a caller that holds the wildcard, or
     * presented nothing, is offered everything.
     *
     * WHO ASKS IS PART OF THE QUESTION. A house's gate sees a seat calling a verb of a built capability with that
     * verb's own words in hand, because what decides that call is a person's admission, not the word (greenhouse
     * decisions/0590). The first cut of this asked as nobody, so no seat was ever offered a built verb — admitted or
     * not — and a call to one never reached the door, where the refusal a person admits from is recorded. A built
     * verb is offered to a seat whether or not a person admitted it yet: its refusal IS how a person is asked.
     *
     * @return list<string>
     */
    public function notOfferedToThisCaller(): array
    {
        $caller = new ToolContext(principal: $this->principalOfTheCaller(), channel: $this->channel, scopes: $this->scopesOfTheCaller());
        $gate = $this->catalogue->getPolicyGate();
        $names = [];
        foreach (array_column($this->catalogue->getToolSummaries(), 'name') as $name) {
            $definition = $this->catalogue->getDefinition($name);
            if ($definition !== null && !$gate->authorizeScopes($caller, $definition->name, $definition->scopes)->allowed) {
                $names[] = $definition->name;
            }
        }

        return $names;
    }

    /**
     * WHAT THE LOOP TURNED AWAY BECAUSE IT WAS NOT ON THE OFFER IS WRITTEN IN THE SESSION'S LOG (greenhouse
     * decisions/0601; decided by Rod on 2026-10-08).
     *
     * A model can name a tool this door did not offer in that step. The loop answers it by itself and never asks
     * this door, so the log kept no trace that the session had tried — measured: in a real run it could not be known
     * whether a resident had called a verb it built (evidence/1163 §10). The loop now tells whoever asked to be told
     * (`AgentOrchestrator::setUnofferedCall()` of milpa/ai-gateway); this is what the house does with it. THE OFFER
     * DOES NOT CHANGE AND NOTHING RUNS: the call is kept as refused, with why it was not on the offer.
     *
     * Without a session there is no log, and nothing is written.
     *
     * @param array<string, mixed> $arguments
     * @param string               $answer    what the loop told the model; the door keeps its own reason, which says more
     */
    public function turnedAway(string $tool, array $arguments, string $answer): void
    {
        if ($this->chat && ChatProviderDeclaration::refuses($tool, $arguments)) {
            $arguments = [];
        }
        $because = $this->whyNotOffered($tool);
        if ($because === null || !$this->gate instanceof SessionToolGate) {
            return;
        }
        $resolvedTool = $this->catalogue->getDefinition($tool);
        $readinessKey = $resolvedTool !== null ? $resolvedTool->name : $tool;
        $this->gate->notOffered($tool, $arguments, $because, \sprintf('«%s» was not offered to this session in this step: %s. Nothing ran, and the offer is the same.', $tool, match ($because) {
            'unknown' => 'this house has no tool by that name',
            'withdrawn' => 'it was withdrawn from this session',
            'precondition' => 'something it needs is missing in this house — ' . implode('; ', array_column($this->readiness?->of($readinessKey)->missing ?? [], 'reason')),
            default => 'whoever runs it holds no scope it declares',
        }));
    }

    /**
     * Ask a loop to tell this door of every call it turns away because it was not offered — when the loop can. With
     * a gateway whose loop cannot tell, the leg is the leg it was and such a call leaves no trace, as before. Which
     * gateway is installed is not known until here, so the loop is asked as a plain object, like its other seams.
     */
    public function hearOfWhatIsTurnedAway(object $loop): void
    {
        if (method_exists($loop, 'setUnofferedCall')) {
            $loop->setUnofferedCall($this->turnedAway(...));
        }
    }

    /**
     * Why a tool is not on this caller's offer now — or null: it is. `unknown`: this house has no tool by that name.
     * `withdrawn`: it was taken off this session's table. `scope`: whoever runs the session holds no scope it
     * declares, asked the way {@see notOfferedToThisCaller()} asks — as the caller. `precondition`: something it needs
     * was missing in this house when the leg started.
     */
    public function whyNotOffered(string $tool): ?string
    {
        $definition = $this->catalogue->getDefinition($tool);
        if ($definition === null) {
            return 'unknown';
        }
        if (\in_array($definition->name, $this->withdrawn(), true)) {
            return 'withdrawn';
        }

        if (\in_array($definition->name, $this->notOfferedToThisCaller(), true)) {
            return 'scope';
        }

        return $this->readiness?->of($definition->name)?->state === ReadinessState::Inoperative ? 'precondition' : null;
    }

    /**
     * The one line a leg's prompt says of what its offer left out — or nothing, when it left nothing out. Named
     * without a contract: the session knows they exist and whose they are.
     *
     * @param list<string> $names
     */
    public static function namesNotOffered(array $names): string
    {
        return $names === [] ? '' : self::NOT_OFFERED . implode(', ', $names)
            . '. A person runs these, or grants the scope one of them asks for; a call to one of them is refused.';
    }

    /**
     * Whoever this bridge calls for: the request's explicit authority, or the actor it identified, or who granted, or
     * the default of a caller that presented nothing. One rule, for the call and for the offer.
     */
    private function principalOfTheCaller(): ?string
    {
        return $this->authority !== null
            ? $this->authority->principal
            : ($this->identity?->actor->id ?? $this->grants[0]->principal ?? ToolContext::cli()->principal);
    }

    /**
     * The scopes of whoever this bridge calls for: the request's explicit authority, or the token it presented, or
     * the default of a caller that presented nothing. One rule, for the call and for the offer.
     *
     * @return list<string>
     */
    private function scopesOfTheCaller(): array
    {
        // WHAT A STANDING GRANT LENT THIS CALLER WAS FOR THE CALL THAT OPENED THIS DOOR, AND FOR NOTHING THROUGH IT
        // (greenhouse decisions/0615, «Lo que la revisión encontró», 1): the door calls for its caller as it is on its
        // own. Rebuilt from the scopes alone, the word lent for one call authorized every step that asked for it.
        return $this->authority !== null
            ? array_values(\Milpa\AppRuntime\Standing\HouseStandingJudge::withoutLent($this->authority)->scopes)
            : PresentedToken::scopes($this->identity, array_values(ToolContext::cli()->scopes));
    }

    /**
     * The table's current removals forbid execution; record-only history does not.
     *
     * @return list<string>
     */
    protected function withdrawn(): array
    {
        return $this->table?->removed() ?? [];
    }

    /**
     * Preserve historical withdrawal and the current refusal's explicit recovery cause.
     *
     * AND A REFUSAL THE HOUSE READ FROM ITSELF (greenhouse decisions/0591): this flag is how the loop is told to
     * hand a reason back to the model instead of ending the leg on it. There is no gate to walk around there —
     * nobody was going to be asked — and the reason names the one call that lifts it.
     */
    protected function optionRemoved(string $tool): bool
    {
        return ($this->table?->wasRemoved($tool) ?? false)
            || ($this->gate instanceof SessionToolGate
                && ($this->gate->recoveryRefusalWasHidden($tool)
                    || $this->gate->refusalWasForeknown($tool)
                    || $this->gate->refusalWasSterileLoop($tool)));
    }

    /**
     * The chain, for whoever has to explain in six months why this call landed.
     *
     * @return list<array{principal: ?string, operation: string, tool: string, arguments: array<string, mixed>, confirm_token: string, provenance: string, session: ?string}>
     */
    public function consentChain(): array
    {
        return $this->chain;
    }

    /**
     * Emits `scope_fragility` when a consent denial lands beside a same-operation grant whose
     * argument constraints do not cover this call — greenhouse evidence/0444: a material naming
     * decision silently changed the authority scope; the grant was textual, the intent was not.
     *
     * THE DENIAL IS RECOGNISED BY ITS REASON, because the reason is all that reaches this frame:
     * `PolicyGate` returns a typed {@see \Milpa\ToolRuntime\Policy\AuthorizationResult}, but the
     * registry folds it into a failed `ToolResult` and the client re-throws only its message — the
     * same released `?string` channel the gate's UNJUDGEABLE marker rides. «needs explicit
     * consent» is the stable core of that denial's reason. A session-gate refusal
     * ({@see ToolCallRefused}) is a different frontier and never this observation.
     *
     * One occurrence, one signal — the first stale grant names the observation, and digests travel
     * instead of raw values on both sides. With no seam, silence: an observation channel must
     * never break (or even touch) the observed run.
     *
     * @param array<string, mixed> $args
     */
    private function signalIfConsentScopeWasFragile(\Throwable $rechazo, string $tool, array $args): void
    {
        if ($this->debtSignals === null || $rechazo instanceof ToolCallRefused) {
            return;
        }
        if (! str_contains($rechazo->getMessage(), 'needs explicit consent')) {
            return;
        }

        foreach ($this->grants as $grant) {
            if (! $grant->operation->is($tool) || CapabilityConsent::covers($grant, $tool, $args)) {
                continue;
            }

            $this->debtSignals->emit(DebtSignal::SCOPE_FRAGILITY, [
                'operation' => $grant->operation->canonical,
                'grantedArgumentsDigest' => self::digest($grant->arguments),
                'requestedArgumentsDigest' => self::digest($args),
            ]);

            return;
        }
    }

    /** @param array<string, mixed> $args */
    private function grantThatCovers(string $tool, array $args): ?ConsentGrant
    {
        // A broader, earlier permission must not displace the person who confirmed this exact package.
        $first = null;
        foreach ($this->grants as $grant) {
            if (!CapabilityConsent::covers($grant, $tool, $args)) {
                continue;
            }
            if ($grant->provenance === CapabilityConsent::PROVENANCE) {
                return $grant;
            }
            $first ??= $grant;
        }

        return $first;
    }
}
