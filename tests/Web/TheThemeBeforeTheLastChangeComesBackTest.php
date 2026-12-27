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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Agent\AuthoringWriteSetPolicy;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Web\ThemeOperations;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use Milpa\Command\RollbackContracts;
use Milpa\Live\Theme\SafeThemeMorph;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `ui:theme:set` promises «guaranteed», and what undoes it is the theme that was there (greenhouse decisions/0675).
 *
 * It named `ui:theme:reset`, which took the house to Milpa's own look: over a house that already had a theme, the
 * promised inverse lost it. `config/theme.json` was overwritten with no copy of what it held.
 *
 * @guards one earlier copy, a restore that alternates, and an answer that carries the exact call that undoes it
 *
 * @refuses to touch the theme when there is nothing to go back to, or when what is stored cannot be read
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(ThemeStore::class)]
#[CoversClass(ThemeOperations::class)]
#[CoversClass(TrialWorkspace::class)]
#[CoversClass(AuthoringWriteSetPolicy::class)]
final class TheThemeBeforeTheLastChangeComesBackTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-theme-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o777, true);
    }

    protected function tearDown(): void
    {
        chmod($this->root . '/config', 0o777);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** What the answer of `ui:theme:set` names is run as it reads, and the bytes are the ones that were there. */
    public function testTheCallThatUndoesASetPutsTheEarlierThemeBack(): void
    {
        self::assertTrue($this->call('ui:theme:set', ['mode' => 'light', 'palette' => ['accentHue' => 150]])['ok']);
        $earlier = $this->stored();

        $answer = $this->call('ui:theme:set', ['mode' => 'dark', 'density' => 'compact']);
        self::assertNotSame($earlier, $this->stored());
        self::assertSame(['operation' => 'ui:theme:reset', 'arguments' => ['previous' => true]], $answer['undo'] ?? null);

        $undone = $this->call($answer['undo']['operation'], $answer['undo']['arguments']);

        self::assertTrue($undone['ok'], json_encode($undone) ?: '');
        self::assertSame($earlier, $this->stored());
        self::assertSame('light', $undone['theme']['mode'] ?? null);
        self::assertTrue($undone['customized']);
    }

    public function testRunTwiceItAlternates(): void
    {
        $this->call('ui:theme:set', ['mode' => 'light']);
        $light = $this->stored();
        $this->call('ui:theme:set', ['mode' => 'dark', 'density' => 'compact']);
        $dark = $this->stored();

        foreach ([$light, $dark, $light, $dark] as $step => $expected) {
            self::assertTrue($this->call('ui:theme:reset', ['previous' => true])['ok']);
            self::assertSame($expected, $this->stored(), "step {$step}");
        }
    }

    /** The first theme of a house comes after no theme: what was there is Milpa's own look, and it comes back too. */
    public function testTheFirstThemeIsUndoneToNoThemeAtAll(): void
    {
        $this->call('ui:theme:set', ['mode' => 'light']);
        $light = $this->stored();

        $undone = $this->call('ui:theme:reset', ['previous' => true]);
        self::assertTrue($undone['ok']);
        self::assertFalse($undone['customized']);
        self::assertNull($this->stored(), 'no file, as before the first theme');

        self::assertTrue($this->call('ui:theme:reset', ['previous' => true])['customized']);
        self::assertSame($light, $this->stored());
    }

    /** A reset to Milpa's look is a change as well, and it is undone the same way. */
    public function testAResetIsUndoneToo(): void
    {
        $this->call('ui:theme:set', ['mode' => 'light']);
        $light = $this->stored();

        $reset = $this->call('ui:theme:reset', []);
        self::assertSame([true, true, false], [$reset['ok'], $reset['reset'], $reset['customized']]);
        self::assertNull($this->stored());

        $this->call($reset['undo']['operation'], $reset['undo']['arguments']);
        self::assertSame($light, $this->stored());
    }

    /** A reset with nothing to remove changes nothing, so it neither promises an undo nor moves the copy. */
    public function testAResetThatRemovesNothingLeavesTheCopyAlone(): void
    {
        $nothing = $this->call('ui:theme:reset', []);
        self::assertSame([true, false], [$nothing['ok'], $nothing['reset']]);
        self::assertArrayNotHasKey('undo', $nothing);
        self::assertFileDoesNotExist($this->root . '/' . ThemeStore::PREVIOUS_PATH);
    }

    public function testWithNoEarlierThemeItRefusesAndTouchesNothing(): void
    {
        file_put_contents($this->root . '/' . ThemeStore::PATH, $theme = '{"mode":"light"}');

        $refused = $this->call('ui:theme:reset', ['previous' => true]);

        self::assertFalse($refused['ok']);
        self::assertSame('no_previous_theme', $refused['error']);
        self::assertStringContainsString(ThemeStore::PREVIOUS_PATH, $refused['reason']);
        self::assertSame($theme, $this->stored());
        self::assertFileDoesNotExist($this->root . '/' . ThemeStore::PREVIOUS_PATH);
    }

    public function testAnEarlierCopyThatCannotBeReadIsRefusedAndNothingMoves(): void
    {
        $this->call('ui:theme:set', ['mode' => 'light']);
        $theme = $this->stored();
        foreach (['', '{broken', '"text"', '{"rawCss":"body{}"}', '{"mode":"neon"}'] as $copy) {
            file_put_contents($this->root . '/' . ThemeStore::PREVIOUS_PATH, $copy);

            $refused = $this->call('ui:theme:reset', ['previous' => true]);

            self::assertFalse($refused['ok'], $copy);
            self::assertSame('no_previous_theme', $refused['error'], $copy);
            self::assertSame($theme, $this->stored(), $copy);
            self::assertStringEqualsFile($this->root . '/' . ThemeStore::PREVIOUS_PATH, $copy);
        }
    }

    /** `previous` is yes or no. Read loosely, a «true» written as text would have been a reset to Milpa's look. */
    #[DataProvider('notABoolean')]
    public function testAnythingButABooleanIsRefused(mixed $previous): void
    {
        $this->call('ui:theme:set', ['mode' => 'light']);
        $theme = $this->stored();

        $refused = $this->call('ui:theme:reset', ['previous' => $previous]);

        self::assertFalse($refused['ok']);
        self::assertSame($theme, $this->stored());
    }

    /** @return iterable<string, array{mixed}> */
    public static function notABoolean(): iterable
    {
        yield 'text' => ['true'];
        yield 'number' => [1];
        yield 'list' => [[]];
    }

    /** `false` is the reset to Milpa's look, as when it is not said. */
    public function testFalseIsTheResetToTheDefaults(): void
    {
        $this->call('ui:theme:set', ['mode' => 'light']);
        self::assertTrue($this->call('ui:theme:reset', ['previous' => false])['reset']);
        self::assertNull($this->stored());
    }

    /**
     * A stored theme nobody can read used to be merged as if it were Milpa's own, and overwritten without a word.
     *
     * @param string $stored what `config/theme.json` holds
     */
    #[DataProvider('unreadable')]
    public function testAStoredThemeThatCannotBeReadIsSaidAndNotOverwritten(string $stored): void
    {
        file_put_contents($this->root . '/' . ThemeStore::PATH, $stored);

        foreach (['ui:theme:get' => [], 'ui:theme:set' => ['mode' => 'light']] as $operation => $input) {
            $refused = $this->call($operation, $input);
            self::assertFalse($refused['ok'], $operation);
            self::assertSame('stored_theme_unreadable', $refused['error'], $operation);
            self::assertStringContainsString(ThemeStore::PATH, $refused['reason'], $operation);
            self::assertStringContainsString('ui:theme:reset', $refused['remedy'], $operation);
        }
        self::assertSame($stored, $this->stored());
        self::assertFileDoesNotExist($this->root . '/' . ThemeStore::PREVIOUS_PATH);

        // The remedy works, and the bytes a person wrote are not lost with it.
        self::assertTrue($this->call('ui:theme:reset', [])['reset']);
        self::assertStringEqualsFile($this->root . '/' . ThemeStore::PREVIOUS_PATH, $stored);
        self::assertTrue($this->call('ui:theme:set', ['mode' => 'light'])['ok']);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'empty' => [''];
        yield 'not JSON' => ['{broken'];
        yield 'JSON, no object' => ['"light"'];
        yield 'a key no theme has' => ['{"rawCss":"body{}"}'];
        yield 'a value no theme has' => ['{"mode":"neon"}'];
    }

    /** Nothing is half done: when the copy cannot be written the theme stays, and no temporary file is left. */
    public function testWhenNothingCanBeWrittenTheThemeStaysAsItWas(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes anywhere');
        }
        $this->call('ui:theme:set', ['mode' => 'light']);
        $theme = $this->stored();
        chmod($this->root . '/config', 0o555);
        try {
            @$this->call('ui:theme:set', ['mode' => 'dark']);
            self::fail('a theme that was not written is not reported as set');
        } catch (\RuntimeException $error) {
            self::assertSame('Cannot write house theme configuration.', $error->getMessage());
        }
        chmod($this->root . '/config', 0o777);

        self::assertSame($theme, $this->stored());
        self::assertSame(['theme.json', 'theme.previous.json'], array_values(array_diff(scandir($this->root . '/config') ?: [], ['.', '..'])));
    }

    /** The copy cannot be put in place (something else is there): the theme stays, and what was written beside it goes. */
    public function testWhenTheCopyCannotBePutInPlaceTheThemeStays(): void
    {
        file_put_contents($this->root . '/' . ThemeStore::PATH, $theme = '{"mode":"light"}');
        mkdir($this->root . '/' . ThemeStore::PREVIOUS_PATH);
        foreach (['ui:theme:set' => ['mode' => 'dark'], 'ui:theme:reset' => []] as $operation => $input) {
            try {
                $this->call($operation, $input);
                self::fail($operation . ' did not keep the copy and said nothing');
            } catch (\RuntimeException $error) {
                self::assertSame('Cannot write house theme configuration.', $error->getMessage());
            }
        }

        self::assertSame($theme, $this->stored());
        self::assertSame(['theme.json', 'theme.previous.json'], array_values(array_diff(scandir($this->root . '/config') ?: [], ['.', '..'])));
    }

    /** What `coa doctor` asks of every promise, and the ceilings of both operations. */
    public function testThePromiseNamesAnOperationThisTableOffers(): void
    {
        $operations = $this->operations();

        self::assertSame([], RollbackContracts::findings($operations));
        self::assertSame(Reversibility::Guaranteed, $operations['ui:theme:set']->effects?->reversibility);
        self::assertSame('ui.theme.reset', $operations['ui:theme:set']->effects->rollbackOperation()?->canonical);
        self::assertStringContainsString('ui:theme:reset --previous', $operations['ui:theme:set']->description);
        self::assertSame(Reversibility::Compensatable, $operations['ui:theme:reset']->effects?->reversibility);
        self::assertStringContainsString('ui:theme:reset --previous', (string) $operations['ui:theme:reset']->effects->rollbackContract);
    }

    /**
     * A resident sets a theme twice in one trial and it is promoted once. What comes back is the theme the house had: the
     * first of the two was never a theme of this house.
     */
    public function testInATrialTheCopyIsOfTheThemeTheTrialStartedFrom(): void
    {
        foreach ([null, 'light'] as $mode) {
            $mode === null ?: $this->call('ui:theme:set', ['mode' => $mode]);
            $house = $this->stored() ?? "{}\n";
            $trial = TrialWorkspace::materialize($this->root, 'theme', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
            $inTheTrial = array_column((new ThemeOperations(ThemeStore::forRoot($trial->copy)))->operations(), null, 'name')['ui:theme:set']->handler;

            foreach ([40, 80, 120] as $hue) {
                self::assertTrue($inTheTrial(['palette' => ['accentHue' => $hue]])['ok']);
            }

            self::assertEqualsCanonicalizing([ThemeStore::PATH, ThemeStore::PREVIOUS_PATH], array_keys($trial->diff()));
            self::assertStringEqualsFile($trial->copy . '/' . ThemeStore::PREVIOUS_PATH, $house, 'from ' . ($mode ?? 'no theme'));
        }
    }

    /** The control: the same three changes, in the house, leave the copy of the last one — each was a theme it had. */
    public function testInTheHouseEveryChangeWasATheme(): void
    {
        self::assertNull(TrialWorkspace::baselineOf($this->root));
        foreach ([40, 80, 120] as $hue) {
            $this->call('ui:theme:set', ['palette' => ['accentHue' => $hue]]);
        }
        $this->call('ui:theme:reset', ['previous' => true]);

        self::assertSame(80.0, (float) ThemeStore::forRoot($this->root)->current()->accentHue);
        self::assertSame(SafeThemeMorph::defaults()->mode, ThemeStore::forRoot($this->root)->current()->mode);
    }

    private function stored(): ?string
    {
        $file = $this->root . '/' . ThemeStore::PATH;

        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    /** @return array<string, Operation> */
    private function operations(): array
    {
        return array_column((new ThemeOperations(ThemeStore::forRoot($this->root)))->operations(), null, 'name');
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function call(string $operation, array $input): array
    {
        return ($this->operations()[$operation]->handler)($input);
    }
}
