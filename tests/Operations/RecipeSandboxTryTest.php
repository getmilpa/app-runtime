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

use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\Command\Operation;
use Milpa\Console\Consent;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Verifies ADR 0675 Decision #10 (`sandbox-then-sign`):
 * - `recipe:try` runs keyless without demanding cryptographic consent (`Consent::demanded() === false`),
 *   writes ONLY into a disposable `var/trials/` preview directory, leaves the real app untouched,
 *   and returns the exact signed `promoteCommand`.
 * - `recipe:apply` continues to demand cryptographic consent (`Consent::demanded() === true`).
 */
final class RecipeSandboxTryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-recipe-try-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/recipes', 0o775, true);
        mkdir($this->root . '/vendor', 0o775, true);
        file_put_contents($this->root . '/recipes/notes.json', json_encode([
            'foundation' => ['domain' => 'notes', 'objective' => 'Personal notes'],
            'requires' => ['capabilities' => []],
            'work' => [
                ['op' => 'screen:list', 'args' => []],
            ],
        ], \JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testRecipeTryRunsKeylessInDisposableSandboxWhileApplyStillDemandsSignature(): void
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'plugins' => [],
        ]);
        $container->registerService(Kernel::class, $kernel);

        $ops = [];
        foreach ((new RecipeOperations($container))->operations() as $op) {
            $ops[$op->name] = $op;
        }

        self::assertArrayHasKey('recipe:try', $ops);
        self::assertArrayHasKey('recipe:apply', $ops);

        /** @var Operation $tryOp */
        $tryOp = $ops['recipe:try'];
        /** @var Operation $applyOp */
        $applyOp = $ops['recipe:apply'];

        // Positive control: keyless disposable sandbox trial requires NO signature.
        self::assertFalse(Consent::demanded($tryOp, ['recipe' => 'notes']));
        // Negative control: real application promotion STILL demands cryptographic signature.
        self::assertTrue(Consent::demanded($applyOp, ['recipe' => 'notes']));

        $result = ($tryOp->handler)(['recipe' => 'notes']);
        self::assertTrue($result['ok'] ?? false);
        self::assertTrue($result['disposable'] ?? false);
        self::assertStringStartsWith('var/trials/recipe-notes-', (string) ($result['previewDir'] ?? ''));
        self::assertStringContainsString('--sign', (string) ($result['promoteCommand'] ?? ''));
        self::assertFileExists($this->root . '/' . $result['previewFile']);

        // Path traversal refused cleanly.
        $traversal = ($tryOp->handler)(['recipe' => '../etc/passwd']);
        self::assertFalse($traversal['ok'] ?? true);
    }

    /** Whoever read a trial promotes that plan and no other, so its four mentions are one digest. */
    public function testTheTrialNamesThePlanThatItsPromotionSigns(): void
    {
        $container = new DIContainer();
        $container->registerService(Kernel::class, Kernel::boot(['root' => $this->root, 'container' => $container, 'plugins' => []]));

        $trial = $this->tryIn($container)(['recipe' => 'notes']);
        $plan = $this->handler($container, 'recipe:plan')(['recipe' => 'notes']);
        $preview = json_decode((string) file_get_contents($this->root . '/' . $trial['previewFile']), true, 512, \JSON_THROW_ON_ERROR);

        self::assertMatchesRegularExpression('/\Asha256:[a-f0-9]{64}\z/', $plan['plan_digest'], 'control: the plan has one');
        self::assertSame($plan['plan_digest'], $trial['planDigest']);
        self::assertSame($plan['plan_digest'], $preview['planDigest']);
        foreach ([$trial, $preview] as $said) {
            self::assertSame(1, preg_match('/ --plan=(\S+) --sign\z/', $said['promoteCommand'], $signed));
            self::assertSame($plan['plan_digest'], $signed[1]);
        }
    }

    /** The name is wrong whether or not an app booted, and that is what the caller can correct. */
    public function testANameThatIsAPathIsRefusedBeforeTheKernelIsAsked(): void
    {
        $try = $this->tryIn(new DIContainer());

        self::assertSame(['ok' => false, 'error' => '«../etc/passwd» is not a recipe name: a recipe is named, not located'], $try(['recipe' => '../etc/passwd']));
        self::assertSame('no kernel: recipe:try needs a booted app', $try(['recipe' => 'notes'])['error'] ?? null, 'control: a name that is a name goes on');
    }

    /** A preview that could not be written is not a preview: nothing names a file that is not there. */
    public function testATrialItCannotWriteIsNotReportedAsOne(): void
    {
        $container = new DIContainer();
        $container->registerService(Kernel::class, Kernel::boot(['root' => $this->root, 'container' => $container, 'plugins' => []]));
        mkdir($this->root . '/var/trials', 0o775, true);
        $mask = umask(0o777);
        try {
            $result = $this->tryIn($container)(['recipe' => 'notes']);
        } finally {
            umask($mask);
        }

        self::assertSame(['ok' => false, 'error' => 'cannot write the preview of this trial under var/trials/'], $result);
        self::assertSame([], glob($this->root . '/var/trials/*'), 'and it leaves no empty trial behind');
    }

    /** @return \Closure(array<string, mixed>): array<string, mixed> */
    private function tryIn(DIContainer $container): \Closure
    {
        return $this->handler($container, 'recipe:try');
    }

    /** @return \Closure(array<string, mixed>): array<string, mixed> */
    private function handler(DIContainer $container, string $name): \Closure
    {
        foreach ((new RecipeOperations($container))->operations() as $operation) {
            if ($operation->name === $name) {
                return ($operation->handler)(...);
            }
        }
        self::fail($name . ' is not declared');
    }
}
