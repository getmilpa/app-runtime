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

use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\ObservedInTheHouse;
use Milpa\AppRuntime\Agent\SessionBookkeeping;
use Milpa\AppRuntime\Operations\TrialRouteObservation;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A route that takes no GET says what it takes, and how to rehearse it (getmilpa/framework#290).
 *
 * The house answered 405 with an `Allow` header, the observer read only the `Content-Type`, and the note said «GET
 * /events answered HTTP 405» and nothing else. A `screen-served` claim on it was then refused with «have the house
 * look again with route:observe» — the same anonymous GET, answered 405 for as long as the route is what it is.
 *
 * A real house on disk, booted from its own `config/boot.php` and served by its own `public/index.php`.
 *
 * @guards the methods a 405 allows, in the entry and in the note, with the arguments that rehearse one of them
 *
 * @refuses a `screen-served` claim on a 405 that sends whoever asked back to the same GET; an `Allow` on any other
 *          status, or from a process that died
 *
 * @subject-in milpa/app-runtime
 */
final class ARouteThatTakesNoGetSaysWhatItTakesTest extends TestCase
{
    private string $root;

    private InMemoryEventStore $events;

    private SessionStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-route-405-' . bin2hex(random_bytes(4));
        foreach (['vendor', 'config', 'public', 'var'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o777, true);
        }
        file_put_contents($this->root . '/vendor/autoload.php', '<?php return require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';');
        file_put_contents($this->root . '/config/boot.php', '<?php return ["container" => new \Milpa\Container\DIContainer(), "plugins" => []];');
        // The runtime's own router answers /events and its own emitter sends every answer; /by-hand is a controller's 405.
        file_put_contents($this->root . '/public/index.php', <<<'PHP'
            <?php
            require __DIR__ . '/../vendor/autoload.php';
            use Milpa\Http\HttpMethod;
            use Nyholm\Psr7\Response;
            $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();
            $app = new \Milpa\Http\MicroApp($psr17);
            $app->route(HttpMethod::POST, '/events', static fn () => new Response(202, ['Allow' => 'POST'], 'accepted'));
            $app->route(HttpMethod::GET, '/fine', static fn () => new Response(200, ['Allow' => 'GET'], 'fine'));
            $app->route(HttpMethod::GET, '/by-hand', static fn () => new Response(405, require __DIR__ . '/../config/by-hand.php'));
            $response = $app->handle(new \Nyholm\Psr7\ServerRequest($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']));
            (new \Milpa\Runtime\Http\ResponseEmitter())->emit($response);
            if (is_file(__DIR__ . '/../config/die')) {
                exit(3);
            }
            PHP);
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s', 'Receive events at POST /events.');
        $this->store->setTodo('s', new Todo('t1', 'Receive an event', TodoStatus::Pending));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testThe405SaysWhatTheRouteTakesAndHowToRehearseIt(): void
    {
        $seen = $this->observe(['path' => '/events']);

        self::assertTrue($seen['ok'], (string) json_encode($seen));
        self::assertSame(
            ['route' => 'GET /events', 'subject' => '/events', 'status' => 405, 'environment' => ['kind' => 'house'], 'allow' => 'POST'],
            array_diff_key($seen['observed'][0], ['bytes' => 0, 'sha256' => 0]),
        );
        self::assertStringContainsString('GET /events answered HTTP 405.', $seen['note']);
        self::assertStringEndsWith(' /events takes no GET (Allow: POST). To rehearse one it takes, call route:observe with method="POST" and '
            . 'workspace="house" (or a trial), plus body and headers if it reads them.', $seen['note']);
    }

    /** The advice is worth what it does: the arguments the note names are the ones that get an answer. */
    public function testTheRehearsalTheNoteNamesIsAnswered(): void
    {
        $note = $this->observe(['path' => '/events'])['note'];
        self::assertSame(1, preg_match('/method="(\w+)" and workspace="(\w+)"/', $note, $named), $note);

        $rehearsed = $this->observe(['path' => '/events', 'method' => $named[1], 'workspace' => $named[2]]);

        self::assertSame(202, $rehearsed['observed'][0]['status'] ?? null, (string) json_encode($rehearsed));
        self::assertSame('accepted', $rehearsed['excerpt']);
        self::assertArrayNotHasKey('allow', $rehearsed['observed'][0], 'what an answer that is no 405 allows is not the question');
        self::assertStringNotContainsString(' takes no ', $rehearsed['note']);
    }

    /** A rehearsal that is answered 405 is told what to ask in that same rehearsal, whatever method it sent. */
    public function testA405InARehearsalNamesItsOwnWorkspace(): void
    {
        $note = $this->observe(['path' => '/fine', 'workspace' => 'house', 'method' => 'DELETE', 'then' => ['/events']])['note'];

        self::assertStringContainsString('/fine takes no DELETE (Allow: GET). To rehearse one it takes, call route:observe with method="GET" and workspace="house".', $note);
        self::assertStringContainsString('/events takes no GET (Allow: POST)', $note, 'the GET after it has its own');
    }

    /** @param array<string, string|list<string>> $headers */
    #[DataProvider('allowed')]
    public function testTheAllowIsReadHoweverItWasSent(array $headers, ?string $allow, string $says): void
    {
        file_put_contents($this->root . '/config/by-hand.php', '<?php return ' . var_export($headers, true) . ';');

        $seen = $this->observe(['path' => '/by-hand']);

        self::assertSame(405, $seen['observed'][0]['status'], (string) json_encode($seen));
        self::assertSame($allow, $seen['observed'][0]['allow'] ?? null);
        self::assertSame($allow !== null, \array_key_exists('allow', $seen['observed'][0]));
        self::assertStringContainsString($says, $seen['note']);
        self::assertStringContainsString('route:observe', $seen['note']);
    }

    /** @return iterable<string, array{array<string, string|list<string>>, ?string, string}> */
    public static function allowed(): iterable
    {
        $unsaid = '/by-hand takes no GET. route:observe sends GET unless told otherwise: for another method, pass method (POST, PUT, PATCH or DELETE) and '
            . 'workspace="house" (or a trial), plus body and headers if the route reads them.';
        yield 'several lines, in any case, one of them repeated' => [['aLLoW' => ['PUT ,  PATCH', 'PUT', 'DELETE']], 'PUT, PATCH, DELETE', 'method="PUT" and workspace="house"'];
        yield 'another header that starts alike' => [['Allow-Patch' => 'application/json'], null, $unsaid];
        yield 'no header' => [[], null, $unsaid];
        yield 'an empty one' => [['Allow' => ''], null, $unsaid];
        yield 'what is no method' => [['Allow' => "caf\xe9, {\"path\":\"/\"}"], null, $unsaid];
        yield 'the method it just refused, with another' => [['Allow' => 'GET, POST'], 'GET, POST', 'method="POST" and workspace="house"'];
        yield 'a method route:observe does not send' => [['Allow' => 'PURGE'], 'PURGE', '/by-hand takes no GET (Allow: PURGE), and route:observe sends only GET, POST, PUT, PATCH, DELETE.'];
    }

    public function testOnlyA405OfAProcessThatFinishedCarriesIt(): void
    {
        $fine = $this->observe(['path' => '/fine']);
        self::assertSame(200, $fine['observed'][0]['status'], (string) json_encode($fine));
        self::assertArrayNotHasKey('allow', $fine['observed'][0]);
        self::assertStringNotContainsString(' takes no ', $fine['note']);

        touch($this->root . '/config/die');
        $died = $this->observe(['path' => '/events']);
        self::assertNull($died['observed'][0]['status'], (string) json_encode($died));
        self::assertArrayNotHasKey('allow', $died['observed'][0]);
        self::assertStringNotContainsString(' takes no ', $died['note']);
    }

    public function testAServedClaimOnA405IsNotSentBackToTheSameGet(): void
    {
        $seq = $this->record($this->observe(['path' => '/events']));

        $refused = $this->claim('/events', 'screen-served');

        self::assertFalse($refused['ok']);
        self::assertSame(
            "the claim is refused: the house answered «/events» with HTTP 405 at seq {$seq}, and screen-served covers only a route that "
            . 'answers an anonymous GET with 200. /events takes no GET (Allow: POST). To rehearse one it takes, call route:observe '
            . 'with method="POST" and workspace="house" (or a trial), plus body and headers if it reads them. What closes its todo '
            . 'is test-passed or artifact-created',
            $refused['error'],
        );
        self::assertStringNotContainsString('route:observe {"path":', $refused['error']);
        self::assertStringNotContainsString('look again', $refused['error']);
        self::assertSame(
            ['/events' => ['seq' => $seq, 'status' => 405, 'served' => false, 'allow' => 'POST']],
            ObservedInTheHouse::last($this->events->replay(SessionStore::PREFIX . 's')),
        );
    }

    /** The two kinds the refusal names are accepted for a todo whose route takes no GET. */
    public function testTheKindsTheRefusalNamesCloseTheTodo(): void
    {
        $this->record($this->observe(['path' => '/events']));
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w1'], '{"ok":true,"promoted":["src/Plugins/Events/Events.php"]}', true, true);
        $this->store->recordToolCall('s', 'test', ['filter' => 'EventsTest'], '{"ok":true,"tests":3}', true, true);
        $this->store->setTodo('s', new Todo('t2', 'Write it', TodoStatus::Pending));

        self::assertTrue($this->claim('EventsTest', 'test-passed')['ok']);
        self::assertTrue($this->claim('src/Plugins/Events/Events.php', 'artifact-created', 't2')['ok']);
    }

    /** A receipt with no `allow` — older than this, or of a route that did not say — is refused the same way. */
    public function testA405ThatNamedNoMethodIsNotSentBackToTheSameGetEither(): void
    {
        $this->record(['ok' => true, 'observed' => [['route' => 'GET /events', 'subject' => '/events', 'status' => 405, 'environment' => ['kind' => 'house']]]]);

        $refused = (string) $this->claim('/events', 'screen-served')['error'];

        self::assertStringContainsString('HTTP 405', $refused);
        self::assertStringContainsString('/events takes no GET. route:observe sends GET unless told otherwise', $refused);
        self::assertStringContainsString('test-passed or artifact-created', $refused);
        self::assertStringNotContainsString('Allow', $refused);
        self::assertStringNotContainsString('route:observe {"path":', $refused);
    }

    /** Any other answer may change, and the same GET is how the house sees that it did. */
    public function testAnyOtherAnswerIsStillAskedAgain(): void
    {
        $this->record(['ok' => true, 'observed' => [['route' => 'GET /events', 'subject' => '/events', 'status' => 404, 'environment' => ['kind' => 'house'], 'allow' => 'POST']]]);

        $refused = (string) $this->claim('/events', 'screen-served')['error'];

        self::assertStringContainsString('When it holds, have the house look again with route:observe {"path":"/events"} and claim again', $refused);
        self::assertStringNotContainsString(' takes no ', $refused);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function observe(array $input): array
    {
        /** @var array<string, mixed> */
        return ((new TrialRouteObservation($this->root, new HouseRouteObserver()))->operation()->handler)($input);
    }

    /** @param array<string, mixed> $seen */
    private function record(array $seen): int
    {
        return $this->store->recordToolCall('s', 'route_observe', ['path' => '/events'], (string) json_encode($seen));
    }

    /** @return array<string, mixed> */
    private function claim(string $reference, string $kind, string $todo = 't1'): array
    {
        foreach ((new SessionBookkeeping($this->store, 's', $this->events))->operations() as $operation) {
            if ($operation->name === 'work:claim-verified') {
                /** @var array<string, mixed> */
                return ($operation->handler)(['todo' => $todo, 'kind' => $kind, 'reference' => $reference]);
            }
        }
        self::fail('work:claim-verified is not offered');
    }
}
