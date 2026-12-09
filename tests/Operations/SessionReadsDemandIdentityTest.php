<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\Auth\Actor;
use Milpa\Auth\ActorType;
use Milpa\Auth\AuthContext;
use Milpa\Auth\Contracts\CredentialVerifier;
use Milpa\Auth\Credential;
use Milpa\Auth\Http\AuthOperationHttpPolicy;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * Reading a session is authority, not a public read (greenhouse decisions/0082 and security audit D-1).
 *
 * Every session-read operation offered over `mcp` or `http` must declare at least one scope or permission so
 * `OperationHttpPolicy` refuses anonymous callers (401) and tokens without the read scope (403).
 */
final class SessionReadsDemandIdentityTest extends TestCase
{
    /** @var list<string> */
    private const array SESSION_READS = [
        'agent:observe',
        'session:owner',
        'agent:sessions',
        'agent:show',
        'agent:timeline',
        'agent:board',
        'agent:argument',
        'agent:result',
    ];

    public function testEverySessionReadOnHttpOrMcpDeclaresAScope(): void
    {
        $byName = $this->catalog();
        foreach (self::SESSION_READS as $name) {
            self::assertArrayHasKey($name, $byName, "expected session-read operation {$name} in catalogue");
            $op = $byName[$name];
            if (! $op->supportsSurface('mcp') && ! $op->supportsSurface('http')) {
                continue;
            }
            self::assertTrue(
                $op->scopes !== [] || $op->permission !== null,
                \sprintf('«%s» reads a session over mcp/http without declaring scopes or permission', $name),
            );
        }

        self::assertSame(['agent:read'], $byName['agent:observe']->scopes);
        self::assertSame(['agent:read'], $byName['session:owner']->scopes);
    }

    public function testAnonymousAndWrongScopeHttpCallsToAgentObserveAndSessionOwnerAreRefused(): void
    {
        $byName = $this->catalog();
        $container = new DIContainer();
        $container->registerService(CredentialVerifier::class, new class () implements CredentialVerifier {
            public function verify(Credential $credential): AuthContext
            {
                return AuthContext::anonymous();
            }
        });
        $factory = new Psr17Factory();
        $policy = new AuthOperationHttpPolicy($container, $factory, $factory);

        foreach (['agent:observe', 'session:owner'] as $name) {
            $op = $byName[$name];

            $anonymous = (new ServerRequest('GET', '/' . str_replace(':', '/', $name)))
                ->withAttribute('milpa.auth', AuthContext::anonymous());
            $verdict = $policy->enforce($op, $anonymous);
            self::assertNotNull($verdict, "anonymous request to {$name} must be refused");
            self::assertSame(401, $verdict->getStatusCode(), "anonymous request to {$name} must return 401");

            $wrongScope = (new ServerRequest('GET', '/' . str_replace(':', '/', $name)))
                ->withAttribute('milpa.auth', AuthContext::authenticated(
                    new Actor('rod', ActorType::User, ['agent:run']),
                ));
            $verdict = $policy->enforce($op, $wrongScope);
            self::assertNotNull($verdict, "agent:run token must not read {$name}");
            self::assertSame(403, $verdict->getStatusCode(), "wrong scope for {$name} must return 403");

            $allowed = (new ServerRequest('GET', '/' . str_replace(':', '/', $name)))
                ->withAttribute('milpa.auth', AuthContext::authenticated(
                    new Actor('rod', ActorType::User, ['agent:read']),
                ));
            self::assertNull($policy->enforce($op, $allowed), "agent:read token must be admitted to {$name}");
        }
    }

    /** @return array<string, Operation> */
    private function catalog(): array
    {
        $container = new DIContainer();
        $byName = [];
        foreach ([new SessionOperations($container), new AgentOperations($container)] as $provider) {
            foreach ($provider->operations() as $op) {
                $byName[$op->name] = $op;
            }
        }

        return $byName;
    }
}
