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

use Milpa\AppRuntime\Agent\Artifact\ArtifactRegistry;
use Milpa\AppRuntime\Agent\Role\AgentRole;
use Milpa\AppRuntime\Agent\Role\RoleRegistry;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;

/**
 * Declarative operation contracts for sub-agent delegation, resumption, messaging, and role discovery.
 *
 * @internal
 */
final readonly class SubAgentDescriptors
{
    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $spawn   handler for `agent_spawn`
     * @param \Closure(array<string, mixed>): array<string, mixed> $resume  handler for `agent_resume`
     * @param \Closure(array<string, mixed>): array<string, mixed> $message handler for `agent_message`
     */
    public function __construct(
        private RoleRegistry $roles,
        private ArtifactRegistry $artifacts,
        private \Closure $spawn,
        private \Closure $resume,
        private \Closure $message,
    ) {
    }

    /**
     * All four delegation operations in canonical order.
     *
     * @return list<Operation>
     */
    public function all(): array
    {
        return [$this->spawn(), $this->resume(), $this->message(), $this->roles()];
    }

    /** Operation descriptor for spawning a child session with fresh context. */
    public function spawn(): Operation
    {
        return new Operation(
            'agent_spawn',
            'Delegate a sub-task to a sub-agent with a fresh context. The sub-agent does not see this '
            . 'conversation: give it in `brief` everything it needs (the goal, concrete paths, '
            . 'constraints) and in `done_when` how it will know it has finished. It returns its final '
            . 'report, never its history. Useful when a sub-task is self-contained and this conversation '
            . 'cares about its result, not about how it got there.',
            $this->spawn,
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'brief' => [
                        'type' => 'string',
                        'description' => 'The whole assignment: the goal, the inputs (paths, not pasted content) and '
                            . 'the constraints. NUMBER IT: what is numbered arrives, and what hangs after the list is '
                            . 'lost — measured, 8/8 against 1/8.',
                    ],
                    'done_when' => [
                        'type' => 'string',
                        'description' => 'OPTIONAL, and only if you can name a fact the sub-agent can check WITH THE '
                            . 'TOOLS IT HAS. A criterion it cannot reach is worse than none: it leaves it looking for a '
                            . 'state that never comes. When in doubt, leave it out.',
                    ],
                    'must' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Obligations the sub-agent must ALWAYS meet, one per item '
                            . '(e.g. «write a plan before you start»). They go apart from the brief because they '
                            . 'arrive guaranteed: the system numbers them and puts them at the end of the assignment. '
                            . 'Measured, an obligation of order given this way is met 8/8. For a PROHIBITION prefer '
                            . '`deny`, which enforces it; for a hard guarantee of order, `first`.',
                    ],
                    'deny' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Tools the sub-agent must NOT have, by name (e.g. «plugins_lock»). It is '
                            . 'not a request: they leave its catalogue and it cannot call them. Prefer this to asking '
                            . 'in `must` — what is asked for is met less often than what does not exist.',
                    ],
                    'first' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Tools the sub-agent has to run BEFORE any other, by name (e.g. «plan»). '
                            . 'It is not a request: until they have run, the rest of its calls do not proceed. It is '
                            . 'the enforced form of «do X before you start» — asking in `must` delivers the sentence, '
                            . 'this changes what it can do.',
                    ],
                    'role' => $this->roleSchema(),
                    'produces' => [
                        'type' => 'string',
                        'enum' => $this->artifacts->kinds(),
                        'description' => 'Optional, and PREFER IT over describing a format in the brief: the '
                            . 'artifact the sub-agent must deliver. The system tells it the exact shape, CHECKS what '
                            . 'comes back and hands it back to fix if it does not comply — so what reaches you '
                            . 'already has that shape and you read it field by field instead of interpreting it. '
                            . 'A format asked for in prose is checked by nobody.',
                    ],
                ],
                'required' => ['brief'],
            ],
            mutating: false,
            requiresConfirmation: true,
            effects: self::delegationEffects(),
        );
    }

    /** Operation descriptor for resuming a paused child session with its own history. */
    public function resume(): Operation
    {
        return new Operation(
            'agent_resume',
            'Resume a sub-agent that was left paused and whose question has already been answered. It '
            . 'runs with its own history — resuming is not re-delegating — and returns its new report. Use '
            . 'the sub_session that agent_spawn gave you back.',
            $this->resume,
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'sub_session' => [
                        'type' => 'string',
                        'description' => 'The id of the child session that agent_spawn returned.',
                    ],
                ],
                'required' => ['sub_session'],
            ],
            mutating: false,
            requiresConfirmation: true,
            effects: self::delegationEffects(),
        );
    }

    /** Operation descriptor for sending an informational message along the session tree. */
    public function message(): Operation
    {
        return new Operation(
            'agent_message',
            'Send a message to another session in this tree: a sub-agent of yours, or whoever '
            . 'delegated to you. Use it to correct mid-task, to pass on something you learned after '
            . 'delegating, or to say something without waiting to finish. IT CARRIES INFORMATION, '
            . 'NOT PERMISSIONS: it authorises nothing, raises no autonomy and answers no pending '
            . 'question.',
            $this->message,
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'to' => [
                        'type' => 'string',
                        'description' => 'The target session id: a sub-agent of yours, or whoever delegated to you.',
                    ],
                    'message' => [
                        'type' => 'string',
                        'description' => 'What you want to tell them. It reaches their conversation marked as coming from you.',
                    ],
                ],
                'required' => ['to', 'message'],
            ],
            mutating: false,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );
    }

    /** Operation descriptor for listing the specialists this app declares and their origins. */
    public function roles(): Operation
    {
        return new Operation(
            'agent:roles',
            'The specialists this app can delegate to, and where each one came from.',
            fn (): array => [
                'ok' => true,
                'roles' => array_map(
                    static fn (AgentRole $role): array => $role->toArray(),
                    $this->roles->all(),
                ),
                'collisions' => $this->roles->collisions(),
            ],
            mutating: false,
            effects: EffectProfile::readOnly(),
            surfaces: ['cli', 'tui', 'mcp'],
        );
    }

    /**
     * The roles this app declares, by name, or that there are none: a free phrase was never one of them.
     *
     * @return array{type: string, enum?: list<string>, description: string}
     */
    private function roleSchema(): array
    {
        $declared = $this->roles->names();
        if ($declared === []) {
            return ['type' => 'string', 'description' => 'Optional declared role name. This app declares no roles — omit this field.'];
        }

        return [
            'type' => 'string',
            'enum' => $declared,
            'description' => 'Optional: the declared role the sub-agent works as, by name. A role brings its own '
                . 'prompt and restrictions. Omit this field to delegate without one.',
        ];
    }

    /** Shared EffectProfile for spawning and resuming a child session. */
    private static function delegationEffects(): EffectProfile
    {
        return new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::Irreversible,
            Authority::WriteAsUser,
            subject: Subject::Executable,
        );
    }
}
