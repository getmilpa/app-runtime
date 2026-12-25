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

namespace Milpa\AppRuntime\Tests\Operations\Session;

use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\TestCase;

/** The catalogue is composed of five descriptors and is still ONE list: its order, its scopes and its doors do not move. */
final class TheCatalogueOfSessionOperationsTest extends TestCase
{
    public function testTheOperationsKeepTheirOrder(): void
    {
        self::assertSame([
            'agent:sessions', 'agent:show', 'agent:mode', 'agent:goal', 'agent:timeline', 'agent:observe', 'agent:argument', 'agent:result',
            'agent:answer', 'agent:board', 'agent:discard', 'session:own', 'identity:enroll', 'identity:grant', 'identity:revoke',
            'identity:bootstrap', 'identity:invite', 'identity:seat', 'identity:admit', 'identity:withdraw', 'identity:seats', 'identity:accept',
        ], \array_slice(array_column($this->operations(), 'name'), 0, 22));
    }

    public function testWithoutTheAgentOnlyWhatNeedsNoSessionIsOffered(): void
    {
        self::assertSame(
            ['identity:enroll', 'identity:revoke', 'identity:bootstrap', 'identity:invite'],
            array_column(SessionOperations::withoutTheAgent($this->operations()), 'name'),
        );
    }

    public function testEveryReadOfASessionAsksForAScopeAndNoReadMutates(): void
    {
        foreach ($this->operations() as $op) {
            if (\in_array($op->name, ['agent:sessions', 'agent:show', 'agent:timeline', 'agent:observe', 'agent:argument', 'agent:result', 'agent:board'], true)) {
                self::assertSame($op->name === 'agent:observe' ? ['agent:read'] : ['agent:read', 'agent:answer'], $op->scopes, $op->name);
                self::assertFalse($op->mutating, $op->name);
                self::assertSame(Mutation::None, $op->effects?->mutation, $op->name);
            }
        }
    }

    public function testWhoeverAsksForASessionIsToldWhereItsNameComesFrom(): void
    {
        $source = ['tool' => 'agent:sessions', 'path' => 'sessions', 'key' => 'session'];
        foreach ($this->operations() as $op) {
            if (\in_array($op->name, ['agent:show', 'agent:mode', 'agent:goal', 'agent:timeline', 'agent:observe', 'agent:answer', 'agent:board', 'agent:discard'], true)) {
                self::assertSame($source, $op->inputSchema['properties']['session']['x-milpa-source'] ?? null, $op->name);
            }
        }
    }

    /** @return list<Operation> */
    private function operations(): array
    {
        return (new SessionOperations(new DIContainer()))->operations();
    }
}
