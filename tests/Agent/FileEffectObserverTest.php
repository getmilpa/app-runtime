<?php

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\FileEffectObserver;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use PHPUnit\Framework\TestCase;

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
final class FileEffectObserverTest extends TestCase
{
    public function testChangesHaveStableIdentitiesAndPromotionIsAnotherStage(): void
    {
        $empty = [];
        $a = ['src/X.php' => hash('sha256', 'a')];
        $b = ['src/X.php' => hash('sha256', 'b')];
        $added = FileEffectObserver::compare($empty, $a, 'proposal');
        self::assertTrue($added->known);
        self::assertCount(1, $added->artifacts);
        self::assertEquals($added, FileEffectObserver::compare($empty, $a, 'proposal'));
        self::assertSame([], FileEffectObserver::compare($a, $a, 'proposal')->artifacts);
        self::assertNotSame($added->artifacts, FileEffectObserver::compare($empty, $a, 'applied')->artifacts);
        self::assertNotSame($added->artifacts, FileEffectObserver::compare($a, $b, 'proposal')->artifacts);
        self::assertCount(1, FileEffectObserver::compare($a, $empty, 'proposal')->artifacts);
        self::assertFalse(FileEffectObserver::compare(null, $a, 'proposal')->known);
        self::assertFalse(FileEffectObserver::compare($a, null, 'proposal')->known);
    }

    public function testNativeBehaviorEvidenceNeedsARealPositiveVerdictAndStableInputs(): void
    {
        $output = ['ok' => true, 'ran' => true, 'tests' => 1, 'assertions' => 1, 'errors' => 0, 'failures' => 0];
        $state = ['tests/XTest.php' => hash('sha256', 'test'), 'src/X.php' => hash('sha256', 'subject')];
        $args = ['path' => 'tests/XTest.php'];
        $proof = FileEffectObserver::testEvidence('test', $args, $state, $output);
        self::assertCount(1, $proof);
        self::assertSame($proof, FileEffectObserver::testEvidence('test', $args + ['timeout' => 10], $state, $output));
        self::assertNotSame($proof, FileEffectObserver::testEvidence('test', $args, $state + ['src/Y.php' => hash('sha256', 'new')], $output));
        self::assertSame([], FileEffectObserver::testEvidence('make', $args, $state, $output));
        self::assertSame([], FileEffectObserver::testEvidence('test', $args, null, $output));
        foreach (['ok' => false, 'ran' => false, 'tests' => 0, 'assertions' => 0, 'errors' => 1, 'failures' => 1] as $key => $value) {
            self::assertSame([], FileEffectObserver::testEvidence('test', $args, $state, array_replace($output, [$key => $value])));
        }
        self::assertSame([], FileEffectObserver::testEvidence('test', $args, $state, null));
    }

    public function testNativeBehaviorEvidenceNormalizesBarePluginSelectorConsistently(): void
    {
        $output = ['ok' => true, 'ran' => true, 'tests' => 2, 'assertions' => 4, 'errors' => 0, 'failures' => 0];
        $state = ['tests/Plugins/Atletas/AcademiasTest.php' => hash('sha256', 'test')];

        $byPlugin = FileEffectObserver::testEvidence('test', ['plugin' => 'Atletas'], $state, $output);
        $byPath = FileEffectObserver::testEvidence('test', ['path' => 'tests/Plugins/Atletas'], $state, $output);
        self::assertCount(1, $byPlugin);
        self::assertSame($byPath, $byPlugin);
        self::assertNotSame($byPlugin, FileEffectObserver::testEvidence('test', ['plugin' => 'Otros'], $state, $output));
        self::assertNotSame($byPlugin, FileEffectObserver::testEvidence('test', [], $state, $output));
        self::assertSame(
            FileEffectObserver::testEvidence('test', [], $state, $output),
            FileEffectObserver::testEvidence('test', ['plugin' => '../Bad'], $state, $output),
            'invalid plugin identifier must never synthesize a path',
        );
    }

    public function testHostSnapshotPreservesDeletionAndRejectsLinks(): void
    {
        $root = sys_get_temp_dir() . '/effect-observer-' . bin2hex(random_bytes(5));
        mkdir($root);
        try {
            file_put_contents($root . '/x', 'x');
            self::assertSame(['x' => hash('sha256', 'x')], FileEffectObserver::hostSnapshot($root, ['x', 'missing']));
            symlink($root . '/x', $root . '/link');
            self::assertNull(FileEffectObserver::hostSnapshot($root, ['link']));
        } finally {
            @unlink($root . '/link');
            @unlink($root . '/x');
            rmdir($root);
        }
    }

    public function testBaseDigestScopesProposalIdentitiesAcrossHostEpochsWithoutAllowingSameBaselineGaming(): void
    {
        $root = sys_get_temp_dir() . '/effect-base-digest-' . bin2hex(random_bytes(5));
        mkdir($root . '/src', 0o700, true);
        $stub = \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php';
        try {
            file_put_contents($root . '/src/A.php', "<?php // a v1\n");

            // Same-baseline anti-gaming control: two trials from identical host state have identical base digests
            // and produce identical proposal artifact identities for the same file edit.
            $w1 = TrialWorkspace::materialize($root, 'w1', $stub);
            $w2 = TrialWorkspace::materialize($root, 'w2', $stub);
            $base1 = FileEffectObserver::baseDigest($w1);
            $base2 = FileEffectObserver::baseDigest($w2);
            self::assertNotNull($base1);
            self::assertSame($base1, $base2);

            $before1 = FileEffectObserver::trialSnapshot($w1);
            $before2 = FileEffectObserver::trialSnapshot($w2);
            file_put_contents($w1->copy . '/src/A.php', "<?php // a v2\n");
            file_put_contents($w2->copy . '/src/A.php', "<?php // a v2\n");
            $after1 = FileEffectObserver::trialSnapshot($w1);
            $after2 = FileEffectObserver::trialSnapshot($w2);

            $prop1 = FileEffectObserver::compare($before1, $after1, 'proposal', baseDigest: $base1);
            $prop2 = FileEffectObserver::compare($before2, $after2, 'proposal', baseDigest: $base2);
            self::assertCount(1, $prop1->artifacts);
            self::assertSame($prop1->artifacts, $prop2->artifacts);

            // Backward compatibility: null and empty baseDigest produce the exact legacy unscoped identity.
            $legacyNull = FileEffectObserver::compare($before1, $after1, 'proposal');
            $legacyEmpty = FileEffectObserver::compare($before1, $after1, 'proposal', baseDigest: '');
            self::assertSame($legacyNull->artifacts, $legacyEmpty->artifacts);
            self::assertNotSame($legacyNull->artifacts, $prop1->artifacts);

            // Post-promotion rebuild control: host changes (unrelated file B lands), fresh trial w3 edits A
            // to the exact same bytes and produces a NEW proposal artifact identity.
            file_put_contents($root . '/src/B.php', "<?php // promoted B\n");
            $w3 = TrialWorkspace::materialize($root, 'w3', $stub);
            $base3 = FileEffectObserver::baseDigest($w3);
            self::assertNotNull($base3);
            self::assertNotSame($base1, $base3);

            $before3 = FileEffectObserver::trialSnapshot($w3);
            file_put_contents($w3->copy . '/src/A.php', "<?php // a v2\n");
            $after3 = FileEffectObserver::trialSnapshot($w3);
            $prop3 = FileEffectObserver::compare($before3, $after3, 'proposal', baseDigest: $base3);
            self::assertCount(1, $prop3->artifacts);
            self::assertNotSame($prop1->artifacts, $prop3->artifacts);

            // Unreadable/corrupt manifest fails safely to null.
            file_put_contents($w3->baseDirectory() . '/manifest.json', '{not valid');
            self::assertNull(FileEffectObserver::baseDigest($w3));
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($root);
        }
    }
}
