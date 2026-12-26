<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\Command\DeclaredCondition;
use Milpa\Command\Operation;

/**
 * Holds an operation to the contract it declares: every condition is broken, or seen to hold, by running it.
 *
 * The names are compared whole and in order, so a condition nobody breaks here is red, and so is a test of one the
 * operation stopped declaring.
 */
trait KeepsWhatItDeclares
{
    /**
     * @param array<string, array{0: \Closure(): array<string, mixed>, 1: non-empty-string}> $broken what breaks each precondition, and what the refusal says
     * @param array<string, \Closure(): void>                                                $holds  what each postcondition is seen by, after a run
     */
    private function keepsWhatItDeclares(Operation $operation, array $broken, array $holds): void
    {
        $name = static fn (DeclaredCondition $condition): string => $condition->name;
        self::assertSame(array_map($name, $operation->preconditions), array_keys($broken), $operation->name . ': every precondition is broken here, and no other');
        self::assertSame(array_map($name, $operation->postconditions), array_keys($holds), $operation->name . ': every postcondition is looked at here, and no other');
        foreach ($broken as $condition => [$break, $says]) {
            $answer = $break();
            self::assertNotTrue($answer['ok'] ?? null, "{$operation->name} ran with «{$condition}» broken");
            self::assertStringContainsString($says, (string) ($answer['error'] ?? $answer['refused'] ?? ''), "{$operation->name} names «{$condition}»");
        }
        foreach ($holds as $look) {
            $look();
        }
    }
}
