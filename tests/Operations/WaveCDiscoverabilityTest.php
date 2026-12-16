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

use Milpa\AppRuntime\Agent\Skill\SkillRegistry;
use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\CapabilityIndex;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Wave C slice 2 discoverability improvements in `milpa/app-runtime` (greenhouse decisions/0650):
 * - `SkillRegistry` reads `skills/<name>/SKILL.md` in addition to `resources/skills/<name>/SKILL.md` and fixes `skill_load`.
 * - `CapabilityIndex::derive()` picks the newest stable version, preserves full manifest metadata, and
 *   `CapabilityIndex::read()` / `fromMarketplace()` consume `milpahq/index@1`.
 * - `CapabilityOperations` `outputSchema` accurately types `unlocks`, `provides`, `ports`, and `Capabilities::state()`
 *   surfaces `briefing`.
 */
final class WaveCDiscoverabilityTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-wavec-ar-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/var/marketplace', 0o775, true);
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
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testSkillRegistryReadsPackageSkillsDirAndAnnouncesSkillLoad(): void
    {
        $pkgDir = $this->root . '/pkg-devtools';
        mkdir($pkgDir . '/skills/wave-skill', 0o775, true);
        file_put_contents(
            $pkgDir . '/skills/wave-skill/SKILL.md',
            "---\nname: wave-skill\ndescription: Wave capability skill.\n---\nUse this.\n",
        );

        $registry = new SkillRegistry(
            $this->root,
            static fn (string $package): ?string => $package === 'milpa/devtools' ? $pkgDir : null,
        );

        $skill = $registry->get('wave-skill');
        self::assertNotNull($skill);
        self::assertSame('milpa/devtools', $skill->origin);

        $announcement = $registry->announcement(['skill_load']);
        self::assertStringContainsString('call `skill_load`', $announcement);
        self::assertStringContainsString('- wave-skill: Wave capability skill.', $announcement);
    }

    public function testCapabilityIndexDerivePrefersStableVersionAndPreservesFullMetadata(): void
    {
        $fetcher = static function (string $url): ?string {
            if ($url === CapabilityIndex::LIST_URL) {
                return (string) json_encode(['packageNames' => ['milpa/phpstan-rules']]);
            }

            return (string) json_encode([
                'packages' => [
                    'milpa/phpstan-rules' => [
                        [
                            'version' => 'dev-main',
                            'extra' => ['milpa' => ['capability' => ['id' => 'phpstan-rules', 'title' => 'Dev']]],
                        ],
                        [
                            'version' => 'v0.2.0-rc1',
                            'extra' => ['milpa' => ['capability' => ['id' => 'phpstan-rules', 'title' => 'RC']]],
                        ],
                        [
                            'version' => 'v0.1.0',
                            'extra' => [
                                'milpa' => [
                                    'capability' => [
                                        'id' => 'phpstan-rules',
                                        'title' => 'Architectural rules',
                                        'unlocks' => ['phpstan'],
                                        'provides' => ['dev.phpstan-rules'],
                                        'briefing' => 'Enforces Milpa conventions.',
                                        'dev' => true,
                                        'phpstan_extensions' => ['rules.neon'],
                                        'contracts' => ['dev.phpstan-rules' => 'Milpa\\PHPStan\\Rules'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
        };

        $index = CapabilityIndex::derive($fetcher);
        $entry = $index['capabilities']['milpa/phpstan-rules'] ?? null;

        self::assertIsArray($entry);
        self::assertSame('v0.1.0', $entry['version']);
        self::assertTrue($entry['dev']);
        self::assertSame(['rules.neon'], $entry['phpstan_extensions']);
        self::assertSame(['dev.phpstan-rules' => 'Milpa\\PHPStan\\Rules'], $entry['contracts']);
    }

    public function testCapabilityIndexReadsMarketplaceSchemaFromDiskAndFeedsState(): void
    {
        file_put_contents(
            $this->root . '/var/marketplace/index.json',
            (string) json_encode([
                'schema' => 'milpahq/index@1',
                'generatedAt' => '2026-12-15T20:00:00Z',
                'entries' => [
                    [
                        'kind' => 'capability',
                        'package' => 'milpa/forms',
                        'capability' => [
                            'id' => 'forms',
                            'title' => 'Typed form schema',
                            'unlocks' => ['FormSchema'],
                            'provides' => ['web.forms'],
                            'briefing' => 'Use FormSchema::define().',
                        ],
                        'versions' => ['latest' => 'v0.1.0', 'graduated' => 'v0.1.0'],
                    ],
                ],
            ]),
        );

        $read = CapabilityIndex::read($this->root);
        self::assertIsArray($read);
        self::assertSame('milpahq/index@1', $read['source']);
        self::assertSame('2026-12-15T20:00:00Z', $read['derived_at']);
        self::assertSame('Use FormSchema::define().', $read['capabilities']['milpa/forms']['briefing']);

        $state = Capabilities::state($this->root . '/vendor', $read);
        $available = array_column($state['available'], null, 'package');
        self::assertArrayHasKey('milpa/forms', $available);
        self::assertSame('Use FormSchema::define().', $available['milpa/forms']['briefing']);
    }

    public function testCapabilityOperationsOutputSchemaMatchesRealArrayAndObjectTypes(): void
    {
        $ops = (new CapabilityOperations())->operations();
        $capOp = null;
        foreach ($ops as $op) {
            if ($op->name === 'capabilities') {
                $capOp = $op;
                break;
            }
        }

        self::assertNotNull($capOp);
        $props = $capOp->outputSchema['properties'] ?? [];
        self::assertSame('array', $props['installed']['items']['properties']['unlocks']['type'] ?? null);
        self::assertSame('array', $props['installed']['items']['properties']['provides']['type'] ?? null);
        self::assertSame('object', $props['ports']['type'] ?? null);
    }
}
