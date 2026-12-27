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

namespace Milpa\AppRuntime\Tests\Operations;

use PHPUnit\Framework\TestCase;

/**
 * `coa serve --json`, run for real. Every command answers a program in one line, and this one said two of prose; it holds
 * the terminal until it stops, so its line is the first thing it writes and not the last. And neither form announces an
 * address that another program answers.
 */
final class ServeAnswersAProgramTest extends TestCase
{
    private string $root;

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-serve-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o700, true);
        mkdir($this->root . '/public');
        file_put_contents($this->root . '/config/boot.php', '<?php return ["container" => new \Milpa\Container\DIContainer(), "plugins" => []];');
        file_put_contents($this->root . '/config/operations.php', '<?php return [\Milpa\AppRuntime\Operations\AgentOperations::class];');
        file_put_contents($this->root . '/config/app.php', '<?php return [];');
        file_put_contents($this->root . '/public/index.php', '<?php error_log("a visit"); echo "this house";');
    }

    protected function tearDown(): void
    {
        $this->stop();
        foreach (['config/app.php', 'config/operations.php', 'config/boot.php', 'public/index.php'] as $file) {
            unlink($this->root . '/' . $file);
        }
        rmdir($this->root . '/config');
        rmdir($this->root . '/public');
        rmdir($this->root);
    }

    public function testItSaysWhereItServesInOneLineAndServes(): void
    {
        if (!\function_exists('pcntl_exec')) {
            self::markTestSkipped('this PHP has no pcntl, so serve refuses');
        }
        $port = self::freePort();
        $this->start('--json', '--port=' . $port, '--workers=2');
        $answer = json_decode($this->line(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(['ok', 'result'], array_keys($answer), 'the envelope of every other answer');
        self::assertTrue($answer['ok']);
        self::assertSame(
            ['ok' => true, 'state' => 'starting', 'url' => "http://localhost:{$port}/", 'host' => '127.0.0.1', 'port' => $port, 'workers' => 2],
            array_intersect_key($answer['result'], array_flip(['ok', 'state', 'url', 'host', 'port', 'workers'])),
        );
        self::assertIsResource($this->process);
        self::assertSame(proc_get_status($this->process)['pid'], $answer['result']['pid'], 'the process to stop is the one that answered');
        self::assertSame('this house', $this->visit($answer['result']['url']));

        [$output, $errors] = $this->stop();
        self::assertSame('', $output, 'nothing but that line, also after a visit');
        self::assertStringContainsString('a visit', $errors, 'control: the server did write its log');
    }

    public function testAPersonIsStillToldInProse(): void
    {
        if (!\function_exists('pcntl_exec')) {
            self::markTestSkipped('this PHP has no pcntl, so serve refuses');
        }
        $port = self::freePort();
        $this->start('--port=' . $port);

        self::assertSame('Serving ' . basename($this->root) . " at http://localhost:{$port}/, 8 workers\n", $this->line());
        self::assertSame("Press Ctrl+C to stop.\n", $this->line());
        self::assertSame('this house', $this->visit("http://localhost:{$port}/"));
    }

    public function testAnAddressThatIsTakenIsNotAnnounced(): void
    {
        $other = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($other);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($other, false), ':'), 1);

        $this->start('--json', '--port=' . $port);
        $answer = json_decode($this->line(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([false, false], [$answer['ok'], $answer['result']['ok']]);
        self::assertStringStartsWith("cannot listen on 127.0.0.1:{$port}: ", $answer['result']['error']);
        [$more, , $exit] = $this->ended();
        self::assertSame(['', 1], [$more, $exit]);

        $this->start('--port=' . $port);
        [$said, , $exit] = $this->ended();
        self::assertStringContainsString("cannot listen on 127.0.0.1:{$port}: ", $said);
        self::assertStringNotContainsString('Serving', $said);
        self::assertSame(1, $exit);

        fclose($other);
    }

    private function start(string ...$flags): void
    {
        $code = 'require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'exit((new \Milpa\AppRuntime\Console\Application(getcwd()))->run($argv));';
        $process = proc_open([\PHP_BINARY, '-r', $code, '--', 'serve', ...$flags], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes, $this->root);
        self::assertIsResource($process);
        $this->process = $process;
    }

    /** The next line of its output, waited for. */
    private function line(): string
    {
        $read = [$this->pipes[1]];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 15), 'it said nothing');

        return (string) fgets($this->pipes[1]);
    }

    private function visit(string $url): string
    {
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $body = @file_get_contents($url);
            if (\is_string($body)) {
                return $body;
            }
            usleep(50_000);
        }
        self::fail($url . ' never answered');
    }

    /**
     * Stop it, when it is still there.
     *
     * @return array{string, string} what was left to read of its output and of its errors
     */
    private function stop(): array
    {
        if ($this->process === null) {
            return ['', ''];
        }
        proc_terminate($this->process);

        return \array_slice($this->ended(), 0, 2);
    }

    /** @return array{string, string, int} what was left to read of its output and of its errors, and its exit code, once it ended */
    private function ended(): array
    {
        self::assertIsResource($this->process);
        $left = [(string) stream_get_contents($this->pipes[1]), (string) stream_get_contents($this->pipes[2])];
        $exit = proc_close($this->process);
        $this->process = null;

        return [...$left, $exit];
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        return $port;
    }
}
