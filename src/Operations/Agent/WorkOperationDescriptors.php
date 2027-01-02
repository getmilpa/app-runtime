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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\CandidateProjection;
use Milpa\AppRuntime\Entity\SeedOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;

/**
 * The operations that read the work of a session: its candidate, its evidence, its state, its entities, its owner.
 */
final readonly class WorkOperationDescriptors
{
    /** @param \Closure(): ?SessionStore $sessionStore where this app keeps its sessions, asked when an operation runs */
    public function __construct(
        private DIContainerInterface $container,
        private \Closure $sessionStore,
        private SessionFacts $facts,
    ) {
    }

    /**
     * The declarations, in the order the catalogue lists them.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            // A session read needs the agent capability, but never a model/provider.
            ...(Capabilities::installed('agent') ? [new Operation(
                name: 'candidate:state',
                description: 'Read the current location and byte continuity of a producer-verified single-file trial candidate. A next operation still needs native permission and a fresh state check.',
                handler: fn (array $input): array => CandidateProjection::read($input, $this->container, $this->sessionStore, evidence: false),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => ['type' => 'string', 'description' => 'The session containing the producer and trial receipts'],
                        'workspace' => ['type' => 'string', 'description' => 'The workspace returned by edit or implement'],
                    ],
                    'required' => ['session', 'workspace'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'session' => ['type' => 'string'],
                        'workspace' => ['type' => 'string'],
                        'state' => ['type' => 'string', 'enum' => ['pending', 'promoted', 'contradicted', 'indeterminate']],
                        'reason' => ['type' => 'string'],
                        'artifact' => ['type' => ['object', 'null'], 'description' => 'Candidate path and SHA-256 from its recorded judgment'],
                        'verification' => ['type' => ['object', 'null'], 'description' => 'Producer declaration only; may describe conformance without behavior testing'],
                        'evidence' => ['type' => ['object', 'array'], 'description' => 'Receipt references when known, otherwise an empty array'],
                        'inputScope' => ['type' => 'string'],
                        'authorization' => ['type' => 'string', 'enum' => ['not_evaluated']],
                        'next' => ['type' => ['object', 'null'], 'description' => 'An existing operation and arguments, with requiresRecheck=true; never permission'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                effects: EffectProfile::readOnly(),
                scopes: ['agent:read'],
                surfaces: ['cli', 'tui', 'mcp'],
            ), new Operation(
                name: 'acceptance:evidence',
                description: 'Read current candidate, requested test scope and immutable screen review evidence. Full diagnostics remain in the referenced session receipt. This read neither approves nor activates anything.',
                handler: fn (array $input): array => CandidateProjection::read($input, $this->container, $this->sessionStore, evidence: true),
                inputSchema: [
                    'type' => 'object',
                    'required' => ['session', 'workspace', 'test', 'screen'],
                    'properties' => [
                        'session' => ['type' => 'string'],
                        'workspace' => ['type' => 'string', 'description' => 'The edit/implement candidate workspace, not the test workspace'],
                        'test' => ['type' => 'object', 'required' => ['path', 'filter'], 'additionalProperties' => false,
                            'properties' => ['path' => ['type' => 'string'], 'filter' => ['type' => 'string']]],
                        'screen' => ['type' => 'object', 'required' => ['name', 'type'],
                            'properties' => ['name' => ['type' => 'string'], 'type' => ['type' => 'string'], 'definition' => ['type' => 'object']]],
                    ],
                ],
                outputSchema: ['type' => 'object', 'required' => ['ok'], 'properties' => [
                    'ok' => ['type' => 'boolean'], 'session' => ['type' => 'string'],
                    'schema' => ['type' => 'string'],
                    'state' => ['type' => 'string', 'enum' => ['current_evidence', 'historical_evidence', 'failed', 'incomplete', 'indeterminate']],
                    'authorization' => ['type' => 'string', 'enum' => ['not_evaluated']],
                    'humanApproval' => ['type' => 'string', 'enum' => ['not_recorded']],
                    'scope' => ['type' => 'object'], 'candidate' => ['type' => ['object', 'null']],
                    'test' => ['type' => 'object'], 'screen' => ['type' => 'object'],
                    'reason' => ['type' => 'string'], 'error' => ['type' => 'string'],
                ]],
                effects: EffectProfile::readOnly(),
                scopes: ['agent:read'],
                surfaces: ['cli', 'tui', 'mcp'],
            )] : []),
            new Operation(
                name: 'work:snapshot',
                description: 'Where the WORK stands in one call, derived from the session\'s own stream plus live open trial diffs on disk: objective, closure, open_trials (when any remain unpromoted), materialized, verified, blocked, unclosable, next executable actions, and the house debt — so nothing is re-derived by re-reading files (greenhouse decisions/0187, D-06)',
                handler: fn (array $input): array => $this->facts->workSnapshot($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session whose work state should be derived',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'session' => ['type' => 'string'],
                        'objective' => ['type' => 'string', 'description' => 'The plan of record — the criterion the rest is judged by'],
                        'open_trials' => [
                            'type' => 'array',
                            'description' => 'Live trial workspaces touched by this session that still have unpromoted file diffs on disk (omitted when none exist)',
                            'items' => [
                                'type' => 'object',
                                'required' => ['workspace', 'files'],
                                'properties' => [
                                    'workspace' => ['type' => 'string'],
                                    'files' => ['type' => 'array', 'items' => ['type' => 'string']],
                                ],
                            ],
                        ],
                        'materialized' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Artifacts a mutating call\'s own ok:true proved into being'],
                        'verified' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Artifacts whose latest producer-declared verdict is still positive'],
                        'blocked' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'What a human must decide: the pending question and any blocked todo'],
                        'unclosable' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Todos whose weakest named artifact is not verified — the completion gate would reject the claim'],
                        'nextExecutableActions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What recovery may act on: artifacts still needing work and open todos'],
                        'houseDebt' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Framework gaps the house itself signalled this session'],
                        'closure' => ['type' => 'object', 'description' => 'The verdict the house would record if the leg ended now: verified, reasons, scope and — while it does not close — objectives, one row per todo, verb or artifact with its last change, where that change is (admission), its current verification and what it is missing'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads the session's own stream and derives: it changes nothing, reaches nobody,
                // spends no authority — the same contract as house:context, over work instead of structure.
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'the answer itself: stream-derived fields (materialized, verified, blocked, house debt, closure) plus live open trial diffs on disk when any remain unpromoted',
            ),
            // The rows a work is born with (greenhouse decisions/0574): declared, and the house seeds them.
            ...(new SeedOperations($this->container))->operations(),
            new Operation(
                name: 'entity:contract',
                description: 'The semantics of a generated entity, PROVEN by execution: mutability (immutable/mutable), update semantics (replace_entity/mutate_in_place) and the identity it persists by — so an implementation is judged against what the house actually created, not against what the model assumed (greenhouse decisions/0187, D-04)',
                handler: fn (array $input): array => $this->facts->entityContract($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'class' => [
                            'type' => 'string',
                            'description' => 'The entity by its short name, e.g. <Entity> — or <Plugin>/<Entity> when two plugins have one (its class also works)',
                        ],
                    ],
                    'required' => ['class'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'class' => ['type' => 'string'],
                        'mutability' => ['type' => 'string', 'description' => 'immutable or mutable — proven by mutating a throwaway instance, not read off the readonly keyword'],
                        'updateSemantics' => ['type' => 'string', 'description' => 'replace_entity for an immutable entity, mutate_in_place for a mutable one'],
                        'persistenceIdentity' => ['type' => ['string', 'null'], 'description' => 'The field the entity persists by, `id` when it declares one'],
                        'probed' => ['type' => 'boolean'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reflects the class and mutates a DISCARDED instance to decide mutability: it reads
                // the class, changes nothing the app can see, spends no authority.
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
                observableEvidence: 'the answer itself: mutability is whatever PHP did to a throwaway instance — a readonly entity reports immutable because its second write threw the same Error the agent hit; a plain one reports mutable because the write landed',
            ),
            new Operation(
                name: 'session:owner',
                description: 'Who the house recognizes as this session\'s verified owner right now — re-verified live, or the system user when none',
                handler: fn (array $input): array => $this->facts->ownerOf($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'session' => [
                            'type' => 'string',
                            'description' => 'The session to read the recognized owner of',
                            'x-milpa-source' => ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'],
                        ],
                    ],
                    'required' => ['session'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'session' => ['type' => 'string'],
                        'verified' => ['type' => 'boolean', 'description' => 'True only when a signature was re-verified live and its signer is recognized'],
                        'owner' => ['type' => ['string', 'null'], 'description' => 'The recognized principal as key:<fingerprint>, or null for the system user'],
                        'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the recognized owner may do'],
                        'note' => ['type' => 'string', 'description' => 'Why there is no verified owner, when there is not'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // A projection may not proclaim what only the house can verify: it RE-VERIFIES the
                // stored assertion live and reports the fact, so a surface can show identity without
                // inventing it (greenhouse decisions/0117). It reads, reaches nobody, changes nothing.
                effects: EffectProfile::readOnly(),
                // Reading a session's owner is authority, not a public read (greenhouse decisions/0082, security debt D-1).
                scopes: ['agent:read'],
            ),
        ];
    }
}
