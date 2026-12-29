<?php

/**
 * (c) Rodrigo Vicente - TeamX Agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialInputObserver;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
use Milpa\Command\Effect\{Authority, EffectProfile, Externality, Mutation, Reversibility, Subject};
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ToolRuntime\ToolResult;
use Psr\Log\NullLogger;

/**
 * One session authoring in composable trials: the session gate, the loop guard, the router, the runner and the real
 * `make`, `implement` and `edit` handlers in a child process. Two things are fixtures: the launcher drops the
 * confinement, and `test` is a judge that reads one file of the copy and fails while it says «broken».
 */
final class TrialAuthoringHouse
{
    public const string SERVICE = 'src/Plugins/Carts/Services/PriceService.php';

    public readonly string $root;
    public readonly SessionStore $sessions;
    public readonly TrialRouter $router;
    private readonly TrialAwareRegistry $door;
    private readonly SessionToolGate $gate;

    /**
     * @param string $alter PHP the child runs after its handler, with `$operation`, `$input` and `$output` in scope
     */
    public function __construct(string $alter = '', ?TrialInputObserver $observer = null)
    {
        $this->root = TinyHouse::create('Carts');
        file_put_contents($this->root . '/launch', <<<'SH'
#!/bin/sh
while [ "$1" != "--" ] && [ $# -gt 0 ]; do shift; done
shift
exec "$@"
SH);
        chmod($this->root . '/launch', 0o700);
        file_put_contents($this->root . '/child.php', str_replace(
            ['AUTOLOAD', 'SERVICE', '/* ALTER */'],
            [var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true), var_export(self::SERVICE, true), $alter],
            <<<'PHP'
<?php
require AUTOLOAD;
[, $operation, $json] = $argv;
$input = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
chdir(__DIR__);
$roots = new \Milpa\DevTools\Support\RootResolver(__DIR__);
$output = match ($operation) {
    'make' => (new \Milpa\DevTools\Operations\MakeHandler($roots, static fn (): null => null, static fn (): array => []))->handle($input + ['no_verify' => true]),
    'implement' => (new \Milpa\DevTools\Operations\ImplementHandler($roots))->handle($input),
    'edit' => (new \Milpa\DevTools\Operations\EditHandler($roots))->handle($input),
    'test' => (static function (): array {
        file_put_contents('var/runs', 'x', FILE_APPEND);
        $broken = str_contains((string) @file_get_contents(SERVICE), 'broken');
        return ['ok' => !$broken, 'ran' => true, 'tests' => 1, 'assertions' => 1, 'failures' => (int) $broken, 'errors' => 0]
            + ($broken ? ['error' => 'the price is broken'] : []);
    })(),
};
/* ALTER */
echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($output['ok'] ? 0 : 1);
PHP,
        ));
        $this->sessions = new SessionStore(new InMemoryEventStore());
        $this->sessions->start('s-1', 'price the cart', AutonomyMode::Auto);
        $this->router = new TrialRouter(
            $this->root,
            new TrialRunner(bwrap: $this->root . '/launch', inputObserver: $observer),
            $this->root . '/child.php',
            confinedTesting: true,
        );
        $operations = array_map(self::operation(...), ['make', 'implement', 'edit', 'test']);
        $inner = new ToolRegistry(new NullLogger());
        foreach ($operations as $operation) {
            $inner->register($operation->name, $operation->description, ['type' => 'object'], static fn (): never => throw new \LogicException('the host must not run it'));
        }
        $this->door = new TrialAwareRegistry($inner, $this->router, $operations, $this->sessions, 's-1');
        $session = $this->sessions->load('s-1') ?? throw new \LogicException('no session');
        $this->gate = new SessionToolGate($this->sessions, $session, $operations, vigiaDeBucle: new SterileLoopGuard(), trialRouter: $this->router);
    }

    private static function operation(string $name): Operation
    {
        return new Operation($name, $name, static fn (): array => [], mutating: true, effects: new EffectProfile(
            Mutation::Persistent,
            $name === 'test' ? Externality::Public : Externality::None,
            Reversibility::Compensatable,
            Authority::WriteAsUser,
            subject: Subject::Executable,
        ));
    }

    public function close(): void
    {
        TinyHouse::remove($this->root);
    }

    /**
     * What a turn does with one call: ask the gate, run it, and tell the gate what came back.
     *
     * @param array<string, mixed> $args
     *
     * @return ToolResult|string the result, or the reason the gate gave for not running it
     */
    public function call(string $tool, array $args): ToolResult|string
    {
        $refused = $this->gate->refuse($tool, $args);
        if ($refused !== null) {
            return $refused;
        }
        $result = $this->door->call($tool, $args);
        $said = $result->success ? json_encode($result->data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : (string) $result->error;
        $this->gate->recorded($tool, $args, $said, $result->success);

        return $result;
    }

    /** Scaffold a service in a trial: a new one, or the open one named. */
    public function scaffold(string $workspace = 'new', string $what = 'service', string $name = 'PriceService'): TrialWorkspace
    {
        $made = $this->call('make', ['what' => $what, 'plugin' => 'Carts', 'name' => $name, 'workspace' => $workspace]
            + ($what === 'entity' ? ['fields' => 'title:string'] : []));
        if (!$made instanceof ToolResult || !$made->success) {
            throw new \LogicException(\is_string($made) ? $made : (string) $made->error);
        }

        return $this->router->workspace($made->data['workspace']) ?? throw new \LogicException('no workspace');
    }

    /** A complete body for a scaffolded service. */
    public static function body(string $statement, string $class = 'PriceService'): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Carts\\Services;\n\n"
            . "final class {$class}\n{\n    public function price(): int\n    {\n        {$statement}\n    }\n}\n";
    }

    /** How many times the judge really ran in a copy. */
    public static function runs(TrialWorkspace $ws): int
    {
        return \strlen((string) @file_get_contents($ws->copy . '/var/runs'));
    }

    /** @return array{staging_state: string, allowed_next: list<array{tool: string, args: array<string, mixed>}>, note: string, ...} */
    public static function state(TrialWorkspace $ws): array
    {
        return TrialPromotionStagingGuard::state($ws, $ws->diff())->project();
    }
}
