<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\ConsoleSigner;
use Milpa\AppRuntime\Console\TerminalCall;
use Milpa\AppRuntime\Tests\Fixtures\LabSigner;
use Milpa\AppRuntime\Web\ScreenOperations;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\ThemeOperations;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Command\Operation;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Live\Theme\SafeThemeMorph;
use Milpa\Plugin\Contracts\AppRoot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `coa ui:theme:reset --dry-run --sign` deleted the theme: with no input schema the terminal had nothing to hold the
 * flag against, the handler reads no input, and the rehearsal somebody asked for was the real thing.
 *
 * @guards the screen and theme commands that take nothing: any flag ends the call before a signature is asked for
 */
final class AFlagNoScreenOrThemeCommandTakesRunsNothingTest extends TestCase
{
    use OpensAConsole;

    private const TAKE_NOTHING = ['ui:theme:get', 'screen:types', 'screen:readings', 'screen:list'];

    /** What the reset takes, and the only thing: one yes or no (greenhouse decisions/0675). */
    private const RESET = 'ui:theme:reset';

    /** @return iterable<string, array{string, string}> */
    public static function slips(): iterable
    {
        foreach ([...self::TAKE_NOTHING, self::RESET] as $command) {
            foreach (['--dry-run', '--dry-run=true', '--name=home', '--force'] as $flag) {
                yield $command . ' ' . $flag => [$command, $flag];
            }
        }
    }

    #[DataProvider('slips')]
    public function testItIsRefusedAndTheThemeStays(string $command, string $flag): void
    {
        $theme = $this->theme();
        [$exit, $said] = $this->signed($command, [$flag, '--sign']);

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString('«' . $command . '» has no flag ' . explode('=', $flag)[0] . '. Nothing ran.', $said);
        self::assertStringNotContainsString('authorized', $said, 'nothing is signed for a call that will not run');
        self::assertFileExists($theme);
    }

    /** The control: without the flag each one answers, and the reset does delete. What stopped the others was the flag. */
    public function testWithoutTheFlagEachOneRuns(): void
    {
        $theme = $this->theme();
        foreach (self::TAKE_NOTHING as $command) {
            [$exit, $said] = $this->signed($command, []);
            self::assertSame(0, $exit, $command . ': ' . $said);
        }
        self::assertFileExists($theme);

        [$exit, $said] = $this->signed(self::RESET, ['--sign']);
        self::assertSame(0, $exit, $said);
        self::assertFileDoesNotExist($theme);

        // And the one flag it has, typed as anybody types it: the theme that was deleted is there again.
        [$exit, $said] = $this->signed(self::RESET, ['--previous', '--sign']);
        self::assertSame(0, $exit, $said);
        self::assertFileExists($theme);
    }

    /** With nothing to go back to the command says so, ends in 1 and leaves the theme. */
    public function testTheFlagOfTheResetIsRefusedWhenThereIsNoEarlierTheme(): void
    {
        $theme = $this->theme();
        unlink($this->root . '/' . ThemeStore::PREVIOUS_PATH);

        [$exit, $said] = $this->signed(self::RESET, ['--previous', '--sign']);

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString('there is no ' . ThemeStore::PREVIOUS_PATH, $said);
        self::assertFileExists($theme);
    }

    /** No operation of these two providers leaves its input undeclared: the next one is held to it as well. */
    public function testEveryOperationDeclaresItsInput(): void
    {
        foreach ($this->operations() as $name => $operation) {
            self::assertSame('object', $operation->inputSchema['type'] ?? null, $name);
            if (\in_array($name, self::TAKE_NOTHING, true)) {
                self::assertSame([[], false], [$operation->inputSchema['properties'] ?? null, $operation->inputSchema['additionalProperties'] ?? null], $name);
            }
            if ($name === self::RESET) {
                self::assertSame([['previous'], false], [array_keys($operation->inputSchema['properties']), $operation->inputSchema['additionalProperties'] ?? null]);
            }
        }
    }

    /** @return array<string, Operation> */
    private function operations(): array
    {
        return array_column([
            ...(new ThemeOperations(ThemeStore::forRoot($this->root)))->operations(),
            ...(new ScreenOperations(new ScreenStore($this->root . '/var/screens.json'), registry: static fn (): null => null, readings: static fn (): null => null))->operations(),
        ], null, 'name');
    }

    /** A theme this house chose, on disk. */
    private function theme(): string
    {
        ThemeStore::forRoot($this->root)->save(SafeThemeMorph::defaults());

        return $this->root . '/config/theme.json';
    }

    /**
     * One command typed at a console that has a key to sign with.
     *
     * @param list<string> $typed
     *
     * @return array{0: int, 1: string}
     */
    private function signed(string $command, array $typed): array
    {
        $operation = $this->operations()[$command];
        $key = new LabSigner();
        $house = $this->house($operation);
        $house->container()->registerService(AppRoot::class, new AppRoot($this->root));

        return $this->said(static fn (): int => (new TerminalCall($house, new ConsoleSigner($house, $key, $key)))->run(
            $operation,
            $typed,
            new PlainTextCliRenderer(),
            static fn (\Closure $run): int => $run(),
        ));
    }
}
