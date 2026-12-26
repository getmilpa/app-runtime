<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\CapabilityIndex;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** End-to-end discovery, cache authority and install diagnostics, entirely offline. */
#[RequiresPhpExtension('sodium')]
final class MarketplaceRefreshTest extends TestCase
{
    private string $root;
    private string $cache;
    private string $raw;
    private string $public;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-market-' . bin2hex(random_bytes(6));
        $this->cache = $this->root . '/var/capability-index.json';
        mkdir($this->root . '/config', 0o700, true);
        [$this->raw, $this->public] = MarketplaceFixture::sign();
        $this->configure($this->public);
    }

    protected function tearDown(): void
    {
        $tree = new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($tree, \RecursiveIteratorIterator::CHILD_FIRST) as $path) {
            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($this->root);
    }

    public function testOneSignedFetchPersistsVerbatimAndCarriesFactsThroughDiscoveryAndEnable(): void
    {
        $calls = [];
        $summary = CapabilityIndex::refresh(function (string $url) use (&$calls): string {
            $calls[] = $url;

            return $this->raw;
        }, '2099-09-09', $this->root);
        self::assertSame([MarketplaceFixture::URL], $calls);
        self::assertTrue($summary['ok']);
        self::assertSame(1, $summary['capabilities']);
        self::assertSame(['example/lens'], $summary['packages']);
        self::assertSame($this->raw, file_get_contents($this->cache));

        $index = CapabilityIndex::read($this->root);
        $vendor = $this->root . '/vendor';
        $answer = Capabilities::answer($vendor);
        $dry = Capabilities::install('lens', $vendor, dryRun: true, index: $index, root: $this->root);
        foreach ([$summary, $index, $answer, $dry['catalogue']] as $facts) {
            self::assertTrue($facts['verified']);
            self::assertSame(MarketplaceFixture::KEY_ID, $facts['key_id']);
            self::assertSame(MarketplaceFixture::DATE, $facts['derived_at']);
            self::assertSame(MarketplaceFixture::URL, $facts['registry']);
            self::assertSame('ed25519', $facts['signature']['alg']);
            self::assertArrayNotHasKey('fallback_reason', $facts);
        }
        self::assertSame('composer require example/lens', $dry['command']);
        self::assertTrue($answer['complete']);
        self::assertStringContainsString('verified Ed25519', $answer['source']);
        self::assertIsInt($answer['age_seconds']);
        self::assertSame('milpahq/index@1', $answer['index_source']);

        $entry = $index['capabilities']['example/lens'];
        self::assertSame('v1.2.0', $entry['version']);
        self::assertSame(['Example\Lens'], $entry['contracts']);
        self::assertFalse($entry['dev']);
        mkdir($vendor . '/composer', 0o700, true);
        file_put_contents($vendor . '/composer/installed.json', '{"packages":[{"name":"example/lens","extra":{"milpa":{"capability":{"id":"local","title":"Actual delivery"}}}}]}');
        $installed = Capabilities::answer($vendor)['installed'][0];
        self::assertSame('Actual delivery', $installed['title']);
        self::assertSame('local', $installed['id']);
        foreach ([$entry, $answer['available'][0], $installed, $dry] as $row) {
            self::assertSame('capability', $row['kind']);
            self::assertSame('v1.2.0', $row['graduated']);
            self::assertSame('v1.3.0', $row['latest']);
            self::assertSame('Example', $row['provenance']['publisher']);
            self::assertSame(['greenhouse:decisions/9876'], $row['evidence']);
        }
        self::assertSame('capability_not_in_index', $this->missing()['reason']);
    }

    public function testAnOutageOrBadSignatureCannotReplaceAVerifiedSnapshotEvenWhenPackagistIsHealthy(): void
    {
        $this->prime();
        foreach ([
            'registry_unreachable' => null,
            'not_an_index' => '<html>200 OK</html>',
            'signature_invalid' => str_replace('magnifying', 'tampered', $this->raw),
        ] as $reason => $response) {
            $attempt = CapabilityIndex::refresh($this->transport($response), root: $this->root);
            self::assertFalse($attempt['ok']);
            self::assertSame($reason, $attempt['reason']);
            self::assertSame($reason, $attempt['fallback_reason']);
            self::assertTrue($attempt['verified']);
            self::assertTrue($attempt['stale']);
            self::assertSame(MarketplaceFixture::DATE, $attempt['kept']);
            self::assertIsInt($attempt['age_seconds']);
            self::assertSame($this->raw, file_get_contents($this->cache));
        }
        self::assertTrue(CapabilityIndex::read($this->root)['verified']);
        self::assertSame(['greenhouse:decisions/9876'], Capabilities::answer($this->root . '/vendor')['available'][0]['evidence']);
    }

    public function testASignedRefreshThatFinishesDuringAPackagistFetchWinsAtCommitTime(): void
    {
        $transport = $this->transport(null);
        $result = CapabilityIndex::refresh(function (string $url) use ($transport): ?string {
            if ($url === CapabilityIndex::LIST_URL) {
                $this->prime();
            }

            return $transport($url);
        }, root: $this->root);

        self::assertFalse($result['ok']);
        self::assertTrue($result['verified']);
        self::assertSame(MarketplaceFixture::DATE, $result['kept']);
        self::assertSame($this->raw, file_get_contents($this->cache));
    }

    public function testTheFallbackAndTheOfflineFloorExplainDifferentAbsences(): void
    {
        $offline = CapabilityIndex::refresh(static fn (): ?string => null, root: $this->root);
        self::assertFalse($offline['ok']);
        self::assertNull($offline['kept']);
        self::assertFalse($offline['stale']);
        self::assertSame('registry_unreachable', $offline['reason']);
        self::assertSame('offline_floor', $offline['source']);
        self::assertFileDoesNotExist($this->cache);
        self::assertSame('offline_floor', $this->missing()['reason']);
        self::assertFalse($this->missing()['catalogue']['verified']);

        $fallback = CapabilityIndex::refresh($this->transport('<html>200 OK</html>'), '2026-01-01T00:00:00Z', $this->root);
        self::assertTrue($fallback['ok']);
        self::assertSame(['example/fallback'], $fallback['packages']);
        self::assertSame(CapabilityIndex::LIST_URL, $fallback['source']);
        $stored = file_get_contents($this->cache);
        $state = Capabilities::answer($this->root . '/vendor');
        self::assertSame('example/fallback', $state['available'][0]['package']);
        foreach ([$fallback, CapabilityIndex::read($this->root), $state, $this->missing()['catalogue']] as $facts) {
            self::assertFalse($facts['verified']);
            self::assertSame('not_an_index', $facts['fallback_reason']);
            self::assertArrayNotHasKey('key_id', $facts);
            self::assertArrayNotHasKey('signature', $facts);
        }
        self::assertSame('not_an_index', $this->missing()['reason']);
        $failed = CapabilityIndex::refresh(static fn (): ?string => null, root: $this->root);
        self::assertFalse($failed['ok']);
        self::assertTrue($failed['stale']);
        self::assertSame('2026-01-01T00:00:00Z', $failed['kept']);
        self::assertSame('registry_unreachable', $failed['packagist_reason']);
        self::assertSame($stored, file_get_contents($this->cache));
        $this->prime();
        self::assertSame($this->raw, file_get_contents($this->cache));
    }


    public function testTamperedSignedFilesAreRejectedOnBothPathsAndCannotSelfDeclareTrust(): void
    {
        $this->prime();
        mkdir($this->root . '/var/marketplace');
        $mirror = $this->root . '/var/marketplace/index.json';
        $unsigned = json_encode(MarketplaceFixture::document(), \JSON_THROW_ON_ERROR);
        file_put_contents($mirror, $unsigned);
        self::assertTrue(CapabilityIndex::read($this->root)['verified']);

        unlink($mirror);
        file_put_contents($this->cache, $unsigned);
        self::assertNull(CapabilityIndex::read($this->root));
        unlink($this->cache);
        foreach ([$this->cache, $mirror] as $path) {
            file_put_contents($path, $this->raw);
            self::assertTrue(CapabilityIndex::read($this->root)['verified']);
            foreach ([
                str_replace('example/lens', 'example/mens', $this->raw),
                str_replace('"signature":{', '"signature":{"extra":1,', $this->raw),
                str_replace('"signature":{', '"verified":true,"signature":{', $this->raw),
                '{"derived_at":"today","verified":true,"capabilities":[],"signature":null}',
                substr($unsigned, 0, -1) . ',"signature":null}',
            ] as $invalid) {
                file_put_contents($path, $invalid);
                self::assertNull(CapabilityIndex::read($this->root));
            }
            unlink($path);
        }
        file_put_contents($mirror, $unsigned);
        $legacy = CapabilityIndex::read($this->root);
        self::assertFalse($legacy['verified']);
        self::assertSame('unsigned', $legacy['fallback_reason']);
        self::assertSame('v1.2.0', $legacy['capabilities']['example/lens']['version']);
    }

    public function testKeyReplacementAndRevocationRecheckTheExactSnapshotBeforeFallingBack(): void
    {
        $this->prime();
        [, $other] = MarketplaceFixture::sign();
        $this->configure($other);
        self::assertNull(CapabilityIndex::read($this->root));
        $failed = CapabilityIndex::refresh(static fn (): ?string => null, root: $this->root);
        self::assertNull($failed['kept']);
        self::assertSame($this->raw, file_get_contents($this->cache));
        $this->configure($this->public);
        self::assertTrue(CapabilityIndex::read($this->root)['verified']);

        mkdir($this->root . '/.milpa');
        file_put_contents($this->root . '/.milpa/agent.json', '{"capabilities":{"registry_key":""}}');
        self::assertNull(CapabilityIndex::read($this->root));
        $response = CapabilityIndex::refresh($this->transport($this->raw), root: $this->root);
        self::assertTrue($response['ok']);
        self::assertFalse($response['verified']);
        self::assertSame('registry_key_missing', $response['fallback_reason']);
        self::assertSame('registry_key_missing', $this->missing()['reason']);
        self::assertSame('example/fallback', $response['packages'][0]);
        self::assertNotSame($this->raw, file_get_contents($this->cache));
    }

    public function testUntrustedNativeCacheCannotAssertVerificationOrHandComposerAnUnsafeName(): void
    {
        $bad = 'acme/lens --with-option';
        $index = [
            'source' => 'example-mirror', 'capabilities' => [$bad => ['id' => 'lens']],
            'verified' => true, 'key_id' => 'forged',
        ];
        CapabilityIndex::write($index, '2026-09-01T00:00:00Z', $this->root);
        $encoded = json_decode(file_get_contents($this->cache), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('example-mirror', $encoded['source']);
        $encoded['verified'] = true;
        file_put_contents($this->cache, json_encode($encoded, \JSON_THROW_ON_ERROR));
        $native = CapabilityIndex::read($this->root);
        self::assertFalse($native['verified']);
        self::assertArrayNotHasKey('key_id', $native);
        self::assertSame([], $native['capabilities']);
        self::assertSame('example-mirror', $native['source']);
        $result = Capabilities::install('lens', $this->root . '/vendor', static fn () => self::fail('Unsafe package reached Composer.'), index: $index);
        self::assertFalse($result['ok']);
        self::assertNotContains($bad, $result['available']);
    }

    public function testAMalformedListingCannotEraseAnEarlierUnsignedCatalogue(): void
    {
        $when = '2026-09-21T01:02:03Z';
        $first = CapabilityIndex::refresh($this->transport(null), $when, $this->root);
        self::assertSame(['example/fallback'], $first['packages']);
        $before = file_get_contents($this->cache);

        foreach (['{}', '{"0":"example/lens"}', '["../bad",false,{"id":"fake"}]'] as $names) {
            $result = CapabilityIndex::refresh(static fn (string $url): ?string => match ($url) {
                MarketplaceFixture::URL => null,
                CapabilityIndex::LIST_URL => '{"packageNames":' . $names . '}',
                default => self::fail('Invalid listings cannot request package metadata.'),
            }, '2099-01-01', $this->root);
            self::assertFalse($result['ok']);
            self::assertSame('not_an_index', $result['packagist_reason']);
            self::assertSame($when, $result['kept']);
            self::assertSame($before, file_get_contents($this->cache));
        }
    }

    public function testAnUnsignedFallbackDoesNotClaimGraduationAndAnEmptyListingIsStillAnAnswer(): void
    {
        $first = CapabilityIndex::refresh($this->transport(str_replace('lens', 'frame', $this->raw)), root: $this->root);
        self::assertTrue($first['ok']);
        self::assertSame('signature_invalid', $first['fallback_reason']);
        self::assertSame('signature_invalid', $this->missing()['reason']);
        $available = Capabilities::answer($this->root . '/vendor')['available'][0];
        self::assertSame('v0.9.0', $available['latest']);
        self::assertArrayNotHasKey('graduated', $available);
        self::assertArrayNotHasKey('evidence', $available);

        $empty = CapabilityIndex::refresh(static fn (string $url): ?string => $url === CapabilityIndex::LIST_URL ? '{"packageNames":[]}' : null, root: $this->root);
        self::assertTrue($empty['ok']);
        self::assertSame(0, $empty['capabilities']);
        self::assertSame('registry_unreachable', $empty['fallback_reason']);
    }

    public function testTheInstallerAndSchemaDistinguishAvailableInstalledAndMissingContracts(): void
    {
        $doc = MarketplaceFixture::document();
        $doc['entries'][0]['versions']['graduated'] = null;
        $doc['entries'][0]['evidence'] = [];
        [$raw, $public] = MarketplaceFixture::sign($doc);
        $this->configure($public);
        $summary = CapabilityIndex::refresh($this->transport($raw), root: $this->root);
        self::assertTrue($summary['verified']);
        $row = Capabilities::answer($this->root . '/vendor')['available'][0];
        self::assertNull($row['graduated']);
        self::assertSame('v1.3.0', $row['version']);
        self::assertSame([], $row['evidence']);

        $operation = array_column((new CapabilityOperations())->operations(), null, 'name')['capabilities'];
        $properties = $operation->outputSchema['properties'];
        foreach (['registry', 'verified', 'derived_at', 'age_seconds', 'signature', 'key_id', 'fallback_reason', 'index_source'] as $field) {
            self::assertArrayHasKey($field, $properties);
        }
        foreach (['installed', 'available'] as $group) {
            foreach (['kind', 'graduated', 'latest', 'provenance', 'evidence'] as $field) {
                self::assertArrayHasKey($field, $properties[$group]['items']['properties']);
            }
        }
    }

    public function testTheOptionalProvenanceObjectIsNeverInventedAsAnEmptyList(): void
    {
        self::assertNull(CapabilityIndex::fromMarketplace(['entries' => []]));
        $doc = MarketplaceFixture::document();
        unset($doc['entries'][0]['provenance']);
        $index = CapabilityIndex::fromMarketplace($doc);
        self::assertArrayNotHasKey('provenance', $index['capabilities']['example/lens']);
    }

    public function testAPackageWithOnlyPrereleasesKeepsTheFirstReadableOne(): void
    {
        $index = CapabilityIndex::derive(static fn (string $url): string => $url === CapabilityIndex::LIST_URL
            ? '{"packageNames":["example/beta"]}'
            : '{"packages":{"example/beta":[false,{"version":"v1.0-beta","extra":{"milpa":{"capability":{"id":"beta"}}}}]}}');
        self::assertSame('v1.0-beta', $index['capabilities']['example/beta']['latest']);
    }

    public function testFailureToLockLeavesAnExistingIndexUntouched(): void
    {
        mkdir($this->root . '/var/capability-index.lock', 0o700, true);
        file_put_contents($this->cache, $this->raw);
        try {
            CapabilityIndex::write(['capabilities' => []], MarketplaceFixture::DATE, $this->root);
            self::fail('Writing without the lock must fail.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('cannot lock', $error->getMessage());
        }
        self::assertSame($this->raw, file_get_contents($this->cache));
    }

    public function testARefusedAtomicReplacementLeavesNoPartialArtifact(): void
    {
        mkdir($this->cache, 0o700, true);
        try {
            CapabilityIndex::write(['capabilities' => []], MarketplaceFixture::DATE, $this->root);
            self::fail('Replacing a directory must fail.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('cannot publish', $error->getMessage());
        }
        self::assertSame([], glob($this->root . '/var/.capabilities-*'));
        self::assertDirectoryExists($this->cache);
    }

    private function configure(string $public): void
    {
        $settings = ['capabilities' => [
            'registry' => MarketplaceFixture::URL,
            'registry_key' => $public,
            'registry_key_id' => MarketplaceFixture::KEY_ID,
        ]];
        file_put_contents($this->root . '/config/app.php', '<?php return ' . var_export($settings, true) . ';');
    }

    private function prime(): void
    {
        self::assertTrue(CapabilityIndex::refresh($this->transport($this->raw), root: $this->root)['verified']);
    }

    /** @return array<string, mixed> */
    private function missing(): array
    {
        return Capabilities::install('missing', $this->root . '/vendor', dryRun: true, index: CapabilityIndex::read($this->root), root: $this->root);
    }

    private function transport(?string $registry): callable
    {
        return static fn (string $url): ?string => match ($url) {
            MarketplaceFixture::URL => $registry,
            CapabilityIndex::LIST_URL => '{"packageNames":["example/fallback"]}',
            'https://repo.packagist.org/p2/example/fallback.json' => '{"packages":{"example/fallback":[{"version":"v0.9.0","extra":{"milpa":{"capability":{"id":"fallback","title":"Fallback"}}}}]}}',
            default => self::fail('Unexpected registry request.'),
        };
    }
}
