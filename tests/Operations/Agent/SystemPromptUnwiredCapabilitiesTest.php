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

namespace Milpa\AppRuntime\Tests\Operations\Agent;

use Milpa\AppRuntime\Agent\Skill\SkillRegistry;
use Milpa\AppRuntime\Operations\Agent\HouseAccess;
use Milpa\AppRuntime\Operations\Agent\LegSettings;
use Milpa\AppRuntime\Operations\Agent\SkillShelf;
use Milpa\AppRuntime\Operations\Agent\SystemPromptBuilder;
use Milpa\AppRuntime\Operations\HouseStart;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Unwired installed capabilities must never be presented as already active in the system prompt,
 * and HouseStart::next() must name what wiring them unlocks.
 */
final class SystemPromptUnwiredCapabilitiesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-unwired-prompt-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/vendor/composer', 0o700, true);
        mkdir($this->root . '/config', 0o700, true);
        file_put_contents($this->root . '/config/operations.php', "<?php\nreturn [];\n");
        file_put_contents($this->root . '/config/plugins.php', "<?php\nreturn [];\n");
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode([
            'packages' => [
                [
                    'name' => 'milpa/data',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'persistence',
                                'title' => 'Persistence',
                                'briefing' => 'Data persistence is wired and ready.',
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'milpa/devtools',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'devtools',
                                'title' => 'Scaffolding and diagnosis',
                                'operations' => ['Milpa\\DevTools\\Operations\\DevToolsOperations'],
                                'unlocks' => ['make', 'implement', 'edit', 'test'],
                                'briefing' => 'DevTools provides make, implement, edit, and test.',
                            ],
                        ],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testUnwiredCapabilityIsSeparatedFromWiredBriefingAndNamedWithUnlocks(): void
    {
        $builder = $this->builder();

        // Positive control with capabilities_enable offered: wired stays in installed, unwired is called out explicitly.
        $prompt = $builder->build(['capabilities_enable', 'house_start'], null)->text;
        self::assertStringContainsString('Data persistence is wired and ready.', $prompt);
        self::assertStringNotContainsString('DevTools provides make, implement, edit, and test.', $prompt);
        self::assertStringContainsString('Installed in Composer, NOT wired yet', $prompt);
        self::assertStringContainsString('capabilities_enable', $prompt);
        self::assertStringContainsString('`milpa/devtools` — unlocks: make, implement, edit, test', $prompt);

        // Negative control without capabilities_enable offered: still honest, never names an absent tool (ADR 0592).
        $restricted = $builder->build(['house_start'], null)->text;
        self::assertStringNotContainsString('DevTools provides make, implement, edit, and test.', $restricted);
        self::assertStringContainsString('not available in this session', $restricted);
        self::assertStringNotContainsString('capabilities_enable', $restricted);

        // HouseStart::next() names what wiring an installed-but-unwired package unlocks when offered, and omits it otherwise.
        $state = Capabilities::state($this->root . '/vendor');
        $next = HouseStart::next($state, ['capabilities:enable' => 'capabilities:enable'], $this->root, false);
        self::assertNotEmpty($next);
        self::assertStringContainsString('milpa/devtools', $next[0]['command']);
        self::assertStringContainsString('without running Composer; unlocks: make, implement, edit, test', $next[0]['why']);

        $withoutEnable = HouseStart::next($state, ['house:start' => 'house:start'], $this->root, false);
        self::assertSame([], array_filter($withoutEnable, static fn (array $s): bool => str_contains($s['command'], 'milpa/devtools')));

        // Wiring an already-installed unwired package returns its declared `unlocked` list without running Composer.
        $composerRan = false;
        $wired = Capabilities::install(
            'milpa/devtools',
            vendor: $this->root . '/vendor',
            runner: static function () use (&$composerRan): array {
                $composerRan = true;

                return [0, []];
            },
            root: $this->root,
        );
        self::assertTrue($wired['ok'] ?? false);
        self::assertFalse($composerRan);
        self::assertSame(['make', 'implement', 'edit', 'test'], $wired['unlocked'] ?? null);

        // Negative control: re-enabling an already-wired package is a no-op and omits `unlocked`.
        $alreadyWired = Capabilities::install(
            'milpa/devtools',
            vendor: $this->root . '/vendor',
            runner: static function () use (&$composerRan): array {
                $composerRan = true;

                return [0, []];
            },
            root: $this->root,
        );
        self::assertTrue($alreadyWired['ok'] ?? false);
        self::assertFalse($composerRan);
        self::assertArrayNotHasKey('unlocked', $alreadyWired);

        // Single-fault flip: once wired in config/operations.php, devtools moves cleanly into wired briefings.
        $afterWiring = $builder->build(['capabilities_enable', 'make'], null)->text;
        self::assertStringContainsString('DevTools provides make, implement, edit, and test.', $afterWiring);
        self::assertStringNotContainsString('Installed in Composer, NOT wired yet', $afterWiring);
    }

    public function testUnwiredFallbackTitleAndFreshGuardForNonOperationCapabilities(): void
    {
        mkdir($this->root . '/vendor/milpa/static-rules', 0o700, true);
        file_put_contents($this->root . '/vendor/milpa/static-rules/rules.neon', "parameters:\n");
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 8\n");
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode([
            'packages' => [
                [
                    'name' => 'milpa/static-rules',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'static-rules',
                                'title' => 'Static Analysis Rules',
                                'phpstan_extensions' => ['vendor/milpa/static-rules/rules.neon'],
                                'unlocks' => ['php bin/coa static:check'],
                                'briefing' => 'Static rules active.',
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'milpa/title-only',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'title-only',
                                'title' => 'Title Fallback Capability',
                                'operations' => ['Milpa\\TitleOnly\\Op'],
                                'unlocks' => [],
                                'briefing' => 'Title-only active.',
                            ],
                        ],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR));

        $prompt = $this->builder()->build(['capabilities_enable'], null)->text;
        self::assertStringContainsString('`milpa/title-only` — Title Fallback Capability', $prompt);
        self::assertStringNotContainsString('Title-only active.', $prompt);

        // Wiring an installed-but-unwired package whose only missing piece is phpstan_extensions
        // (no operations/plugins) must keep the repair hint rather than letting commandsAmong()
        // override it (kills the mutation that removes `$fresh &&`).
        $wired = Capabilities::install(
            'milpa/static-rules',
            vendor: $this->root . '/vendor',
            runner: static fn (): array => [0, []],
            root: $this->root,
        );
        self::assertTrue($wired['ok'] ?? false);
        self::assertSame(['php bin/coa static:check'], $wired['unlocked'] ?? null);
        self::assertStringContainsString('it was installed but not declared', (string) ($wired['hint'] ?? ''));
    }

    public function testProjectionRefreshesBriefingsInPlaceWhenWiringChangesAndStaysByteIdenticalOtherwise(): void
    {
        $builder = $this->builder(constitution: 'Never guess semantics.');
        $draft = $builder->build(['capabilities_enable', 'house_start'], null);
        self::assertNotNull($draft->skills);

        $project = $draft->skills;
        $suffix = "\n\nNot offered: unrelated_tool.";
        $base = $draft->text . $suffix;

        // Negative control: with unchanged wiring, projection stays byte-identical across normal and lazy-tool calls.
        self::assertSame($base, $project($base, [['name' => 'capabilities_enable'], ['name' => 'house_start']]));
        self::assertSame($base, $project($base, [['name' => 'describe_tool']]));
        // Negative control: custom prompt override is never rewritten.
        self::assertSame('Custom prompt.', $project('Custom prompt.', [['name' => 'capabilities_enable']]));

        // Live wiring flip during the same leg: milpa/devtools moves into wired briefings on the very next projection call.
        $wired = Capabilities::install(
            'milpa/devtools',
            vendor: $this->root . '/vendor',
            runner: static fn (): array => [0, []],
            root: $this->root,
        );
        self::assertTrue($wired['ok'] ?? false);

        $nextTools = [['name' => 'capabilities_enable'], ['name' => 'house_start'], ['name' => 'make']];
        $projected = $project($base, $nextTools);
        self::assertStringContainsString('DevTools provides make, implement, edit, and test.', $projected);
        self::assertStringNotContainsString('Installed in Composer, NOT wired yet', $projected);
        self::assertStringContainsString('Never guess semantics.', $projected);
        self::assertStringEndsWith($suffix, $projected);

        // Next-leg parity: projected Step 1 prompt is byte-identical to a fresh Leg-2 build (zero second KV-cache wipe).
        $freshLeg = $builder->build(['capabilities_enable', 'house_start', 'make'], null)->text . $suffix;
        self::assertSame($freshLeg, $projected);

        // Stability after wiring: subsequent steps with no further wiring change stay byte-identical.
        self::assertSame($projected, $project($base, $nextTools));
        self::assertSame('Custom prompt.', $project('Custom prompt.', $nextTools));
    }

    public function testProjectionUpdatesCapabilityWiringAndSkillsAtomicallyFromEmptyInstalledBlock(): void
    {
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => []], \JSON_THROW_ON_ERROR));
        mkdir($this->root . '/skills/builder', 0o700, true);
        file_put_contents(
            $this->root . '/skills/builder/SKILL.md',
            "---\nname: builder\ndescription: Scaffold with make.\nrequires: make\n---\nUse make first.\n",
        );

        $builder = $this->builder(houseSkillsOnly: true, constitution: 'House law holds.');
        $draft = $builder->build(['capabilities_enable', 'skill_load'], null);
        self::assertNotNull($draft->skills);
        self::assertStringNotContainsString('What this app has installed:', $draft->text);
        self::assertStringNotContainsString('<available_skills>', $draft->text);

        // Both slots start empty and become non-empty on the exact same model call after enable.
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode([
            'packages' => [[
                'name' => 'milpa/devtools',
                'extra' => [
                    'milpa' => [
                        'capability' => [
                            'id' => 'devtools',
                            'title' => 'DevTools',
                            'operations' => ['Milpa\\DevTools\\Operations\\DevToolsOperations'],
                            'briefing' => 'DevTools is live.',
                        ],
                    ],
                ],
            ]],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/config/operations.php', "<?php\nreturn [\\Milpa\\DevTools\\Operations\\DevToolsOperations::class];\n");

        $projected = ($draft->skills)($draft->text, [['name' => 'capabilities_enable'], ['name' => 'skill_load'], ['name' => 'make']]);
        $freshLeg = $builder->build(['capabilities_enable', 'skill_load', 'make'], null)->text;

        self::assertSame($freshLeg, $projected);
        self::assertStringContainsString("What this app has installed:\n- DevTools is live.", $projected);
        self::assertStringContainsString('- builder: Scaffold with make.', $projected);
    }

    private function builder(?string $constitution = null, bool $houseSkillsOnly = false): SystemPromptBuilder
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => [],
        ]);
        $container->registerService(Kernel::class, $kernel);
        if ($houseSkillsOnly) {
            $container->registerService(SkillRegistry::class, static fn (string $root): SkillRegistry => new SkillRegistry($root, static fn (): ?string => null));
        }
        $house = new HouseAccess($container);

        return new SystemPromptBuilder(
            $house,
            new LegSettings($house),
            new SkillShelf($house),
            static fn () => null,
            static fn (): ?string => $constitution,
            static fn () => null,
            static fn (): array => [],
            static fn (): array => [],
        );
    }
}
