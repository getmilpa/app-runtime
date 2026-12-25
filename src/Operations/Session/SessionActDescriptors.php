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

namespace Milpa\AppRuntime\Operations\Session;

use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;

/**
 * The operations that decide about a session, one declaration each.
 *
 * WHY THEY ARE OPERATIONS AND NOT AN INTERACTIVE PROMPT: a session pauses in one process and is answered in another —
 * the next day, from another machine, from another surface. A `readline()` inside the loop would have tied the answer
 * to the process that asked.
 */
final readonly class SessionActDescriptors
{
    /** Hold what each act runs. */
    public function __construct(private SessionSettings $settings, private SessionAnswers $answers, private SessionOwnership $ownership)
    {
    }

    /** How far a session may go without asking. */
    public function mode(): Operation
    {
        return new Operation(
            name: 'agent:mode',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // Append-only stream: a decision is a fact, and facts are not withdrawn.
                Reversibility::Irreversible,
                // It raises how far the agent may act WITHOUT ASKING — it spends the human's
                // authority over decisions that have not happened yet.
                Authority::WriteAsUser,
                // `Data`, not `Configuration`: the mode is a fact on the session's ledger, not a setting of the app.
                subject: Subject::Data,
            ),
            description: 'Change how far a session may go without asking',
            handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->settings->mode($input, $ctx),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                    'mode' => [
                        'type' => 'string',
                        'enum' => ['ask', 'acknowledge', 'auto'],
                        'description' => 'ask asks before mutating · acknowledge says so and goes on · auto goes on alone',
                    ],
                ],
                'required' => ['session', 'mode'],
            ],
            // It changes the session, and raises or lowers how much autonomy an automatic process has. It asks for no
            // signature because nothing on the other side avoids one: going up to `auto` pre-approves nothing that
            // demands a signature — it only stops asking about what can be undone.
            mutating: true,
            // HTTP joins the surfaces (greenhouse decisions/0202): the Desktop's mode chip now
            // reaches the session it names, instead of relabelling a chip while the run stays `ask`.
            surfaces: ['cli', 'tui', 'mcp', 'http'],
            // AND SAYS WHO MAY (greenhouse decisions/0208): raising a session's autonomy drives the
            // agent, so it takes the same `agent:run` that `agent` takes — a token minted with it,
            // or the passkey session on the request. Anonymous over HTTP is 401, not a mode change.
            scopes: ['agent:run'],
        );
    }

    /** The person's standing intent for a session. */
    public function goal(): Operation
    {
        return new Operation(
            name: 'agent:goal',
            // THE SAME PROFILE AS `agent:mode`, for the same reason. The goal is session state on
            // an append-only stream — setting it again supersedes it, but the fact that it was
            // declared is not withdrawn — and it spends the human's authority over decisions that
            // have not happened yet: the gate reads it as the STANDING ASK (decisions/0009), and in
            // the automatic mode it bounds what may run without a question (decisions/0202).
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                // `Data`, not `Configuration`: the goal is a fact on the session's ledger, not a setting of the app.
                subject: Subject::Data,
            ),
            description: 'The human\'s standing intent for a session — set it, clear it, or read it. The gate judges targets against it; in auto mode it bounds what runs without asking. It never pre-consents a signature or a third-party egress.',
            handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->settings->goal($input, $ctx),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                    'goal' => [
                        'type' => 'string',
                        'description' => 'The new standing goal; omit it (and `clear`) to read the current one',
                    ],
                    'clear' => [
                        'type' => 'boolean',
                        'description' => 'true clears the goal: the session keeps no standing ask beyond each turn\'s prompt',
                    ],
                ],
                'required' => ['session'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'session' => ['type' => 'string'],
                    'goal' => ['type' => 'string', 'description' => 'The standing goal after this call; empty when there is none'],
                    'changed' => ['type' => 'boolean', 'description' => 'Whether this call wrote a new goal to the session'],
                    'error' => ['type' => 'string', 'description' => 'Why nothing was written; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // Mutates the session — and what it widens is the standing ask, not the gate: a call
            // that requires a signature, or reaches a third party, stops in every mode whatever
            // the goal names. Nothing pre-consents those (decisions/0202).
            mutating: true,
            surfaces: ['cli', 'tui', 'mcp', 'http'],
            // The same scope as `agent:mode`, for the same reason (greenhouse decisions/0208): the
            // standing goal steers what runs, so setting it is driving the agent.
            scopes: ['agent:run'],
        );
    }

    /** The answer to the question that paused a session. */
    public function answer(): Operation
    {
        return new Operation(
            name: 'agent:answer',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
            // IT DOES NOT SAY «and resume it»: answering appends the answer and gives back the hint to pick the session
            // up; the loop does NOT run again. A description that promised it felt like an agent that had gone quiet.
            description: 'Answer the question that paused a session; it does not resume the loop',
            // THE CONTEXT TRAVELS WITH THE INVOCATION, never through the container: a handler that reads it from around
            // can forget to and keep working, and the container can hold the actor of the request before.
            handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->answers->answer($input, $ctx),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                    'answer' => ['type' => 'string', 'description' => 'Your answer — `yes` authorises the operation for this session, `no` denies it'],
                    // WHAT THE ANSWER SAW (greenhouse decisions/0633). A promotion's question names the bytes its
                    // answer covers; an answer to it names the same digest, so an answer given to what one screen
                    // showed never lands on a question that changed after.
                    'digest' => ['type' => 'string', 'description' => 'The digest of the changes you were shown (`diff:…`, read with agent:show). Required to answer a question that names one — a promotion — and it must be that question\'s'],
                    'question' => ['type' => 'string', 'description' => 'The id of the question you were shown; if given, the answer is refused when a question with another id is waiting (two asks of one operation share an id; a promotion is told apart by its digest)'],
                    'counter' => ['type' => 'string', 'description' => 'A COUNTER instead of answer: your constraint (e.g. «use 200, not 250»). It grants nothing — it re-queues the session so the agent re-proposes the call with your constraint, and that call re-faces the gate. Mutually exclusive with `answer`.'],
                    // THE STRUCTURAL COUNTER (greenhouse decisions/0067): tighten the EFFECT ENVELOPE
                    // the proposed call may run under — the five axes, nothing else. A key that is
                    // not an axis is a change of target, and that is `counter`. `guaranteed` is not
                    // offered: it needs a producer-backed rollback contract, never a click.
                    'envelope' => [
                        'type' => 'object',
                        'description' => 'Tighten instead of answer: the effect envelope the proposed call is allowed to run under, as the axes you want LOWERED (e.g. {"reversibility":"compensatable"}). Granted at the gate as meet(declared ceiling, yours) — it can only lower, never widen — and the SAME call runs if it fits. Mutually exclusive with `answer` and `counter`.',
                        'properties' => [
                            'mutation' => ['type' => 'string', 'enum' => ['none', 'ephemeral', 'persistent']],
                            'externality' => ['type' => 'string', 'enum' => ['none', 'same_principal', 'third_party', 'public']],
                            'reversibility' => ['type' => 'string', 'enum' => ['compensatable', 'manual_recovery', 'irreversible']],
                            'authority' => ['type' => 'string', 'enum' => ['none', 'read', 'write_as_user', 'privileged']],
                            'subject' => ['type' => 'string', 'enum' => ['none', 'data', 'configuration', 'executable']],
                        ],
                        'additionalProperties' => false,
                        'minProperties' => 1,
                    ],
                ],
                'required' => ['session'],
            ],
            mutating: true,
            // OVER HTTP TOO, now that identity arrives whole. What makes it safe is not the channel: it is that the scope
            // demands an authenticated actor, that the `InvocationContext` brings it here, and that the operation REFUSES
            // when it does not arrive. Without the three, a permission would be written under the server process's name.
            scopes: ['agent:answer'],
            surfaces: ['cli', 'tui', 'mcp', 'http'],
            // AN ANSWER CONTINUES THE SESSION THAT ASKED (greenhouse decisions/0526 §2, 0546). The session is the
            // sequence, and the `agent` receipt that opened it covers answering it: a signed chat in ask mode
            // answers its own questions without signing each answer. Only that session — the door binds the
            // receipt to it — only an `agent` receipt, and always as the signer judged today (its scopes).
            continues: static fn (array $arguments): ?string => \is_string($arguments['session'] ?? null) ? $arguments['session'] : null,
            citesReceiptsOf: ['agent'],
        );
    }

    /** The end of a session nobody will answer. */
    public function discard(): Operation
    {
        return new Operation(
            name: 'agent:discard',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
            description: 'Discard a session: it stops waiting and nothing can resume it',
            handler: fn (array $input, ?InvocationContext $ctx = null): array => $this->answers->discard($input, $ctx),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                    'because' => ['type' => 'string', 'description' => 'Why it is discarded — it stays in the stream'],
                ],
                'required' => ['session', 'because'],
            ],
            mutating: true,
            // THE SAME FLOOR AS ANSWERING: discarding decides about a session, so it demands a verified actor on every
            // channel that promises identity.
            scopes: ['agent:answer'],
            surfaces: ['cli', 'tui', 'mcp', 'http'],
        );
    }

    /** The signed assertion that names a session's owner. */
    public function own(): Operation
    {
        return new Operation(
            name: 'session:own',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // Append-only stream: ownership is a fact once asserted, and facts are not
                // withdrawn — revocation is its own governed act, undecided on purpose
                // (greenhouse decisions/0056).
                Reversibility::Irreversible,
                // It binds the HUMAN'S identity to the session: everything the authority judge
                // later grants those facts is spent on this signature's account.
                Authority::WriteAsUser,
                subject: Subject::Configuration,
            ),
            description: 'Own this session: store the signed assertion that names its owner — verifiably',
            handler: fn (array $input): array => $this->ownership->own($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => [
                        'type' => 'string',
                        'description' => 'The session identifier this signature will be bound to',
                        'x-milpa-source' => SessionParameter::SOURCE,
                    ],
                ],
                'required' => ['session'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was stored — the error says why'],
                    'session' => ['type' => 'string', 'description' => 'The session that now carries the assertion'],
                    'owner' => ['type' => 'string', 'description' => 'The verified signer, as key:<fingerprint> — never the terminal user'],
                    'note' => ['type' => 'string', 'description' => 'What was stored, and what every consumer must still do'],
                    'error' => ['type' => 'string', 'description' => 'Why owning did not happen; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            mutating: true,
            // THE SIGNATURE IS THE ACT, not a formality around it: the signed payload IS the
            // assertion this operation stores. Without --sign there is nothing to store.
            requiresConfirmation: true,
        );
    }
}
