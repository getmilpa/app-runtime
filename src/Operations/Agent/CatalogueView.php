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

use Milpa\Command\Operation;
use Milpa\Console\McpProjector;

/**
 * What an agent would receive from this app — the SAME registry it is handed, never a re-derivation.
 *
 * An artifact that walked the declared operations and assembled its own answer would print a plausible imitation, and
 * an adversary auditing it would be auditing the imitation. And it says of WHICH world it speaks: a debugger that shows
 * a subset without saying so is worse than one that fails.
 */
final readonly class CatalogueView
{
    /** Hold the seams, the table and the tools a session adds to it. */
    public function __construct(private AgentHost $host, private ToolTable $table, private SessionTools $sessionTools)
    {
    }

    /**
     * The catalogue of one session, or the one without a session — with what a session would add NAMED beside it.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function read(array $input): array
    {
        $readOnly = ($input['reads'] ?? false) === true;
        $sessionId = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $store = $this->host->sessionStore();

        // A SESSION THAT DOES NOT EXIST IS SAID: the bare catalogue would answer another question.
        if ($sessionId !== '' && ($store === null || $store->load($sessionId) === null)) {
            return [
                'ok' => false,
                'session' => $sessionId,
                'error' => $store === null
                    ? 'this app keeps no sessions, so there is none to show'
                    : "there is no session «{$sessionId}»",
                'hint' => 'run it with `php bin/coa agent "…" --session=' . $sessionId . ' --sign`',
            ];
        }

        $ofTheSession = $store === null ? [] : $this->sessionTools->operations($store, $sessionId);
        // What a session would ADD does not depend on the kernel, so it is worked out before looking at one: an app
        // without a kernel used to keep quiet about it.
        $more = $sessionId === '' ? self::whatASessionAdds($ofTheSession) : [];
        $shown = ['reads' => $readOnly, 'session' => $sessionId === '' ? null : $sessionId];

        $declarations = [];
        $registry = $this->table->assemble($sessionId === '' ? [] : $ofTheSession, $readOnly, declarations: $declarations);
        if ($registry === null) {
            return [
                'ok' => false,
                ...$shown,
                'total' => 0,
                'tools' => [],
                'error' => 'this app has no kernel, so nobody has assembled a catalogue to show yet',
                ...$more,
            ];
        }

        $tools = ToolTable::summaries($registry, $declarations, $this->table->readiness($declarations));
        usort($tools, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return ['ok' => true, ...$shown, 'total' => \count($tools), 'tools' => $tools, ...$more];
    }

    /**
     * Named in the AGENT'S spelling, whose view this is: a reader who asked for `agent:roles` would have asked for a
     * tool that does not exist by that name.
     *
     * @param list<Operation> $operations
     *
     * @return array{withSession: array{more: int, tools: list<string>, why: string}, hint: string}
     */
    private static function whatASessionAdds(array $operations): array
    {
        $names = array_values(array_filter(array_map(
            static fn (Operation $op): string => class_exists(McpProjector::class) ? McpProjector::toolName($op->name) : $op->name,
            $operations,
        )));
        sort($names);

        return [
            'withSession' => [
                'more' => \count($names),
                'tools' => $names,
                'why' => 'they exist only inside a session: they are closures bound to it',
            ],
            'hint' => $names === []
                ? 'this app keeps no sessions, so this catalogue is the whole one'
                : 'pass --session=<id> to see the catalogue an agent in a session receives',
        ];
    }
}
