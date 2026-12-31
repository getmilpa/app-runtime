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

use Milpa\AppRuntime\Operations\SessionArgumentOperation;
use Milpa\AppRuntime\Operations\SessionResultOperation;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * The operations that read a session, one declaration each.
 *
 * SHOWING A READ DOES NOT GRANT THE RIGHT TO READ IT (greenhouse decisions/0082): the facts of a session belong to the
 * actor that runs it. Without scopes the HTTP policy is not even asked, and `config/http.php` was a list of public
 * things (evidence/0318). Any of the two scopes reads: the token that answers keeps reading, and a read-only token
 * exists at last. The observation asks for `agent:read` alone.
 */
final readonly class SessionReadDescriptors
{
    /** Who may read a session: whoever reads, and whoever answers. */
    private const array READERS = ['agent:read', 'agent:answer'];

    /** Hold what each read runs. */
    public function __construct(private SessionReadings $readings, private SessionPages $pages, private SessionBoard $board)
    {
    }

    /** The sessions of this app, one row each. */
    public function sessions(): Operation
    {
        return new Operation(
            name: 'agent:sessions',
            scopes: self::READERS,
            effects: EffectProfile::readOnly(),
            description: 'The agent sessions of this app, and where each one stands',
            handler: fn (array $input): array => $this->readings->all(),
            inputSchema: ['type' => 'object', 'properties' => []],
            // WHAT COMES BACK — because three other operations demand a `session` and nothing in
            // the catalogue said where one comes from (evidence/0095). The chain already ran:
            // this returns rows keyed `session` and `agent:show`, `agent:board` and
            // `agent:timeline` ask for exactly that key. It was true and unpublished, so an
            // agent could plan one call and never two.
            //
            // Declared against the command's real output, never against what the shape looks
            // like it should be: an outputSchema that lies is worse than none, since a reader
            // plans against it. `enum` values are the AutonomyMode cases and the three arms of
            // the state match below — read, not guessed.
            outputSchema: [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean', 'description' => 'False when this app has nowhere to store sessions'],
                    'total' => ['type' => 'integer', 'description' => 'How many sessions were read'],
                    'error' => ['type' => 'string', 'description' => 'Why the listing could not be produced; absent when ok'],
                    'sessions' => [
                        'type' => 'array',
                        'description' => 'One row per session, newest first as the store yields them',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'session' => ['type' => 'string', 'description' => 'The session identifier — what agent:show, agent:board and agent:timeline ask for'],
                                'goal' => ['type' => 'string', 'description' => 'What the session was opened to achieve'],
                                'mode' => ['type' => 'string', 'enum' => ['ask', 'acknowledge', 'auto'], 'description' => 'How much autonomy it was granted'],
                                'turns' => ['type' => 'integer', 'description' => 'How many turns it has taken'],
                                'state' => ['type' => 'string', 'enum' => ['viva', 'esperando respuesta', 'terminada'], 'description' => 'Where it stands right now'],
                                'pending' => ['type' => 'integer', 'description' => 'Todos still open'],
                                'unexplained' => ['type' => 'integer', 'description' => 'Work done that no card explains'],
                            ],
                            'required' => ['session', 'goal', 'mode', 'turns', 'state', 'pending', 'unexplained'],
                        ],
                    ],
                ],
                // Only `ok` survives both arms: the failure arm returns `error` and no listing.
                'required' => ['ok'],
            ],
            mutating: false,
        );
    }

    /** One session whole. */
    public function show(): Operation
    {
        return new Operation(
            name: 'agent:show',
            scopes: self::READERS,
            effects: EffectProfile::readOnly(),
            description: 'Everything known about one session: goal, plan, todos, permissions and how it ended',
            handler: fn (array $input): array => $this->readings->show($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                ],
                'required' => ['session'],
            ],
            mutating: false,
        );
    }

    /** What happened in a session, for a surface to paint. */
    public function timeline(): Operation
    {
        return new Operation(
            name: 'agent:timeline',
            scopes: self::READERS,
            effects: EffectProfile::readOnly(),
            description: 'What happened in a session, translated for a surface to paint: cards, plan and closing',
            handler: fn (array $input): array => $this->readings->timeline($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                    'since' => ['type' => 'integer', 'description' => 'The last sequence you already saw; 0 brings everything'],
                ],
                'required' => ['session'],
            ],
            mutating: false,
            // OVER HTTP TOO: reading what already happened authorizes nothing, and it is just what a browser needs to
            // paint the work live.
            surfaces: ['cli', 'tui', 'mcp', 'http'],
        );
    }

    /** What the agent was given and what it did with it, from the same source. */
    public function observe(): Operation
    {
        return new Operation(
            name: 'agent:observe',
            effects: EffectProfile::readOnly(),
            description: 'What the agent was given and what it did with it, from the same source — including what this view cannot say',
            handler: fn (array $input): array => $this->readings->observe($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                ],
                'required' => ['session'],
            ],
            mutating: false,
            // Reading a session is authority, not a public read (greenhouse decisions/0082, security debt D-1).
            scopes: ['agent:read'],
            // ON EVERY SURFACE: an agent sits at the developer's desk as often as a person does.
            surfaces: ['cli', 'tui', 'mcp', 'http'],
        );
    }

    /** One recorded argument, by pages. */
    public function argument(): Operation
    {
        return new SessionArgumentOperation(
            name: 'agent:argument',
            scopes: self::READERS,
            effects: EffectProfile::readOnly(),
            description: 'Read complete JSON pages of one recorded tool argument, including a rejected proposal. Go on by passing next_offset as the integer offset, or next_cursor unchanged as cursor: it binds the call and content, not the growing journal. A recorded argument is not evidence that its code was accepted or applied.',
            handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->pages->argument($input, $authority),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => ['type' => 'string', 'description' => 'The session that recorded the call',
                        'x-milpa-source' => SessionParameter::SOURCE],
                    'seq' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Exact sequence of a session.tool_called event in that session'],
                    'argument' => ['type' => 'string', 'description' => 'Exact top-level string argument name, such as content; not a JSON path'],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Where to go on, in bytes: the next_offset of the page before, as the number it is; omit to start. In place of cursor, not with cursor.'],
                    'cursor' => ['type' => 'string', 'description' => 'The other way to go on: the preceding next_cursor, unchanged. Prefer offset; omit both to start. Grants no permission.'],
                    'max_chars' => ['type' => 'integer', 'minimum' => 256, 'description' => 'Explicit JSON character budget outside a model transport; may only tighten its budget'],
                ],
                'required' => ['session', 'seq', 'argument'],
            ],
            mutating: false,
            surfaces: ['cli', 'tui', 'mcp'],
        );
    }

    /** One recorded result, by pages. */
    public function result(): Operation
    {
        return new SessionResultOperation(
            name: 'agent:result',
            scopes: self::READERS,
            effects: EffectProfile::readOnly(),
            description: 'Read complete JSON pages of one recorded tool result by session and sequence, including a failed call. Go on by passing next_offset as the integer offset, or next_cursor unchanged as cursor. This reads stored bytes without invoking the producer. call_ok and storage_complete describe the record; reading it does not prove execution, acceptance or approval.',
            handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->pages->result($input, $authority),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => ['type' => 'string', 'description' => 'The session that recorded the result',
                        'x-milpa-source' => SessionParameter::SOURCE],
                    'seq' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Exact sequence of a session.tool_called event in that session'],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Where to go on, in bytes: the next_offset of the page before, as the number it is; omit to start. In place of cursor, not with cursor.'],
                    'cursor' => ['type' => 'string', 'description' => 'The other way to go on: the preceding next_cursor, unchanged. Prefer offset; omit both to start. Grants no permission.'],
                    'max_chars' => ['type' => 'integer', 'minimum' => 256, 'description' => 'Explicit JSON character budget outside a model transport; may only tighten its budget'],
                ],
                'required' => ['session', 'seq'],
            ],
            mutating: false,
            surfaces: ['cli', 'tui', 'mcp'],
        );
    }

    /** The work of one session as four columns. */
    public function board(): Operation
    {
        return new Operation(
            name: 'agent:board',
            scopes: self::READERS,
            effects: EffectProfile::readOnly(),
            description: 'The work of one session as four columns, derived from its stream',
            handler: fn (array $input): array => $this->board->show($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'session' => SessionParameter::NAMED,
                ],
                'required' => ['session'],
            ],
            mutating: false,
            // OVER HTTP TOO, like `agent:timeline` and for the same reason.
            surfaces: ['cli', 'tui', 'mcp', 'http'],
        );
    }
}
