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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\AppRuntime\Agent\EffectClasses;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * `agent` itself: the one operation of this group that reaches a model.
 *
 * WHAT CANNOT BE DONE IS NOT OFFERED. This framework ships tiny and grows by opt-in, and an operation whose only answer
 * is «this app does not have…» makes the listing lie; `coa capabilities` is where what is missing shows. The guard asks
 * for `agent-runs` ALONE: running and remembering are two capabilities, and an app with a model but without
 * `milpa/agent` still runs — it just does not survive the process.
 */
final readonly class AgentOperationDescriptor
{
    /** @param \Closure(array<string, mixed>, ?InvocationContext, ?ToolContext): array<string, mixed> $run one governed run */
    public function __construct(private \Closure $run)
    {
    }

    /**
     * The declaration, or nothing when this app has nobody to run it.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        if (!Capabilities::installed('agent-runs')) {
            return [];
        }

        return [
            new Operation(
                name: 'agent',
                effects: new EffectProfile(
                    Mutation::Persistent,
                    // THE ONE THAT DOES NOT LOOK LIKE IT: this sends the petition, and whatever
                    // context it carries, to a model provider. It is the widest reach in the whole
                    // catalogue and nothing here is called «send».
                    Externality::ThirdParty,
                    // A prompt cannot be un-sent, and this house's event streams are never rewritten.
                    Reversibility::Irreversible,
                    Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
                description: 'Ask the agent to do something using the operations of this app',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => ($this->run)($input, $context, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'prompt' => ['type' => 'string', 'description' => 'What you want it to do, in your own words'],
                        'steps' => ['type' => 'integer', 'description' => 'Ceiling on model↔tool steps; 12 when unsaid'],
                        'session' => ['type' => 'string', 'description' => 'Continue this session — without it, every question starts from zero'],
                        'mode' => ['type' => 'string', 'enum' => ['ask', 'acknowledge', 'auto'], 'description' => 'Autonomy: ask asks before mutating, auto carries on alone. Neither skips a signature'],
                        // Discovery precedes Kernel registration over HTTP (greenhouse 0400/0718).
                        // Describe the installed capability, not the store's boot-time availability.
                        // Invocation still refuses these inputs if no session store can be composed.
                        ...(Capabilities::installed('agent') ? [
                            'diagnostic' => ['type' => 'string', 'description' => 'Immutable read-only JSON diagnostic: path, sha256, fields map and equals map; optional output:json_schema requests a finite structured response. Declare before execution; omit to retain. This is an answer criterion, never permission or work verification.'],
                            'delivery' => ['type' => 'string', 'description' => 'Immutable caller-declared delivery: workspace, artifactPath, test {path, filter}, screen {name, type, definition?}. CLI accepts JSON. Omit to retain the declaration; changing it requires a new session. This is scope, not approval.'],
                            'expectation' => ['type' => 'string', 'description' => 'Immutable expected delivery before model or tool execution: JSON test {path, filter}, screen {name, type, definition?}, optional members [exact relative artifact paths]. Omit to retain it. Scope, not approval.'],
                            'deliveryCandidate' => ['type' => 'string', 'description' => 'Bind this native promoted candidate workspace to the previously declared expectation. The SDK derives its artifact and any declared member producers, preserving the expected test and screen.'],
                            'deny' => ['type' => 'string', 'description' => 'Comma-separated tools withdrawn from its catalogue. Requires --session'],
                            // THE DESCRIPTION IS BUILT FROM THE LIST, never copied beside it: two copies disagree
                            // the day somebody changes one (greenhouse evidence/0141).
                            'denyEffects' => ['type' => 'string', 'description' => EffectClasses::describe()],
                            // THE DENY'S MIRROR (greenhouse evidence/0442): what the operator
                            // withdraws travels as `deny`; what the operator CONSENTS TO at launch
                            // travels here, seeded into the session as the same fact a mid-session
                            // yes produces. Signature-class operations are refused at seeding.
                            'grant' => ['type' => 'string', 'description' => 'Comma-separated launch grants, each `op` or `op:key=value[;key2=value2]` — seeded into the session as operator consent. Requires --session; a signature-class operation is refused'],
                        ] : []),
                        'first' => ['type' => 'string', 'description' => 'Comma-separated tools that must run before anything else proceeds — an ordering obligation, executed rather than asked'],
                    ],
                    'required' => ['prompt'],
                ],
                // IT MUTATES, and says so: the agent can call operations that change things. What it does NOT do is
                // ask for a signature itself — each tool that demands one asks when it is called, naming that call.
                // A signature here would consent to «whatever the agent decides», which nobody can consent to.
                mutating: true,
                // OVER HTTP TOO (greenhouse decisions/0190): the passkey ceremony of the same origin
                // (PasskeyIntentAdmission + /webauthn/intent) carries a person's consent into the turn, so a turn over
                // HTTP skips no signature — each tool that demands one still parks its question, and the person answers
                // it with their key, on this origin.
                surfaces: ['cli', 'http'],
                // WHO MAY DRIVE IT, declared (greenhouse decisions/0208). Without a scope the HTTP
                // policy was never consulted and `POST /agent` ran for anyone who reached the server
                // — with the server's own credentials. Now it takes an actor holding `agent:run`: a
                // token minted with it, or the passkey session `PasskeySessionMiddleware` puts on the
                // request. An anonymous call answers 401, a signed-in one without the scope 403. The
                // CLI, where the caller IS the operator, enforces no scopes and is unchanged.
                scopes: ['agent:run'],
                // THE SEQUENCE IS THE SESSION (greenhouse decisions/0458, 0500). The first leg signs;
                // the legs that continue the same session cite that receipt and run under the same
                // signer — without it, an unsigned leg ran as the terminal's wildcard, not the seat.
                continues: static fn (array $arguments): ?string => \is_string($arguments['session'] ?? null) ? $arguments['session'] : null,
            ),
        ];
    }
}
