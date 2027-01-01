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

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionPolicy;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AffirmativeAnswer;
use Milpa\AppRuntime\Agent\KeyedDeclarations;
use Milpa\AppRuntime\Agent\PluginRegistryMerge;
use Milpa\AppRuntime\Agent\SessionGateQuestions;
use Milpa\AppRuntime\Agent\SessionPromotionConsent;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Tests\Fixtures\ApprovedPromotion;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Three-way per-FQCN merging of `config/plugins.php`, sibling conflict reporting, and pre-consent stale refusal.
 *
 * @internal
 */
final class PluginRegistryMergeTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-plugin-merge-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o777, true);
        mkdir($this->root . '/var', 0o777, true);
        mkdir($this->root . '/src/Plugins/Core', 0o777, true);
        file_put_contents($this->root . '/src/A.php', "<?php // a\n");
        file_put_contents($this->root . '/config/plugins.php', <<<'PHP'
<?php

/**
 * Registered application plugins.
 */

declare(strict_types=1);

use App\Plugins\Core\Core;

return [
    // Always active
    Core::class,
];

PHP);
    }

    protected function tearDown(): void
    {
        self::rmrf($this->root);
    }

    public function testDisjointPluginRegistrationsMergeCleanlyPreserveCommentsAndUndo(): void
    {
        $a = $this->trial('pa');
        $b = $this->trial('pb');

        file_put_contents($a->copy . '/config/plugins.php', <<<'PHP'
<?php

/**
 * Registered application plugins.
 */

declare(strict_types=1);

use App\Plugins\Alpha\Alpha;
use App\Plugins\Core\Core;

return [
    // Always active
    Core::class,
    Alpha::class,
];

PHP);
        file_put_contents($b->copy . '/config/plugins.php', <<<'PHP'
<?php

/**
 * Registered application plugins.
 */

declare(strict_types=1);

use App\Plugins\Beta\Beta;
use App\Plugins\Core\Core;

return [
    // Always active
    Core::class,
    Beta::class,
];

PHP);

        $first = $this->promote($a);
        self::assertTrue($first['ok'] ?? false, json_encode($first) ?: '');
        self::assertSame([
            ['workspace' => 'pb', 'files' => ['config/plugins.php']],
        ], $first['other_trials_with_changes'] ?? null, 'cleanly mergeable sibling must not be flagged conflicting');
        self::assertStringContainsString('pb (config/plugins.php — promote or discard)', (string) ($first['note'] ?? ''));

        $second = $this->promote($b);
        self::assertTrue($second['ok'] ?? false, json_encode($second) ?: '');
        self::assertSame(['config/plugins.php' => ['App\\Plugins\\Beta\\Beta']], $second['merged'] ?? null);

        $merged = (string) file_get_contents($this->root . '/config/plugins.php');
        self::assertStringContainsString('Registered application plugins.', $merged);
        self::assertStringContainsString('// Always active', $merged);
        self::assertStringContainsString('use App\\Plugins\\Alpha\\Alpha;', $merged);
        self::assertStringContainsString('use App\\Plugins\\Beta\\Beta;', $merged);
        self::assertStringContainsString('    Core::class,', $merged);
        self::assertStringContainsString('    Alpha::class,', $merged);
        self::assertStringContainsString('    Beta::class,', $merged);
        self::assertSame(
            ['App\\Plugins\\Core\\Core', 'App\\Plugins\\Alpha\\Alpha', 'App\\Plugins\\Beta\\Beta'],
            $this->evaluatedPlugins($merged),
        );

        $undo = TrialWorkspace::undo($this->root, $b->id);
        self::assertTrue($undo['ok'] ?? false, json_encode($undo) ?: '');
        self::assertSame(
            ['App\\Plugins\\Core\\Core', 'App\\Plugins\\Alpha\\Alpha'],
            $this->evaluatedPlugins((string) file_get_contents($this->root . '/config/plugins.php')),
            'undoing the merged promotion removes Beta and keeps Alpha',
        );
    }

    public function testSamePluginRegisteredByTwoTrialsConflictsAndFlagsSibling(): void
    {
        $a = $this->trial('ca');
        $b = $this->trial('cb');

        $withAlpha = <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Alpha\Alpha;
use App\Plugins\Core\Core;

return [
    Core::class,
    Alpha::class,
];

PHP;
        file_put_contents($a->copy . '/config/plugins.php', $withAlpha);
        file_put_contents($b->copy . '/config/plugins.php', $withAlpha);

        $first = $this->promote($a);
        self::assertTrue($first['ok'] ?? false, json_encode($first) ?: '');
        self::assertSame([
            ['workspace' => 'cb', 'files' => ['config/plugins.php'], 'conflicts' => ['config/plugins.php']],
        ], $first['other_trials_with_changes'] ?? null);

        $refused = $this->promote($b);
        self::assertFalse($refused['ok'] ?? true);
        self::assertSame(['config/plugins.php' => ['App\\Plugins\\Alpha\\Alpha']], $refused['conflicts'] ?? null);
    }

    public function testRemovalRemovesEntryAndOrphanedUseWhileConflictingWhenAlreadyRemoved(): void
    {
        $a = $this->trial('ra');
        $b = $this->trial('rb');
        $c = $this->trial('rc');

        file_put_contents($a->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Alpha\Alpha;
use App\Plugins\Core\Core;

return [
    Core::class,
    Alpha::class,
];

PHP);
        file_put_contents($b->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
];

PHP);
        file_put_contents($c->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
];

PHP);

        self::assertTrue($this->promote($a)['ok'] ?? false);
        $removed = $this->promote($b);
        self::assertTrue($removed['ok'] ?? false, json_encode($removed) ?: '');
        self::assertSame(['config/plugins.php' => ['App\\Plugins\\Core\\Core']], $removed['merged'] ?? null);

        $afterRemoval = (string) file_get_contents($this->root . '/config/plugins.php');
        self::assertStringNotContainsString('use App\\Plugins\\Core\\Core;', $afterRemoval);
        self::assertStringNotContainsString('Core::class', $afterRemoval);
        self::assertSame(['App\\Plugins\\Alpha\\Alpha'], $this->evaluatedPlugins($afterRemoval));

        // Third trial also tries to remove Core, which is no longer present in house -> conflict.
        $conflict = $this->promote($c);
        self::assertFalse($conflict['ok'] ?? true);
        self::assertSame(['config/plugins.php' => ['App\\Plugins\\Core\\Core']], $conflict['conflicts'] ?? null);
    }

    public function testShortNameCollisionUsesFullyQualifiedClassWithoutCollidingUse(): void
    {
        $a = $this->trial('sa');
        $b = $this->trial('sb');

        file_put_contents($a->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Core\Core;
use App\Plugins\Alpha\Plugin;

return [
    Core::class,
    Plugin::class,
];

PHP);
        file_put_contents($b->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Core\Core;
use App\Plugins\Beta\Plugin;

return [
    Core::class,
    Plugin::class,
];

PHP);

        self::assertTrue($this->promote($a)['ok'] ?? false);
        $second = $this->promote($b);
        self::assertTrue($second['ok'] ?? false, json_encode($second) ?: '');

        $merged = (string) file_get_contents($this->root . '/config/plugins.php');
        self::assertStringContainsString('use App\\Plugins\\Alpha\\Plugin;', $merged);
        self::assertStringNotContainsString('use App\\Plugins\\Beta\\Plugin;', $merged);
        self::assertStringContainsString('    \\App\\Plugins\\Beta\\Plugin::class,', $merged);
        self::assertSame(
            ['App\\Plugins\\Core\\Core', 'App\\Plugins\\Alpha\\Plugin', 'App\\Plugins\\Beta\\Plugin'],
            $this->evaluatedPlugins($merged),
        );
    }

    public function testAliasedImportsAndEmptySingleLineRegistryMergeCleanly(): void
    {
        file_put_contents($this->root . '/config/plugins.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n");
        $a = $this->trial('ea');
        $b = $this->trial('eb');

        file_put_contents($a->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Alpha\Alpha as FirstPlugin;

return [
    FirstPlugin::class,
];

PHP);
        file_put_contents($b->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    \App\Plugins\Beta\Beta::class,
];

PHP);

        self::assertTrue($this->promote($a)['ok'] ?? false);
        $second = $this->promote($b);
        self::assertTrue($second['ok'] ?? false, json_encode($second) ?: '');

        $merged = (string) file_get_contents($this->root . '/config/plugins.php');
        self::assertSame(
            ['App\\Plugins\\Alpha\\Alpha', 'App\\Plugins\\Beta\\Beta'],
            $this->evaluatedPlugins($merged),
        );
    }

    public function testCommentOnlyTrialEditFailsClosedToFileLevelStaleRefusal(): void
    {
        $a = $this->trial('fa');
        $b = $this->trial('fb');

        file_put_contents($a->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Alpha\Alpha;
use App\Plugins\Core\Core;

return [
    Core::class,
    Alpha::class,
];

PHP);
        file_put_contents($b->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Core\Core;

// Only a comment changed, membership is identical to base.
return [
    Core::class,
];

PHP);

        self::assertTrue($this->promote($a)['ok'] ?? false);
        $refused = $this->promote($b);
        self::assertFalse($refused['ok'] ?? true);
        self::assertSame([KeyedDeclarations::PLUGIN_REGISTRY_PATH], $refused['stale'] ?? null);
        self::assertArrayNotHasKey('conflicts', $refused);
    }

    /** @return iterable<string, array{string}> */
    public static function nonDeclarativePluginFiles(): iterable
    {
        yield 'variable expression' => ["<?php\n\$p = App\\Plugins\\X\\X::class;\nreturn [\$p];\n"];
        yield 'function call' => ["<?php\nreturn array_merge([App\\Plugins\\Core\\Core::class], [App\\Plugins\\X\\X::class]);\n"];
        yield 'conditional' => ["<?php\nif (true) { return [App\\Plugins\\X\\X::class]; }\nreturn [];\n"];
        yield 'loop' => ["<?php\nforeach ([] as \$x) {}\nreturn [];\n"];
        yield 'dynamic class string' => ["<?php\nreturn ['App\\\\Plugins\\\\Core\\\\Core', 'App\\\\Plugins\\\\X\\\\X'];\n"];
        yield 'multiple returns' => ["<?php\nreturn [App\\Plugins\\Core\\Core::class];\nreturn [App\\Plugins\\X\\X::class];\n"];
        yield 'associative entry' => ["<?php\nreturn ['core' => App\\Plugins\\Core\\Core::class];\n"];
        yield 'reserved self::class' => ["<?php\nreturn [self::class];\n"];
        yield 'syntax error' => ["<?php\nreturn [App\\Plugins\\Core\\Core::class\n"];
        yield 'extra statement after return' => ["<?php\nreturn [App\\Plugins\\Core\\Core::class];\n\$sentinel = 1;\n"];
        yield 'side-effect call that must never run' => ["<?php\nfile_put_contents(__DIR__ . '/executed.flag', 'pwn');\nreturn [App\\Plugins\\Core\\Core::class];\n"];
        yield 'grouped use import' => ["<?php\nuse App\\Plugins\\{Core\\Core, Alpha\\Alpha};\nreturn [Core::class, Alpha::class];\n"];
        yield 'comma use import' => ["<?php\nuse App\\Plugins\\Core\\Core, App\\Plugins\\Alpha\\Alpha;\nreturn [Core::class, Alpha::class];\n"];
        yield 'use function import' => ["<?php\nuse function strlen;\nreturn [App\\Plugins\\Core\\Core::class];\n"];
        yield 'use const import' => ["<?php\nuse const PHP_EOL;\nreturn [App\\Plugins\\Core\\Core::class];\n"];
        yield 'namespace declaration' => ["<?php\nnamespace App\\Config;\nreturn [\\App\\Plugins\\Core\\Core::class];\n"];
        yield 'short open tag' => ["<? return [App\\Plugins\\Core\\Core::class];\n"];
        yield 'closing php tag' => ["<?php\nreturn [App\\Plugins\\Core\\Core::class];\n?>\n"];
        yield 'declare strict_types=0' => ["<?php\ndeclare(strict_types=0);\nreturn [App\\Plugins\\Core\\Core::class];\n"];
        yield 'declare ticks=1' => ["<?php\ndeclare(ticks=1);\nreturn [App\\Plugins\\Core\\Core::class];\n"];
        yield 'duplicate FQCN in same file' => ["<?php\nreturn [App\\Plugins\\Core\\Core::class, App\\Plugins\\Core\\Core::class];\n"];
        yield 'case-colliding duplicate FQCN in same file' => ["<?php\nreturn [App\\Plugins\\Core\\Core::class, App\\Plugins\\Core\\core::class];\n"];
        yield 'array spread expression' => ["<?php\nreturn [App\\Plugins\\Core\\Core::class, ...\$extra];\n"];
    }

    #[DataProvider('nonDeclarativePluginFiles')]
    public function testNonDeclarativeHouseOrProposedFilesFailClosedWithoutExecutingPhp(string $malformed): void
    {
        $a = $this->trial('na');
        $b = $this->trial('nb');

        file_put_contents($a->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Alpha\Alpha;
use App\Plugins\Core\Core;

return [
    Core::class,
    Alpha::class,
];

PHP);
        file_put_contents($b->copy . '/config/plugins.php', $malformed);

        self::assertTrue($this->promote($a)['ok'] ?? false);
        $refused = $this->promote($b);
        self::assertFalse($refused['ok'] ?? true);
        self::assertSame([KeyedDeclarations::PLUGIN_REGISTRY_PATH], $refused['stale'] ?? null);
        self::assertFileDoesNotExist($this->root . '/config/executed.flag');
        self::assertFileDoesNotExist($b->copy . '/config/executed.flag');

        // Also test malformed house directly through PluginRegistryMerge::merge().
        $tmpHouse = $this->root . '/config/malformed-house.php';
        file_put_contents($tmpHouse, $malformed);
        self::assertNull(PluginRegistryMerge::merge(
            $a->baseDirectory() . '/base/config/plugins.php',
            $this->root . '/config/plugins.php',
            $tmpHouse,
            true,
        ));
        self::assertFileDoesNotExist($this->root . '/config/executed.flag');
    }

    public function testConsentRefusesUnmergeableStaleAndConflictingTrialsBeforePausingWhileAllowingCleanMerge(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Register plugins', AutonomyMode::Auto);
        $router = new TrialRouter($this->root, new TrialRunner(), $this->stub());
        $operation = new Operation('sandbox:promote', 'Promote.', null, mutating: true);

        // 1. Unmergeably stale plain file: src/A.php moved in the house.
        $stalePlain = $this->trial('stale1');
        file_put_contents($stalePlain->copy . '/src/A.php', "<?php // trial\n");
        file_put_contents($this->root . '/src/A.php', "<?php // house moved\n");

        $consent = $this->consent($store, $router);
        self::assertFalse($consent->promotableFromAnswer('stale1'));
        $refusal = $consent->judge($operation, ['workspace' => 'stale1'], null);
        self::assertNotNull($refusal);
        self::assertStringContainsString('src/A.php', $refusal);
        self::assertNull($store->load('s')?->question, 'must refuse stale trial without raising a PendingQuestion');

        // 2. Parallel plugin trials: first promotes Alpha; second conflicts on Alpha; third cleanly merges Beta.
        $first = $this->trial('plug1');
        $conflicting = $this->trial('plug2');
        $mergeable = $this->trial('plug3');

        $alphaFile = <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Alpha\Alpha;
use App\Plugins\Core\Core;

return [
    Core::class,
    Alpha::class,
];

PHP;
        $betaFile = <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Beta\Beta;
use App\Plugins\Core\Core;

return [
    Core::class,
    Beta::class,
];

PHP;
        file_put_contents($first->copy . '/config/plugins.php', $alphaFile);
        file_put_contents($conflicting->copy . '/config/plugins.php', $alphaFile);
        file_put_contents($mergeable->copy . '/config/plugins.php', $betaFile);

        self::assertTrue($this->promote($first)['ok'] ?? false);

        // Conflicting config/plugins.php refused before human consent.
        $consent = $this->consent($store, $router);
        self::assertFalse($consent->promotableFromAnswer('plug2'));
        $conflictRefusal = $consent->judge($operation, ['workspace' => 'plug2'], null);
        self::assertNotNull($conflictRefusal);
        self::assertStringContainsString('config/plugins.php', $conflictRefusal);
        self::assertStringContainsString('App\\Plugins\\Alpha\\Alpha', $conflictRefusal);
        self::assertNull($store->load('s')?->question, 'must refuse conflicting plugins.php without raising a PendingQuestion');

        // Cleanly mergeable config/plugins.php asks consent, honors yes, and boots merged house through BootProbe.
        self::assertTrue($consent->promotableFromAnswer('plug3'));
        $questionLine = $consent->judge($operation, ['workspace' => 'plug3'], null);
        self::assertNotNull($questionLine);
        self::assertSame('perm:sandbox:promote', $store->load('s')?->question?->id);

        $store->answer('s', 'perm:sandbox:promote', AffirmativeAnswer::YES, new Principal('passkey:person', verified: true), 'test');
        $approved = $this->consent($store, $router);
        self::assertNull($approved->judge($operation, ['workspace' => 'plug3'], null));

        mkdir($this->root . '/vendor', 0o777, true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n");
        $probeScript = $this->root . '/var/boot-check.php';
        file_put_contents($probeScript, <<<'PHP'
<?php
$candidateRoot = $argv[2] ?? '';
$plugins = require $candidateRoot . '/config/plugins.php';
$expected = ['App\\Plugins\\Core\\Core', 'App\\Plugins\\Alpha\\Alpha', 'App\\Plugins\\Beta\\Beta'];
if ($plugins === $expected) {
    echo "@@house-observe " . json_encode(['ok' => true]) . "\n";
    exit(0);
}
echo "@@house-observe " . json_encode(['ok' => false, 'error' => 'unexpected plugins: ' . implode(',', $plugins)]) . "\n";
exit(1);
PHP);
        $probe = new BootProbe(script: $probeScript, runner: new TrialRunner(bwrap: '/nonexistent-bwrap'));
        $promoteOp = (new TrialOperations(new DIContainer(), $store, $this->root, bootProbe: $probe))->operations()[0];
        $result = ($promoteOp->handler)(
            ['workspace' => 'plug3'],
            null,
            new ToolContext(
                principal: 'w',
                channel: 'cli',
                scopes: ['*'],
                extra: [TrialOperations::APPROVED_PROMOTION => $approved->approvedPromotion(...)],
            ),
        );

        self::assertTrue($result['ok'] ?? false, json_encode($result) ?: '');
        self::assertSame(
            ['App\\Plugins\\Core\\Core', 'App\\Plugins\\Alpha\\Alpha', 'App\\Plugins\\Beta\\Beta'],
            $this->evaluatedPlugins((string) file_get_contents($this->root . '/config/plugins.php')),
            'HouseBootWitness + BootProbe booted and landed the merged config/plugins.php candidate',
        );
    }

    public function testSharedNamespaceImportStaysWhenSurvivingEntryStillUsesItAndSymlinkFailsClosed(): void
    {
        file_put_contents($this->root . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Shared;

return [
    Shared\First::class,
    Shared\Second::class,
];

PHP);
        $a = $this->trial('sh1');
        $b = $this->trial('sh2');

        file_put_contents($a->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Shared;
use App\Plugins\Extra\Extra;

return [
    Shared\First::class,
    Shared\Second::class,
    Extra::class,
];

PHP);
        file_put_contents($b->copy . '/config/plugins.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Plugins\Shared;

return [
    Shared\Second::class,
];

PHP);

        self::assertTrue($this->promote($a)['ok'] ?? false);
        $merged = $this->promote($b);
        self::assertTrue($merged['ok'] ?? false, json_encode($merged) ?: '');
        $contents = (string) file_get_contents($this->root . '/config/plugins.php');
        self::assertStringContainsString('use App\\Plugins\\Shared;', $contents, 'shared import still used by Shared\\Second must remain');
        self::assertSame(
            ['App\\Plugins\\Shared\\Second', 'App\\Plugins\\Extra\\Extra'],
            $this->evaluatedPlugins($contents),
        );

        // Symlinked input fails closed without reading through the link.
        $link = $this->root . '/config/symlink-plugins.php';
        symlink($this->root . '/config/plugins.php', $link);
        self::assertNull(PluginRegistryMerge::merge(
            $a->baseDirectory() . '/base/config/plugins.php',
            $this->root . '/config/plugins.php',
            $link,
            true,
        ));
    }

    public function testSingleLineNoTrailingCommaAndCommentOnReturnLineAndCrlfAndCaseCollision(): void
    {
        // 1. Single-line `return [Core::class];` (no trailing comma, no whitespace before `]`).
        file_put_contents(
            $this->root . '/config/plugins.php',
            "<?php\n\ndeclare(strict_types=1);\n\nuse App\\Plugins\\Core\\Core;\n\nreturn [Core::class];\n",
        );
        $s1 = $this->trial('sl1');
        $s2 = $this->trial('sl2');
        file_put_contents(
            $s1->copy . '/config/plugins.php',
            "<?php\n\ndeclare(strict_types=1);\n\nuse App\\Plugins\\Core\\Core;\nuse App\\Plugins\\Alpha\\Alpha;\n\nreturn [Core::class, Alpha::class];\n",
        );
        file_put_contents(
            $s2->copy . '/config/plugins.php',
            "<?php\n\ndeclare(strict_types=1);\n\nuse App\\Plugins\\Core\\Core;\nuse App\\Plugins\\Beta\\Beta;\n\nreturn [Core::class, Beta::class];\n",
        );
        self::assertTrue($this->promote($s1)['ok'] ?? false);
        $singleMerged = $this->promote($s2);
        self::assertTrue($singleMerged['ok'] ?? false, json_encode($singleMerged) ?: '');
        self::assertSame(
            ['App\\Plugins\\Core\\Core', 'App\\Plugins\\Alpha\\Alpha', 'App\\Plugins\\Beta\\Beta'],
            $this->evaluatedPlugins((string) file_get_contents($this->root . '/config/plugins.php')),
        );

        // 2. Comment ending on the `return [` line falls back safely to inline `\FQCN::class,`.
        file_put_contents(
            $this->root . '/config/plugins.php',
            "<?php\n/* header */ return [\n    \\App\\Plugins\\Core\\Core::class,\n];\n",
        );
        $c1 = $this->trial('cm1');
        $c2 = $this->trial('cm2');
        file_put_contents(
            $c1->copy . '/config/plugins.php',
            "<?php\n/* header */ return [\n    \\App\\Plugins\\Core\\Core::class,\n    \\App\\Plugins\\Alpha\\Alpha::class,\n];\n",
        );
        file_put_contents(
            $c2->copy . '/config/plugins.php',
            "<?php\n/* header */ return [\n    \\App\\Plugins\\Core\\Core::class,\n    \\App\\Plugins\\Beta\\Beta::class,\n];\n",
        );
        self::assertTrue($this->promote($c1)['ok'] ?? false);
        $commentMerged = $this->promote($c2);
        self::assertTrue($commentMerged['ok'] ?? false, json_encode($commentMerged) ?: '');
        $commentBytes = (string) file_get_contents($this->root . '/config/plugins.php');
        self::assertStringContainsString('/* header */ return [', $commentBytes);
        self::assertStringContainsString('\\App\\Plugins\\Beta\\Beta::class,', $commentBytes);
        self::assertSame(
            ['App\\Plugins\\Core\\Core', 'App\\Plugins\\Alpha\\Alpha', 'App\\Plugins\\Beta\\Beta'],
            $this->evaluatedPlugins($commentBytes),
        );

        // 3. CRLF newline style is preserved without mixing bare LF lines.
        $crlfBase = "<?php\r\n\r\ndeclare(strict_types=1);\r\n\r\nuse App\\Plugins\\Core\\Core;\r\n\r\nreturn [\r\n    Core::class,\r\n];\r\n";
        file_put_contents($this->root . '/config/plugins.php', $crlfBase);
        $r1 = $this->trial('cr1');
        $r2 = $this->trial('cr2');
        file_put_contents(
            $r1->copy . '/config/plugins.php',
            "<?php\r\n\r\ndeclare(strict_types=1);\r\n\r\nuse App\\Plugins\\Core\\Core;\r\nuse App\\Plugins\\Alpha\\Alpha;\r\n\r\nreturn [\r\n    Core::class,\r\n    Alpha::class,\r\n];\r\n",
        );
        file_put_contents(
            $r2->copy . '/config/plugins.php',
            "<?php\r\n\r\ndeclare(strict_types=1);\r\n\r\nuse App\\Plugins\\Core\\Core;\r\nuse App\\Plugins\\Beta\\Beta;\r\n\r\nreturn [\r\n    Core::class,\r\n    Beta::class,\r\n];\r\n",
        );
        self::assertTrue($this->promote($r1)['ok'] ?? false);
        self::assertTrue($this->promote($r2)['ok'] ?? false);
        $crlfMerged = (string) file_get_contents($this->root . '/config/plugins.php');
        self::assertStringContainsString("\r\n", $crlfMerged);
        self::assertSame(0, preg_match('/(?<!\r)\n/', $crlfMerged), 'CRLF file must not gain bare LF line endings');

        // 4. Case-colliding FQCN across trials is refused as a conflict.
        $k1 = $this->trial('kc1');
        $k2 = $this->trial('kc2');
        file_put_contents(
            $k1->copy . '/config/plugins.php',
            "<?php\ndeclare(strict_types=1);\nreturn [\\App\\Plugins\\Core\\Core::class, \\App\\Plugins\\Alpha\\Alpha::class, \\App\\Plugins\\Beta\\Beta::class, \\App\\Plugins\\Gamma\\Gamma::class];\n",
        );
        file_put_contents(
            $k2->copy . '/config/plugins.php',
            "<?php\ndeclare(strict_types=1);\nreturn [\\App\\Plugins\\Core\\Core::class, \\App\\Plugins\\Alpha\\Alpha::class, \\App\\Plugins\\Beta\\Beta::class, \\App\\Plugins\\Gamma\\gamma::class];\n",
        );
        self::assertTrue($this->promote($k1)['ok'] ?? false);
        $caseConflict = $this->promote($k2);
        self::assertFalse($caseConflict['ok'] ?? true);
        self::assertSame(['config/plugins.php' => ['App\\Plugins\\Gamma\\gamma']], $caseConflict['conflicts'] ?? null);
    }

    public function testSymlinkedParentDirectoryRefusesInConsentWithoutUncaughtExceptionOrPendingQuestion(): void
    {
        $outside = sys_get_temp_dir() . '/milpa-outside-' . bin2hex(random_bytes(5));
        mkdir($outside, 0o777, true);
        // Identical bytes to the house's original config/plugins.php: only CandidateTreeInspector::regularPath()
        // before $ws->stale() prevents following `config -> $outside` and treating the target as unmoved.
        copy($this->root . '/config/plugins.php', $outside . '/plugins.php');

        try {
            $trial = $this->trial('symparent');
            file_put_contents(
                $trial->copy . '/config/plugins.php',
                "<?php\ndeclare(strict_types=1);\nreturn [\\App\\Plugins\\Core\\Core::class, \\App\\Plugins\\Beta\\Beta::class];\n",
            );

            // Replace house `config` directory with a symlink pointing outside the house.
            self::rmrf($this->root . '/config');
            symlink($outside, $this->root . '/config');

            $store = new SessionStore(new InMemoryEventStore());
            $store->start('s', 'Register plugins', AutonomyMode::Auto);
            $router = new TrialRouter($this->root, new TrialRunner(), $this->stub());
            $operation = new Operation('sandbox:promote', 'Promote.', null, mutating: true);
            $consent = $this->consent($store, $router);

            self::assertFalse($consent->promotableFromAnswer('symparent'));
            $refusal = $consent->judge($operation, ['workspace' => 'symparent'], null);
            self::assertNotNull($refusal);
            self::assertStringContainsString('cannot be promoted', $refusal);
            self::assertNull($store->load('s')?->question, 'symlinked parent must refuse cleanly with no PendingQuestion');
        } finally {
            if (is_link($this->root . '/config')) {
                unlink($this->root . '/config');
            }
            self::rmrf($outside);
        }
    }

    private function consent(SessionStore $store, TrialRouter $router): SessionPromotionConsent
    {
        $session = $store->load('s');
        self::assertNotNull($session);
        $questions = new SessionGateQuestions($store, $session, new SessionPolicy(), trialRouter: $router);

        return new SessionPromotionConsent($store, $session, $questions, $router);
    }

    private function trial(string $id): TrialWorkspace
    {
        return TrialWorkspace::materialize($this->root, $id, $this->stub());
    }

    private function stub(): string
    {
        return \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php';
    }

    /** @return array<string, mixed> */
    private function promote(TrialWorkspace $trial): array
    {
        $promote = (new TrialOperations(new DIContainer(), root: $this->root))->operations()[0];

        return ($promote->handler)(['workspace' => $trial->id], null, ApprovedPromotion::of(new ToolContext(
            principal: 'w',
            channel: 'cli',
            scopes: ['*'],
        ), $this->root, $trial->id));
    }

    /**
     * Evaluate a known-good test fixture in memory purely to assert PHP agrees with the tokenizer's FQCN list.
     *
     * @return list<string>
     */
    private function evaluatedPlugins(string $php): array
    {
        $tmp = $this->root . '/var/eval-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($tmp, $php);
        $loaded = require $tmp;
        unlink($tmp);
        self::assertIsArray($loaded);

        return array_values(array_map('strval', $loaded));
    }

    private static function rmrf(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::rmrf($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
