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

use Milpa\AppRuntime\Support\CapabilityIndex;
use Milpa\AppRuntime\Support\CapabilityRegistryConfig;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** No registry response participates in the local trust decision. */
final class CapabilityRegistryConfigTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-registry-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o700, true);
        mkdir($this->root . '/.milpa');
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/config/app.php');
        @unlink($this->root . '/.milpa/agent.json');
        rmdir($this->root . '/config');
        rmdir($this->root . '/.milpa');
        rmdir($this->root);
    }

    public function testTheOfficialOriginAloneGetsTheEmbeddedTimeLimitedPin(): void
    {
        $from = strtotime('2026-12-19T02:37:17Z');
        $until = strtotime('2028-12-19T02:37:17Z');
        $config = CapabilityRegistryConfig::load($this->root, $from);
        self::assertSame('https://milpahq.com/index.json', $config->registry);
        self::assertSame('milpahq-2026', CapabilityRegistryConfig::DEFAULT_KEY_ID);
        self::assertSame('0e4e3f0863d3d52c9e92e8440f5b976bf1426d456952ac5fdb28394e1a7f4fa0', hash('sha256', base64_decode(CapabilityRegistryConfig::DEFAULT_PUBLIC_KEY, true)));
        $echo = static fn (string $url): string => $url;
        self::assertSame($config->registry, $config->fetch($echo));
        self::assertSame($config->registry, CapabilityRegistryConfig::load($this->root, $until - 1)->fetch($echo));
        self::assertNull(CapabilityRegistryConfig::load($this->root, $from - 1)->fetch($echo));
        self::assertNull(CapabilityRegistryConfig::load($this->root, $until)->fetch($echo));

        $this->configure(['registry' => MarketplaceFixture::URL]);
        $custom = CapabilityRegistryConfig::load($this->root, $from);
        self::assertNull($custom->fetch(static fn () => self::fail('An unpinned origin must not be queried.')));
    }

    #[RequiresPhpExtension('sodium')]
    public function testOperatorRotationAndMachineRevocationOverrideTheDefault(): void
    {
        [$raw, $key] = MarketplaceFixture::sign();
        $this->configure(['registry_key' => $key, 'registry_key_id' => MarketplaceFixture::KEY_ID]);
        $config = CapabilityRegistryConfig::load($this->root, strtotime('2030-01-01T00:00:00Z'));
        self::assertTrue($config->verify($raw)['verified']);
        file_put_contents($this->root . '/.milpa/agent.json', '{"capabilities":{"registry_key_id":"different"}}');
        self::assertSame('signature_invalid', CapabilityRegistryConfig::load($this->root)->verify($raw)['reason']);
        file_put_contents($this->root . '/.milpa/agent.json', '{"capabilities":{"registry_key":""}}');
        $revoked = CapabilityRegistryConfig::load($this->root, strtotime('2027-06-01T00:00:00Z'));
        self::assertSame('registry_key_missing', $revoked->verify($raw)['reason']);
        self::assertNull($revoked->fetch(static fn () => self::fail('No registry fetch after revocation.')));
    }

    public function testLocalOrCredentialBearingUrlsAndInvalidKeyTypesDoNotReachTheTransport(): void
    {
        foreach (['file:///dev/null', 'http://example.test/registry', 'https://name@example.test/x', 'https://x:y@example.test/x', 'https://', []] as $url) {
            $this->configure(['registry' => $url, 'registry_key' => 'configured']);
            self::assertSame('', CapabilityRegistryConfig::load($this->root)->registry);
            self::assertNull(CapabilityRegistryConfig::load($this->root)->fetch(static fn () => self::fail('Unexpected request.')));
        }
        foreach (['', null, 0, false, []] as $disabled) {
            $this->configure(['registry_key' => $disabled]);
            self::assertNull(CapabilityRegistryConfig::load($this->root, strtotime('2027-01-01'))->fetch(static fn (): string => 'unexpected'));
        }
    }

    public function testHttpTransportNeverFollowsARedirect(): void
    {
        $fetch = (new \ReflectionMethod(CapabilityIndex::class, 'httpFetcher'))->invoke(null);
        self::assertTrue(stream_wrapper_register('milparegistrytest', RegistryStreamProbe::class));
        try {
            self::assertNull($fetch('milparegistrytest://example.test/index'));
            self::assertSame(0, RegistryStreamProbe::$options['http']['follow_location']);
            self::assertSame(10, RegistryStreamProbe::$options['http']['timeout']);
        } finally {
            stream_wrapper_unregister('milparegistrytest');
        }
    }

    /** @param array<string, mixed> $settings */
    private function configure(array $settings): void
    {
        file_put_contents($this->root . '/config/app.php', '<?php return ' . var_export(['capabilities' => $settings], true) . ';');
    }
}

/** Observe the context passed to a real stream without making network requests. */
final class RegistryStreamProbe
{
    /** @var resource */
    public $context;

    /** @var array<string, mixed> */
    public static array $options = [];

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$options = stream_context_get_options($this->context);

        return false;
    }
}
