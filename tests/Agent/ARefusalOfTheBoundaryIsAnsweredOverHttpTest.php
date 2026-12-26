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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Standing\HouseStandingJudge;
use Milpa\AppRuntime\Standing\NotAbsorbed;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\AppRuntime\Tests\Standing\LabHouse;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Console\Http\HttpProjector;
use Milpa\Console\Http\OperationRefusedException;
use Milpa\Console\OperationBoundary;
use Milpa\Console\OperationPermissionPolicy;
use Milpa\Container\DIContainer;
use Milpa\Eventing\EventDispatcher;
use Milpa\Http\Routing\RouteResult;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Policy\AuthorizationResult;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * What the house refuses at its boundary is a decision, and over HTTP it is answered as one: a 403 or a 409 with its
 * sentence, never the 500 of an accident. And an accident stays a 500 that repeats nothing of it.
 */
final class ARefusalOfTheBoundaryIsAnsweredOverHttpTest extends TestCase
{
    private ?LabHouse $house = null;

    private bool $ran = false;

    protected function tearDown(): void
    {
        $this->house?->destroy();
    }

    private function mutation(string $name = 'orders.place', ?string $permission = null): Operation
    {
        return new Operation($name, 'd', function (): array {
            $this->ran = true;

            return ['ok' => true];
        }, mutating: true, permission: $permission, effects: new EffectProfile(
            Mutation::Persistent,
            Externality::SamePrincipal,
            Reversibility::Compensatable,
            Authority::WriteAsUser,
            subject: Subject::Data,
        ));
    }

    /**
     * Serve one operation over HTTP, to nobody or to this caller.
     *
     * @param list<string>         $scopes
     * @param array<string, mixed> $body
     */
    private function serve(DIContainer $container, Operation $operation, ?string $caller = null, array $scopes = [], array $body = [], bool $admitted = false): ResponseInterface
    {
        $events = $container->has(MilpaEventDispatcherInterface::class) ? $container->get(MilpaEventDispatcherInterface::class) : null;
        $admits = new class () implements OperationHttpPolicy {
            public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
            {
                return null;
            }
        };
        $projector = new HttpProjector([$operation], $container, new Psr17Factory(), new Psr17Factory(), policy: $admitted ? $admits : null, dispatcher: $events instanceof MilpaEventDispatcherInterface ? $events : null);
        $request = (new Psr17Factory())->createServerRequest('POST', $projector->routes()[0]->path)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new Psr17Factory())->createStream((string) json_encode((object) $body)))
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($projector->routes()[0]));
        if ($caller !== null) {
            $request = $request->withAttribute('milpa.auth', new class ((object) ['id' => $caller, 'scopes' => $scopes]) {
                public function __construct(public object $actor)
                {
                }

                public function isAuthenticated(): bool
                {
                    return true;
                }
            });
        }

        $response = $projector->handle($request);
        if ($response->getStatusCode() !== 428) {
            return $response;
        }
        // It asks to be confirmed, so the same call comes back with the token it was given.
        $token = json_decode((string) $response->getBody(), true)['confirm_token'];
        $request->getBody()->rewind();

        return $projector->handle($request->withHeader('Confirm-Token', $token));
    }

    /** A house with the policy every app installs, and nothing else. */
    private function plain(?OperationPermissionPolicy $permissions = null): DIContainer
    {
        $container = new DIContainer();
        if ($permissions !== null) {
            $container->registerService(OperationPermissionPolicy::class, $permissions);
        }
        PluginAuthoringPolicy::install($container, sys_get_temp_dir() . '/milpa-refusal-' . bin2hex(random_bytes(6)));

        return $container;
    }

    /** @return array<string, mixed> */
    private static function refusal(ResponseInterface $response, int $status, string $code): array
    {
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame([$status, $code], [$response->getStatusCode(), $body['error'] ?? null], (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['ok', 'error', 'message'], array_keys($body));
        self::assertFalse($body['ok']);

        return $body;
    }

    public function testAnUnsignedMutationIsForbiddenAndSaysWhy(): void
    {
        $body = self::refusal($this->serve($this->plain(), $this->mutation()), 403, 'operation_refused');

        self::assertSame("Mutation 'orders_place' declares no authority for a finite principal.", $body['message']);
        self::assertFalse($this->ran);
    }

    public function testACallerTheHouseKnowsIsForbiddenWhatItWasNotGiven(): void
    {
        $body = self::refusal($this->serve($this->plain(), $this->mutation(permission: 'orders:place'), 'teacher-1', ['orders:read'], admitted: true), 403, 'operation_refused');

        self::assertStringContainsString("requires the permission 'orders:place'", $body['message']);
        self::assertFalse($this->ran);
    }

    public function testAnAuthoringRefusalIsADecisionToo(): void
    {
        $body = self::refusal($this->serve($this->plain(), $this->mutation('make'), 'teacher-1', ['plugins:write']), 403, 'operation_refused');

        self::assertSame('Scoped authoring requires one canonical plugin name.', $body['message']);
        self::assertFalse($this->ran);
    }

    public function testAnAccidentWhileJudgingRunsNothingAndSaysNothingOfItself(): void
    {
        $broken = new class () implements OperationPermissionPolicy {
            public function enforce(Operation $op, ToolContext $caller, array $arguments): AuthorizationResult
            {
                throw new \RuntimeException('SQLSTATE[HY000] access denied for lab-user at lab-database');
            }
        };

        $response = $this->serve($this->plain($broken), $this->mutation(permission: 'orders:place'), 'teacher-1', admitted: true);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('internal_error', json_decode((string) $response->getBody(), true)['error']);
        self::assertStringNotContainsString('lab-', (string) $response->getBody());
        self::assertFalse($this->ran);
    }

    public function testAnAccidentOfTheJudgeOfGrantsIsNotTheHouseSayingNo(): void
    {
        $this->house = new LabHouse();
        $this->house->granted();
        $broken = new HouseStandingJudge($this->house->root, $this->house, static fn (): never => throw new \RuntimeException('lab-secret-place'));
        $container = new DIContainer();
        $container->registerService(OperationBoundary::class, new PluginAuthoringPolicy($this->house->root, standing: $broken));

        $response = $this->serve($container, $this->mutation(), 'key:' . LabHouse::SEAT, ['agent:run']);

        self::assertSame(500, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringNotContainsString('lab-secret-place', (string) $response->getBody());
        self::assertFalse($this->ran);
    }

    public function testABookThatDoesNotVerifyStopsASeatWithAConflict(): void
    {
        $this->house = new LabHouse();
        file_put_contents($this->house->root . '/' . StandingLedger::PATH, "not a line of the book\n");

        $body = self::refusal($this->serve($this->house->container, $this->mutation(), 'key:' . LabHouse::SEAT, ['agent:run']), 409, 'standing_stopped');

        self::assertStringStartsWith('The book of standing grants does not verify (', $body['message']);
        self::assertStringNotContainsString($this->house->root, $body['message']);
        self::assertFalse($this->ran);
    }

    public function testAGrantOverAnActTheHttpPolicyAdmittedIsAConflict(): void
    {
        $this->house = new LabHouse();
        $this->house->granted();
        $events = new EventDispatcher(new NullLogger());
        $container = new DIContainer();
        $container->registerService(MilpaEventDispatcherInterface::class, $events);
        PluginAuthoringPolicy::install($container, $this->house->root);

        $body = self::refusal($this->serve($container, $this->mutation('lab:merge', 'lab:merge'), 'key:' . LabHouse::SEAT, ['agent:run'], admitted: true), 409, 'standing_conflict');

        self::assertStringStartsWith('A standing grant names this call of `lab:merge`', $body['message']);
        self::assertFalse($this->ran);
    }

    public function testAnActTheBookCannotHoldIsAConflictThatNamesNoPathOfTheServer(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes to a read-only file: this control cannot distinguish there');
        }
        $this->house = new LabHouse();
        $this->house->granted();
        $candidate = $this->house->candidate('a.tar', 'candidate a');
        $this->house->as(LabHouse::SEAT, 'lab:scan', ['path' => $candidate]);
        $book = $this->house->root . '/' . StandingLedger::PATH;
        chmod($book, 0o400);
        $this->house->boots();
        try {
            $response = $this->serve($this->house->container, $this->house->operation('lab:merge'), 'key:' . LabHouse::SEAT, LabHouse::SEAT_SCOPES, ['path' => $candidate], admitted: true);
        } finally {
            chmod($book, 0o600);
        }

        $body = self::refusal($response, 409, 'standing_not_absorbed');
        self::assertStringContainsString('could not be opened for writing: ' . StandingLedger::PATH, $body['message']);
        self::assertStringNotContainsString($this->house->root, (string) $response->getBody());
        self::assertSame([], $this->house->done('merged'));
    }

    public function testTheRefusalsAreStillTheRuntimeExceptionsTheirCallersCatch(): void
    {
        $previous = new \RuntimeException('why');
        $refused = new NotAbsorbed('nothing ran', previous: $previous);

        self::assertInstanceOf(OperationRefusedException::class, $refused);
        self::assertSame(['nothing ran', 0, $previous, 409, 'standing_not_absorbed'], [$refused->getMessage(), $refused->getCode(), $refused->getPrevious(), $refused->httpStatus, $refused->errorCode]);
        self::assertSame('', (new NotAbsorbed())->getMessage());
        self::assertSame(7, (new NotAbsorbed('coded', 7))->getCode());
    }

    public function testAWriterPastItsBudgetIsStoppedWithAConflict(): void
    {
        $this->house = new LabHouse();
        $this->house->granted();
        $candidate = $this->house->candidate('a.tar', 'candidate a');
        $scan = fn (): ResponseInterface => $this->serve($this->house->container, $this->house->operation('lab:scan'), 'ci', ['lab:scan'], ['path' => $candidate], admitted: true);
        self::assertSame(200, $scan()->getStatusCode(), 'a control: with budget left, the same call runs');
        for ($n = $this->house->ledger()->spentBy('ci')['lines']; $n < StandingLedger::BUDGET; ++$n) {
            $this->house->writtenByHand(StandingLedger::MEASURED, ['by' => 'lab.scan', 'arguments' => ['path' => 'x-' . $n], 'subject' => 'sha256:' . hash('sha256', (string) $n), 'ok' => true, 'instrument' => 'sha256:any', 'who' => 'ci', 'at' => $this->house->now->format(\DATE_ATOM), 'arrived' => 'unsigned']);
        }

        self::assertStringContainsString('spent its budget', self::refusal($scan(), 409, 'standing_stopped')['message']);
    }
}
