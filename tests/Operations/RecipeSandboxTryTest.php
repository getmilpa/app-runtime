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
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\Command\Effect\Mutation;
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

    /** A preview says how it is seen and how it is erased, and both commands know it. */
    public function testAPreviewIsListedAndErasedByTheCommandsItsNoteNames(): void
    {
        $container = $this->booted();
        [$first, $second] = [$this->tryIn($container)(['recipe' => 'notes']), $this->tryIn($container)(['recipe' => 'notes'])];
        self::assertStringContainsString('`php bin/coa sandbox:list`', $first['note']);
        self::assertStringContainsString("`php bin/coa sandbox:discard --workspace={$first['workspace']} --sign`", $first['note']);
        self::assertSame(Mutation::Persistent, $this->sandbox('sandbox:discard')->effectCeiling()->mutation, 'control: the terminal runs no unsigned call that lasts');

        $row = static fn (array $trial): array => [
            'workspace' => $trial['workspace'], 'recipe' => 'notes', 'planDigest' => $trial['planDigest'], 'previewFile' => $trial['previewFile'],
        ];
        $expected = [$row($first), $row($second)];
        usort($expected, static fn (array $a, array $b): int => $a['workspace'] <=> $b['workspace']);
        self::assertSame(['ok' => true, 'trials' => [], 'previews' => $expected], ($this->sandbox('sandbox:list')->handler)([]));

        self::assertSame(['ok' => true, 'discarded' => $first['workspace']], $this->discard($first['workspace']));
        self::assertDirectoryDoesNotExist($this->root . '/' . $first['previewDir']);
        self::assertSame([$row($second)], ($this->sandbox('sandbox:list')->handler)([])['previews']);
        self::assertSame(['ok' => false, 'error' => "no trial «{$first['workspace']}» to discard"], $this->discard($first['workspace']));
    }

    /** Only what `recipe:try` makes is a preview: another name, a link or a trial is not one, and none of it is erased. */
    public function testNothingButAPreviewIsErasedAsOne(): void
    {
        $trial = $this->tryIn($this->booted())(['recipe' => 'notes']);
        $trials = $this->root . '/var/trials';
        $preview = (string) file_get_contents($this->root . '/' . $trial['previewFile']);
        $outside = $this->root . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/preview.json', $preview);

        foreach (['recipe-notes-ABCDEF01', 'recipe-notes-abcdef0', 'recipe-notes-abcdef012', 'recipe--abcdef01', 'recipe-a..b-abcdef01', "recipe-notes-abcdef01\n", 'other-notes-abcdef01', 'my-recipe-notes-abcdef01'] as $name) {
            mkdir($trials . '/' . $name);
            file_put_contents($trials . '/' . $name . '/preview.json', $preview);
        }
        symlink($outside, $trials . '/recipe-link-abcdef01');
        mkdir($trials . '/recipe-file-abcdef01');
        symlink($outside . '/preview.json', $trials . '/recipe-file-abcdef01/preview.json');
        mkdir($trials . '/recipe-hard-abcdef01');
        link($outside . '/preview.json', $trials . '/recipe-hard-abcdef01/preview.json');
        mkdir($trials . '/recipe-none-abcdef01');
        mkdir($trials . '/recipe-directory-abcdef01/preview.json', 0o775, true);
        $made = scandir($trials);
        self::assertIsArray($made);

        self::assertSame([$trial['workspace']], array_column(($this->sandbox('sandbox:list')->handler)([])['previews'], 'workspace'));
        foreach ([...array_diff($made, [$trial['workspace']]), '', '../../outside', '../trials/' . $trial['workspace'], $trial['workspace'] . '/', './' . $trial['workspace'], $trials . '/' . $trial['workspace']] as $name) {
            self::assertSame(['ok' => false, 'error' => "no trial «{$name}» to discard"], $this->discard($name));
        }
        self::assertSame($made, scandir($trials));
        self::assertSame($preview, file_get_contents($outside . '/preview.json'));
        self::assertTrue($this->discard($trial['workspace'])['ok'], 'control: the one that is a preview goes');
    }

    public function testATrialsDirectoryThatIsALinkListsAndErasesNothing(): void
    {
        $trial = $this->tryIn($this->booted())(['recipe' => 'notes']);
        rename($this->root . '/var/trials', $this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $this->root . '/var/trials');

        self::assertSame([], ($this->sandbox('sandbox:list')->handler)([])['previews']);
        self::assertFalse($this->discard($trial['workspace'])['ok']);
        self::assertFileExists($this->root . '/elsewhere/' . $trial['workspace'] . '/preview.json');
    }

    /** Somebody else's file in the directory of a preview is theirs: the preview stays, and it says why. */
    public function testAPreviewThatHoldsSomethingElseIsKept(): void
    {
        $trial = $this->tryIn($this->booted())(['recipe' => 'notes']);
        file_put_contents($this->root . '/' . $trial['previewDir'] . '/notes.txt', 'mine');

        self::assertSame(
            ['ok' => false, 'error' => "{$trial['previewDir']} holds something recipe:try did not write (notes.txt), so nothing in it was erased"],
            $this->discard($trial['workspace']),
        );
        self::assertFileExists($this->root . '/' . $trial['previewFile']);
        self::assertStringEqualsFile($this->root . '/' . $trial['previewDir'] . '/notes.txt', 'mine');
        self::assertSame([$trial['workspace']], array_column(($this->sandbox('sandbox:list')->handler)([])['previews'], 'workspace'));
    }

    /** A preview cut short is still listed, said to be unreadable, and can be erased. */
    public function testAPreviewThatCannotBeReadIsListedAsSuchAndErased(): void
    {
        $trial = $this->tryIn($this->booted())(['recipe' => 'notes']);
        foreach (['{"disposable": tr', '[]', '{"disposable":true,"recipe":["notes"],"planDigest":"sha256:short"}'] as $bytes) {
            file_put_contents($this->root . '/' . $trial['previewFile'], $bytes);
            self::assertSame([[
                'workspace' => $trial['workspace'], 'recipe' => null, 'planDigest' => null, 'previewFile' => $trial['previewFile'],
                'error' => 'preview.json does not hold what recipe:try writes',
            ]], ($this->sandbox('sandbox:list')->handler)([])['previews']);
        }
        self::assertTrue($this->discard($trial['workspace'])['ok']);
        self::assertSame([], glob($this->root . '/var/trials/*'));
    }

    private function booted(): DIContainer
    {
        $container = new DIContainer();
        $container->registerService(Kernel::class, Kernel::boot(['root' => $this->root, 'container' => $container, 'plugins' => []]));

        return $container;
    }

    private function sandbox(string $name): Operation
    {
        return array_column((new TrialOperations(new DIContainer(), null, $this->root))->operations(), null, 'name')[$name];
    }

    /** @return array<string, mixed> */
    private function discard(string $workspace): array
    {
        return ($this->sandbox('sandbox:discard')->handler)(['workspace' => $workspace]);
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
