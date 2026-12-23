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

use Milpa\AppRuntime\Agent\ConfinedWork;
use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * SQL capability migrations (`db:migrate`, `db:rollback`) route through {@see HouseWork} rather
 * than a disposable trial copy (greenhouse evidence/1318).
 *
 * In 1318 R4, `DbOperations` (`milpa/sql`) declared `Subject::Data` and `Externality::None`, yet
 * `HouseWork` only scanned `\Plugins\<Name>\` classes, causing every `db:migrate` call to run in
 * a disposable trial copy with `changed: []` while leaving the host SQLite database unmigrated.
 */
final class SqlMigrationsRunAsHouseWorkTest extends TestCase
{
    private string $root;
    private string $bwrap;
    private string $runnerScript;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-sql-work-' . bin2hex(random_bytes(6));
        $this->bwrap = $this->root . '-bwrap';
        $this->runnerScript = $this->root . '-runner.php';
        file_put_contents($this->bwrap, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($this->bwrap, 0o755);
        mkdir($this->root . '/var', 0o755, true);
        mkdir($this->root . '/config', 0o755, true);
        mkdir($this->root . '/src', 0o755, true);
        file_put_contents($this->root . '/src/A.php', "<?php // a\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        @unlink($this->bwrap);
        @unlink($this->runnerScript);
    }

    public function testDbMigrateAndRollbackConfineToDedicatedHouseSqliteDirectoryAndMutateHouseNotTrial(): void
    {
        $work = new HouseWork(
            $this->root,
            [],
            ['driver' => 'sqlite', 'path' => $this->root . '/var/db/app.sqlite'],
            new TrialRunner(bwrap: $this->bwrap),
        );

        foreach (['db:migrate', 'db:rollback'] as $opName) {
            $plan = $work->planFor(self::sqlOp($opName));
            self::assertNotNull($plan, "{$opName} must plan as house work even when provided outside src/Plugins/");
            self::assertSame(['var/db'], $plan->state);
            self::assertSame('storage', $plan->source);
            self::assertTrue($plan->confined);
            self::assertTrue($plan->preImage);
            self::assertNull($plan->asks);
            self::assertNull($plan->refused);
        }

        // End-to-end through TrialAwareRegistry: executes in the house (var/db), creating ZERO trial copies.
        file_put_contents($this->runnerScript, <<<'PHP'
<?php
declare(strict_types=1);
$house = $argv[1];
file_put_contents($house . '/var/db/app.sqlite', "migrated-v1\n");
echo json_encode(['ok' => true, 'executed' => ['0001_create_schema']]), "\n";
PHP);

        $op = self::sqlOp('db:migrate');
        $inner = new ToolRegistry(new NullLogger());
        $inner->register('db_migrate', $op->description, ['type' => 'object', 'properties' => new \stdClass()], static fn (): array => ['direct' => true], new ToolOptions(mutating: true));

        $runner = new TrialRunner(bwrap: $this->bwrap);
        $router = new TrialRouter($this->root, $runner, $this->runnerScript);
        $registry = new TrialAwareRegistry($inner, $router, [$op]);
        $registry->runsWorkInTheHouse($work, new ConfinedWork($this->root, $runner, $this->runnerScript));

        $result = $registry->call('db_migrate', []);
        self::assertTrue($result->success, (string) $result->error);
        self::assertTrue($result->data['ran_in_house'] ?? false);
        self::assertTrue($result->data['changed'] ?? false);
        self::assertSame("migrated-v1\n", file_get_contents($this->root . '/var/db/app.sqlite'));
        self::assertSame([], TrialWorkspace::ids($this->root), 'db:migrate must never materialize a disposable trial copy');
    }

    public function testDbMigrateAsksHumanForSharedVarExternalPathNetworkOrUnconfiguredStorage(): void
    {
        $op = self::sqlOp('db:migrate');
        $cases = [
            'shared var/ directory' => [['driver' => 'sqlite', 'path' => 'var/app.sqlite'], 'directory of its own'],
            'external SQLite path (1318 R4)' => [['driver' => 'sqlite', 'path' => '/tmp/rentals.sqlite'], 'lies outside the house'],
            'network MySQL' => [['driver' => 'mysql', 'dsn' => 'mysql:host=127.0.0.1;dbname=app'], 'network'],
            'network PostgreSQL' => [['driver' => 'pgsql', 'dsn' => 'pgsql:host=127.0.0.1;dbname=app'], 'network'],
            'in-memory SQLite' => [['driver' => 'sqlite', 'path' => ':memory:'], 'no house-local SQLite directory'],
            'unconfigured storage' => [null, 'no house-local SQLite directory'],
        ];

        foreach ($cases as $label => [$storage, $expectedFragment]) {
            $work = new HouseWork($this->root, [], $storage, new TrialRunner(bwrap: $this->bwrap));
            $plan = $work->planFor($op);
            self::assertNotNull($plan, "{$label}: must plan as house work (asking a person) rather than falling into a trial copy");
            self::assertFalse($plan->confined, $label);
            self::assertNull($plan->refused, $label);
            self::assertStringContainsString($expectedFragment, (string) $plan->asks, $label);
        }
    }

    public function testDbMigrateRefusesForbiddenHousePathsAndNeverLowersControlsOnNonWorkDeclarations(): void
    {
        $op = self::sqlOp('db:migrate');

        foreach (['config/app.sqlite', 'src/app.sqlite', 'var/../config/app.sqlite', 'var/db/evil.php'] as $badPath) {
            $work = new HouseWork($this->root, [], ['driver' => 'sqlite', 'path' => $badPath], new TrialRunner(bwrap: $this->bwrap));
            $plan = $work->planFor($op);
            self::assertNotNull($plan, $badPath);
            self::assertNotNull($plan->refused, $badPath);
            self::assertFalse($plan->confined, $badPath);
        }

        // Negative control: symlink inside var/ is refused.
        symlink($this->root . '/config', $this->root . '/var/linkdir');
        $symWork = new HouseWork($this->root, [], ['driver' => 'sqlite', 'path' => 'var/linkdir/app.sqlite'], new TrialRunner(bwrap: $this->bwrap));
        $symPlan = $symWork->planFor($op);
        self::assertNotNull($symPlan?->refused);
        self::assertStringContainsString('link', (string) $symPlan->refused);

        // Negative control: unclassified or non-data db:migrate NEVER plans as house work.
        $goodWork = new HouseWork($this->root, [], ['driver' => 'sqlite', 'path' => 'var/db/app.sqlite'], new TrialRunner(bwrap: $this->bwrap));
        self::assertNull($goodWork->planFor(new Operation(name: 'db:migrate', description: 'unclassified', handler: static fn (): array => [], mutating: true)));
        self::assertNull($goodWork->planFor(self::sqlOp('db:migrate', subject: Subject::Executable)));
        self::assertNull($goodWork->planFor(self::sqlOp('db:migrate', externality: Externality::ThirdParty)));
        self::assertNull($goodWork->planFor(self::sqlOp('db:migrate', requiresConfirmation: true)));
    }

    private static function sqlOp(
        string $name,
        Subject $subject = Subject::Data,
        Externality $externality = Externality::None,
        bool $requiresConfirmation = false,
    ): Operation {
        return new Operation(
            name: $name,
            description: 'SQL migration operation',
            handler: static fn (): array => ['ok' => true],
            mutating: true,
            requiresConfirmation: $requiresConfirmation,
            effects: new EffectProfile(
                Mutation::Persistent,
                $externality,
                Reversibility::Compensatable,
                Authority::Privileged,
                subject: $subject,
                rollbackContract: $name === 'db:migrate' ? 'db:rollback' : null,
            ),
        );
    }
}
