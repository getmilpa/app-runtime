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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Support\HouseFile;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * A partial failure leaves the proposal open. Undo keeps its receipt until
 * every pre-image is back, even if a writer or a directory permission moved.
 *
 * @guards verified house changes, boot rollback and manual recovery (0655)
 *
 * @refuses displaced files, unsafe paths, missing backups and false success
 *
 * @subject-in milpa/app-runtime
 */
final class VerifiedTrialPromotionTest extends TestCase
{
    private string $root;
    private SessionStore $sessions;
    private InMemoryEventStore $events;
    private TrialWorkspace $workspace;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-verified-trial-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/z', 0o700, true);
        file_put_contents($this->root . '/a.txt', 'original');
        file_put_contents($this->root . '/c-old.txt', 'previous');
        file_put_contents($this->root . '/z/tail.txt', 'tail');
        $this->sessions = new SessionStore($this->events = new InMemoryEventStore());
        $this->sessions->start('s1', 'trial', AutonomyMode::Ask);
        $this->workspace = TrialWorkspace::materialize($this->root, 'trial-01', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    /** @return array<string, mixed> */
    private function runTrial(string $name = 'promote', string $id = 'trial-01'): array
    {
        foreach ((new TrialOperations(new DIContainer(), $this->sessions, $this->root))->operations() as $op) {
            if ($op->name === 'sandbox:' . $name) {
                return ($op->handler)(['workspace' => $id, 'session' => 's1']);
            }
        }
        self::fail('Missing sandbox operation');
    }

    private function assertUnrecorded(): void
    {
        self::assertDirectoryExists($this->workspace->copy);
        self::assertFileDoesNotExist($this->workspace->baseDirectory() . '/promoted.json');
        self::assertSame([], array_filter($this->events->replay('agent-session:s1'), static fn ($e) => $e->type === 'session.trial_promoted'));
    }

    private function denyWrites(string $directory): void
    {
        chmod($directory, 0o500);
        clearstatcache();
        if (is_writable($directory)) {
            chmod($directory, 0o700);
            self::markTestSkipped('Requires a user without permission overrides');
        }
    }

    public function testARealFailedUnlinkReversesEarlierWritesAndDeletesAndDoesNotRecord(): void
    {
        file_put_contents($this->workspace->copy . '/a.txt', 'new');
        file_put_contents($this->workspace->copy . '/b.txt', 'fresh');
        unlink($this->workspace->copy . '/c-old.txt');
        unlink($this->workspace->copy . '/z/tail.txt');
        $this->denyWrites($this->root . '/z');
        try {
            $receipt = $this->runTrial();
        } finally {
            chmod($this->root . '/z', 0o700);
        }
        self::assertFalse($receipt['ok']);
        self::assertArrayNotHasKey('restoration_incomplete', $receipt);
        self::assertSame('original', file_get_contents($this->root . '/a.txt'));
        self::assertFileDoesNotExist($this->root . '/b.txt');
        self::assertSame('previous', file_get_contents($this->root . '/c-old.txt'));
        self::assertSame('tail', file_get_contents($this->root . '/z/tail.txt'));
        $this->assertUnrecorded();
        self::assertTrue($this->runTrial()['ok']);
        self::assertFileDoesNotExist($this->root . '/z/tail.txt');
        self::assertFileDoesNotExist($this->root . '/c-old.txt');
    }

    public function testUndoDoesNotLoseTheReceiptOnFailedUnlink(): void
    {
        file_put_contents($this->workspace->copy . '/a.txt', 'landed');
        file_put_contents($this->workspace->copy . '/z/new.txt', 'introduced');
        self::assertTrue($this->runTrial()['ok']);
        $dir = $this->workspace->baseDirectory();
        $record = file_get_contents($dir . '/promoted.json');
        $this->denyWrites($this->root . '/z');
        try {
            $receipt = $this->runTrial('undo');
        } finally {
            chmod($this->root . '/z', 0o700);
        }
        self::assertFalse($receipt['ok']);
        self::assertSame('landed', file_get_contents($this->root . '/a.txt'));
        self::assertSame('introduced', file_get_contents($this->root . '/z/new.txt'));
        self::assertSame($record, file_get_contents($dir . '/promoted.json'));
        self::assertSame('original', file_get_contents($dir . '/pre/a.txt'));
        self::assertTrue($this->runTrial('undo')['ok']);
        self::assertSame('original', file_get_contents($this->root . '/a.txt'));
        self::assertFileDoesNotExist($this->root . '/z/new.txt');
    }

    public function testAllPreimagesMustBeSafeBeforeEvenTheFirstChange(): void
    {
        $inode = fileinode($this->root . '/a.txt');
        file_put_contents($this->workspace->copy . '/a.txt', 'different');
        unlink($this->workspace->copy . '/z/tail.txt');
        $pre = $this->workspace->baseDirectory() . '/pre';
        mkdir($pre);
        symlink($this->root, $pre . '/z');
        try {
            self::assertFalse($this->runTrial()['ok']);
            self::assertFileDoesNotExist($this->root . '/tail.txt');
            self::assertSame($inode, fileinode($this->root . '/a.txt'));
            $this->assertUnrecorded();
        } finally {
            unlink($pre . '/z');
        }
    }

    public function testRejectsUnsafeTargetsEvenIfTheirBytesAreIdentical(): void
    {
        file_put_contents($this->workspace->copy . '/a.txt', 'landed');
        file_put_contents($this->workspace->copy . '/z/tail.txt', 'changed');
        rename($this->root . '/z', $this->root . '/other');
        symlink('other', $this->root . '/z');
        try {
            self::assertFalse($this->runTrial()['ok']);
        } finally {
            unlink($this->root . '/z');
        }
        rename($this->root . '/other', $this->root . '/z');
        link($this->root . '/a.txt', $this->root . '/another');
        self::assertFalse($this->runTrial()['ok']);
        unlink($this->root . '/another');
        unlink($this->root . '/a.txt');
        symlink('gone', $this->root . '/a.txt');
        self::assertFalse($this->runTrial()['ok']);
        self::assertTrue(is_link($this->root . '/a.txt'));
        $this->assertUnrecorded();
    }

    public function testUndoRefusesTamperedMissingOrLinkedPreimagesEvenWithALegacyReceipt(): void
    {
        file_put_contents($this->workspace->copy . '/a.txt', 'landed');
        self::assertTrue($this->runTrial()['ok']);
        $base = $this->workspace->baseDirectory();
        $pre = $base . '/pre/a.txt';
        file_put_contents($pre, 'tampered');
        self::assertFalse($this->runTrial('undo')['ok']);
        unlink($pre);
        self::assertFalse($this->runTrial('undo')['ok']);
        unlink($base . '/preimages.json');
        self::assertFalse($this->runTrial('undo')['ok']);
        symlink($this->root . '/z/tail.txt', $pre);
        self::assertFalse($this->runTrial('undo')['ok']);
        self::assertSame('landed', file_get_contents($this->root . '/a.txt'));
        self::assertFileExists($base . '/promoted.json');
    }

    public function testWorkspaceIdsAndDirectoryLinksCannotSelectAnotherTrial(): void
    {
        $base = $this->workspace->baseDirectory();
        symlink('trial-01', \dirname($base) . '/alias');
        try {
            foreach (['alias', 'trial-01/../trial-01', '.', '..', 'a\\b', "trial-01\0"] as $id) {
                self::assertNull(TrialWorkspace::open($this->root, $id));
                foreach (['promote', 'undo', 'discard'] as $operation) {
                    self::assertFalse($this->runTrial($operation, $id)['ok']);
                }
            }
            self::assertSame(['trial-01'], TrialWorkspace::ids($this->root));
        } finally {
            unlink(\dirname($base) . '/alias');
        }
        rename($base . '/copy', $base . '/real');
        symlink('real', $base . '/copy');
        try {
            self::assertNull(TrialWorkspace::open($this->root, 'trial-01'));
            self::assertFalse($this->runTrial('discard')['ok']);
        } finally {
            unlink($base . '/copy');
        }
    }

    public function testBootRollbackNeverClobbersAnotherWriterAndReportsIncompleteRestoration(): void
    {
        $root = TinyHouse::create('Blog');
        try {
            $witness = new HouseBootWitness($root, probeBefore: false);
            $boot = $witness->writeIfItBoots(
                ['config/plugins.php' => 'broken', 'storage/new.txt' => 'mine'],
                static function () use ($root): void {
                    file_put_contents($root . '/config/plugins.php', '<?php throw new \RuntimeException("changed by another writer");');
                    file_put_contents($root . '/storage/new.txt', 'mine');
                },
            );
            self::assertNotNull($boot['refused']);
            self::assertTrue($boot['said']['restoration_incomplete']);
            self::assertArrayNotHasKey('rolled_back', $boot['said']);
            self::assertStringContainsString('another writer', (string) file_get_contents($root . '/config/plugins.php'));
            self::assertFileDoesNotExist($root . '/storage/new.txt');
        } finally {
            TinyHouse::remove($root);
        }
    }

    public function testIdenticalContentAlreadyInstalledBySomeoneElseNeverCountsAsOurWrite(): void
    {
        $file = new HouseFile($this->root, 'a.txt');
        $claimed = false;
        $landed = static function () use (&$claimed): void {
            $claimed = true;
        };
        $inode = fileinode($this->root . '/a.txt');
        try {
            $file->replace(hash('sha256', 'different'), 'original', $landed);
            self::fail('The target moved before installation');
        } catch (\RuntimeException) {
            self::assertFalse($claimed);
            self::assertSame($inode, fileinode($this->root . '/a.txt'));
            self::assertSame([], glob($this->root . '/a.txt.trial-*'));
        }
        $file->replace(hash('sha256', 'original'), 'new', $landed);
        self::assertTrue($claimed);
        self::assertSame('new', $file->read());
    }

    public function testAnExistingOrLinkedReceiptIsRejectedBeforeChangingTheHouse(): void
    {
        $inode = fileinode($this->root . '/a.txt');
        file_put_contents($this->workspace->copy . '/a.txt', 'landed');
        $file = $this->workspace->baseDirectory() . '/promoted.json';
        file_put_contents($file, '{}');
        self::assertFalse($this->runTrial()['ok']);
        self::assertSame('{}', file_get_contents($file));
        unlink($file);
        symlink('missing', $file);
        try {
            self::assertFalse($this->runTrial()['ok']);
            self::assertTrue(is_link($file));
            self::assertSame($inode, fileinode($this->root . '/a.txt'));
            self::assertDirectoryExists($this->workspace->copy);
        } finally {
            unlink($file);
        }
    }

    public function testUndoRejectsMalformedAndContradictoryReceiptsBeforeApplyingAnyFiles(): void
    {
        file_put_contents($this->workspace->copy . '/a.txt', 'landed');
        self::assertTrue($this->runTrial()['ok']);
        $dir = $this->workspace->baseDirectory();
        $receipt = $dir . '/promoted.json';
        $original = file_get_contents($receipt);
        $sha = hash('sha256', 'landed');
        foreach ([
            ['status' => 'deleted', 'sha256' => $sha],
            ['status' => 'modified', 'sha256' => null],
            ['status' => 'unsupported', 'sha256' => $sha],
            ['status' => 'modified', 'sha256' => ''],
            ['status' => 'added'],
        ] as $bogus) {
            file_put_contents($receipt, json_encode(['a.txt' => $bogus], JSON_THROW_ON_ERROR));
            self::assertFalse($this->runTrial('undo')['ok']);
            self::assertSame('landed', file_get_contents($this->root . '/a.txt'));
            self::assertSame('original', file_get_contents($dir . '/pre/a.txt'));
        }
        file_put_contents($receipt, $original);
        file_put_contents($dir . '/preimages.json', '{}');
        self::assertFalse($this->runTrial('undo')['ok']);
        self::assertSame('landed', file_get_contents($this->root . '/a.txt'));
    }

    public function testBootRollbackReportsFailedRemovalAndStillRestoresTheOtherFiles(): void
    {
        $root = TinyHouse::create('Blog');
        $config = 'config/plugins.php';
        $broken = '<?php throw new \RuntimeException("broken");';
        $before = file_get_contents($root . '/' . $config);
        try {
            $boot = (new HouseBootWitness($root, probeBefore: false))->writeIfItBoots(
                [$config => $broken, 'storage/new.txt' => 'mine'],
                function () use ($root, $config, $broken): void {
                    file_put_contents($root . '/' . $config, $broken);
                    file_put_contents($root . '/storage/new.txt', 'mine');
                    $this->denyWrites($root . '/storage');
                },
            );
            self::assertNotNull($boot['refused']);
            self::assertTrue($boot['said']['restoration_incomplete']);
            self::assertArrayNotHasKey('rolled_back', $boot['said']);
            self::assertSame($before, file_get_contents($root . '/' . $config));
            self::assertSame('mine', file_get_contents($root . '/storage/new.txt'));
        } finally {
            chmod($root . '/storage', 0o700);
            TinyHouse::remove($root);
        }
    }
}
