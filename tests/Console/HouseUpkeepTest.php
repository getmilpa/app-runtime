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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Console\HouseUpkeep;
use Milpa\AppRuntime\Support\BootProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `coa update` and `coa repair`: what Composer said and did, printed field by field — and nothing run for a slip. */
final class HouseUpkeepTest extends TestCase
{
    use OpensAConsole;

    private string|false $path = false;

    /** @param array<string, bool|string> $boots */
    private function upkeep(array $boots = ['ok' => true]): HouseUpkeep
    {
        file_put_contents($this->root . '/observe.php', '<?php echo "@@house-observe " . ' . var_export((string) json_encode($boots), true) . ' . "\n";');

        return new HouseUpkeep($this->root, new BootProbe(script: $this->root . '/observe.php', runner: new TrialRunner('/nonexistent/bwrap')));
    }

    /**
     * Run an act with a stand-in `composer` first on PATH: it writes down what it was asked and runs `$does` where it stands.
     *
     * @param \Closure(): int $act
     *
     * @return array{0: int, 1: string, 2: string} the exit, what was printed and what Composer was asked
     */
    private function withComposer(string $does, \Closure $act): array
    {
        mkdir($this->root . '/var/fakebin');
        file_put_contents($this->root . '/var/fakebin/composer', "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg($this->root . '/var/asked') . "\n" . $does . "\n");
        chmod($this->root . '/var/fakebin/composer', 0o755);
        $path = (string) getenv('PATH');
        putenv('PATH=' . $this->root . '/var/fakebin:' . $path);
        try {
            [$exit, $said] = $this->said($act);
        } finally {
            putenv('PATH=' . $path);
        }

        return [$exit, $said, (string) @file_get_contents($this->root . '/var/asked')];
    }

    /** A house with Composer's files and one package of the family installed. */
    private function installed(string $version): void
    {
        mkdir($this->root . '/vendor/composer', 0o777, true);
        file_put_contents($this->root . '/composer.json', '{"require": {"milpa/shelf": "*"}}');
        file_put_contents($this->root . '/composer.lock', '{}');
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n");
        file_put_contents($this->root . '/vendor/composer/installed.json', self::shelf($version));
    }

    private static function shelf(string $version): string
    {
        return (string) json_encode(['packages' => [['name' => 'milpa/shelf', 'version' => $version]]], \JSON_UNESCAPED_SLASHES);
    }

    public function testADryRunPrintsWhatComposerWouldDoLineByLine(): void
    {
        [$exit, $said, $asked] = $this->withComposer("echo 'Lock file operations: 1 update'\necho '  - Upgrading milpa/shelf'", fn (): int => $this->upkeep()->update(['--dry-run']));

        self::assertSame(0, $exit);
        self::assertSame("update milpa/* --dry-run --no-interaction\n", $asked);
        self::assertSame("ok:          1\ndry_run:     1\ncommand:     composer update 'milpa/*'\nwould:\n  Lock file operations: 1 update\n    - Upgrading milpa/shelf\n", $said);
    }

    public function testOnlyThePackagesNamedAreAsked(): void
    {
        [$exit, , $asked] = $this->withComposer('exit 1', fn (): int => $this->upkeep()->update(['milpa/a', '--dry-run', 'milpa/b']));

        self::assertSame(1, $exit, 'what Composer refuses fails');
        self::assertSame("update milpa/a milpa/b --dry-run --no-interaction\n", $asked);
    }

    public function testAnUpdateSaysWhichVersionsMoved(): void
    {
        $this->installed('1.0.0');
        $this->child();

        [$exit, $said] = $this->withComposer("printf '%s' " . escapeshellarg(self::shelf('1.1.0')) . ' > vendor/composer/installed.json', fn (): int => $this->upkeep()->update(['--accept-unconfined=a machine of these tests']));

        self::assertSame(0, $exit, $said);
        self::assertStringContainsString("changed:\n  milpa/shelf                1.0.0 → 1.1.0\n", $said);
        self::assertSame([['doctor']], $this->started(), 'and the doctor of the house is asked whether it still boots');
    }

    public function testAnUpdateComposerRefusedSaysWhyAndWhatWasNotWritten(): void
    {
        $this->installed('1.0.0');

        [$exit, $said] = $this->withComposer("echo 'conflict: no such version'; exit 2", fn (): int => $this->upkeep()->update(['--accept-unconfined=a machine of these tests']));

        self::assertSame(1, $exit);
        self::assertStringContainsString("error:       conflict: no such version\n", $said);
        self::assertStringContainsString("unwritten:   [\"composer.json\",\"composer.lock\",\"vendor\\/\"]\n", $said);
    }

    public function testAnUpdateThatMovedNothingSaysSo(): void
    {
        $this->installed('1.0.0');
        $this->child();

        [$exit, $said] = $this->withComposer('true', fn (): int => $this->upkeep()->update(['--accept-unconfined=a machine of these tests']));

        self::assertSame(0, $exit, $said);
        self::assertStringContainsString("changed: nada se movió\n", $said);
    }

    /** @param list<string> $typed */
    #[DataProvider('slips')]
    public function testASlipRunsNothing(string $command, array $typed, string $says): void
    {
        [$exit, $said, $asked] = $this->withComposer('true', fn (): int => $command === 'update' ? $this->upkeep()->update($typed) : $this->upkeep()->repair($typed));

        self::assertSame([1, ''], [$exit, $asked]);
        self::assertStringContainsString($says, $said);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function slips(): iterable
    {
        yield 'update, the words apart' => ['update', ['--accept-unconfined', 'mine'], '✗ --accept-unconfined takes its words after "="'];
        yield 'repair, the words twice' => ['repair', ['milpa/shelf', '--accept-unconfined=a', '--accept-unconfined=b'], '✗ --accept-unconfined was given more than once'];
        yield 'repair what' => ['repair', ['--dry-run'], 'usage: php bin/coa repair <package>'];
        yield 'repair by position' => ['repair', ['milpa/one', 'milpa/two'], '«milpa/one» is not a repair'];
        yield 'repair by flag' => ['repair', ['milpa/one', '--package=milpa/two'], '«milpa/two» is not a repair'];
    }
}
