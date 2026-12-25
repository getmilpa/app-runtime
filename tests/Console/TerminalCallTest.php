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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\ConsoleSigner;
use Milpa\AppRuntime\Console\TerminalCall;
use Milpa\AppRuntime\Tests\Fixtures\LabSigner;
use Milpa\Command\Operation;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Plugin\Contracts\AppRoot;
use PHPUnit\Framework\TestCase;

/** One command of the terminal: judged by its scope, then by its signature, and run once inside what a person accepted. */
final class TerminalCallTest extends TestCase
{
    use OpensAConsole;

    /** @var list<array<string, mixed>> */
    private array $ran = [];

    /** How many times the call was wrapped in what a person accepted for it. */
    private int $held = 0;

    /**
     * @param list<string> $typed
     *
     * @return array{0: int, 1: string}
     */
    private function call(Operation $operation, array $typed): array
    {
        $house = $this->house($operation);
        $house->container()->registerService(AppRoot::class, new AppRoot($this->root));
        $key = new LabSigner();

        return $this->said(fn (): int => (new TerminalCall($house, new ConsoleSigner($house, $key, $key)))->run($operation, $typed, new PlainTextCliRenderer(), function (\Closure $run): int {
            ++$this->held;

            return $run();
        }));
    }

    private function records(string $name, bool $lasting, string ...$scopes): Operation
    {
        return new Operation(
            name: $name,
            description: 'd',
            handler: function (array $input): array {
                $this->ran[] = $input;

                return ['ok' => true];
            },
            inputSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => false],
            mutating: $lasting,
            scopes: array_values($scopes),
            effects: $this->operation('x', lasting: $lasting)->effects,
        );
    }

    public function testAReadRunsOnceAndTakesByPositionWhatItRequires(): void
    {
        [$exit, $said] = $this->call($this->records('shelf.read', false), ['oak']);

        self::assertSame(0, $exit, $said);
        self::assertSame([['name' => 'oak']], $this->ran);
        self::assertSame(1, $this->held);
    }

    public function testAWordNobodyAskedForRunsNothing(): void
    {
        [$exit, $said] = $this->call($this->records('shelf.read', false), ['oak', 'pine']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('pine', $said);
        self::assertSame([[], 0], [$this->ran, $this->held]);
    }

    public function testWhatLastsRunsOnlySigned(): void
    {
        [$exit, $said] = $this->call($this->records('shelf.put', true), ['oak']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('This call is not signed', $said);
        self::assertSame([[], 0], [$this->ran, $this->held]);

        [$exit, $said] = $this->call($this->records('shelf.put', true), ['oak', '--sign']);
        self::assertSame(0, $exit, $said);
        self::assertStringContainsString('✓ authorized by', $said);
        self::assertSame([['name' => 'oak']], $this->ran);
    }

    public function testATokenIsJudgedByItsScopesBeforeAnySignature(): void
    {
        putenv('MILPA_TOKEN=tk-write');

        [$exit, $said] = $this->call($this->records('shelf.erase', true, 'shelf:erase'), ['oak', '--sign']);

        self::assertSame(1, $exit);
        self::assertStringContainsString("Missing required scope for tool 'shelf_erase'", $said);
        self::assertStringNotContainsString('authorized by', $said);
        self::assertSame([[], 0], [$this->ran, $this->held]);
    }
}
