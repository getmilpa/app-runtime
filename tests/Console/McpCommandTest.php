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

use Milpa\AppRuntime\Console\ConsoleHouse;
use Milpa\AppRuntime\Console\KernelSupervisor;
use Milpa\AppRuntime\Console\McpCommand;
use Milpa\AppRuntime\Console\McpDoor;
use Milpa\Command\Operation;
use PHPUnit\Framework\TestCase;

/** `coa mcp`: the protocol on one stream, what a person reads on another, and the door each call passes. */
final class McpCommandTest extends TestCase
{
    use OpensAConsole;

    /** @var list<array<string, mixed>> the calls that reached the door */
    private array $asked = [];

    /**
     * Serve those lines and give back the exit, the messages of the protocol and what a person read.
     *
     * @param list<string|array<string, mixed>>                            $lines
     * @param (\Closure(array<string, mixed>): ?array<string, mixed>)|null $door
     * @param list<string>                                                 $argv
     *
     * @return array{0: int, 1: list<array<string, mixed>>, 2: string}
     */
    private function serve(array $lines, ?\Closure $door = null, array $argv = ['--child'], ?ConsoleHouse $house = null, ?string $filter = null): array
    {
        $paths = [];
        foreach (['in', 'out', 'err'] as $stream) {
            $paths[$stream] = $this->root . '/var/' . $stream;
        }
        file_put_contents($paths['in'], implode("\n", array_map(static fn (string|array $line): string => \is_string($line) ? $line : (string) json_encode($line), $lines)));
        $in = fopen($paths['in'], 'r');
        $out = fopen($paths['out'], 'w');
        $err = fopen($paths['err'], 'w');
        self::assertTrue(\is_resource($in) && \is_resource($out) && \is_resource($err));
        if ($filter !== null) {
            stream_filter_append($in, $filter, \STREAM_FILTER_READ);
        }
        $exit = (new McpCommand($house ?? $this->house(), 'milpa · mcp — ', function (array $request, array $byTool) use ($door): ?array {
            $this->asked[] = [$request['params']['name'] ?? null, \count($byTool) > 0];

            return $door === null ? null : $door($request);
        }, $in, $out, $err))->run(['coa', 'mcp', ...$argv]);
        $messages = array_map(static fn (string $line): array => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($paths['out']))));

        return [$exit, array_values($messages), (string) file_get_contents($paths['err'])];
    }

    /** @return array<string, mixed> */
    private static function call(int $id, string $tool): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]];
    }

    /** A house with two verbs: a read, and one whose handler rewrites what the kernel read. */
    private function offers(): void
    {
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . OperationsOverMcp::class . '::class];');
        OperationsOverMcp::$root = $this->root;
    }

    public function testEachLineIsAnsweredOnceAndABlankOneNotAtAll(): void
    {
        $this->offers();

        [$exit, $messages, $read] = $this->serve(['', 'not json', '3', ['jsonrpc' => '2.0', 'id' => 'p', 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'ping'], self::call(7, 'shelf_read'), ['jsonrpc' => '2.0', 'id' => 8, 'method' => 'prompts/list', 'params' => ['name' => 'shelf_read']]]);

        self::assertSame(0, $exit);
        self::assertSame('', $read);
        self::assertCount(5, $messages);
        $error = ['jsonrpc' => '2.0', 'error' => ['code' => -32700, 'message' => 'Parse error'], 'id' => null];
        self::assertSame([$error, $error, ['jsonrpc' => '2.0', 'id' => 'p', 'result' => []]], \array_slice($messages, 0, 3));
        self::assertSame(7, $messages[3]['id']);
        self::assertStringContainsString('"ran":"shelf"', (string) $messages[3]['result']['content'][0]['text']);
        self::assertStringContainsString('"principal":"stdio"', (string) $messages[3]['result']['content'][0]['text']);
        self::assertSame([['shelf_read', true]], $this->asked, 'only a call of a tool passes the door');
    }

    public function testWhatTheDoorAnswersNeverReachesTheServer(): void
    {
        $this->offers();

        [, $messages] = $this->serve([self::call(1, 'shelf_change')], static fn (array $request): array => ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => 'refused']);

        self::assertSame([['jsonrpc' => '2.0', 'id' => 1, 'result' => 'refused']], $messages);
        self::assertSame('<?php return [];', file_get_contents($this->root . '/config/app.php'), 'the operation did not run');
    }

    public function testAChildWhoseHouseChangedAnswersWhatItRanAndLeavesTheRest(): void
    {
        $this->offers();

        [$exit, $messages, $read] = $this->serve([self::call(1, 'shelf_change'), self::call(2, 'shelf_read')]);

        self::assertSame(KernelSupervisor::STALE, $exit);
        self::assertSame([1], array_column($messages, 'id'), 'the second request is for the next child');
        self::assertSame("milpa · mcp — the house changed (config/app.php), after the request that changed it: a clean process takes over\n", $read);
    }

    public function testAChildWhoseHouseAnotherProcessChangedRunsNothing(): void
    {
        $this->offers();
        $changes = new ConsoleHouse($this->root, function (): \Milpa\Runtime\Kernel {
            $kernel = $this->house()->kernel();
            file_put_contents($this->root . '/storage/plugins.json', '{"disabled": ["AShelf"]}');

            return $kernel;
        }, static fn (): array => [], static fn (): null => null);

        [$exit, $messages, $read] = $this->serve([self::call(1, 'shelf_read')], house: $changes);

        self::assertSame([KernelSupervisor::STALE, []], [$exit, $messages]);
        self::assertStringContainsString('before running a request: a clean process takes over', $read);
    }

    public function testAChangeMadeBeforeTheFirstRequestIsNoticedAtTheFirstRequest(): void
    {
        $this->offers();
        stream_filter_register('milpa.changes-the-house', ChangesTheHouseWhenRead::class);
        ChangesTheHouseWhenRead::$file = $this->root . '/config/app.php';

        [$exit, $messages, $read] = $this->serve([self::call(1, 'shelf_read')], filter: 'milpa.changes-the-house');

        self::assertSame([KernelSupervisor::STALE, []], [$exit, $messages]);
        self::assertStringContainsString('the house changed (config/app.php), before running a request', $read);
    }

    public function testTheTokenPresentedIsWhoCallsAndOneThatHoldsNothingIsSaidOnce(): void
    {
        $this->offers();
        putenv('MILPA_TOKEN=tk-write');
        [, $messages, $read] = $this->serve([self::call(1, 'shelf_read')]);
        self::assertStringContainsString('"principal":"actor-tk-write"', (string) $messages[0]['result']['content'][0]['text']);
        self::assertSame('', $read);

        $this->kernel = null;
        putenv('MILPA_TOKEN=tk-none');
        [, , $read] = $this->serve([]);
        self::assertStringStartsWith('milpa · mcp — the token in MILPA_TOKEN verifies: every call that asks for a scope is refused.', $read);
    }

    public function testAHouseThatDoesNotBootSaysWhyWhereThePersonReads(): void
    {
        $broken = new ConsoleHouse($this->root, static fn (): never => throw new \RuntimeException('no boot'), static fn (): array => [], static fn (): null => null);

        self::assertSame([1, [], "✗ no boot\n"], $this->serve([self::call(1, 'shelf_read')], house: $broken));
    }

    public function testTheProcessTheClientStartedHoldsNoKernel(): void
    {
        $this->child('while (($line = fgets(STDIN)) !== false) { $asked = json_decode($line, true); echo json_encode(["jsonrpc" => "2.0", "id" => $asked["id"], "result" => "from the child"]), "\n"; }');

        [$exit, $messages, $read] = $this->serve([['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list']], argv: []);

        self::assertSame(0, $exit);
        self::assertContains(['jsonrpc' => '2.0', 'id' => 5, 'result' => 'from the child'], $messages);
        self::assertStringStartsWith("milpa · mcp — MCP stdio server ready (close stdin to stop)\n", $read);
        self::assertSame([['mcp', '--child']], $this->started());
        self::assertNull($this->kernel);
    }

    // ── the door ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function testACallTheHouseLetsRunIsAnsweredByTheServer(): void
    {
        $inputs = [];
        $door = new McpDoor(['shelf_read' => $this->operation('shelf.read')], static function (Operation $operation, array $input, \Closure $goesOn) use (&$inputs): mixed {
            $inputs[] = $input;

            return $goesOn();
        });

        self::assertNull($door->answer(['id' => 1, 'params' => ['name' => 'shelf_read', 'arguments' => ['a' => 1, 'confirm_token' => 'x']]]));
        self::assertNull($door->answer(['id' => 2, 'params' => ['name' => 'nobody_declares_it']]));
        self::assertNull($door->answer(['id' => 3]));
        self::assertSame([['a' => 1]], $inputs, 'the confirm token is of the transport, and what is not declared asks nothing');
    }

    public function testWhatTheHouseAnswersIsAResultAModelCanRead(): void
    {
        $answers = [
            ['ok' => true, 'ran' => 'cited'],
            ['ok' => false, 'error' => 'sign it', 'refused' => 'unsigned', 'sign' => 'php bin/coa shelf:put --sign'],
            ['ok' => false, 'refused' => 'consent'],
            'nothing readable',
        ];
        $door = new McpDoor(['shelf_put' => $this->operation('shelf.put')], static function () use (&$answers): mixed {
            return array_shift($answers);
        });
        $read = function () use ($door): array {
            $answer = $door->answer(['id' => 4, 'params' => ['name' => 'shelf_put']]);
            self::assertSame(['2.0', 4, 'text'], [$answer['jsonrpc'] ?? null, $answer['id'] ?? null, $answer['result']['content'][0]['type'] ?? null]);

            return [$answer['result']['isError'] ?? null, json_decode((string) $answer['result']['content'][0]['text'], true)];
        };
        $meta = ['tool' => 'shelf_put', 'channel' => 'mcp'];

        self::assertSame([false, ['success' => true, 'data' => ['ok' => true, 'ran' => 'cited'], 'message' => null, 'error' => null, 'meta' => $meta]], $read());
        self::assertSame([true, ['success' => false, 'data' => null, 'message' => null, 'error' => 'sign it', 'meta' => $meta + ['code' => 'UNSIGNED_LASTING_CHANGE', 'type' => 'error', 'sign' => 'php bin/coa shelf:put --sign']]], $read());
        self::assertSame([true, ['success' => false, 'data' => null, 'message' => null, 'error' => 'refused', 'meta' => $meta + ['code' => 'CONSENT_NEEDS_SIGNATURE', 'type' => 'error', 'sign' => null]]], $read());
        self::assertSame([true, ['success' => false, 'data' => null, 'message' => null, 'error' => 'the call answered nothing', 'meta' => $meta]], $read());
    }
}
