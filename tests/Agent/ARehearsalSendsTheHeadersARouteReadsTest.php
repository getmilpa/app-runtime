<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A route that reads a header can be observed, and so can a POST of a house with no open trial (getmilpa/framework#286).
 *
 * A signed webhook answers by what its headers say, and once its trial was promoted nothing could ask it: a POST needs a
 * rehearsal. `headers` travel only in one, and `workspace: "house"` rehearses the house as it is, in a copy.
 *
 * @guards the headers arrive as they were given, and only with the request they were given for
 *
 * @refuses a header that is a credential, a host, framing or a proxy's word; one that is no header; any of them on the
 *          live house; a rehearsal of the house that nothing confines, or that could pass for the house itself
 *
 * @subject-in milpa/app-runtime
 */
final class ARehearsalSendsTheHeadersARouteReadsTest extends TestCase
{
    private const string BODY = '{"event":"paid"}';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-route-headers-' . bin2hex(random_bytes(4));
        foreach (['vendor', 'public', 'var', 'src'] as $directory) {
            mkdir($this->root . '/' . $directory, 0o777, true);
        }
        file_put_contents($this->root . '/vendor/autoload.php', '<?php return require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';');
        file_put_contents($this->root . '/var/state', 'of the house');
        file_put_contents($this->root . '/public/index.php', <<<'PHP'
            <?php
            $accepted = dirname(__DIR__) . '/var/accepted';
            $body = (string) file_get_contents('php://input');
            http_response_code(200);
            if ($_SERVER['REQUEST_URI'] === '/accepted') {
                echo is_file($accepted) ? file_get_contents($accepted) : 'none';
            } elseif ($_SERVER['REQUEST_URI'] === '/process') {
                echo str_contains((string) json_encode([$argv, getenv()]), 'only-in-a-header') ? 'told to the process' : 'not told';
            } elseif ($_SERVER['REQUEST_URI'] === '/left') {
                echo count(glob(dirname(__DIR__) . '/var/route-observe-headers-*'));
            } elseif ($_SERVER['REQUEST_URI'] === '/secrets') {
                // Its own two files, and the house's: a copy is made under the house, so its own path says where that is.
                $house = explode('/var/boot-candidates/', dirname(__DIR__))[0];
                $read = static fn (string $file): string => str_contains((string) @file_get_contents($file), 'not-a-real-one') ? 'read' : 'not read';
                echo json_encode([$house, array_map($read, [dirname(__DIR__) . '/.milpa/secrets.json', dirname(__DIR__) . '/.env', $house . '/.milpa/secrets.json', $house . '/.env'])]);
            } elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
                echo json_encode(array_filter($_SERVER, static fn (string $key): bool => str_starts_with($key, 'HTTP_'), ARRAY_FILTER_USE_KEY));
            } elseif (hash_equals(hash_hmac('sha256', ($_SERVER['HTTP_X_PARTNER_TIMESTAMP'] ?? '') . '.' . $body, 'test-key'), $_SERVER['HTTP_X_PARTNER_SIGNATURE'] ?? '')) {
                http_response_code(202);
                file_put_contents($accepted, $_SERVER['REQUEST_METHOD'] . ' ' . $body);
            } else {
                http_response_code(401);
            }
            PHP);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[DataProvider('writes')]
    public function testASignedRequestIsObservedInACopyOfTheHouseAndTheHouseStaysAsItWas(string $method): void
    {
        $before = $this->files();

        $seen = $this->observe($this->signed() + ['path' => '/hook', 'workspace' => 'house', 'method' => $method, 'then' => ['/accepted']]);

        self::assertTrue($seen['ok'], (string) json_encode($seen));
        self::assertSame(
            ['route' => $method . ' /hook', 'subject' => '/hook', 'status' => 202, 'environment' => ['kind' => 'trial', 'workspace' => 'house']],
            array_intersect_key($seen['observed'][0], ['route' => 0, 'subject' => 0, 'status' => 0, 'environment' => 0, 'predicate' => 0, 'servedAt' => 0])
        );
        self::assertSame($method . ' ' . self::BODY, $seen['then'][0]['excerpt'] ?? null, 'what it wrote was written, in the copy');
        self::assertSame(['kind' => 'trial', 'workspace' => 'house'], $seen['observed'][1]['environment']);
        self::assertStringContainsString('in a copy of this house as it is now — not the house itself, and thrown away after', $seen['note']);
        self::assertSame($before, $this->files(), 'the house, and nothing left of the copy');
    }

    /** @return iterable<string, array{string}> */
    public static function writes(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method => [$method];
        }
    }

    /** One fault each: the header is what the route judged. */
    public function testWithoutItsHeadersOrWithAnotherValueTheSameRequestIsRefusedByTheRoute(): void
    {
        $signed = $this->signed() + ['path' => '/hook', 'workspace' => 'house', 'method' => 'POST'];

        self::assertSame(401, $this->observe(['headers' => []] + $signed)['observed'][0]['status']);
        self::assertSame(401, $this->observe(['headers' => ['X-Partner-Timestamp' => '1700000001'] + $signed['headers']] + $signed)['observed'][0]['status']);
        self::assertSame(202, $this->observe($signed)['observed'][0]['status'], 'the control');
    }

    public function testAnOpenTrialIsAskedWithHeadersToo(): void
    {
        TrialWorkspace::materialize($this->root, 'w1', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');

        $seen = $this->observe($this->signed() + ['path' => '/hook', 'workspace' => 'w1', 'method' => 'POST']);

        self::assertSame(202, $seen['observed'][0]['status'] ?? null, (string) json_encode($seen));
        self::assertSame(['kind' => 'trial', 'workspace' => 'w1'], $seen['observed'][0]['environment']);
    }

    public function testTheHeadersArriveAsGivenAndOnlyWithTheirRequest(): void
    {
        $sent = ['X-Trace' => "caf\u{e9} \"a\", b", 'accept' => 'application/json', 'If-None-Match' => ''];

        $seen = $this->observe(['path' => '/hook', 'workspace' => 'house', 'headers' => $sent, 'then' => ['/hook']]);

        self::assertEquals(
            ['HTTP_HOST' => 'localhost', 'HTTP_X_TRACE' => $sent['X-Trace'], 'HTTP_ACCEPT' => 'application/json', 'HTTP_IF_NONE_MATCH' => ''],
            json_decode($seen['excerpt'], true)
        );
        self::assertEquals(['HTTP_HOST' => 'localhost', 'HTTP_ACCEPT' => 'text/html'], json_decode($seen['then'][0]['excerpt'], true));
        self::assertSame(
            $this->observe(['path' => '/hook', 'workspace' => 'house', 'headers' => $sent])['excerpt'],
            $this->observe(['path' => '/hook', 'workspace' => 'house', 'headers' => (object) $sent])['excerpt'],
            'an object is a map too'
        );
    }

    /** «Served» is what an anonymous visitor got, and a visitor who sent something is not that one. */
    public function testAGetWithHeadersIsNeverServed(): void
    {
        $plain = $this->observe(['path' => '/hook', 'workspace' => 'house'])['observed'][0];
        $asked = $this->observe(['path' => '/hook', 'workspace' => 'house', 'headers' => ['X-Trace' => 'a']])['observed'][0];

        self::assertSame('served', $plain['predicate'] ?? null, 'the control: without them it is what a trial always answered');
        self::assertSame(200, $asked['status']);
        self::assertArrayNotHasKey('predicate', $asked);
        self::assertArrayNotHasKey('servedAt', $asked);
        self::assertSame(['trial', 'trial'], [$plain['environment']['kind'], $asked['environment']['kind']], 'and neither is of the house');
    }

    public function testNeitherTheArgumentsNorTheEnvironmentOfTheProcessSayAHeader(): void
    {
        self::assertSame('not told', $this->observe(['path' => '/process', 'workspace' => 'house', 'headers' => ['X-Trace' => 'only-in-a-header']])['excerpt']);
        self::assertStringContainsString('only-in-a-header', $this->observe(['path' => '/', 'workspace' => 'house', 'headers' => ['X-Trace' => 'only-in-a-header']])['excerpt'], 'the control');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function refusals(): iterable
    {
        foreach (['Authorization', 'Cookie', 'Host', 'Content-Length', 'Transfer-Encoding', 'Forwarded', 'X-Real-IP', 'Connection', 'TE', 'Upgrade',
            'X-Forwarded-For', 'X-Forwarded-Proto', 'X-Forwarded', 'Proxy-Authorization', 'Proxy-Connection', 'Proxy',
            'Client-IP', 'X-Client-IP', 'True-Client-IP', 'CF-Connecting-IP', 'X-Original-Host', 'X-Host', 'X-Original-URL', 'X-Rewrite-URL',
            'X-HTTP-Method-Override', 'X-Method-Override', 'X-HTTP-Method', 'Keep-Alive', 'Trailer', 'Expect',
            'PHP-Auth-User', 'PHP-Auth-PW', 'PHP-Auth-Digest', 'PHP-Auth'] as $name) {
            foreach (array_unique([$name, strtolower($name), strtoupper($name)]) as $written) {
                yield "«{$written}»" => [['X-Trace' => 'a', $written => 'a'], "«{$written}» does not travel"];
            }
        }
        foreach (['Content-Type', 'content-type'] as $written) {
            yield "«{$written}»" => [[$written => 'text/plain'], 'content_type'];
        }
        $map = 'headers must be an object of names and texts';
        yield 'a list' => [['X-Trace: a'], $map];
        yield 'a text' => ['X-Trace: a', $map];
        yield 'a number for a value' => [['X-Trace' => 1], $map];
        yield 'nothing for a value' => [['X-Trace' => null], $map];
        yield 'a list for a value' => [['X-Trace' => ['a', 'b']], $map];
        foreach (['an empty name' => '', 'a space' => 'X Trace', 'an underscore' => 'X_Trace', 'a colon' => 'X-Trace:', 'a line' => "X-Trace\n", 'two lines' => "X-Trace\r\nCookie", 'an accent' => "X-Tr\u{e1}ce", 'a number' => 7] as $case => $name) {
            yield 'a name with ' . $case => [['X-Other' => 'a', $name => 'a'], 'the name of a header'];
        }
        foreach (['CR' => "\r", 'LF' => "\n", 'CRLF' => "\r\nCookie: a", 'NUL' => "\0", 'a tab' => "\t", 'DEL' => "\x7f", 'a control of two bytes' => "\u{85}", 'bytes that are no text' => "\xff"] as $case => $bytes) {
            yield 'a value with ' . $case => [['X-Trace' => 'a' . $bytes], '«X-Trace»'];
            yield 'a value that ends in ' . $case => [['X-Trace' => $bytes], '«X-Trace»'];
        }
        yield 'one name written twice' => [['X-Trace' => 'a', 'x-trace' => 'b'], '«x-trace» is given twice'];
        yield 'one name written twice, the other way round' => [['x-trace' => 'a', 'X-Trace' => 'b'], '«X-Trace» is given twice'];
        yield 'one more than sixteen' => [array_fill_keys(array_map(static fn (int $n): string => 'X-' . $n, range(1, 17)), 'a'), 'at most 16'];
        yield 'a value of 1025 bytes' => [['X-Trace' => str_repeat('a', 1025)], '1024 bytes'];
        yield 'a value of 1025 bytes in fewer letters' => [['X-Trace' => str_repeat("\u{e9}", 512) . 'a'], '1024 bytes'];
        yield 'more than 8192 bytes, counting the names' => [array_fill_keys(array_map(static fn (int $n): string => 'X-' . $n, range(1, 8)), str_repeat('a', 1022)), '8192 bytes'];
    }

    #[DataProvider('refusals')]
    public function testWhatIsNoHeaderOfARehearsalIsRefusedBeforeAnythingRuns(mixed $headers, string $says): void
    {
        foreach ([['workspace' => 'house'], []] as $where) {
            // An observer that cannot confine says so before it runs anything: these are judged before that.
            $seen = $this->observe($where + ['path' => '/hook', 'headers' => $headers], new HouseRouteObserver(bwrap: '/nonexistent/bwrap'));

            self::assertFalse($seen['ok']);
            self::assertStringContainsString($says, $seen['error']);
        }
    }

    public function testTheLargestItTakesArrivesWhole(): void
    {
        // Eight names of three bytes: 24 + 7 × 1024 + 1000 = 8192.
        $most = array_fill_keys(array_map(static fn (int $n): string => 'X-' . $n, range(1, 7)), str_repeat('a', 1024)) + ['X-8' => str_repeat('b', 1000)];
        self::assertSame(200, $this->observe(['path' => '/hook', 'workspace' => 'house', 'headers' => $most])['observed'][0]['status'] ?? null);

        $sixteen = array_fill_keys(array_map(static fn (int $n): string => 'X-' . $n, range(1, 16)), 'a');
        self::assertCount(18, json_decode($this->observe(['path' => '/hook', 'workspace' => 'house', 'headers' => $sixteen])['excerpt'], true), 'and the two every request has');
    }

    /** The house is asked as an anonymous visitor asks it, or not at all (greenhouse decisions/0549). */
    public function testTheLiveHouseIsNeverSentAHeader(): void
    {
        $seen = $this->observe(['path' => '/hook', 'headers' => ['X-Trace' => 'a']]);

        self::assertFalse($seen['ok']);
        self::assertStringContainsString('headers travel only in a rehearsal', $seen['error']);
        self::assertStringContainsString('workspace="house"', $seen['error']);
        $plain = $this->observe(['path' => '/hook', 'headers' => []]);
        self::assertSame(['served', ['kind' => 'house']], [$plain['observed'][0]['predicate'] ?? null, $plain['observed'][0]['environment'] ?? null], 'the control: none is none');
    }

    public function testAWriteWithoutAWorkspaceIsStillRefusedAndSaysBothWays(): void
    {
        $seen = $this->observe($this->signed() + ['path' => '/hook', 'method' => 'POST']);

        self::assertFalse($seen['ok']);
        self::assertStringContainsString('a POST is observed only in a rehearsal', $seen['error']);
        self::assertStringContainsString('workspace="house"', $seen['error']);
        self::assertFileDoesNotExist($this->root . '/var/accepted');
    }

    #[DataProvider('anyMethod')]
    public function testAHostThatCannotConfineRehearsesNoHouse(string $method): void
    {
        $before = $this->files();

        $seen = $this->observe(['path' => '/hook', 'workspace' => 'house', 'method' => $method], new HouseRouteObserver(bwrap: '/nonexistent/bwrap'));

        self::assertFalse($seen['ok']);
        self::assertStringContainsString('cannot confine', $seen['error']);
        self::assertStringNotContainsString('promote', $seen['error'], 'there is nothing to promote');
        self::assertSame($before, $this->files());
        self::assertDirectoryDoesNotExist($this->root . '/var/boot-candidates', 'no copy was even started');
    }

    /** @return iterable<string, array{string}> */
    public static function anyMethod(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'POST' => ['POST'];
    }

    #[DataProvider('partsOfAHouse')]
    public function testAHouseThatCannotServeIsNotRehearsed(string $missing): void
    {
        unlink($this->root . $missing);

        $seen = $this->observe(['path' => '/hook', 'workspace' => 'house']);

        self::assertFalse($seen['ok']);
        self::assertStringContainsString('no front controller', $seen['error']);
        self::assertDirectoryDoesNotExist($this->root . '/var/boot-candidates');
    }

    /** @return iterable<string, array{string}> */
    public static function partsOfAHouse(): iterable
    {
        yield 'its front controller' => ['/public/index.php'];
        yield 'its autoloader' => ['/vendor/autoload.php'];
    }

    /** «house» is a word of this operation: a trial of that name, put on the disk by hand, would answer for the house. */
    public function testATrialCalledHouseIsNotWhatIsAsked(): void
    {
        foreach (['house', 'other'] as $id) {
            mkdir($this->root . '/var/trials/' . $id . '/copy/public', 0o777, true);
            file_put_contents($this->root . '/var/trials/' . $id . '/copy/public/index.php', '<?php http_response_code(418);');
        }

        self::assertNull(TrialWorkspace::open($this->root, 'house'));
        self::assertSame(['other'], TrialWorkspace::ids($this->root), 'the control: the same trial, by another name');
        self::assertSame(200, $this->observe(['path' => '/hook', 'workspace' => 'house'])['observed'][0]['status']);
        self::assertFalse($this->observe(['path' => '/hook', 'workspace' => 'House'])['ok'], 'and it is that word, not one like it');
    }

    /** However it is written: where the disk tells no case apart, «House» is the same directory. */
    #[DataProvider('wordsForTheHouse')]
    public function testNoTrialTakesTheNameOfTheHouse(string $id): void
    {
        $runner = \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php';
        TrialWorkspace::materialize($this->root, $id . 's', $runner);
        self::assertNotNull(TrialWorkspace::open($this->root, $id . 's'), 'the control');

        try {
            TrialWorkspace::materialize($this->root, $id, $runner);
            self::fail('a trial was made by the name of the house');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString('«house» is the house itself', $refused->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->root . '/var/trials/' . $id);
    }

    /** @return iterable<string, array{string}> */
    public static function wordsForTheHouse(): iterable
    {
        foreach (['house', 'House', 'HOUSE'] as $id) {
            yield $id => [$id];
        }
    }

    /** A copy knows where its house is, and still reads no secret of it. */
    public function testACopyOfTheHouseReadsNoSecretOfIt(): void
    {
        mkdir($this->root . '/.milpa');
        file_put_contents($this->root . '/.milpa/secrets.json', '{"partner":{"key":"not-a-real-one"}}');
        file_put_contents($this->root . '/.env', 'PARTNER=not-a-real-one');

        $live = json_decode($this->observe(['path' => '/secrets'])['excerpt'], true);
        $copy = json_decode($this->observe(['path' => '/secrets', 'workspace' => 'house'])['excerpt'], true);

        self::assertSame([$this->root, ['read', 'read', 'read', 'read']], $live, 'the control: the house itself reads them');
        self::assertSame([$this->root, ['not read', 'not read', 'not read', 'not read']], $copy);
    }

    /** The observer has callers of its own, and none of them may send a header to a process nothing confines. */
    public function testTheObserverItselfSendsNoHeaderUnconfined(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('only in a confined copy');

        (new HouseRouteObserver())->observeRoute($this->root, '/hook', headers: ['X-Trace' => 'a']);
    }

    /** @param array<string, string> $headers */
    #[DataProvider('neverSent')]
    public function testTheObserverItselfJudgesWhatItIsGiven(array $headers, string $says): void
    {
        $before = $this->files();

        try {
            (new HouseRouteObserver())->observeRoute($this->root, '/hook', 0, 'POST', '{}', 'application/json', true, $this->root, $headers);
            self::fail('it was sent');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString($says, $refused->getMessage());
        }
        self::assertSame($before, $this->files(), 'nothing was written, not even the body');
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function neverSent(): iterable
    {
        yield 'a host' => [['Host' => 'elsewhere.example'], '«Host» does not travel'];
        yield 'a credential' => [['X-Trace' => 'a', 'authorization' => 'a'], '«authorization» does not travel'];
        yield 'two lines' => [['X-Trace' => "a\r\nCookie: a"], 'one line of text'];
        yield 'no name' => [['' => 'a'], 'the name of a header'];
    }

    public function testTheObserverItselfWritesNoHeaderThroughALink(): void
    {
        rename($this->root . '/var', $this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $this->root . '/var');
        $before = scandir($this->root . '/elsewhere');

        try {
            (new HouseRouteObserver())->observeRoute($this->root, '/hook', 0, 'POST', '{}', 'application/json', true, $this->root, ['X-Trace' => 'a']);
            self::fail('it was sent');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('symbolic link', $refused->getMessage());
        }
        self::assertSame($before, scandir($this->root . '/elsewhere'));
    }

    /** They are of one request: the ones after it, and whoever reads the directory next, find nothing of them. */
    public function testTheHeadersAreGoneOnceTheirRequestWasAnswered(): void
    {
        $seen = $this->observe(['path' => '/left', 'workspace' => 'house', 'headers' => ['X-Trace' => 'a'], 'then' => ['/left']]);
        self::assertSame(['1', '0'], [$seen['excerpt'], $seen['then'][0]['excerpt']]);

        $left = fn (): array => glob($this->root . '/var/route-observe-headers-*') ?: [];
        self::assertSame(200, (new HouseRouteObserver())->observeRoute($this->root, '/hook', confined: true, secretsRoot: $this->root, headers: ['X-Trace' => 'a'])['entry']['status']);
        self::assertSame([], $left());

        try {
            (new HouseRouteObserver())->observeRoute($this->root, "/hook\0", confined: true, secretsRoot: $this->root, headers: ['X-Trace' => 'a']);
            self::fail('the control: no process starts with that path');
        } catch (\ValueError) {
            self::assertSame([], $left(), 'nor when it could not be made');
        }
    }

    /** @return iterable<string, array{0: ?string, 1?: string}> what the file says, and where it is when that is the fault */
    public static function unreadable(): iterable
    {
        yield 'a file that is not there' => [null];
        yield 'half a file' => ['{"X-Trace":'];
        yield 'a list' => ['["a"]'];
        yield 'none' => ['{}'];
        yield 'a value that is no text' => ['{"X-Trace":["a"]}'];
        yield 'a number among the names' => ['{"X-Trace":"a","0":"b"}'];
        yield 'an empty name' => ['{"":"a"}'];
        yield 'a name with an underscore' => ['{"X_Trace":"a"}'];
        yield 'a host' => ['{"Host":"elsewhere.example"}'];
        yield 'a credential' => ['{"X-Trace":"a","authorization":"a"}'];
        yield 'a value of two lines' => ['{"X-Trace":"a\r\nCookie: a"}'];
        foreach (['a link', 'a link to a file outside var/', 'outside var/', 'outside var/, by a path that starts there', 'in a directory whose name starts like var', 'in a directory of var/ that is a link', 'in a var/ that is a link'] as $where) {
            yield 'a good file: ' . $where => ['{"X-Trace":"a"}', $where];
        }
    }

    /** A request that lost its headers, or took somebody else's, would be another one, answered as if it were this. */
    #[DataProvider('unreadable')]
    public function testARequestWhoseHeadersCannotBeReadIsNotMade(?string $contents, string $where = 'in var/'): void
    {
        [$exit, $answer] = $this->askTheProbe($this->placed($contents, $where));

        self::assertSame(2, $exit);
        self::assertSame(['ok' => false, 'error' => 'the headers of this request could not be read'], $answer);
        self::assertSame(200, $this->askTheProbe()[1]['status'], 'the control: without them it is made');
    }

    public function testARequestWhoseHeadersAreInItsOwnVarIsMade(): void
    {
        [$exit, $answer] = $this->askTheProbe($this->placed('{"X-Trace":"a"}', 'in var/'));

        self::assertSame([0, 200], [$exit, $answer['status']]);
        self::assertSame('a', json_decode((string) base64_decode($answer['head'], true), true)['HTTP_X_TRACE']);
    }

    public function testTheContractSaysHowToSendThemAndHowToRehearseTheHouse(): void
    {
        $operation = $this->operation(new HouseRouteObserver());

        self::assertSame('object', $operation->inputSchema['properties']['headers']['type']);
        self::assertSame(['type' => 'string'], $operation->inputSchema['properties']['headers']['additionalProperties']);
        self::assertStringContainsString('"house"', $operation->inputSchema['properties']['workspace']['description']);
        self::assertStringContainsString('`headers`', $operation->description);
        self::assertFalse($operation->mutating);
    }

    /** The path of a file of headers that says `$contents`, put where the case says. */
    private function placed(?string $contents, string $where): string
    {
        $root = $this->root;
        mkdir($root . '/varied');
        $real = $root . match ($where) {
            'in var/', 'a link' => '/var/headers',
            'in a directory whose name starts like var' => '/varied/headers',
            default => '/headers',
        };
        if ($contents !== null) {
            file_put_contents($real, $contents);
        }
        $link = static function (string $target, string $link): void {
            self::assertTrue(symlink($target, $link));
        };
        if ($where === 'in a var/ that is a link') {
            rename($root . '/var', $root . '/state');
            rename($real, $root . '/state/headers');
            $link($root . '/state', $root . '/var');

            return $root . '/var/headers';
        }
        if ($where === 'in a directory of var/ that is a link') {
            $link($root, $root . '/var/linked');

            return $root . '/var/linked/headers';
        }
        if (str_starts_with($where, 'a link')) {
            $link($real, $root . '/var/link');

            return $root . '/var/link';
        }

        return $where === 'outside var/, by a path that starts there' ? $root . '/var/../headers' : $real;
    }

    /** @return array{int, array<string, mixed>} the exit and the answer of the process the observer runs, asked by itself */
    private function askTheProbe(string ...$headers): array
    {
        exec(implode(' ', array_map('escapeshellarg', [\PHP_BINARY, \dirname(__DIR__, 2) . '/resources/house-observe.php', 'request', $this->root, 'GET', '/hook', '400', '', '', ...$headers])) . ' 2>/dev/null', $lines, $exit);

        return [$exit, json_decode(substr((string) end($lines), \strlen('@@house-observe ')), true)];
    }

    /** @return array{body: string, headers: array<string, string>} */
    private function signed(): array
    {
        return ['body' => self::BODY, 'headers' => ['X-Partner-Timestamp' => '1700000000', 'X-Partner-Signature' => hash_hmac('sha256', '1700000000.' . self::BODY, 'test-key')]];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function observe(array $input, HouseRouteObserver $observer = new HouseRouteObserver()): array
    {
        $handler = $this->operation($observer)->handler;
        self::assertIsCallable($handler);

        return $handler($input);
    }

    private function operation(HouseRouteObserver $observer): Operation
    {
        foreach ((new TrialOperations(new DIContainer(), null, $this->root, $observer))->operations() as $operation) {
            if ($operation->name === 'route:observe') {
                return $operation;
            }
        }
        self::fail('no route:observe');
    }

    /** @return array<string, string> every file of the house, its state and any copy under it included */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[$file->getPathname()] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
