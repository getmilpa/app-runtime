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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\CapabilityComposerManifest;
use Milpa\AppRuntime\Support\CapabilityInstaller;
use Milpa\AppRuntime\Support\DeclarationLedger;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\TestCase;

/**
 * The Composer stand-in writes real manifests, locks and vendor records. Both partitions,
 * their boot probes, the swap and the witnessed declaration transaction run as shipped.
 *
 * @subject-in milpa/app-runtime
 */
final class CapabilityBatchTest extends TestCase
{
    private const PACKAGES = ['milpa/phpstan-rules', 'milpa/sql', 'milpa/auth', 'milpa/testing', 'milpa/devtools', 'milpa/sql'];

    private string $root;
    private string|false $noDev;
    private HouseBootWitness $witness;

    /** @var list<string> */
    private array $commands = [];

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        $this->root = TinyHouse::create();
        mkdir($this->root . '/vendor/composer');
        file_put_contents($this->root . '/config/operations.php', "<?php\nreturn [\n];\n");
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 6\n");
        $this->json($this->root, 'composer.json', ['name' => 'lab/batch', 'config' => ['policy' => ['advisories' => ['block' => true]]]]);
        $this->json($this->root, 'composer.lock', ['content-hash' => str_repeat('0', 32)]);
        $this->json($this->root, 'vendor/composer/installed.json', ['packages' => [], 'dev' => true]);
        $this->witness = new HouseBootWitness($this->root, unconfinedAccepted: (new TrialRunner())->available() ? null : 'disposable test fixture without credentials');
        $this->noDev = getenv('COMPOSER_NO_DEV');
        putenv('COMPOSER_NO_DEV');
    }

    protected function tearDown(): void
    {
        putenv($this->noDev === false ? 'COMPOSER_NO_DEV' : 'COMPOSER_NO_DEV=' . $this->noDev);
        TinyHouse::remove($this->root);
    }

    /** @param array<string, mixed> $value */
    private function json(string $root, string $path, array $value): void
    {
        file_put_contents($root . '/' . $path, json_encode($value, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $digest = hash_file('sha256', $file->getPathname());
            if ($digest === false) {
                self::fail('Could not fingerprint the batch fixture.');
            }
            $files[$file->getPathname()] = $digest;
        }
        ksort($files);

        return $files;
    }

    /** @return array{int, list<string>} */
    private function composer(string $command, string $cwd): array
    {
        $this->commands[] = $command;
        $this->directories[] = $cwd;
        $dev = str_contains($command, ' --dev ');
        $deploy = str_contains($command, ' --update-no-dev');
        $manifest = CapabilityComposerManifest::read($cwd . '/composer.json');
        $lock = CapabilityComposerManifest::read($cwd . '/composer.lock');
        $vendor = CapabilityComposerManifest::read($cwd . '/vendor/composer/installed.json');
        $vendor['dev'] = !$deploy;
        foreach (explode(' ', $command) as $package) {
            if (!str_starts_with($package, 'milpa/')) {
                continue;
            }
            $cap = ['id' => Capabilities::knownIds()[$package]];
            if (\in_array($package, ['milpa/sql', 'milpa/devtools'], true)) {
                $cap['operations'] = [$package === 'milpa/sql' ? 'Lab\\Database' : 'Lab\\Make'];
            }
            $entry = ['name' => $package, 'extra' => ['milpa' => ['capability' => $cap]]];
            $manifest[$dev ? 'require-dev' : 'require'][$package] = '^0.7.2';
            $lock[$dev ? 'packages-dev' : 'packages'][] = $entry;
            if (!$dev || !$deploy) {
                $vendor['packages'][] = $entry;
            }
        }
        $this->json($cwd, 'composer.json', $manifest);
        $this->json($cwd, 'composer.lock', $lock);
        $this->json($cwd, 'vendor/composer/installed.json', $vendor);

        return [0, []];
    }

    /** @param list<string> $requests
     * @return array<string, mixed>
     */
    private function install(array $requests = self::PACKAGES, ?callable $run = null): array
    {
        return Capabilities::installBatch($requests, $this->root, $run ?? $this->composer(...), $this->witness);
    }

    public function testBothPartitionsShareAStageAndEachFileIsDeclaredExactlyOnce(): void
    {
        $result = $this->install();
        self::assertTrue($result['ok'], json_encode($result, \JSON_THROW_ON_ERROR));
        self::assertSame(2, $result['composer_runs']);
        self::assertSame(array_values(array_unique(self::PACKAGES)), $result['capabilities_enabled']);
        self::assertSame([
            'composer require milpa/sql milpa/auth milpa/devtools --no-plugins --no-scripts --no-interaction',
            'composer require --dev milpa/phpstan-rules milpa/testing --no-plugins --no-scripts --no-interaction',
        ], $this->commands);
        self::assertSame($this->directories[0], $this->directories[1]);
        self::assertNotSame($this->root, $this->directories[0]);
        self::assertDirectoryDoesNotExist($this->directories[0]);

        $ledger = CapabilityComposerManifest::read($this->root . '/' . DeclarationLedger::PATH);
        foreach (['config/operations.php', 'config/plugins.php', 'config/app.php', 'phpstan.neon'] as $file) {
            self::assertSame(1, $ledger['files'][$file]['writes']);
            self::assertSame(hash_file('sha256', $this->root . '/' . $file), $ledger['files'][$file]['last']);
        }
        self::assertSame(['Lab\\Database', 'Lab\\Make'], require $this->root . '/config/operations.php');
        self::assertStringContainsString('extension.neon', (string) file_get_contents($this->root . '/phpstan.neon'));
        $manifest = CapabilityComposerManifest::read($this->root . '/composer.json');
        self::assertSame('>=0.7.2 <1.0', $manifest['require']['milpa/sql']);
        self::assertSame('>=0.7.2 <1.0', $manifest['require-dev']['milpa/phpstan-rules']);
        self::assertSame(CapabilityComposerManifest::composerContentHash($manifest), CapabilityComposerManifest::read($this->root . '/composer.lock')['content-hash']);

        $before = $this->snapshot();
        self::assertSame(0, $this->install()['composer_runs']);
        self::assertSame($before, $this->snapshot());
    }

    public function testTheVendorAndEnvironmentBothPreserveProductionAndLockedDevIsNotWired(): void
    {
        $this->json($this->root, 'vendor/composer/installed.json', ['packages' => [], 'dev' => false]);
        $result = $this->install(['milpa/sql', 'milpa/phpstan-rules']);
        self::assertTrue($result['ok']);
        self::assertSame(['milpa/sql'], $result['capabilities_enabled']);
        self::assertSame(['milpa/phpstan-rules'], $result['locked_dev']);
        self::assertSame(2, $result['composer_runs']);
        self::assertSame(0, $this->install(['milpa/phpstan-rules'])['composer_runs']);
        self::assertStringNotContainsString('extension.neon', (string) file_get_contents($this->root . '/phpstan.neon'));

        $vendor = CapabilityComposerManifest::read($this->root . '/vendor/composer/installed.json');
        $this->json($this->root, 'vendor/composer/installed.json', ['dev' => true] + $vendor);
        putenv('COMPOSER_NO_DEV=1');
        self::assertSame(['milpa/testing'], $this->install(['milpa/testing'])['locked_dev']);
        foreach ($this->commands as $command) {
            self::assertStringContainsString(' --update-no-dev ', $command);
        }
    }

    public function testTheSecondFailureDiscardsBothPartitionsWithoutPublishingComposerOutput(): void
    {
        $before = $this->snapshot();
        $result = $this->install(run: function (string $command, string $cwd): array {
            $this->composer($command, $cwd);

            return [\count($this->commands) === 2 ? 1 : 0, ['private composer detail']];
        });
        self::assertFalse($result['ok']);
        self::assertSame(2, $result['composer_runs']);
        self::assertSame([], $result['capabilities_enabled']);
        self::assertStringNotContainsString('private composer detail', json_encode($result, \JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->snapshot());
    }

    /** The output is withheld for what it can carry; which command failed, and how to read it, is not. */
    public function testAComposerThatFailsIsNamedWithTheCommandThatShowsItsOutput(): void
    {
        $result = $this->install(['milpa/sql', 'milpa/testing'], fn (string $command, string $cwd): array => str_contains($command, ' --dev ')
            ? [2, ['private composer detail']] : $this->composer($command, $cwd));
        self::assertSame(
            'Composer exited with code 2 on `composer require --dev milpa/testing`, and nothing was written. Its output can carry credentials, '
            . 'so it is not repeated here: `php bin/coa capabilities:enable milpa/testing --sign` shows it.',
            $result['error'],
        );
    }

    /** Whoever reads «no bwrap» installs it, and on a machine that has it that changes nothing. */
    public function testAMachineThatCannotConfineSaysWhatItLacksAndWhatCanBeDone(): void
    {
        $before = $this->snapshot();
        $tool = sys_get_temp_dir() . '/milpa-bwrap-' . bin2hex(random_bytes(4));
        file_put_contents($tool, "#!/bin/sh\nexit 1\n");
        chmod($tool, 0o755);
        try {
            foreach ([$tool => 'bwrap is installed, and is refused a namespace here', $tool . '-absent' => 'bwrap is not installed'] as $bwrap => $lacks) {
                $this->witness = new HouseBootWitness($this->root, new BootProbe(runner: new TrialRunner(bwrap: $bwrap)));
                $result = $this->install(['milpa/sql']);
                self::assertStringContainsString("({$lacks})", $result['error']);
                self::assertStringContainsString('Nothing was written; the house is as it was.', $result['error']);
                self::assertStringContainsString('--accept-unconfined="<the risk you accept>"', $result['error']);
                self::assertSame(0, $result['composer_runs']);
            }
        } finally {
            unlink($tool);
        }
        self::assertSame([], $this->commands);
        self::assertSame($before, $this->snapshot());
    }

    /** The boot's own line reaches the person, and a secret of the house that it carries does not. */
    public function testAStageThatDoesNotBootSaysWhyWithTheSecretsTakenOut(): void
    {
        file_put_contents($this->root . '/.env', "LAB_SECRET=redaction-fixture\n");
        $before = $this->snapshot();
        $result = $this->install(['milpa/sql'], function (string $command, string $cwd): array {
            file_put_contents($cwd . '/config/boot.php', '<?php throw new \RuntimeException("the package broke redaction-fixture");');

            return $this->composer($command, $cwd);
        });
        self::assertStringContainsString('The house does not boot with this change', $result['error']);
        self::assertStringContainsString('the package broke [secret]', $result['error']);
        self::assertSame($before, $this->snapshot());
    }

    /** Where the stage cannot take the place of vendor/, a batch stops: it never runs Composer on the live house. */
    public function testAVendorThatCannotBeReplacedIsSaidToBeTheReason(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root renames in a directory nobody may write');
        }
        $before = $this->snapshot();
        try {
            $result = $this->install(['milpa/sql'], function (string $command, string $cwd): array {
                chmod($this->root, 0o555);

                return $this->composer($command, $cwd);
            });
        } finally {
            chmod($this->root, 0o755);
        }
        self::assertSame(
            'The staged vendor/ could not take the place of the one in this house, whose filesystem did not rename it, and nothing was written.',
            $result['error'],
        );
        self::assertCount(1, $this->commands);
        self::assertSame($before, $this->snapshot());
    }

    public function testMissingDeliveryAndAnUnwritableDeclarationBothPutThePreviousVendorBack(): void
    {
        $before = $this->snapshot();
        $result = $this->install(['milpa/sql'], static function (string $command, string $cwd): array {
            file_put_contents($cwd . '/composer.lock', '{}');

            return [0, []];
        });
        self::assertFalse($result['ok']);
        self::assertStringContainsString('Composer did not deliver a requested capability.', $result['error']);
        self::assertSame($before, $this->snapshot());

        unlink($this->root . '/config/operations.php');
        $before = $this->snapshot();
        self::assertFalse($this->install(['milpa/sql'])['ok']);
        self::assertSame($before, $this->snapshot());

        file_put_contents($this->root . '/config/operations.php', '<?php $providers = []; return $providers;');
        $before = $this->snapshot();
        self::assertFalse($this->install()['ok']);
        self::assertSame($before, $this->snapshot());
    }

    public function testBatchRepairsCommentedEntriesInLongArraysAndAnalysisIncludesOnlyOnce(): void
    {
        $list = $this->root . '/config/operations.php';
        $neon = $this->root . '/phpstan.neon';
        $extension = 'vendor/milpa/phpstan-rules/extension.neon';
        $prefix = "<?php\nreturn array(\n    // \\Lab\\Database::class,\n";
        $suffix = ");\n// ];\n";
        file_put_contents($list, $prefix . $suffix);
        file_put_contents($neon, "includes:\n    # - {$extension}\n");

        $packages = ['milpa/sql', 'milpa/phpstan-rules'];
        self::assertTrue($this->install($packages)['ok']);
        self::assertSame($prefix . "    \\Lab\\Database::class,\n" . $suffix, file_get_contents($list));
        self::assertSame("includes:\n    - {$extension}\n    # - {$extension}\n", file_get_contents($neon));

        $before = $this->snapshot();
        self::assertSame(0, $this->install($packages)['composer_runs']);
        self::assertSame($before, $this->snapshot());
    }

    public function testACommentAfterTheLastValueSurvivesADeclarationWithoutATrailingComma(): void
    {
        $list = $this->root . '/config/operations.php';
        file_put_contents($list, "<?php\nreturn [\n    \\Lab\\First::class // keep this comment\n];\n");
        self::assertTrue($this->install(['milpa/sql'])['ok']);
        self::assertSame(['Lab\\First', 'Lab\\Database'], require $list);
        self::assertStringContainsString('::class, // keep this comment', (string) file_get_contents($list));
    }

    public function testUnknownPackagesAndAnUnstagedHouseCannotRunComposer(): void
    {
        $before = $this->snapshot();
        $unknown = $this->install(['milpa/sql', 'milpa/unknown']);
        self::assertFalse($unknown['ok']);
        self::assertSame('«milpa/unknown» is not a capability this house can enable: `php bin/coa capabilities` lists them.', $unknown['error']);
        self::assertFalse($this->install(['milpa/testing --dev'])['ok']);
        $bare = new CapabilityInstaller($this->root, null, null, null, $this->createStub(BootWitnessInterface::class));
        self::assertFalse($bare->installBatch(['milpa/sql'])['ok']);
        self::assertSame($before, $this->snapshot());

        unlink($this->root . '/vendor/autoload.php');
        $unstaged = $this->install(['milpa/sql']);
        self::assertFalse($unstaged['ok']);
        self::assertStringStartsWith('This house has no vendor/autoload.php', $unstaged['error']);
        self::assertSame([], $this->commands);
    }
}
