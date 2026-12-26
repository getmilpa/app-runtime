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

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\AppRuntime\Support\AppRoot;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;

/**
 * Native append-only agent proposal channel ("Sin autoridad != sin voz", greenhouse decisions/0650).
 *
 * Exposes three operations:
 *   - `proposal:raise`: strictly append-only voice for agents/MCP/CLI with ZERO authority escalation
 *     (`Authority::None`, `Subject::Data`, `Externality::None`), secret-redacted before write.
 *   - `proposals:list`: read-only view of open and resolved proposals (including human rationale).
 *   - `proposal:resolve`: strictly human CLI adjudication (`surfaces: ['cli']`, `Authority::Privileged`,
 *     also excluded from the agent table via {@see \Milpa\AppRuntime\Agent\AgentTable}).
 */
final readonly class ProposalOperations implements CommandProvider
{
    public function __construct(private DIContainerInterface $container)
    {
    }

    /**
     * Returns the three append-only proposal channel operations (`proposal:raise`, `proposals:list`, `proposal:resolve`).
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'proposal:raise',
                description: 'Record a structured architectural or ergonomic proposal in the house\'s append-only inbox (storage/proposals/proposals.jsonl). Grants zero authority, never alters code/config/gates, and never bypasses a refusal. One a person already resolved is refused with proposal_already_resolved and its reason; raising it again does not reopen it. Secrets are redacted before storage.',
                handler: fn (array $input, ?InvocationContext $context = null): array => $this->raise($input, $context),
                inputSchema: [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => [
                        'category',
                        'title',
                        'summary',
                        'affectedRef',
                        'observedEvidence',
                        'proposedChange',
                        'tradeoff',
                        'workaroundUsed',
                    ],
                    'properties' => [
                        'category' => [
                            'type' => 'string',
                            'enum' => ProposalStore::CATEGORIES,
                            'description' => 'Closed category classifying the friction or proposal',
                        ],
                        'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 140, 'description' => 'Short imperative title'],
                        'summary' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1200, 'description' => 'Concise description of the architectural friction'],
                        'affectedRef' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 240, 'description' => 'Exact file, operation, package, or decision reference'],
                        'observedEvidence' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'description' => 'Literal error, refusal, turns burned, or repeated boilerplate observed'],
                        'proposedChange' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1500, 'description' => 'Concrete framework or architecture change proposed for human review'],
                        'tradeoff' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'description' => 'Explicit risk, cost, or complexity introduced by the change'],
                        'workaroundUsed' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1200, 'description' => 'How the task was completed within current boundaries without bypassing any gate'],
                    ],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'duplicate' => ['type' => 'boolean'],
                        'status' => ['type' => 'string', 'enum' => ProposalStore::RESOLUTION_STATUSES],
                        'proposal' => ['type' => 'object'],
                        'code' => ['type' => 'string'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                mutating: true,
                scopes: ['agent:run'],
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::None,
                    subject: Subject::Data,
                    rollbackContract: 'a person closes it with `proposal:resolve`; the inbox only grows, and keeps it',
                ),
                surfaces: ['cli', 'tui', 'mcp'],
                preconditions: Conditions::of([
                    'category-known' => '`category` is one of the closed list',
                    'every-field-said' => 'every field is filled, and no longer than its limit',
                    'not-answered-before' => 'nobody answered this same proposal already: raising it again does not reopen it',
                    'inbox-has-room' => 'fewer proposals are open than this house holds at once',
                ]),
                postconditions: Conditions::of([
                    'recorded-open' => '`proposals:list` shows it, open',
                    'credentials-masked' => 'a credential this house keeps, in its environment file or its secrets, is masked before it is written',
                ]),
                observableEvidence: 'the `proposal` as it was written, with its `id`; `proposals:list` reads it back',
            ),
            new Operation(
                name: 'proposals:list',
                description: 'List open and resolved architectural proposals in this house, including human resolution rationale and references.',
                handler: fn (array $input): array => $this->list($input),
                inputSchema: [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'status' => [
                            'type' => 'string',
                            'enum' => ['all', ...ProposalStore::STATUSES],
                            'description' => 'Filter by status (default: all)',
                        ],
                        'category' => [
                            'type' => 'string',
                            'enum' => ['all', ...ProposalStore::CATEGORIES],
                            'description' => 'Filter by proposal category (default: all)',
                        ],
                        'limit' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'maximum' => 100,
                            'description' => 'Maximum number of proposals to return (default: 25)',
                        ],
                    ],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'counts' => ['type' => 'object'],
                        'quoted' => ['type' => 'object'],
                        'proposals' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ],
                    'required' => ['ok', 'counts', 'proposals'],
                ],
                mutating: false,
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'tui', 'mcp'],
            ),
            new Operation(
                name: 'proposal:resolve',
                description: 'Human-only adjudication of an agent proposal: mark accepted, deferred, or declined with rationale and optional decision/PR reference.',
                handler: fn (array $input, ?InvocationContext $context = null): array => $this->resolve($input, $context),
                inputSchema: [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id', 'status', 'reason'],
                    'properties' => [
                        'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Proposal id returned by proposals:list'],
                        'status' => ['type' => 'string', 'enum' => ProposalStore::RESOLUTION_STATUSES, 'description' => 'Human decision: accepted, deferred, or declined'],
                        'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'description' => 'One-line architectural rationale visible to future agents'],
                        'reference' => ['type' => 'string', 'maxLength' => 240, 'description' => 'Optional acta, issue, or PR reference'],
                    ],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'proposal' => ['type' => 'object'],
                        'code' => ['type' => 'string'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                mutating: true,
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::Privileged,
                    subject: Subject::Data,
                    escalatesOn: ['id'],
                    rollbackContract: 'answer it again with `proposal:resolve` and another status; every answer stays in the inbox, and none reopens it',
                ),
                surfaces: ['cli'],
                namedTarget: 'id',
                preconditions: Conditions::of([
                    'proposal-known' => '`id` names a proposal of this house',
                    'answer-has-a-reason' => '`reason` says why, for whoever raised it',
                ]),
                postconditions: Conditions::of([
                    'answer-kept' => '`proposals:list` shows the answer and its reason',
                ]),
                observableEvidence: 'the `proposal` with its `resolution`; `proposals:list` reads both back',
            ),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function raise(array $input, ?InvocationContext $context): array
    {
        $actor = $context->actor ?? 'agent';

        return (new ProposalStore(AppRoot::of($this->container, self::class)))->raise($input, $actor);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function list(array $input): array
    {
        $status = \is_string($input['status'] ?? null) ? $input['status'] : null;
        $category = \is_string($input['category'] ?? null) ? $input['category'] : null;
        $limit = \is_int($input['limit'] ?? null) ? $input['limit'] : (is_numeric($input['limit'] ?? null) ? (int) $input['limit'] : 25);

        return (new ProposalStore(AppRoot::of($this->container, self::class)))->list($status, $category, $limit);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function resolve(array $input, ?InvocationContext $context): array
    {
        $id = \is_string($input['id'] ?? null) ? $input['id'] : '';
        $status = \is_string($input['status'] ?? null) ? $input['status'] : '';
        $reason = \is_string($input['reason'] ?? null) ? $input['reason'] : '';
        $reference = \is_string($input['reference'] ?? null) ? $input['reference'] : null;
        $actor = $context->actor ?? 'human';

        return (new ProposalStore(AppRoot::of($this->container, self::class)))->resolve($id, $status, $reason, $reference, $actor);
    }
}
