<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Standing;

use Milpa\AppRuntime\Standing\HouseStandingJudge;
use Milpa\AppRuntime\Standing\StandingBookRecorder;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\Command\Operation;
use Milpa\Command\Standing\Canonical;
use PHPUnit\Framework\TestCase;

final class StandingBookRecorderUnitTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-standing-rec-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $entry */
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testRefusalsKeptDeduplicatesAndCapsPerSeatAndGrant(): void
    {
        $line = ['grant' => 'g-1', 'seat' => 'seat-a', 'operation' => 'lab.publish', 'reason' => 'missing'];
        $same = Canonical::json($line);
        $other = ['grant' => 'g-1', 'seat' => 'seat-a', 'operation' => 'lab.publish', 'reason' => 'other'];
        $entries = [
            ['type' => StandingLedger::REFUSED, 'at' => '2026-10-12T00:00:00Z', 'prev' => null, 'hash' => 'h1', 'data' => $other],
        ];

        self::assertSame(1, StandingBookRecorder::refusalsKept($entries, $line, $same));

        $entries[] = ['type' => StandingLedger::REFUSED, 'at' => '2026-10-12T00:00:01Z', 'prev' => 'h1', 'hash' => 'h2', 'data' => $line];
        self::assertNull(StandingBookRecorder::refusalsKept($entries, $line, $same));

        $capped = [];
        for ($i = 0; $i < HouseStandingJudge::REFUSALS_KEPT; ++$i) {
            $capped[] = [
                'type' => StandingLedger::REFUSED,
                'at' => '2026-10-12T00:00:00Z',
                'prev' => null,
                'hash' => 'h' . $i,
                'data' => ['grant' => 'g-1', 'seat' => 'seat-a', 'operation' => 'lab.publish', 'reason' => 'r-' . $i],
            ];
        }
        self::assertNull(StandingBookRecorder::refusalsKept($capped, $line, $same));
    }

    public function testWitnessingAndOverspentReturnNullWithoutLedger(): void
    {
        $recorder = new StandingBookRecorder(
            $this->root,
            static fn () => null,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-10-12T00:00:00Z'),
        );
        $operation = new Operation(name: 'lab:scan', description: 'Scan', handler: static fn (): array => ['ok' => true]);

        self::assertNull($recorder->witnessing($operation, []));
        self::assertNull($recorder->overspent(null));
        self::assertFalse($recorder->saidCalmJustNow([], $operation, 'lab.watch', 'key:a', 'pin', [], new \DateTimeImmutable('2026-10-12T00:00:00Z')));
    }
}
