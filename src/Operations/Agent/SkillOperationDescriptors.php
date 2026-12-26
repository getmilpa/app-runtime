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

use Milpa\AppRuntime\Operations\Conditions;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;

/**
 * The operations over the guidance an app carries: its skills, and the specialist roles that preload them.
 */
final readonly class SkillOperationDescriptors
{
    /**
     * @param \Closure(string): array<string, mixed> $load   hands the model a skill's body
     * @param \Closure(): array<string, mixed>       $list   every skill this app carries
     * @param SkillShelf                             $skills what a person invokes, whatever the model is barred from
     * @param RoleShelf                              $roles  the specialists that preload them
     */
    public function __construct(private \Closure $load, private \Closure $list, private SkillShelf $skills, private RoleShelf $roles)
    {
    }

    /**
     * The declarations, in the order the catalogue lists them.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'skill:load',
                description: 'Load a skill by name and follow its instructions for this task. Call this when a listed skill matches what you are about to do — its guidance is the real next step, not optional.',
                handler: fn (array $input): array => ($this->load)((string) ($input['name'] ?? '')),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'the skill name, e.g. governed-discovery'],
                    ],
                    'required' => ['name'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'name' => ['type' => 'string'],
                        'body' => ['type' => 'string', 'description' => 'the full skill instructions to follow'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads a local skill file: changes nothing, reaches nobody.
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'skill:invoke',
                description: 'A human runs a user-invocable skill: returns its body to put in front of the agent. Never offered to the model — the model\'s own bar is skill:load.',
                handler: fn (array $input): array => $this->skills->invoke((string) ($input['name'] ?? '')),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'the skill name, e.g. <skill>'],
                    ],
                    'required' => ['name'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'name' => ['type' => 'string'],
                        'body' => ['type' => 'string', 'description' => 'the full skill instructions, wrapped exactly as skill:load wraps them'],
                        'error' => ['type' => 'string'],
                    ],
                    'required' => ['ok'],
                ],
                // Reads a local skill file: changes nothing, reaches nobody.
                effects: EffectProfile::readOnly(),
                mutating: false,
                // THE INVOKER COMES FROM THE SURFACE, never from an argument (greenhouse
                // decisions/0202, review). The first cut let `skill:load` take `by: human` — and the
                // model fills the arguments of every tool on its table, so the human's door was a word
                // the model could say. So the human's door is its own operation on the human's
                // surfaces, and `AgentTable::ADJUDICAN` keeps it off the model's table: `skill:load`
                // stays the model's bar, with the same contract it had before.
                surfaces: ['cli', 'tui', 'mcp', 'http'],
                // DRIVING THE AGENT IS A SCOPED ACT (greenhouse decisions/0208): putting a skill in
                // front of the agent steers the run, so over a surface with a policy it takes the
                // same `agent:run` that `agent` itself takes. The `*` wildcard keeps admitting.
                scopes: ['agent:run'],
            ),
            new Operation(
                name: 'skill:list',
                description: 'The skills this app carries — each one\'s name, description, and who may invoke it (the agent, the human, or both). A skill guides judgment; it is not a tool that runs.',
                handler: fn (array $input): array => ($this->list)(),
                inputSchema: ['type' => 'object', 'properties' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'skills' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'description' => ['type' => 'string'],
                                    'modelInvocable' => ['type' => 'boolean', 'description' => 'The agent may reach for it on its own'],
                                    'userInvocable' => ['type' => 'boolean', 'description' => 'The human may invoke it directly'],
                                    'bodyChars' => ['type' => 'integer', 'description' => 'Size of the full instructions loaded on demand'],
                                    'origin' => ['type' => 'string', 'description' => 'Where this skill came from: house or package name'],
                                    'requires' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tool names that must be offered before this skill is advertised'],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['ok'],
                ],
                // Reads the app's skills directory: changes nothing, reaches nobody.
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'agent:role:list',
                description: 'The specialized agent roles this app declares — each with the skills it preloads and the tools it is denied. A role names authority that already governs; the skills only suggest.',
                handler: fn (array $input): array => $this->roles->list(),
                inputSchema: ['type' => 'object', 'properties' => []],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'ok' => ['type' => 'boolean'],
                        'roles' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'origin' => ['type' => 'string'],
                                    'produces' => ['type' => ['string', 'null']],
                                    'deny' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'first' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'skills' => ['type' => 'array', 'items' => ['type' => 'string']],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['ok'],
                ],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'agent:role:declare',
                description: 'Compose a specialist agent: write .milpa/agents/<name>.md from a name, a brief (prompt), the skills it preloads, the tools it is denied, and what it produces. A role names authority that already governs — a role without a brief is a muzzle, not a specialist, and is refused.',
                handler: fn (array $input): array => $this->roles->declare($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'lowercase letters, numbers, hyphens'],
                        'prompt' => ['type' => 'string', 'description' => 'the brief — who this specialist is and how it works'],
                        'skills' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'skills it preloads (they suggest)'],
                        'deny' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'tools withdrawn from its catalogue (this governs)'],
                        'produces' => ['type' => 'string', 'description' => 'the artifact kind its answer is checked against, if any'],
                    ],
                    'required' => ['name', 'prompt'],
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => ['ok' => ['type' => 'boolean'], 'name' => ['type' => 'string'], 'path' => ['type' => 'string'], 'error' => ['type' => 'string']],
                    'required' => ['ok'],
                ],
                mutating: true,
                // Writes one role file the operator owns: a local persistent change, no third party,
                // undone by editing or deleting the file.
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::WriteAsUser,
                    subject: Subject::None,
                    rollbackContract: 'declare it again with `agent:role:declare` and its previous brief, or delete .milpa/agents/<name>.md',
                ),
                preconditions: Conditions::of([
                    'name-is-a-name' => '`name` is lowercase letters, numbers and single hyphens, never a path',
                    'brief-said' => '`prompt` says who the specialist is: a role with restrictions and no brief is refused',
                ]),
                postconditions: Conditions::of([
                    'role-reads-back' => '`agent:role:list` shows the role',
                ]),
                observableEvidence: '`path` names the file written; `agent:role:list` shows what the role declares',
            ),
        ];
    }
}
