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

/** The operations that decide whom the house recognizes, one declaration each. */
final readonly class IdentityDescriptors
{
    /** Hold what each act runs. */
    public function __construct(private IdentityRecognitions $recognitions, private IdentityInvites $invites)
    {
    }

    /** A rooted key becomes an identity of the house. */
    public function enroll(): Operation
    {
        return new Operation(
            name: 'identity:enroll',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // A recognition is a fact once made; withdrawing it is revocation, its own
                // governed act (identity:revoke, greenhouse decisions/0117) — and a later
                // re-recognition keeps the revocation as history (decisions/0207).
                Reversibility::Irreversible,
                // Enrolling an identity decides who the house will believe as a principal — an
                // institutional act, above acting AS a user.
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'Recognize a rooted key as an institutional identity with scopes — it consumes the out-of-band root, never mints it',
            handler: fn (array $input): array => $this->recognitions->enroll($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'fingerprint' => [
                        'type' => 'string',
                        'description' => 'The key to recognize — MUST already be in the out-of-band root, or enrollment refuses it',
                    ],
                    'scopes' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'What policy grants this identity at the moment of recognition',
                    ],
                ],
                'required' => ['fingerprint', 'scopes'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was recognized — the error says why'],
                    'fingerprint' => ['type' => 'string', 'description' => 'The key now recognized'],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it may do'],
                    'authorized_by' => ['type' => 'string', 'description' => 'The verified principal that authorized the recognition, as key:<fingerprint>'],
                    'history_entries' => ['type' => 'integer', 'description' => 'How many prior states the ledger keeps for this key after this recognition — 0 on a first enrollment; a re-recognition pushes the state it replaces onto the entry\'s history and erases nothing (greenhouse decisions/0207)'],
                    'admissions_dropped' => ['type' => 'integer', 'description' => 'Present when this recognition was laid over a seat persons had admitted built capabilities to: how many of those admissions it dropped — a typed list saw no contract (greenhouse decisions/0590)'],
                    'previously_revoked_by' => ['type' => 'string', 'description' => 'Present only when this recognition re-recognizes a key whose standing entry was revoked: the principal that revoked it, as key:<fingerprint>'],
                    'error' => ['type' => 'string', 'description' => 'Why enrollment did not happen; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // The gate enforces this on a permission-aware surface: only a principal that carries
            // identity:enroll may enroll another. Without it the door would be open on HTTP.
            scopes: ['identity:enroll'],
            surfaces: ['cli', 'tui', 'mcp', 'http'],
            mutating: true,
            // The signature names WHO is recognizing: only a verified principal with the
            // identity:enroll scope may enroll another, and the signed payload binds this call.
            requiresConfirmation: true,
        );
    }

    /** A recognized key stops being admitted. */
    public function revoke(): Operation
    {
        return new Operation(
            name: 'identity:revoke',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // A revocation is itself a fact laid over the recognition; withdrawing THAT would
                // be its own act. The enrollment is never erased (greenhouse decisions/0117).
                Reversibility::Irreversible,
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'Revoke a key the house recognized — the enrollment fact stays for the audit trail; the key is no longer admitted',
            handler: fn (array $input): array => $this->recognitions->revoke($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'fingerprint' => [
                        'type' => 'string',
                        'description' => 'The recognized key to revoke — revocation refuses one that was never enrolled',
                    ],
                ],
                'required' => ['fingerprint'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when there was no live recognition to revoke — the error says so'],
                    'fingerprint' => ['type' => 'string', 'description' => 'The key no longer admitted'],
                    'revoked_by' => ['type' => 'string', 'description' => 'The verified principal that authorized the revocation, as key:<fingerprint>'],
                    'error' => ['type' => 'string', 'description' => 'Why revocation did not happen; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            scopes: ['identity:revoke'],
            surfaces: ['cli', 'tui', 'mcp', 'http'],
            mutating: true,
            // The signature names WHO revokes: only a verified principal with identity:revoke may,
            // and the signed payload binds this fingerprint.
            requiresConfirmation: true,
        );
    }

    /** The first signer of an empty house becomes its root. */
    public function bootstrap(): Operation
    {
        return new Operation(
            name: 'identity:bootstrap',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                // The ONLY act that mints a root — deliberately its own scary door, so
                // identity:enroll never has to (greenhouse decisions/0119). Bounded hard: opt-in,
                // greenfield only, self only, sealed after the first.
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'First-run only: the first signer self-enrolls as root of an EMPTY house that opted in — the one act that mints a root, sealed forever after',
            handler: fn (array $input): array => $this->recognitions->bootstrap($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'scopes' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'What the first identity may do — it recognizes its OWN signing key, no other',
                    ],
                ],
                'required' => ['scopes'],
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when the house is not a greenfield that opted in — the error says why'],
                    'fingerprint' => ['type' => 'string', 'description' => 'The signing key, now the root of this house'],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it may do'],
                    'error' => ['type' => 'string', 'description' => 'Why bootstrap did not happen; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            scopes: ['identity:bootstrap'],
            surfaces: ['cli', 'tui', 'mcp', 'http'],
            mutating: true,
            requiresConfirmation: true,
        );
    }

    /** A one-time invitation for a person's passkey. */
    public function invite(): Operation
    {
        return new Operation(
            name: 'identity:invite',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                // Once spent, the credential it admitted stays rooted; an unspent one expires on its own.
                Reversibility::Irreversible,
                // It answers, in advance, for a passkey that does not exist yet — the root of trust a
                // recognition consumes (greenhouse decisions/0498).
                Authority::Privileged,
                subject: Subject::Configuration,
            ),
            description: 'Mint a one-time invitation: the passkey that redeems it is enrolled in the same ceremony, vouched by the key that signed this',
            handler: fn (array $input, ?InvocationContext $context = null): array => $this->invites->invite($input, $context),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'scopes' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'What the invited passkey may do — omitted, what the installed capabilities declare their operator needs, plus identity:enroll',
                    ],
                ],
                // NOTHING IT DOES NOT DECLARE (greenhouse decisions/0616). Its scopes are optional and their default
                // is the widest thing this operation can mint — in a house with a panel, its administrator's. A
                // flag the terminal dropped in silence (`--scope=agent:read`, mistyped) left them unset, so whoever
                // meant to narrow the invitation delegated the most. A flag it does not know is now an error.
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when nothing was minted — the error says why'],
                    'path' => ['type' => 'string', 'description' => 'Where to open it: the enroll page, carrying the one-time secret'],
                    'url' => ['type' => 'string', 'description' => 'The same path on the host `php bin/coa serve` answers by default'],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the passkey that redeems it will hold'],
                    'vouched_by' => ['type' => 'string', 'description' => 'The key that answers for it, as key:<fingerprint>'],
                    'expires_at' => ['type' => 'string', 'description' => 'When it stops admitting anybody'],
                    'error' => ['type' => 'string', 'description' => 'Why nothing was minted; absent when ok'],
                ],
                'required' => ['ok'],
            ],
            // The same scope as recognizing an identity: an invitation IS a recognition, deferred.
            scopes: ['identity:enroll'],
            // The terminal only: its secret is shown once, to whoever signed — never to an agent, never
            // to a web request (greenhouse decisions/0498).
            surfaces: ['cli', 'tui'],
            mutating: true,
            requiresConfirmation: true,
        );
    }
}
