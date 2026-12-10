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

use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\AppRuntime\Config\AgentKeys;
use Milpa\AppRuntime\Operations\AgentOperations;
use PHPUnit\Framework\TestCase;

/**
 * The context the app declares is the budget the Compactor receives — and silence changes nothing.
 *
 * Greenhouse evidence/0443 measured the failure this key exists to prevent: a session against a
 * 32,768-token model re-entered at 35.6k tokens, because only the turn tail had a budget and the
 * summary's system side grew unbounded. `agent.contextTokens` (config first, then the
 * MILPA_AGENT_CONTEXT_TOKENS environment fallback — {@see \Milpa\AppRuntime\Config\AgentEndpoint}
 * owns that precedence) resolves the window; since greenhouse decisions/0538 the `Compactor` receives the
 * LEG'S inherited share of it ({@see \Milpa\AppRuntime\Agent\LegWindow::inheritedContext()}) and derives
 * every share from that. The third test is the control the bridge must never lose: with the key absent
 * everywhere, the Compactor is constructed exactly as it was before the key existed.
 *
 * @internal
 */
final class WindowBudgetConfigTest extends TestCase
{
    private string|false $entorno = false;

    private string|false $proveedor = false;

    protected function setUp(): void
    {
        $this->entorno = getenv('MILPA_AGENT_CONTEXT_TOKENS');
        putenv('MILPA_AGENT_CONTEXT_TOKENS');
        // The window gained a second source in greenhouse decisions/0233; both are neutralised so
        // this battery keeps measuring the bridge, and so no CI run quietly asks a model host.
        $this->proveedor = getenv('MILPA_AGENT_BASE_URL');
        putenv('MILPA_AGENT_BASE_URL');
        AgentEndpoint::useProviderFetcher(static fn (string $url): ?string => null);
    }

    protected function tearDown(): void
    {
        $this->entorno === false
            ? putenv('MILPA_AGENT_CONTEXT_TOKENS')
            : putenv('MILPA_AGENT_CONTEXT_TOKENS=' . $this->entorno);
        $this->proveedor === false
            ? putenv('MILPA_AGENT_BASE_URL')
            : putenv('MILPA_AGENT_BASE_URL=' . $this->proveedor);
        AgentEndpoint::useProviderFetcher(null);
    }

    /**
     * The declared key reaches the Compactor as the LEG'S inherited share of it (greenhouse decisions/0538 §2): a
     * third of the input limit — 32,768 less the 5,120 the house derives for the answer, over three.
     */
    public function testTheDeclaredContextReachesTheCompactor(): void
    {
        $compactor = $this->compactorFor(['contextTokens' => 32768]);

        self::assertSame(LegWindow::sized(32768, 5120)->inheritedContext(), $this->read($compactor, 'windowBudget'));
        self::assertSame(9216, $this->read($compactor, 'windowBudget'));
    }

    /** With no declaration, the documented environment fallback still works. */
    public function testTheEnvironmentFallbackStillDeclaresTheContext(): void
    {
        putenv('MILPA_AGENT_CONTEXT_TOKENS=24000');

        $compactor = $this->compactorFor(null);

        // 24,000 derives no answer limit (under 24,576): the gateway reserves its own 4,096.
        self::assertSame(LegWindow::sized(24000, 4096)->inheritedContext(), $this->read($compactor, 'windowBudget'));
    }

    /**
     * THE CONTROL: absent everywhere, the construction is yesterday's — budget null, defaults whole.
     *
     * If this fails, wiring the budget changed sessions that never asked for one, which is exactly
     * what the null contract of the Compactor forbids.
     */
    public function testAbsentEverywhereTheConstructionIsUnchanged(): void
    {
        $compactor = $this->compactorFor(null);

        self::assertNull($this->read($compactor, 'windowBudget'));
        self::assertSame(40, $this->read($compactor, 'maxTurns'));
        self::assertSame(12, $this->read($compactor, 'keepRecent'));
        self::assertSame(16000, $this->read($compactor, 'maxTokens'));
    }

    /**
     * greenhouse decisions/0233 at the POINT OF USE: what the Compactor receives is the smaller of
     * the two, not merely what the resolver returns.
     *
     * The resolver being right is not the same claim as the bridge passing the right number, and it
     * is the second one that decides whether a session compacts at the ceiling that actually exists.
     */
    public function testTheCompactorReceivesTheSmallerOfTheDeclaredAndTheMeasured(): void
    {
        AgentEndpoint::useProviderFetcher(static fn (string $url): ?string => str_ends_with($url, '/v1/models')
            ? '{"data":[{"meta":{"n_ctx":32768,"n_ctx_train":262144}}]}'
            : null);

        $compactor = $this->compactorFor(['baseUrl' => 'http://provider.test', 'contextTokens' => 100000]);

        self::assertSame(LegWindow::sized(32768, 5120)->inheritedContext(), $this->read($compactor, 'windowBudget'), 'the provider clipped the declaration');
    }

    /** THE INVERSE CONTROL: a tighter declaration reaches the Compactor unclipped. */
    public function testATighterDeclarationReachesTheCompactorUntouched(): void
    {
        AgentEndpoint::useProviderFetcher(static fn (string $url): ?string => str_ends_with($url, '/v1/models')
            ? '{"data":[{"meta":{"n_ctx":32768}}]}'
            : null);

        $compactor = $this->compactorFor(['baseUrl' => 'http://provider.test', 'contextTokens' => 8000]);

        // A quarter of a small window is the gateway's reserve: 6,000 of input, a third of it inherited.
        self::assertSame(2000, $this->read($compactor, 'windowBudget'), 'declaring less is how a human leaves air');
    }

    /** The key is part of the app's declared contract, so `coa config` can teach it. */
    public function testTheKeyIsDeclaredInTheCatalogue(): void
    {
        $declaradas = AgentKeys::todas();

        self::assertArrayHasKey('agent.contextTokens', $declaradas);
        self::assertSame('int', $declaradas['agent.contextTokens']['type']);
    }

    /** @param array<string, mixed>|null $agente the `agent.*` values this app declares */
    private function compactorFor(?array $agente): object
    {
        $ops = (new \ReflectionClass(AgentOperations::class))->newInstanceWithoutConstructor();

        $contenedor = new class ($agente) implements \Milpa\Interfaces\Di\DIContainerInterface {
            /** @param array<string, mixed>|null $agente */
            public function __construct(private readonly ?array $agente)
            {
            }

            public function getContainer(): \Psr\Container\ContainerInterface
            {
                throw new \LogicException('el doble sólo contesta lo que el puente pregunta');
            }

            public function registerService(string $id, string|object $classOrInstance): void
            {
            }

            public function compileContainer(): void
            {
            }

            public function resolve(string $className, bool $singleton = true): mixed
            {
                return null;
            }

            public function tryGet(string $id): mixed
            {
                return $this->has($id) ? $this->get($id) : null;
            }

            public function has(string $id): bool
            {
                return $id === \Milpa\Runtime\Config::class;
            }

            public function get(string $id): mixed
            {
                // A REAL Config, not a double: the bridge reads dot notation, and a double that
                // answered the whole key would skip the very path being measured.
                return new \Milpa\Runtime\Config(
                    $this->agente === null ? [] : ['agent' => $this->agente],
                );
            }
        };

        $p = (new \ReflectionClass(AgentOperations::class))->getProperty('container');
        $p->setAccessible(true);
        $p->setValue($ops, $contenedor);

        $m = (new \ReflectionClass(AgentOperations::class))->getMethod('compactor');
        $m->setAccessible(true);

        return $m->invoke($ops);
    }

    private function read(object $compactor, string $prop): mixed
    {
        $p = (new \ReflectionClass($compactor))->getProperty($prop);
        $p->setAccessible(true);

        return $p->getValue($compactor);
    }
}
