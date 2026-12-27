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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Web\GovernedActionOperationInvoker;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Live\ValueObjects\InteractionRequest;
use Milpa\Live\ValueObjects\SecurityPrincipal;
use Milpa\Live\ValueObjects\StateSnapshot;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Verifies all five mandatory security locks on GovernedActionOperationInvoker (greenhouse decisions/0675):
 * 1. Fixed arguments carried in verified signed state cannot be overridden by browser payloads.
 * 2. Operations restricted off web/live (`supportsSurface()`) are refused fail-closed.
 * 3. Consent-demanding operations return 428 with `/webauthn/intent` and `--sign` guidance.
 * 4. Raw PHP exception messages never leak to browser clients.
 * 5. Narrow `Operations::forNames()` / `declaredForNames()` resolution avoids building unrelated providers.
 */
final class GovernedActionOperationInvokerSecurityTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-invoker-sec-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/config', 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAllFiveSecurityLocksHoldOnGovernedActionInvoker(): void
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'config' => ['live' => ['secret' => str_repeat('a', 32)]],
            'plugins' => [LivePlugin::class, SecurityLocksTestPlugin::class],
        ]);
        $container->registerService(Kernel::class, $kernel);

        $invoker = new GovernedActionOperationInvoker($container);
        $principal = new SecurityPrincipal('u-1', ['sec:run']);

        // Lock 5: an unrelated exploding framework-style provider in config/operations.php is NOT built
        // when the requested operation is already satisfied by the booted kernel (`Operations::forNames()`).
        file_put_contents(
            $this->root . '/config/operations.php',
            "<?php return [\\Milpa\\AppRuntime\\Tests\\Web\\UnrelatedExplodingProvider::class];\n",
        );

        // Lock 1: Fixed args in signed state merge cleanly when omitted and refuse tampering when overridden.
        $signedState = new StateSnapshot('c-1', 'widget', '1.0.0', [
            'fixedArgs' => ['save' => ['tenant' => 'acme']],
        ]);
        $tampered = $invoker->invoke(
            'sec:echo',
            new InteractionRequest('c-1', 'widget', 'save', $signedState, ['tenant' => 'evil', 'note' => 'hi']),
            $principal,
        );
        self::assertFalse($tampered->allowed);
        self::assertSame(403, $tampered->statusCode);
        self::assertSame('fixed_argument_tampered', $tampered->code);

        $honest = $invoker->invoke(
            'sec:echo',
            new InteractionRequest('c-1', 'widget', 'save', $signedState, ['note' => 'hi']),
            $principal,
        );
        self::assertTrue($honest->allowed);
        self::assertSame(['tenant' => 'acme', 'note' => 'hi'], $honest->data);

        // Lock 2: CLI-only operation refused via supportsSurface().
        $cliOnly = $invoker->invoke(
            'sec:cli-only',
            new InteractionRequest('c-1', 'widget', 'run', new StateSnapshot('c-1', 'widget', '1.0.0', [])),
            $principal,
        );
        self::assertFalse($cliOnly->allowed);
        self::assertSame(403, $cliOnly->statusCode);
        self::assertSame('surface_not_supported', $cliOnly->code);

        // Lock 3: 428 confirmation_required carries /webauthn/intent and --sign guidance.
        $consent = $invoker->invoke(
            'sec:confirm',
            new InteractionRequest('c-1', 'widget', 'confirm', new StateSnapshot('c-1', 'widget', '1.0.0', [])),
            $principal,
        );
        self::assertFalse($consent->allowed);
        self::assertSame(428, $consent->statusCode);
        self::assertSame('confirmation_required', $consent->code);
        self::assertSame('/webauthn/intent', $consent->errors['intent_url'] ?? null);
        self::assertSame('php bin/coa sec:confirm --sign', $consent->errors['cli_hint'] ?? null);

        // Lock 4: Raw exception message (e.g. SQL / secret path) never leaks to browser client.
        $failed = $invoker->invoke(
            'sec:boom',
            new InteractionRequest('c-1', 'widget', 'boom', new StateSnapshot('c-1', 'widget', '1.0.0', [])),
            $principal,
        );
        self::assertFalse($failed->allowed);
        self::assertSame(500, $failed->statusCode);
        self::assertSame('operation_failed', $failed->code);
        self::assertStringNotContainsString('SECRET_DB_DSN', $failed->message);
        self::assertStringNotContainsString('/etc/shadow', $failed->message);
    }
}

final class UnrelatedExplodingProvider implements CommandProvider
{
    public function __construct()
    {
        throw new \RuntimeException('Should not instantiate unrelated provider during narrow forNames lookup');
    }

    public function operations(): array
    {
        return [];
    }
}

#[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://milpa.test', name: 'SecLocksPlugin', type: 'App')]
final class SecurityLocksTestPlugin implements PluginInterface, CommandProvider
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    public function container(): DIContainerInterface
    {
        return $this->container;
    }

    public function boot(): void
    {
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }

    public function operations(): array
    {
        return [
            new Operation(
                name: 'sec:echo',
                description: 'Echoes inputs.',
                handler: static fn (array $input): array => $input,
                inputSchema: [
                    'type' => 'object',
                    'required' => ['tenant', 'note'],
                    'properties' => [
                        'tenant' => ['type' => 'string'],
                        'note' => ['type' => 'string'],
                    ],
                ],
                scopes: ['sec:run'],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'sec:cli-only',
                description: 'Terminal-only operation.',
                handler: static fn (): array => ['ok' => true],
                surfaces: ['cli'],
                scopes: ['sec:run'],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'sec:confirm',
                description: 'Needs explicit confirmation.',
                handler: static fn (): array => ['ok' => true],
                mutating: true,
                requiresConfirmation: true,
                scopes: ['sec:run'],
                effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Irreversible),
            ),
            new Operation(
                name: 'sec:boom',
                description: 'Throws internal error.',
                handler: static function (): never {
                    throw new \RuntimeException('SECRET_DB_DSN=/etc/shadow failed');
                },
                scopes: ['sec:run'],
                effects: EffectProfile::readOnly(),
            ),
        ];
    }
}
