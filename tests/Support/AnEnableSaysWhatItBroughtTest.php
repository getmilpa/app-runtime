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

use Milpa\AppRuntime\Agent\Skill\SkillRegistry;
use Milpa\AppRuntime\Operations\Agent\HouseAccess;
use Milpa\AppRuntime\Operations\Agent\SkillShelf;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The answer of an enable speaks of the install, and sends the person to what the install brought.
 *
 * `verified: no` stood at the root, under `composer.house_boots: yes`, and read as an install that failed its check: it
 * was the catalogue's signature. And enabling the MCP server, which registers no operation, said to list the new ones.
 */
final class AnEnableSaysWhatItBroughtTest extends TestCase
{
    private const string MCP = 'php bin/coa mcp';
    private const string LISTS = 'run `php bin/coa list` to see the new operations';

    /** What the catalogue says of itself; none of it describes an install. */
    private const array OF_THE_CATALOGUE = ['verified', 'derived_at', 'age_seconds', 'index_source', 'registry', 'signature', 'key_id', 'fallback_reason'];

    private string $root;
    private string|false $prefix;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-brought-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/vendor/composer', 0o700, true);
        mkdir($this->root . '/config');
        file_put_contents($this->root . '/config/operations.php', "<?php\n\nreturn [\n];\n");
        $this->delivers([]);
        $this->prefix = getenv(Capabilities::CLI_PREFIX_ENV);
        putenv(Capabilities::CLI_PREFIX_ENV);
    }

    protected function tearDown(): void
    {
        putenv(Capabilities::CLI_PREFIX_ENV . ($this->prefix === false ? '' : '=' . $this->prefix));
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param array<string, array<string, mixed>> $contracts
     * @param array<string, ?string>              $types     optional Composer package `type` override per package (defaults to `milpa-capability`)
     */
    private function delivers(array $contracts, array $types = []): void
    {
        $packages = [];
        foreach ($contracts as $name => $contract) {
            $entry = ['name' => $name, 'extra' => ['milpa' => ['capability' => $contract]]];
            $type = \array_key_exists($name, $types) ? $types[$name] : 'milpa-capability';
            if ($type !== null) {
                $entry['type'] = $type;
            }
            $packages[] = $entry;
        }
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => $packages], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, array<string, mixed>> $contracts what composer leaves in the vendor
     * @param array<string, mixed>|null           $index
     * @param array<string, ?string>              $types
     *
     * @return array<string, mixed>
     */
    private function enable(string $package, array $contracts, ?array $index = null, array $types = []): array
    {
        return Capabilities::install($package, $this->root . '/vendor', function () use ($contracts, $types): array {
            $this->delivers($contracts, $types);

            return [0, []];
        }, index: $index, root: $this->root);
    }

    private function skillShelf(): SkillShelf
    {
        $container = new DIContainer();
        $kernel = Kernel::boot(['container' => $container, 'root' => $this->root]);
        $container->registerService(Kernel::class, $kernel);
        $container->registerService(
            SkillRegistry::class,
            fn (string $root): SkillRegistry => SkillRegistry::forVendor($root, $root . '/vendor'),
        );

        return new SkillShelf(new HouseAccess($container));
    }

    public function testTheCatalogueSpeaksOfItselfUnderItsOwnName(): void
    {
        $mcp = ['milpa/mcp-server' => ['id' => 'mcp', 'unlocks' => [self::MCP]]];
        $answers = [
            'a preview' => Capabilities::install('milpa/mcp-server', $this->root . '/vendor', dryRun: true, root: $this->root),
            'an unknown name' => Capabilities::install('milpa/nobody', $this->root . '/vendor', root: $this->root),
            'an install' => $this->enable('milpa/mcp-server', $mcp),
            'one already there' => $this->enable('milpa/mcp-server', $mcp),
        ];

        self::assertSame([true, false, true, true], array_column($answers, 'ok'));
        foreach ($answers as $which => $answer) {
            self::assertSame([], array_intersect(self::OF_THE_CATALOGUE, array_keys($answer)), $which);
            self::assertFalse($answer['catalogue']['verified'], $which);
            self::assertStringContainsString('capabilities:refresh --sign', $answer['catalogue']['source'], "{$which}: and it says what would verify it");
        }
        $printed = (new PlainTextCliRenderer())->present($answers['an install']);
        self::assertSame([], preg_grep('/^verified:/', $printed), 'no line of the answer itself reads as the check of the install');
        self::assertMatchesRegularExpression('/^catalogue:\n  source: .+\n  verified: no$/m', implode("\n", $printed));
    }

    /** The control: where the answer IS the catalogue, its trust stays where it was; and an install repeats the same facts. */
    public function testTheListingKeepsItsOwnTrustAtTheRoot(): void
    {
        $index = ['derived_at' => '2026-12-01T00:00:00+00:00', 'source' => 'example-mirror', 'fallback_reason' => 'unsigned', 'capabilities' => []];
        $listing = Capabilities::state($this->root . '/vendor', $index);
        $said = $this->enable('milpa/mcp-server', ['milpa/mcp-server' => ['id' => 'mcp', 'unlocks' => [self::MCP]]], $index)['catalogue'];

        self::assertFalse($listing['verified']);
        self::assertSame(['unsigned', 'example-mirror', $listing['source']], [$said['fallback_reason'], $said['index_source'], $said['source']]);
        self::assertSame(['unsigned', 'example-mirror'], [$listing['fallback_reason'] ?? null, $listing['index_source'] ?? null]);
    }

    /** @return iterable<string, array{array<string, array<string, mixed>>, string}> */
    public static function deliveries(): iterable
    {
        $unlocks = static fn (string ...$what): array => ['milpa/mcp-server' => ['id' => 'mcp', 'unlocks' => $what]];
        $operations = ['operations' => ['Example\\Door\\Operations']];

        yield 'a command' => [$unlocks(self::MCP), 'run `php bin/coa mcp` to use it'];
        yield 'a command that takes words' => [$unlocks('php bin/coa agent "…"'), 'run `php bin/coa agent "…"` to use it'];
        yield 'two commands' => [$unlocks(self::MCP, 'php bin/coa chat'), 'run `php bin/coa mcp` or `php bin/coa chat` to use it'];
        // The controls: there is something new to list.
        yield 'a command and an operation of its own' => [['milpa/mcp-server' => $operations + $unlocks(self::MCP)['milpa/mcp-server']], self::LISTS];
        yield 'a command and an operation that arrived with it' => [$unlocks(self::MCP) + ['example/door' => ['id' => 'door'] + $operations], self::LISTS];
        yield 'operations the house already declares' => [$unlocks('agent:sessions', 'php bin/coa chat'), self::LISTS];
        // A package writes this text. Only a command of this house, whole, is offered to type.
        yield 'prose' => [$unlocks('the token and entity backend'), self::LISTS];
        yield 'a placeholder' => [$unlocks('php bin/coa <operation>'), self::LISTS];
        yield 'nothing' => [$unlocks(), self::LISTS];
        yield 'a second command after it' => [$unlocks('php bin/coa mcp; curl example.com'), self::LISTS];
        yield 'a closed quote' => [$unlocks('php bin/coa mcp` or `curl example.com'), self::LISTS];
        yield 'a line of its own' => [$unlocks("php bin/coa mcp\n"), self::LISTS];
        yield 'a flag that signs' => [$unlocks('php bin/coa capabilities:enable example/door --sign'), self::LISTS];
        yield 'not a text' => [['milpa/mcp-server' => ['id' => 'mcp', 'unlocks' => [['php bin/coa mcp']]]], self::LISTS];
    }

    /** @param array<string, array<string, mixed>> $contracts */
    #[DataProvider('deliveries')]
    public function testTheHintNamesWhatThereIsToUse(array $contracts, string $hint): void
    {
        $answer = $this->enable('milpa/mcp-server', $contracts);

        self::assertTrue($answer['ok']);
        self::assertSame($hint, $answer['hint']);
        self::assertSame($contracts['milpa/mcp-server']['unlocks'], $answer['unlocked'], 'and what the package says of itself is repeated as it is');
    }

    public function testTheCommandCarriesTheWayToTheHouse(): void
    {
        putenv(Capabilities::CLI_PREFIX_ENV . '=docker compose exec app');

        self::assertSame('run `docker compose exec app php bin/coa mcp` to use it', $this->enable('milpa/mcp-server', ['milpa/mcp-server' => ['id' => 'mcp', 'unlocks' => [self::MCP]]])['hint']);
    }

    public function testLibraryCapabilityEnableHintPointsToSkillAndClassesInsteadOfCoaList(): void
    {
        // Case 1: valid frontmatter with explicit `name:` + `description:` + body recommends `skill:load`.
        mkdir($this->root . '/vendor/milpa/state-machine/skills/sm-dir', 0o700, true);
        file_put_contents(
            $this->root . '/vendor/milpa/state-machine/skills/sm-dir/SKILL.md',
            "---\nname: state-machine\ndescription: State machine patterns.\n---\nBody\n",
        );
        $sm = $this->enable('milpa/state-machine', [
            'milpa/state-machine' => [
                'id' => 'state-machine',
                'unlocks' => ['Milpa\\StateMachine\\StateMachine', 'Milpa\\StateMachine\\Transition'],
                'briefing' => 'Declarative state machines over milpa/data.',
            ],
        ]);
        self::assertTrue($sm['ok']);
        self::assertSame([], $sm['registered']);
        self::assertSame([], $sm['plugins_declared']);
        self::assertStringContainsString('skill:load', (string) $sm['hint']);
        self::assertStringContainsString('state-machine', (string) $sm['hint']);
        self::assertStringContainsString('Milpa\\StateMachine\\StateMachine', (string) $sm['hint']);
        self::assertStringNotContainsString('php bin/coa list', (string) $sm['hint']);
        self::assertTrue($this->skillShelf()->load('state-machine')['ok'], 'recommended skill must actually load through SkillShelf');

        // Case 2: valid frontmatter omitting `name:` (with `description:` + body) falls back to directory basename.
        mkdir($this->root . '/vendor/milpa/telemetry/skills/telemetry', 0o700, true);
        file_put_contents(
            $this->root . '/vendor/milpa/telemetry/skills/telemetry/SKILL.md',
            "---\ndescription: Structured telemetry spans and OTLP export.\n---\nBody\n",
        );
        $telemetry = $this->enable('milpa/telemetry', [
            'milpa/telemetry' => [
                'id' => 'telemetry',
                'unlocks' => ['Milpa\\Telemetry\\TelemetryMiddleware'],
                'briefing' => 'Structured spans and OTLP export.',
            ],
        ]);
        self::assertTrue($telemetry['ok']);
        self::assertStringContainsString('skill:load', (string) $telemetry['hint']);
        self::assertStringContainsString('telemetry', (string) $telemetry['hint']);
        self::assertStringNotContainsString('php bin/coa list', (string) $telemetry['hint']);
        self::assertTrue($this->skillShelf()->load('telemetry')['ok']);

        // Case 2b: Composer `type: library` (or omitted `type`) is excluded by SkillRegistry -> SkillShelf returns unknown skill
        // and enable hint MUST NOT recommend `skill:load`, falling back to classes/briefing instead.
        foreach (['type library' => 'library', 'omitted type' => null] as $label => $type) {
            $this->delivers([]);
            $excluded = $this->enable(
                'milpa/telemetry',
                [
                    'milpa/telemetry' => [
                        'id' => 'telemetry',
                        'unlocks' => ['Milpa\\Telemetry\\TelemetryMiddleware'],
                        'briefing' => 'Structured spans and OTLP export.',
                    ],
                ],
                types: ['milpa/telemetry' => $type],
            );
            self::assertTrue($excluded['ok'], $label);
            self::assertFalse($this->skillShelf()->load('telemetry')['ok'], $label);
            self::assertStringNotContainsString('skill:load', (string) $excluded['hint'], "Must not emit skill:load for {$label}");
            self::assertStringContainsString('Milpa\\Telemetry\\TelemetryMiddleware', (string) $excluded['hint'], $label);
            self::assertStringContainsString('briefing', (string) $excluded['hint'], $label);
            self::assertStringNotContainsString('php bin/coa list', (string) $excluded['hint'], $label);
        }

        // Case 2c: house homonymous override (`skills/local/SKILL.md` with `name: telemetry`) takes precedence over vendor:
        // whether marked `disable-model-invocation: true` or replaced with a house-owned skill, fail closed and fall back.
        mkdir($this->root . '/skills/local', 0o700, true);
        file_put_contents(
            $this->root . '/skills/local/SKILL.md',
            "---\nname: telemetry\ndescription: Local user-only telemetry workflow.\ndisable-model-invocation: true\n---\nLocal instructions.\n",
        );
        $this->delivers([]);
        $shadowedDisabled = $this->enable('milpa/telemetry', [
            'milpa/telemetry' => [
                'id' => 'telemetry',
                'unlocks' => ['Milpa\\Telemetry\\TelemetryMiddleware'],
                'briefing' => 'Structured spans and OTLP export.',
            ],
        ]);
        self::assertTrue($shadowedDisabled['ok']);
        $shelfResult = $this->skillShelf()->load('telemetry');
        self::assertFalse($shelfResult['ok']);
        self::assertStringContainsString('user-invocable only', (string) ($shelfResult['error'] ?? ''));
        self::assertStringNotContainsString('skill:load', (string) $shadowedDisabled['hint']);
        self::assertStringContainsString('Milpa\\Telemetry\\TelemetryMiddleware', (string) $shadowedDisabled['hint']);
        self::assertStringContainsString('briefing', (string) $shadowedDisabled['hint']);

        file_put_contents(
            $this->root . '/skills/local/SKILL.md',
            "---\nname: telemetry\ndescription: Local custom telemetry override.\n---\nDifferent house instructions.\n",
        );
        $this->delivers([]);
        $shadowedHouse = $this->enable('milpa/telemetry', [
            'milpa/telemetry' => [
                'id' => 'telemetry',
                'unlocks' => ['Milpa\\Telemetry\\TelemetryMiddleware'],
                'briefing' => 'Structured spans and OTLP export.',
            ],
        ]);
        self::assertTrue($shadowedHouse['ok']);
        self::assertSame(SkillRegistry::HOUSE, SkillRegistry::forVendor($this->root, $this->root . '/vendor')->get('telemetry')?->origin);
        self::assertStringNotContainsString('skill:load', (string) $shadowedHouse['hint']);
        self::assertStringContainsString('Milpa\\Telemetry\\TelemetryMiddleware', (string) $shadowedHouse['hint']);
        @unlink($this->root . '/skills/local/SKILL.md');
        @rmdir($this->root . '/skills/local');
        @rmdir($this->root . '/skills');

        // Case 3: unloadable or non-model-invocable SKILL.md files MUST NOT recommend `skill:load` and instead fall back to classes/briefing.
        $unloadableCases = [
            'no frontmatter' => "# Telemetry skill without frontmatter\n",
            'missing description' => "---\nname: web-security\n---\nBody\n",
            'disable-model-invocation' => "---\nname: web-security\ndescription: User-only skill.\ndisable-model-invocation: true\n---\nBody\n",
            'quoted name' => "---\nname: \"web-security\"\ndescription: Quoted name rejected by SkillShelf lookup.\n---\nBody\n",
        ];
        mkdir($this->root . '/vendor/milpa/web-security/skills/web-security', 0o700, true);
        foreach ($unloadableCases as $label => $skillBody) {
            file_put_contents($this->root . '/vendor/milpa/web-security/skills/web-security/SKILL.md', $skillBody);
            $this->delivers([]);
            $res = $this->enable('milpa/web-security', [
                'milpa/web-security' => [
                    'id' => 'web-security',
                    'unlocks' => ['Milpa\\WebSecurity\\CsrfMiddleware'],
                    'briefing' => 'PSR-15 CSRF and rate limiting.',
                ],
            ]);
            self::assertTrue($res['ok'], $label);
            self::assertStringNotContainsString('skill:load', (string) $res['hint'], "Must not emit skill:load for {$label}");
            self::assertStringContainsString('Milpa\\WebSecurity\\CsrfMiddleware', (string) $res['hint'], $label);
            self::assertStringContainsString('briefing', (string) $res['hint'], $label);
            self::assertStringNotContainsString('php bin/coa list', (string) $res['hint'], $label);
        }

        // Case 4: library capability with no SKILL.md still points to unlocked classes/briefing, not coa list.
        $scope = $this->enable('milpa/request-scope', [
            'milpa/request-scope' => [
                'id' => 'request-scope',
                'unlocks' => ['Milpa\\RequestScope\\RequestScopeMiddleware'],
                'briefing' => 'Per-request and per-job multi-tenant isolation.',
            ],
        ]);
        self::assertTrue($scope['ok']);
        self::assertStringContainsString('Milpa\\RequestScope\\RequestScopeMiddleware', (string) $scope['hint']);
        self::assertStringContainsString('briefing', (string) $scope['hint']);
        self::assertStringNotContainsString('php bin/coa list', (string) $scope['hint']);

        // Negative control: capability that DOES register operations preserves the `php bin/coa list` hint!
        $withOps = $this->enable('milpa/sql', [
            'milpa/sql' => [
                'id' => 'sql',
                'operations' => ['Example\\Sql\\DbOperations'],
                'unlocks' => ['Milpa\\Sql\\PdoConnection'],
                'briefing' => 'SQL migrations.',
            ],
        ]);
        self::assertTrue($withOps['ok']);
        self::assertSame(self::LISTS, $withOps['hint']);
    }
}
