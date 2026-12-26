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
use Milpa\ToolRuntime\Contracts\ToolContext;

/** The operations that decide what a resident's seat may do, one declaration each. */
final readonly class SeatDescriptors
{
    /** Hold what each act runs. */
    public function __construct(private SeatGrants $grants, private SeatAdmissions $admissions, private IdentityInvites $invites)
    {
    }

    /** The scope one recorded refusal names. */
    public function grant(): Operation
    {
        return new Operation(
            name: 'identity:grant',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // A grant re-recognizes the seat with one more scope; the ledger keeps the state it
                // replaces (decisions/0207), and withdrawing it is revocation or a new recognition.
                Reversibility::Irreversible,
                // Deciding what a seat may do is an institutional act, the same as recognizing it.
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'Grant a seat the one scope a recorded refusal of its session names — only by a principal that answers for the seat (greenhouse decisions/0493)',
            handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->grants->grant($input, $authority),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => ['type' => 'string', 'description' => 'The seat\'s session that recorded the refusal'],
                    'seq' => ['type' => 'integer', 'description' => 'The refused call\'s position in that session — the house re-derives the missing scope from it; no scope is ever typed'],
                    'existing' => ['type' => 'string', 'description' => 'Required when the refused call targets a plugin the house already has: that plugin\'s name, repeated knowingly — the grant opens write over its whole work (greenhouse decisions/0510). Signed with the rest of the call'],
                    'admits' => ['type' => 'string', 'description' => 'Required when the refused call is a verb of a capability built in this house: the digest of the contract the frontier shows for it (`contract`), repeated knowingly — the admission is refused without it, and when the contract moved since (greenhouse decisions/0590)'],
                    'assertion' => [
                        'type' => 'object',
                        'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:grant {session, seq}',
                    ],
                ],
                'required' => ['session', 'seq'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was granted — the error says why'],
                    'fingerprint' => ['type' => 'string', 'description' => 'The seat that received the scope'],
                    'granted' => ['type' => 'string', 'description' => 'The one scope granted, as the refusal named it'],
                    'capability' => ['type' => 'string', 'description' => 'For the admission of a built verb: the capability whose scope was admitted'],
                    'admitted' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For an admission: the verbs it opens to the seat, each pinned by the contract it has now'],
                    'contract' => ['type' => 'string', 'description' => 'For an admission: the digest that was approved'],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the seat may do now'],
                    'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that decided, as passkey:<id> or key:<fingerprint>'],
                    'session_told' => ['type' => 'boolean', 'description' => 'The seat\'s session recorded the grant as a turn it reads (decisions/0495)'],
                    'closed' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For an admission: the seats whose building permit of that capability it closed — in works or admitted, never both (decisions/0590, rule 10)'],
                    'suspended' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'For the building permit of a capability persons admitted: who was admitted what — suspended while that permit stands, until a person admits it again'],
                    'error' => ['type' => 'string', 'description' => 'Why nothing was granted; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // The same scope as recognizing an identity: a grant IS a narrower recognition.
            scopes: ['identity:enroll'],
            // Never MCP: a seat does not decide its own frontier.
            surfaces: ['cli', 'http'],
            mutating: true,
            requiresConfirmation: true,
        );
    }

    /** A one-time invitation for a resident's key. */
    public function seat(): Operation
    {
        return new Operation(
            name: 'identity:seat',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // Once accepted, the key it seated stays rooted; an unaccepted one expires within the hour.
                Reversibility::Irreversible,
                // It answers, in advance, for a resident's key — the root a recognition consumes
                // (greenhouse decisions/0499).
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'Give the resident a seat: mint a one-time invitation its own key accepts by signing — the seat answers to whoever minted it (greenhouse decisions/0499)',
            handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->invites->seat($input, $authority),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'label' => ['type' => 'string', 'description' => 'What the seat is called — «resident» — for whoever reads the ledger and the panel later'],
                    'fingerprint' => ['type' => 'string', 'description' => 'Optional: the resident key\'s fingerprint, when you know it — then only that key can accept'],
                    'assertion' => [
                        'type' => 'object',
                        'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:seat {label[, fingerprint]}, session identity:seat',
                    ],
                ],
                'required' => ['label'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was minted — the error says why'],
                    'label' => ['type' => 'string', 'description' => 'The seat\'s name'],
                    'command' => ['type' => 'string', 'description' => 'What the resident\'s key runs to take the seat, carrying the one-time secret'],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the seat will hold — declared by the house, never by the caller'],
                    'vouched_by' => ['type' => 'string', 'description' => 'Who the seat will answer to, as passkey:<id> or key:<fingerprint>'],
                    'for_key' => ['type' => ['string', 'null'], 'description' => 'The only key that may accept it, or null for any key that signs'],
                    'expires_at' => ['type' => 'string', 'description' => 'When it stops admitting anybody'],
                    'note' => ['type' => 'string', 'description' => 'Where to run the command, and what proves the key'],
                    'error' => ['type' => 'string', 'description' => 'Why nothing was minted; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // The same scope as recognizing an identity: a seat invitation IS a recognition, deferred.
            scopes: ['identity:enroll'],
            // Never MCP: a model does not give itself a seat. The web answer goes to the passkey that just
            // proved THIS act, as the terminal's goes to whoever signed it.
            surfaces: ['cli', 'http'],
            mutating: true,
            requiresConfirmation: true,
        );
    }

    /** One scope of a built capability, without waiting for a refusal. */
    public function admit(): Operation
    {
        return new Operation(
            name: 'identity:admit',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // The ledger keeps the state it replaces (decisions/0207); taking an admission back is its own act.
                Reversibility::Irreversible,
                // Deciding what a seat may do is an institutional act, the same as recognizing it.
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'Admit to a seat one scope of a capability built in this house, without waiting for the seat to be refused — named by the digest of the contract `identity:seats` shows for it, and by nothing else (greenhouse decisions/0597)',
            handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->admissions->admit($input, $authority),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'seat' => ['type' => 'string', 'description' => 'The fingerprint of a seat you answer for'],
                    'admits' => ['type' => 'string', 'description' => 'The digest `identity:seats` shows as `contract` for the scope to admit. It names the capability, the scope and every verb as they are declared now — no capability and no scope is ever typed, and a contract that moved since it was read admits nothing'],
                    'assertion' => [
                        'type' => 'object',
                        'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:admit {seat, admits}',
                    ],
                ],
                'required' => ['seat', 'admits'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was admitted — the error says why'],
                    'fingerprint' => ['type' => 'string', 'description' => 'The seat it was admitted to'],
                    'capability' => ['type' => 'string', 'description' => 'The capability the digest named'],
                    'granted' => ['type' => 'string', 'description' => 'The scope of that capability the digest named'],
                    'admitted' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The verbs it opens to the seat, each pinned by the contract it has now'],
                    'closed' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The seats whose building permit of that capability this admission closed (decisions/0590, rule 10)'],
                    'contract' => ['type' => 'string', 'description' => 'The digest that was approved'],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The seat\'s own scopes, which an admission never changes'],
                    'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that decided, as passkey:<id> or key:<fingerprint>'],
                    'error' => ['type' => 'string', 'description' => 'Why nothing was admitted; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // The same scope as recognizing an identity, and as admitting from a refusal.
            scopes: ['identity:enroll'],
            // Never MCP: a seat does not admit itself.
            surfaces: ['cli', 'http'],
            mutating: true,
            requiresConfirmation: true,
        );
    }

    /** One admission taken back. */
    public function withdraw(): Operation
    {
        return new Operation(
            name: 'identity:withdraw',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // It takes authority away, and admitting again gives it back: the ledger keeps both.
                Reversibility::Compensatable,
                // Deciding what a seat may do is an institutional act, in either direction.
                Authority::Privileged,
                subject: Subject::Configuration,
                rollbackContract: '`identity:admit` with the `contract` that `identity:seats` shows for that scope now',
            ),
            description: 'Take back ONE admission from a seat — one scope of one capability built in this house. It only removes authority; the seat\'s scopes and its other admissions stay, and the ledger keeps who withdrew, when, and what (greenhouse decisions/0590, rule 12)',
            handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->admissions->withdraw($input, $authority),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'seat' => ['type' => 'string', 'description' => 'The fingerprint of a seat you answer for'],
                    'capability' => ['type' => 'string', 'description' => 'The capability the admission is of, as `identity:seats` lists it under `admitted`'],
                    'scope' => ['type' => 'string', 'description' => 'The scope of that capability to take back, as `identity:seats` lists it — it names something the seat holds, never something to give'],
                    'assertion' => [
                        'type' => 'object',
                        'description' => 'Over HTTP: the passkey assertion over the challenge /webauthn/intent/options bound to identity:withdraw {seat, capability, scope}',
                    ],
                ],
                'required' => ['seat', 'capability', 'scope'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was withdrawn — the error says why'],
                    'fingerprint' => ['type' => 'string', 'description' => 'The seat it was taken from'],
                    'capability' => ['type' => 'string'],
                    'withdrawn' => ['type' => 'string', 'description' => 'The scope of that capability that was taken back'],
                    'verbs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The verbs it had opened: the seat\'s next call to any of them is refused'],
                    'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that withdrew, as passkey:<id> or key:<fingerprint>'],
                    'at' => ['type' => 'string', 'description' => 'When, as the ledger keeps it'],
                    'error' => ['type' => 'string', 'description' => 'Why nothing was withdrawn; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // The same scope as admitting: whoever decides what a seat may do decides it both ways.
            scopes: ['identity:enroll'],
            // Never MCP: a seat does not decide what it holds.
            surfaces: ['cli', 'http'],
            mutating: true,
            requiresConfirmation: true,
        );
    }

    /** The seats the caller answers for, and what each holds. */
    public function seats(): Operation
    {
        return new Operation(
            name: 'identity:seats',
            // It reads the ledger and what the house declares; it changes nothing and reaches nobody.
            effects: EffectProfile::readOnly(),
            description: 'The seats you answer for and what each holds: its scopes, what persons admitted to it of the capabilities built in this house — and whether that still stands — and the built verbs no admission covers, marked when the seat\'s own words used to open them (greenhouse decisions/0590)',
            handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->admissions->seats($authority),
            inputSchema: ['type' => 'object', 'properties' => new \stdClass()],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'seats' => [
                        'type' => 'array',
                        'description' => 'One per seat: fingerprint, label, scopes, authorized_by; `admitted` — capability, scope, who and when, and each verb as admitted, changed or gone; `unadmitted` — capability, scope, the verbs no admission covers, and ran_before: true when the seat ran them while only the declared word was asked',
                        'items' => ['type' => 'object'],
                    ],
                    'error' => ['type' => 'string'],
                ],
                'required' => ['ok'],
            ],
            // Whoever may decide a seat's frontier may read what it holds.
            scopes: ['identity:enroll'],
            // Never MCP, like every act about a seat: a seat does not read the line it answers to.
            surfaces: ['cli', 'http'],
        );
    }

    /** The key that signs takes the seat its invitation promised. */
    public function accept(): Operation
    {
        return new Operation(
            name: 'identity:accept',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // Withdrawing a seat is identity:revoke, its own governed act (decisions/0117).
                Reversibility::Irreversible,
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'Take the seat an invitation promised: the key that signs this is the key the house seats (greenhouse decisions/0499)',
            handler: fn (array $input): array => $this->invites->accept($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'invite' => ['type' => 'string', 'description' => 'The one-time secret from identity:seat — the command it printed carries it'],
                ],
                'required' => ['invite'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was seated — the error says why'],
                    'fingerprint' => ['type' => 'string', 'description' => 'The key now seated: the one that signed'],
                    'label' => ['type' => ['string', 'null'], 'description' => 'The seat\'s name, as whoever minted it called it'],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it may do'],
                    'authorized_by' => ['type' => 'string', 'description' => 'Who the seat answers to'],
                    'reason' => ['type' => 'string', 'description' => 'Why nothing was seated, as a code; absent when ok'],
                    'error' => ['type' => 'string', 'description' => 'Why nothing was seated; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // The terminal only: the key lives on the resident's machine, and the signature is the act.
            surfaces: ['cli'],
            mutating: true,
            requiresConfirmation: true,
        );
    }
}
