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

use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Console\ConsoleSigner;
use Milpa\AppRuntime\Console\HouseRecovery;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityEnrolled;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Tests\Fixtures\LabSigner;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The two doors that run when the house does not boot, in this process: what they check, and what they leave. */
final class HouseRecoveryTest extends TestCase
{
    use OpensAConsole {
        setUp as private opens;
        tearDown as private closes;
    }

    protected function setUp(): void
    {
        $this->opens();
        exec('rm -rf ' . escapeshellarg($this->root));
        $this->root = TinyHouse::create('Blog');
    }

    protected function tearDown(): void
    {
        $this->closes();
    }

    /**
     * Attempt a command while a fresh process answers those reasons, one per question; null is «it boots».
     *
     * @param list<string>  $argv
     * @param list<?string> $reasons
     *
     * @return array{0: ?int, 1: string}
     */
    private function attempt(string $command, array $argv, array $reasons = ['Fatal error: it broke', null]): array
    {
        $answers = array_map(static fn (?string $why): array => ['ok' => $why === null] + ($why === null ? [] : ['error' => $why]), $reasons);
        file_put_contents($this->root . '/observe.php', '<?php $asked = __DIR__ . "/var/asked"; $n = is_file($asked) ? (int) file_get_contents($asked) : 0; file_put_contents($asked, (string) ($n + 1)); echo "@@house-observe " . json_encode(' . var_export($answers, true) . '[$n]) . "\n";');
        $key = new LabSigner();

        return $this->said(fn (): ?int => (new HouseRecovery($this->root, new ConsoleSigner($this->house(), $key, $key), new BootProbe(script: $this->root . '/observe.php')))->attempt($command, $argv));
    }

    private function questions(): int
    {
        return (int) @file_get_contents($this->root . '/var/asked');
    }

    /** A trial `w1` that added a file, promoted into the house: what an undo returns. */
    private function promoted(): string
    {
        $trial = TrialWorkspace::materialize($this->root, 'w1', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        mkdir($trial->copy . '/src/Plugins/Extra', 0o777, true);
        file_put_contents($trial->copy . '/src/Plugins/Extra/Extra.php', TinyHouse::pluginSource('Extra'));
        foreach ((new TrialOperations(new DIContainer(), null, $this->root, null, null))->operations() as $operation) {
            if ($operation->name === 'sandbox:promote') {
                \assert(\is_callable($operation->handler));
                self::assertTrue(($operation->handler)(['workspace' => 'w1'])['ok'] ?? false);
            }
        }

        return $this->root . '/src/Plugins/Extra/Extra.php';
    }

    public function testAnyOtherCommandAsksNothingAndAHouseThatBootsGoesByItsOrdinaryDoor(): void
    {
        self::assertSame([null, ''], $this->attempt('sandbox:list', []));
        self::assertSame(0, $this->questions(), 'no process is started for a command that is no recovery');

        self::assertSame([null, ''], $this->attempt('sandbox:undo', ['--workspace=w1', '--sign'], [null]));
        self::assertSame(1, $this->questions());
    }

    public function testASignedUndoReturnsTheHouseAndSaysWhetherItBootsAgain(): void
    {
        $added = $this->promoted();
        self::assertFileExists($added);

        [$exit, $said] = $this->attempt('sandbox:undo', ['--workspace=w1', '--sign']);

        self::assertSame(0, $exit, $said);
        self::assertStringStartsWith("✗ The house does not boot: Fatal error: it broke\n  Recovering without booting it: only sandbox:undo runs here, under the same signature, scope and write-set checks.\n", $said);
        self::assertStringContainsString('✓ authorized by', $said);
        self::assertStringEndsWith("✓ The house boots again.\n", $said);
        self::assertFileDoesNotExist($added);
    }

    public function testAnUndoThatDoesNotMendTheHouseSaysWhatStillBreaksIt(): void
    {
        $this->promoted();

        [$exit, $said] = $this->attempt('sandbox:undo', ['--workspace=w1', '--sign'], ['one thing', 'another thing']);

        self::assertSame(0, $exit, $said);
        self::assertStringEndsWith("✗ The house still does not boot: another thing\n", $said);
    }

    /** The policy of the house judges the call here too, before the signature is spent. */
    public function testAnUndoOfNothingIsRefusedBeforeItsSignatureIsSpent(): void
    {
        [$exit, $said] = $this->attempt('sandbox:undo', ['--workspace=w1', '--sign']);

        self::assertSame(1, $exit);
        self::assertStringEndsWith("✗ No recorded promotion to undo.\n", $said);
        self::assertStringNotContainsString('authorized by', $said);
        self::assertDirectoryDoesNotExist($this->root . '/storage/authorizations');
    }

    /**
     * @param list<string> $argv
     * @param list<string> $scopes what the ledger says the key holds; empty when it names nobody
     */
    #[DataProvider('refusals')]
    public function testARecoveryIsRefusedForTheReasonsOfTheOrdinaryDoor(string $command, array $argv, string $token, array $scopes, string $says): void
    {
        $added = $this->promoted();
        if ($scopes !== []) {
            (new FileEnrollmentStore($this->root . '/storage/identity/enrollments.json'))->record(new IdentityEnrolled((new LabSigner())->fingerprint, $scopes, 'key:0000'));
        }
        putenv('MILPA_TOKEN=' . $token);

        [$exit, $said] = $this->attempt($command, $argv);

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString($says, $said);
        self::assertStringNotContainsString('boots again', $said);
        self::assertSame(1, $this->questions(), 'nothing changed: the house is not asked again');
        self::assertFileExists($added);
        self::assertFileDoesNotExist($this->root . '/storage/plugins.json');
    }

    /** @return iterable<string, array{string, list<string>, string, list<string>, string}> */
    public static function refusals(): iterable
    {
        yield 'a token nobody can judge' => ['sandbox:undo', ['--workspace=w1', '--sign'], 'tk-write', [], 'MILPA_TOKEN is presented, and a token is judged by the token store'];
        yield 'unsigned' => ['sandbox:undo', ['--workspace=w1'], '', [], 'This call is not signed'];
        yield 'unsigned, for a program' => ['sandbox:undo', ['--workspace=w1', '--json'], '', [], '{"ok":false,"error":"This call is not signed'];
        yield 'a key that does not cover the files' => ['sandbox:undo', ['--workspace=w1', '--sign'], '', ['plugins:read'], 'Missing required permission'];
        yield 'a key without the word' => ['plugins:disable-unsafe', ['--name=Blog', '--sign'], '', ['agent:run'], 'plugins:write'];
    }

    /** Turn off a stored plugin of a house whose config/plugins.php says that; null when there is none. */
    private function turnedOff(?string $plugins): void
    {
        $plugins === null ? unlink($this->root . '/config/plugins.php') : file_put_contents($this->root . '/config/plugins.php', $plugins);
        file_put_contents($this->root . '/storage/plugins.json', (string) json_encode(['plugins' => [['name' => 'Blog', 'class' => 'App\\Plugins\\Blog\\Blog', 'enabled' => true, 'installed' => true, 'version' => '0.1.0', 'author' => 't', 'site' => 'https://example.com', 'type' => 'Service']]]));
    }

    #[DataProvider('lists')]
    public function testAStoredPluginIsTurnedOffWhateverTheListOfTheHouseHolds(?string $plugins): void
    {
        $this->turnedOff($plugins);

        [$exit, $said] = $this->attempt('plugins:disable-unsafe', ['--name=Blog', '--sign']);

        self::assertSame(0, $exit, $said);
        self::assertStringContainsString('only plugins:disable-unsafe runs here', $said);
        self::assertStringContainsString('✓ authorized by', $said);
        self::assertStringContainsString('✓ The house boots again.', $said);
        self::assertStringContainsString('"enabled": false', (string) file_get_contents($this->root . '/storage/plugins.json'));
    }

    /** @return iterable<string, array{?string}> */
    public static function lists(): iterable
    {
        yield 'no list' => [null];
        yield 'what is no list' => ['<?php return "nothing";'];
        yield 'a list with what is no class' => ['<?php return [3, null];'];
    }

    /** The door is still offered and signed; the operation reads the list again, so it says what broke and writes nothing. */
    public function testAListThatThrowsIsSaidByTheOperationAndTurnsNothingOff(): void
    {
        $this->turnedOff('<?php throw new \RuntimeException("the list broke");');

        [$exit, $said] = $this->attempt('plugins:disable-unsafe', ['--name=Blog', '--sign']);

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString('✓ authorized by', $said);
        self::assertStringEndsWith("✗ the list broke\n", $said);
        self::assertStringContainsString('"enabled":true', (string) file_get_contents($this->root . '/storage/plugins.json'));
        self::assertSame(1, $this->questions());
    }
}
