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

use Milpa\AppRuntime\Agent\MissingPermission;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Operations\ConfigOperations;
use Milpa\AppRuntime\Operations\HttpExposureOperations;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\HouseOpenApiSource;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Console\Consent;
use Milpa\Container\DIContainer;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HttpExposureOperationsTest extends TestCase
{
    use KeepsWhatItDeclares;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/milpa-http-expose-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0o777, true);
        file_put_contents($this->root . '/config/plugins.php', "<?php\n\nreturn [];\n");
        file_put_contents(
            $this->root . '/config/operations.php',
            "<?php\n\nreturn [\\" . StubHttpExposureProvider::class . "::class];\n",
        );
        file_put_contents($this->root . '/config/http.php', <<<'PHP'
<?php

declare(strict_types=1);

// Keep this header comment intact.
return [
    'expose' => [],
    'middleware' => [
        // Preserve middleware entry verbatim.
        'ExampleMiddleware',
    ],
];
PHP);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/config/*') ?: [] as $file) {
            @unlink($file);
        }
        @unlink($this->root . '/vendor/composer/installed.json');
        @rmdir($this->root . '/vendor/composer');
        @rmdir($this->root . '/vendor');
        @unlink($this->root . MachineOverlay::RUTA);
        @rmdir($this->root . '/.milpa');
        @rmdir($this->root . '/config');
        @rmdir($this->root);
        parent::tearDown();
    }

    private function op(string $name, ?DIContainer $container = null): Operation
    {
        $provider = new HttpExposureOperations($container ?? new DIContainer(), $this->root);
        foreach ($provider->operations() as $operation) {
            if ($operation->name === $name) {
                return $operation;
            }
        }
        self::fail("Operation {$name} not found.");
    }

    public function testExposeAndUnexposeCarryPrivilegedExecutablePostureAndNeverServeOverHttp(): void
    {
        $expose = $this->op('http:expose');
        $unexpose = $this->op('http:unexpose');
        $openapi = $this->op('http:openapi');

        foreach ([$expose, $unexpose, $openapi] as $op) {
            self::assertTrue($op->mutating);
            self::assertFalse($op->requiresConfirmation);
            self::assertSame(['http:write'], $op->scopes);
            self::assertFalse($op->supportsSurface('http'));
            self::assertTrue($op->supportsSurface('cli'));
            self::assertTrue($op->supportsSurface('mcp'));
            self::assertTrue(Consent::demanded($op));
            self::assertSame(Authority::Privileged, $op->effectCeiling()->authority);
            self::assertSame(Subject::Executable, $op->effectCeiling()->subject);
        }
        self::assertSame('operation', $expose->namedTarget);
        self::assertSame('operation', $unexpose->namedTarget);

        $router = new TrialRouter($this->root, new TrialRunner(), '/bin/true');
        self::assertTrue($router->isComposable($expose));
        self::assertTrue($router->isComposable($unexpose));
        self::assertTrue($router->isComposable($openapi));
    }

    /** What the three declare about themselves is what they do (greenhouse decisions/0183). */
    public function testEachKeepsWhatItDeclares(): void
    {
        $file = $this->root . '/config/http.php';
        $before = (string) file_get_contents($file);
        $call = function (string $name, array $input): array {
            $handler = $this->op($name)->handler;
            self::assertIsCallable($handler);

            return $handler($input);
        };
        $unreadable = static function (string $name, array $input) use ($call, $file): array {
            $bytes = (string) file_get_contents($file);
            file_put_contents($file, '<?php return array_merge([], ["expose" => ["demo:scoped_read"]]);');
            $answer = $call($name, $input);
            file_put_contents($file, $bytes);

            return $answer;
        };
        $holds = static function (string $operation, array $config) use ($file, $before): void {
            self::assertSame($config + ['middleware' => ['ExampleMiddleware']], array_replace($config, require $file), $operation);
            self::assertStringContainsString('// Preserve middleware entry verbatim.', (string) file_get_contents($file));
            self::assertNotSame($before, file_get_contents($file));
        };

        $this->keepsWhatItDeclares($this->op('http:expose'), [
            'operation-declared' => [static fn (): array => $call('http:expose', ['operation' => 'demo:nobody']), 'is not declared by this house'],
            'serves-http' => [static fn (): array => $call('http:expose', ['operation' => 'demo:cli_only']), "does not declare the 'http' surface"],
            'somebody-judges-it' => [static fn (): array => $call('http:expose', ['operation' => 'demo:scoped_read']), 'this house registers no'],
            'config-recognised' => [static fn (): array => $unreadable('http:expose', ['operation' => 'demo:public_read']), 'not edited blind'],
        ], [
            'operation-exposed' => static function () use ($call, $holds, $file, $before): void {
                self::assertSame($before, file_get_contents($file), 'nothing that was refused wrote it');
                self::assertSame(['demo:public_read'], $call('http:expose', ['operation' => 'demo:public_read'])['exposed']);
                $holds('http:expose', ['expose' => ['demo:public_read']]);
            },
        ]);
        $this->keepsWhatItDeclares($this->op('http:openapi'), [
            'path-is-literal' => [static fn (): array => $call('http:openapi', ['path' => '/docs/{id}']), 'must be a literal GET path'],
            'config-recognised' => [static fn (): array => $unreadable('http:openapi', ['path' => '/docs.json']), 'not edited blind'],
        ], [
            'document-as-asked' => static function () use ($call, $holds): void {
                self::assertSame('/docs.json', $call('http:openapi', ['path' => '/docs.json'])['openapi']);
                $holds('http:openapi', ['openapi' => '/docs.json', 'expose' => ['demo:public_read']]);
                self::assertFalse($call('http:openapi', ['enabled' => false])['openapi']);
                $holds('http:openapi', ['openapi' => false, 'expose' => ['demo:public_read']]);
            },
        ]);
        $this->keepsWhatItDeclares($this->op('http:unexpose'), [
            'operation-named' => [static fn (): array => $call('http:unexpose', []), 'An operation name is required'],
            'config-recognised' => [static fn (): array => $unreadable('http:unexpose', ['operation' => 'demo:scoped_read']), 'not edited blind'],
        ], [
            'operation-not-exposed' => static function () use ($call, $holds): void {
                self::assertSame([], $call('http:unexpose', ['operation' => 'demo:public_read'])['exposed']);
                $holds('http:unexpose', ['expose' => [], 'openapi' => false]);
            },
        ]);
    }

    public function testExposesAndUnexposesDeclaredHttpOperationPreservingCommentsAndMiddleware(): void
    {
        $expose = $this->op('http:expose')->handler;
        $unexpose = $this->op('http:unexpose')->handler;

        $first = $expose(['operation' => 'demo:public_read']);
        self::assertTrue($first['ok']);
        self::assertSame(['demo:public_read'], $first['exposed']);
        self::assertSame('config/http.php', $first['declared_in']);

        $raw = (string) file_get_contents($this->root . '/config/http.php');
        self::assertStringContainsString('// Keep this header comment intact.', $raw);
        self::assertStringContainsString('// Preserve middleware entry verbatim.', $raw);
        self::assertStringContainsString("'ExampleMiddleware'", $raw);

        /** @var array{expose: list<string>, middleware: list<string>} $parsed */
        $parsed = require $this->root . '/config/http.php';
        self::assertSame(['demo:public_read'], $parsed['expose']);
        self::assertSame(['ExampleMiddleware'], $parsed['middleware']);

        // Idempotent second call leaves config unchanged.
        $again = $expose(['operation' => 'demo:public_read']);
        self::assertTrue($again['ok']);
        self::assertTrue($again['already_exposed']);
        self::assertSame($raw, (string) file_get_contents($this->root . '/config/http.php'));

        // Round-trip removal returns expose to [].
        $removed = $unexpose(['operation' => 'demo:public_read']);
        self::assertTrue($removed['ok']);
        self::assertSame([], $removed['exposed']);

        /** @var array{expose: list<string>, middleware: list<string>} $afterRemove */
        $afterRemove = require $this->root . '/config/http.php';
        self::assertSame([], $afterRemove['expose']);
        self::assertSame(['ExampleMiddleware'], $afterRemove['middleware']);
    }

    public function testRefusesWildcardUnknownNonHttpAndUnprotectedGuardedOperationsFailClosed(): void
    {
        $before = (string) file_get_contents($this->root . '/config/http.php');
        $expose = $this->op('http:expose')->handler;

        // 1. Wildcard refused
        $wildcard = $expose(['operation' => '*']);
        self::assertFalse($wildcard['ok']);
        self::assertStringContainsString('Wildcard', (string) $wildcard['error']);

        // 2. Unknown operation refused
        $unknown = $expose(['operation' => 'nonexistent:op']);
        self::assertFalse($unknown['ok']);
        self::assertStringContainsString('not declared', (string) $unknown['error']);
        self::assertContains('demo:public_read', $unknown['available_http_operations']);

        // 3. CLI-only operation refused
        $cliOnly = $expose(['operation' => 'demo:cli_only']);
        self::assertFalse($cliOnly['ok']);
        self::assertStringContainsString("'http' surface", (string) $cliOnly['error']);

        // 4. Scoped operation without OperationHttpPolicy refused
        $noPolicy = $expose(['operation' => 'demo:scoped_read']);
        self::assertFalse($noPolicy['ok']);
        self::assertStringContainsString('OperationHttpPolicy', (string) $noPolicy['error']);

        // 5. Consent-demanding operation without scopes/permission refused even WITH policy
        $withPolicyContainer = new DIContainer();
        $withPolicyContainer->registerService(OperationHttpPolicy::class, new class () implements OperationHttpPolicy {
            public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
            {
                return null;
            }
        });
        $exposeWithPolicy = $this->op('http:expose', $withPolicyContainer)->handler;

        $unjudgable = $exposeWithPolicy(['operation' => 'demo:unjudgable_privileged']);
        self::assertFalse($unjudgable['ok']);
        self::assertStringContainsString('neither scopes nor permission', (string) $unjudgable['error']);

        // Single-fault proof: none of the five refusals mutated config/http.php
        self::assertSame($before, (string) file_get_contents($this->root . '/config/http.php'));

        // Positive counterpart: scoped operation succeeds once OperationHttpPolicy is registered
        $allowed = $exposeWithPolicy(['operation' => 'demo:scoped_read']);
        self::assertTrue($allowed['ok']);
        self::assertSame(['demo:scoped_read'], $allowed['exposed']);
    }

    /** A preview changes nothing, so nobody signs for it; the same call without it asks as it always did. */
    public function testOnlyTheDryRunIsAskedForNoSignature(): void
    {
        foreach (['http:expose' => ['operation' => 'demo:public_read'], 'http:unexpose' => ['operation' => 'demo:public_read'], 'http:openapi' => []] as $name => $input) {
            $op = $this->op($name);
            self::assertSame(['type' => 'boolean', 'default' => false], array_diff_key($op->inputSchema['properties']['dry_run'], ['description' => 0]));

            self::assertFalse(Consent::demanded($op, $input + ['dry_run' => true]), $name);
            self::assertSame(Mutation::None, $op->ceilingForCall($input + ['dry_run' => true])->mutation);
            foreach ([$input, $input + ['dry_run' => false], $input + ['dry_run' => 'true'], $input + ['dry_run' => 1]] as $forReal) {
                self::assertTrue(Consent::demanded($op, $forReal), $name . ' ' . json_encode($forReal));
            }
        }
    }

    public function testADryRunPassesTheSameGuardsAndOneThatIsNotAYesOrANoIsRefused(): void
    {
        $file = $this->root . '/config/http.php';
        $before = (string) file_get_contents($file);
        foreach ([
            ['http:expose', ['operation' => '*'], 'Wildcard'],
            ['http:expose', ['operation' => 'nonexistent:op'], 'not declared'],
            ['http:expose', ['operation' => 'demo:cli_only'], "does not declare the 'http' surface"],
            ['http:expose', ['operation' => 'demo:scoped_read'], 'this house registers no'],
            ['http:unexpose', [], 'An operation name is required'],
            ['http:openapi', ['path' => '/docs/{id}'], 'must be a literal GET path'],
        ] as [$name, $input, $why]) {
            $refused = ($this->op($name)->handler)($input + ['dry_run' => true]);
            self::assertFalse($refused['ok']);
            self::assertStringContainsString($why, (string) $refused['error']);
            self::assertSame($refused, ($this->op($name)->handler)($input));
        }
        foreach (['true', 1, null, []] as $said) {
            foreach (['http:expose' => ['operation' => 'demo:public_read'], 'http:unexpose' => ['operation' => 'demo:public_read'], 'http:openapi' => []] as $name => $input) {
                self::assertSame(['ok' => false, 'error' => 'dry_run must be true or false'], ($this->op($name)->handler)($input + ['dry_run' => $said]));
            }
        }
        self::assertSame($before, file_get_contents($file));

        $absent = ($this->op('http:unexpose')->handler)(['operation' => 'demo:public_read', 'dry_run' => true]);
        self::assertSame([true, true, true], [$absent['ok'], $absent['already_absent'], $absent['dry_run']]);
        self::assertArrayNotHasKey('would_write', $absent);

        file_put_contents($file, '<?php return array_merge([], ["expose" => []]);');
        $blind = ($this->op('http:expose')->handler)(['operation' => 'demo:public_read', 'dry_run' => true]);
        self::assertFalse($blind['ok']);
        self::assertStringContainsString('not edited blind', $blind['error']);
    }

    public function testRefusesBlindEditWhenConfigHttpHasUnrecognisedShape(): void
    {
        $custom = "<?php\n\$list = [];\nreturn ['expose' => \$list, 'middleware' => []];\n";
        file_put_contents($this->root . '/config/http.php', $custom);

        $result = ($this->op('http:expose')->handler)(['operation' => 'demo:public_read']);

        self::assertFalse($result['ok']);
        self::assertSame('demo:public_read', $result['add_by_hand']);
        self::assertSame($custom, (string) file_get_contents($this->root . '/config/http.php'));
    }

    public function testConfigSetRefusesHttpExposeAndPointsToHttpExposeOperation(): void
    {
        $set = null;
        foreach (ConfigOperations::para($this->root)->operations() as $op) {
            if ($op->name === 'config:set') {
                $set = $op->handler;
            }
        }
        self::assertNotNull($set);

        $result = $set(['key' => 'http.expose', 'value' => ['demo:public_read']]);
        self::assertFalse($result['ok']);
        self::assertStringContainsString('config/http.php', (string) $result['error']);
        self::assertStringContainsString('http:expose', (string) $result['hint']);

        $mw = $set(['key' => 'http.middleware', 'value' => ['ExampleMiddleware']]);
        self::assertFalse($mw['ok']);
        self::assertStringContainsString('config/http.php', (string) $mw['error']);
        self::assertFileDoesNotExist($this->root . MachineOverlay::RUTA);
    }

    public function testHouseOpenApiSourceReflectsExposedAndUnexposedOperations(): void
    {
        file_put_contents(
            $this->root . '/config/boot.php',
            "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n",
        );
        $kernel = AppKernel::boot($this->root);
        $source = new HouseOpenApiSource($kernel, 'Demo', '0.1.0');

        self::assertSame([], $source->operations());

        $exposed = ($this->op('http:expose')->handler)(['operation' => 'demo:public_read']);
        self::assertTrue($exposed['ok']);
        self::assertSame(['demo:public_read'], array_map(static fn (Operation $op): string => $op->name, $source->operations()));

        $unexposed = ($this->op('http:unexpose')->handler)(['operation' => 'demo:public_read']);
        self::assertTrue($unexposed['ok']);
        self::assertSame([], $source->operations());

        // Idempotent unexpose of absent operation
        $again = ($this->op('http:unexpose')->handler)(['operation' => 'demo:public_read']);
        self::assertTrue($again['ok']);
        self::assertTrue($again['already_absent']);
    }

    public function testBootWitnessGatesConfigHttpWritesFailClosed(): void
    {
        $before = (string) file_get_contents($this->root . '/config/http.php');
        $refusing = new DIContainer();
        $refusing->registerService(BootWitnessInterface::class, new class () implements BootWitnessInterface {
            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                return ['refused' => 'Boot probe failed with simulated error.', 'said' => ['boot_checked' => true, 'ok' => true, 'error' => null]];
            }
        });

        $denied = ($this->op('http:expose', $refusing)->handler)(['operation' => 'demo:public_read']);
        self::assertFalse($denied['ok']);
        self::assertSame('Boot probe failed with simulated error.', $denied['error']);
        self::assertTrue($denied['boot_checked']);
        self::assertSame($before, (string) file_get_contents($this->root . '/config/http.php'));

        $accepting = new DIContainer();
        $accepting->registerService(BootWitnessInterface::class, new class () implements BootWitnessInterface {
            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                $commit();

                return ['refused' => null, 'said' => ['boot_checked' => true]];
            }
        });

        $ok = ($this->op('http:expose', $accepting)->handler)(['operation' => 'demo:public_read']);
        self::assertTrue($ok['ok']);
        self::assertTrue($ok['boot_checked']);
        self::assertSame(['demo:public_read'], $ok['exposed']);
    }

    public function testPromotionAuthorizesConfigHttpOnlyWithHttpWriteScope(): void
    {
        $source = sys_get_temp_dir() . '/milpa-http-source-' . bin2hex(random_bytes(4));
        mkdir($source . '/config', 0o777, true);
        copy($this->root . '/config/http.php', $source . '/config/http.php');

        try {
            $policy = new PluginAuthoringPolicy($this->root);

            $allowed = new ToolContext(principal: 'user:operator', scopes: [HttpExposureOperations::SCOPE]);
            $policy->authorizePaths($allowed, [HttpExposureOperations::CONFIG_PATH], $source);

            $denied = new ToolContext(principal: 'user:author', scopes: ['plugins.Demo:write']);
            $this->expectException(MissingPermission::class);
            $this->expectExceptionMessage(HttpExposureOperations::SCOPE);
            $policy->authorizePaths($denied, [HttpExposureOperations::CONFIG_PATH], $source);
        } finally {
            @unlink($source . '/config/http.php');
            @rmdir($source . '/config');
            @rmdir($source);
        }
    }

    public function testHandlesValidationAndRewriteEdgeCasesFailClosed(): void
    {
        self::assertFalse(($this->op('http:expose')->handler)(['operation' => '   '])['ok']);
        self::assertFalse(($this->op('http:unexpose')->handler)(['operation' => ''])['ok']);

        // Nested 'expose' key inside middleware does not confuse the top-level rewrite
        $nested = "<?php\nreturn [\n    \"expose\" => [],\n    'middleware' => ['nested' => ['expose' => []]],\n];\n";
        $rewritten = HttpExposureOperations::rewriteExposeList($nested, ['demo:public_read']);
        self::assertNotNull($rewritten);
        self::assertStringContainsString("'nested' => ['expose' => []]", $rewritten);
        self::assertStringContainsString("'demo:public_read',", $rewritten);

        // Duplicate top-level expose key or missing return/array refused
        self::assertNull(HttpExposureOperations::rewriteExposeList("<?php\nreturn ['expose' => [], 'expose' => []];\n", ['a']));
        self::assertNull(HttpExposureOperations::rewriteExposeList("<?php\n\$x = 1;\n", ['a']));
        self::assertNull(HttpExposureOperations::rewriteExposeList("<?php\nreturn array('expose' => []);\n", ['a']));

        // Broken or missing config/http.php refused cleanly
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn 'not-an-array';\n");
        self::assertFalse(($this->op('http:expose')->handler)(['operation' => 'demo:public_read'])['ok']);

        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => 'not-a-list'];\n");
        self::assertFalse(($this->op('http:unexpose')->handler)(['operation' => 'demo:public_read'])['ok']);

        unlink($this->root . '/config/http.php');
        self::assertFalse(($this->op('http:expose')->handler)(['operation' => 'demo:public_read'])['ok']);
    }

    public function testHttpOpenApiMountsUpdatesUnmountsAndPreservesCommentsAndMiddleware(): void
    {
        $mount = ($this->op('http:openapi')->handler)([]);
        self::assertTrue($mount['ok'], json_encode($mount) ?: '');
        self::assertSame('/openapi.json', $mount['openapi']);
        self::assertSame('config/http.php', $mount['declared_in']);

        $raw = (string) file_get_contents($this->root . '/config/http.php');
        self::assertStringContainsString('// Keep this header comment intact.', $raw);
        self::assertStringContainsString('// Preserve middleware entry verbatim.', $raw);
        self::assertStringContainsString("'ExampleMiddleware'", $raw);
        self::assertSame('/openapi.json', (require $this->root . '/config/http.php')['openapi'] ?? null);

        // Idempotent repeat mount.
        $again = ($this->op('http:openapi')->handler)(['path' => '/openapi.json/']);
        self::assertTrue($again['ok']);
        self::assertTrue($again['already_mounted'] ?? false);

        // Update path cleanly.
        $custom = ($this->op('http:openapi')->handler)(['path' => '/docs/spec.json']);
        self::assertTrue($custom['ok']);
        self::assertSame('/docs/spec.json', $custom['openapi']);
        self::assertSame('/docs/spec.json', (require $this->root . '/config/http.php')['openapi'] ?? null);

        // Unmount sets 'openapi' => false without losing expose or middleware.
        $off = ($this->op('http:openapi')->handler)(['enabled' => false]);
        self::assertTrue($off['ok']);
        self::assertFalse($off['openapi']);
        self::assertFalse((require $this->root . '/config/http.php')['openapi'] ?? true);

        // Idempotent repeat unmount.
        $offAgain = ($this->op('http:openapi')->handler)(['enabled' => false]);
        self::assertTrue($offAgain['ok']);
        self::assertTrue($offAgain['already_disabled'] ?? false);
    }

    public function testHttpOpenApiRefusesInvalidPathsAndConfigSetHttpOpenApi(): void
    {
        foreach (['', 'openapi.json', '/', '/openapi/{id}', '/openapi.json?a=1', '/openapi#top', '/a//b', '/open api'] as $bad) {
            $res = ($this->op('http:openapi')->handler)(['path' => $bad]);
            self::assertFalse($res['ok'], "Expected invalid path {$bad} to be refused");
        }

        self::assertFalse(($this->op('http:openapi')->handler)(['enabled' => 'yes'])['ok']);
        self::assertFalse(($this->op('http:openapi')->handler)(['path' => 123])['ok']);

        $configOps = (new ConfigOperations(new DIContainer(), $this->root))->operations();
        $setOp = null;
        foreach ($configOps as $op) {
            if ($op->name === 'config:set') {
                $setOp = $op;
                break;
            }
        }
        self::assertNotNull($setOp);
        $refused = ($setOp->handler)(['key' => 'http.openapi', 'value' => '/openapi.json']);
        self::assertFalse($refused['ok']);
        self::assertStringContainsString('config/http.php', (string) ($refused['error'] ?? ''));
        self::assertStringContainsString('http:openapi', (string) ($refused['hint'] ?? ''));
        self::assertFileDoesNotExist($this->root . MachineOverlay::RUTA);
    }

    public function testBatchExposeAndUnexposeApplyAtomicallyWithOneBootCheck(): void
    {
        $bootChecks = 0;
        $container = new DIContainer();
        $container->registerService(BootWitnessInterface::class, new class ($bootChecks) implements BootWitnessInterface {
            public function __construct(private int &$count)
            {
            }

            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                ++$this->count;
                $commit();

                return ['refused' => null, 'said' => ['boot_checked' => true]];
            }
        });

        $expose = $this->op('http:expose', $container)->handler;
        $unexpose = $this->op('http:unexpose', $container)->handler;

        // Schema removes required:['operation'], keeps additionalProperties:false, declares both operation and operations.
        $schema = $this->op('http:expose')->inputSchema;
        self::assertArrayNotHasKey('required', $schema);
        self::assertFalse($schema['additionalProperties']);
        self::assertSame('array', $schema['properties']['operations']['type']);
        self::assertSame(1, $schema['properties']['operations']['minItems']);

        // Dry run previews the batch without writing or incrementing boot checks against disk.
        $before = (string) file_get_contents($this->root . '/config/http.php');
        $preview = $expose(['operations' => ['demo:public_read', 'demo:public_second'], 'dry_run' => true]);
        self::assertTrue($preview['ok']);
        self::assertTrue($preview['dry_run']);
        self::assertSame(['demo:public_read', 'demo:public_second'], $preview['operations']);
        self::assertSame(['demo:public_read', 'demo:public_second'], $preview['would_expose']);
        self::assertArrayHasKey('would_write', $preview);
        self::assertSame($before, (string) file_get_contents($this->root . '/config/http.php'));

        // Actual batch expose runs ONE boot check and writes BOTH operations atomically.
        $bootChecks = 0;
        $first = $expose(['operations' => ['demo:public_read', 'demo:public_second']]);
        self::assertTrue($first['ok'], json_encode($first) ?: '');
        self::assertSame(1, $bootChecks);
        self::assertSame(['demo:public_read', 'demo:public_second'], $first['operations']);
        self::assertSame(['demo:public_read', 'demo:public_second'], $first['added']);
        self::assertSame(['demo:public_read', 'demo:public_second'], $first['exposed']);
        self::assertSame('config/http.php', $first['declared_in']);
        self::assertSame(['demo:public_read', 'demo:public_second'], (require $this->root . '/config/http.php')['expose']);

        // Full no-op batch expose returns already_exposed with ZERO boot checks.
        $noop = $expose(['operations' => ['demo:public_read', 'demo:public_second']]);
        self::assertTrue($noop['ok']);
        self::assertTrue($noop['already_exposed']);
        self::assertSame(['demo:public_read', 'demo:public_second'], $noop['operations']);
        self::assertSame(1, $bootChecks);

        // Partial batch unexpose removes only present entries in one write.
        $partial = $unexpose(['operations' => ['demo:public_read', 'demo:absent_op']]);
        self::assertTrue($partial['ok']);
        self::assertSame(2, $bootChecks);
        self::assertSame(['demo:public_read', 'demo:absent_op'], $partial['operations']);
        self::assertSame(['demo:public_read'], $partial['removed']);
        self::assertSame(['demo:public_second'], $partial['exposed']);

        // Partial overlap batch expose adds only the missing one without duplicating the exposed one.
        $readded = $expose(['operations' => ['demo:public_second', 'demo:public_read']]);
        self::assertTrue($readded['ok']);
        self::assertSame(3, $bootChecks);
        self::assertSame(['demo:public_read'], $readded['added']);
        self::assertSame(['demo:public_second', 'demo:public_read'], $readded['exposed']);

        // Full batch unexpose removes both in one boot check.
        $cleared = $unexpose(['operations' => ['demo:public_read', 'demo:public_second']]);
        self::assertTrue($cleared['ok']);
        self::assertSame(4, $bootChecks);
        self::assertSame(['demo:public_read', 'demo:public_second'], $cleared['removed']);
        self::assertSame([], $cleared['exposed']);

        // Idempotent batch unexpose when all absent performs zero boot checks.
        $alreadyGone = $unexpose(['operations' => ['demo:public_read', 'demo:public_second']]);
        self::assertTrue($alreadyGone['ok']);
        self::assertTrue($alreadyGone['already_absent']);
        self::assertSame(['demo:public_read', 'demo:public_second'], $alreadyGone['operations']);
        self::assertSame(4, $bootChecks);
    }

    public function testBatchExposeAndUnexposeFailClosedAtomicallyWithZeroBytesWritten(): void
    {
        $before = (string) file_get_contents($this->root . '/config/http.php');
        $expose = $this->op('http:expose')->handler;
        $unexpose = $this->op('http:unexpose')->handler;

        $cases = [
            'both operation and operations' => ['operation' => 'demo:public_read', 'operations' => ['demo:public_second']],
            'neither operation nor operations' => [],
            'empty operations list' => ['operations' => []],
            'associative non-list operations' => ['operations' => ['a' => 'demo:public_read']],
            'non-array operations' => ['operations' => 'demo:public_read'],
            'blank element in operations' => ['operations' => ['demo:public_read', '   ']],
            'non-string element in operations' => ['operations' => ['demo:public_read', 42]],
            'duplicate after trimming' => ['operations' => ['demo:public_read', ' demo:public_read ']],
            'wildcard entry in batch' => ['operations' => ['demo:public_read', '*']],
            'undeclared entry in batch' => ['operations' => ['demo:public_read', 'demo:missing']],
            'non-http entry in batch' => ['operations' => ['demo:public_read', 'demo:cli_only']],
            'guarded entry without policy in batch' => ['operations' => ['demo:public_read', 'demo:scoped_read']],
        ];

        foreach ($cases as $label => $input) {
            $res = $expose($input);
            self::assertFalse($res['ok'], "Expected refusal for {$label}");
            self::assertSame($before, (string) file_get_contents($this->root . '/config/http.php'), "Zero bytes written for {$label}");
            if ($label === 'undeclared entry in batch') {
                self::assertContains('demo:public_read', $res['available_http_operations']);
                self::assertContains('demo:public_second', $res['available_http_operations']);
            }
        }

        // Unexpose also rejects malformed/ambiguous/duplicate inputs without touching disk.
        foreach ([
            ['operation' => 'demo:public_read', 'operations' => ['demo:public_second']],
            [],
            ['operations' => []],
            ['operations' => ['a' => 'demo:public_read']],
            ['operations' => ['demo:public_read', '']],
            ['operations' => ['demo:public_read', ' demo:public_read ']],
        ] as $badUnexpose) {
            self::assertFalse($unexpose($badUnexpose)['ok']);
        }
        self::assertSame($before, (string) file_get_contents($this->root . '/config/http.php'));
    }

    public function testExposeAppendsSecurityWarningsWhenExpectedMiddlewareIsMissing(): void
    {
        mkdir($this->root . '/vendor/composer', 0o700, true);
        file_put_contents(
            $this->root . '/config/plugins.php',
            "<?php\nreturn [\\Milpa\\AppRuntime\\Web\\PasskeyPlugin::class];\n",
        );
        file_put_contents(
            $this->root . '/vendor/composer/installed.json',
            json_encode(['packages' => [
                ['name' => 'milpa/request-scope'],
                ['name' => 'milpa/telemetry'],
            ]], \JSON_THROW_ON_ERROR),
        );

        $accepting = new DIContainer();
        $accepting->registerService(BootWitnessInterface::class, new class () implements BootWitnessInterface {
            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                $commit();

                return ['refused' => null, 'said' => ['boot_checked' => true]];
            }
        });
        $expose = $this->op('http:expose', $accepting)->handler;

        // Dry run does not attach security_warnings.
        $preview = $expose(['operation' => 'demo:public_read', 'dry_run' => true]);
        self::assertTrue($preview['ok']);
        self::assertArrayNotHasKey('security_warnings', $preview);

        // Actual expose immediately surfaces all 3 missing middleware warnings.
        $exposed = $expose(['operation' => 'demo:public_read']);
        self::assertTrue($exposed['ok']);
        self::assertSame([
            "PasskeyPlugin mounts cookie sessions without CsrfMiddleware in config/http.php 'middleware'.",
            "milpa/request-scope is installed without RequestScopeMiddleware in config/http.php 'middleware'.",
            "milpa/telemetry is installed without TelemetryMiddleware in config/http.php 'middleware'.",
        ], $exposed['security_warnings'] ?? []);
        self::assertStringContainsString('CsrfMiddleware', (string) ($exposed['hint'] ?? ''));
        self::assertStringContainsString('RequestScopeMiddleware', (string) ($exposed['hint'] ?? ''));
        self::assertStringContainsString('TelemetryMiddleware', (string) ($exposed['hint'] ?? ''));

        // Once middleware are configured, exposing another operation emits zero security_warnings.
        file_put_contents($this->root . '/config/http.php', <<<'PHP'
<?php
declare(strict_types=1);
return [
    'expose' => ['demo:public_read'],
    'middleware' => [
        'Milpa\\WebSecurity\\CsrfMiddleware',
        'Milpa\\RequestScope\\RequestScopeMiddleware',
        'Milpa\\Telemetry\\TelemetryMiddleware',
    ],
];
PHP);
        $clean = $expose(['operation' => 'demo:public_second']);
        self::assertTrue($clean['ok']);
        self::assertArrayNotHasKey('security_warnings', $clean);
        self::assertStringNotContainsString('Security:', (string) ($clean['hint'] ?? ''));
    }

    public function testExposeNeverIncludesPluginsConfigTwiceWhenItDeclaresAHelperFunction(): void
    {
        $fn = 'milpa_test_plugins_helper_' . bin2hex(random_bytes(4));
        file_put_contents(
            $this->root . '/config/plugins.php',
            "<?php\nfunction {$fn}(): array { return []; }\nreturn {$fn}();\n",
        );

        $accepting = new DIContainer();
        $accepting->registerService(BootWitnessInterface::class, new class () implements BootWitnessInterface {
            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                $commit();

                return ['refused' => null, 'said' => ['boot_checked' => true]];
            }
        });

        $result = ($this->op('http:expose', $accepting)->handler)(['operation' => 'demo:public_read']);

        self::assertTrue($result['ok']);
        self::assertSame(['demo:public_read'], $result['exposed']);
        self::assertArrayNotHasKey('security_warnings', $result);
        self::assertTrue(\function_exists($fn));
    }

    public function testExposeUsesBootedKernelPluginsRatherThanDiskPluginsConfig(): void
    {
        file_put_contents(
            $this->root . '/config/plugins.php',
            "<?php\nreturn [\\" . PasskeyPlugin::class . "::class];\n",
        );
        file_put_contents(
            $this->root . '/config/boot.php',
            "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n",
        );
        $kernel = AppKernel::boot($this->root);
        $container = $kernel->container();
        $container->registerService(BootWitnessInterface::class, new class () implements BootWitnessInterface {
            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                $commit();

                return ['refused' => null, 'said' => ['boot_checked' => true]];
            }
        });

        // Booted kernel has NO PasskeyPlugin even though config/plugins.php lists it -> no false Passkey warning.
        $result = ($this->op('http:expose', $container)->handler)(['operation' => 'demo:public_read']);

        self::assertTrue($result['ok']);
        self::assertArrayNotHasKey('security_warnings', $result);
    }
}

/** @internal Test fixture provider declaring public, scoped, CLI-only, and unjudgable operations. */
final class StubHttpExposureProvider implements CommandProvider
{
    public function operations(): array
    {
        return [
            new Operation(
                name: 'demo:public_read',
                description: 'Public HTTP read operation',
                handler: static fn (array $input): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'mcp', 'http'],
            ),
            new Operation(
                name: 'demo:public_second',
                description: 'Second public HTTP read operation',
                handler: static fn (array $input): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'mcp', 'http'],
            ),
            new Operation(
                name: 'demo:scoped_read',
                description: 'Scoped HTTP read operation',
                handler: static fn (array $input): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                scopes: ['demo:read'],
                effects: EffectProfile::readOnly(),
                surfaces: ['cli', 'mcp', 'http'],
            ),
            new Operation(
                name: 'demo:cli_only',
                description: 'CLI-only operation',
                handler: static fn (array $input): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                effects: EffectProfile::readOnly(),
                surfaces: ['cli'],
            ),
            new Operation(
                name: 'demo:unjudgable_privileged',
                description: 'Privileged operation without scopes or permission',
                handler: static fn (array $input): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                mutating: true,
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::ManualRecovery,
                    authority: Authority::Privileged,
                    subject: Subject::Executable,
                ),
                surfaces: ['cli', 'http'],
            ),
        ];
    }
}
