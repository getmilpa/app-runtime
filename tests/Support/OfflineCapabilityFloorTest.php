<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Support\Capabilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfflineCapabilityFloorTest extends TestCase
{
    public function testBothMapsOfferTheSameOrderedFloor(): void
    {
        $packages = array_keys(Capabilities::knownOptIns());
        self::assertCount(27, $packages);
        self::assertNotContains('milpa/governance', $packages);

        $sorted = $packages;
        sort($sorted, \SORT_STRING);
        self::assertSame($sorted, $packages);
        self::assertSame($packages, array_keys(Capabilities::knownIds()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function releasedOptIns(): iterable
    {
        yield 'forms' => ['form-sessions', 'Server-side multi-step forms with one-use confirmation'];
        yield 'outbound HTTP' => ['http-egress', 'Validate HTTP destinations and bound each response'];
        yield 'receipts' => ['idempotency-receipts', 'Reserve a scoped HTTP request and replay a matching response'];
        yield 'request scope' => ['request-scope', 'Per-request and per-job multi-tenant context isolation, PSR-11 scoped services, immutable identity, and guaranteed finally reset for persistent workers'];
        yield 'webhooks' => ['webhooks', 'Verify signed webhook deliveries before the handler runs'];
    }

    #[DataProvider('releasedOptIns')]
    public function testAnOfflineHouseCanPreviewByPackageOrId(string $id, string $title): void
    {
        $package = 'milpa/' . $id;
        self::assertSame($title, Capabilities::knownOptIns()[$package] ?? null);
        self::assertSame($id, Capabilities::knownIds()[$package] ?? null);

        foreach ([$package, $id] as $request) {
            $preview = Capabilities::install($request, __DIR__ . '/vendor', dryRun: true, root: __DIR__);
            self::assertTrue($preview['ok'], $request);
            self::assertTrue($preview['dry_run']);
            self::assertSame($package, $preview['capability']);
            self::assertSame('composer require ' . $package, $preview['command']);
        }
    }
}
