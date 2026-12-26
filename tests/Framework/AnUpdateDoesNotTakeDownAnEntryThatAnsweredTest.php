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

namespace Milpa\AppRuntime\Tests\Framework;

use Milpa\AppRuntime\Framework\HttpTemplates;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A house born before framework 0.60 answers until `coa update` brings milpa/http 0.7, and then answers 404 on every
 * route. Its own `coa update` boots a stage with the NEW runtime inside, so the new runtime can say no there, even to a
 * house whose installed runtime knows nothing of this.
 */
final class AnUpdateDoesNotTakeDownAnEntryThatAnsweredTest extends TestCase
{
    /** What public/index.php and public/worker.php carried in every release up to 0.59.3. */
    private const string BEFORE = '<?php use Nyholm\Psr7\Factory\Psr17Factory; use Nyholm\Psr7Server\ServerRequestCreator;
$psr17 = new Psr17Factory();
$request = (new ServerRequestCreator($psr17, $psr17, $psr17, $psr17))->fromGlobals();';

    /** And from 0.60.0. */
    private const string AFTER = '<?php use App\Http\IncomingRequestFactory; use Nyholm\Psr7\Factory\Psr17Factory;
// It was (new ServerRequestCreator($psr17, $psr17, $psr17, $psr17))->fromGlobals() before.
$psr17 = new Psr17Factory();
$request = IncomingRequestFactory::creator($psr17)->fromGlobals();';

    private const string FACTORY_060 = '<?php namespace App\Http; use Nyholm\Psr7Server\ServerRequestCreator; final class IncomingRequestFactory {}';

    private const string FACTORY_064 = '<?php namespace App\Http; use Milpa\Http\Server\IncomingRequestFactory as HttpIncomingRequestFactory; final class IncomingRequestFactory {}';

    private const string PLUGIN_063 = '<?php foreach (Operations::declared($this->container, $declarados, $root) as $operacion) {}';

    private const string PLUGIN_064 = '<?php return method_exists($runtime, "declaredForNames") ? $runtime::declaredForNames($c, $d, $root, $n) : Operations::declared($c, $d, $root);';

    private string $root;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create('Greets');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private static function put(string $root, string $path, string $bytes): void
    {
        is_dir(\dirname($root . '/' . $path)) || mkdir(\dirname($root . '/' . $path), 0o777, true);
        file_put_contents($root . '/' . $path, $bytes);
    }

    private static function http(string $root, string $version, bool $carriesTheFactory = false): void
    {
        self::put($root, 'vendor/composer/installed.json', (string) json_encode(['packages' => [['name' => 'milpa/http', 'version' => $version]]]));
        if ($carriesTheFactory) {
            self::put($root, 'vendor/milpa/http/src/Server/IncomingRequestFactory.php', '<?php');
        }
    }

    /** @param list<string> $paths the files the house is as it received them */
    private function bornWith(array $paths): void
    {
        $files = [];
        foreach ($paths as $path) {
            $files[$path] = hash_file('sha256', $this->root . '/' . $path);
        }
        self::put($this->root, '.milpa/framework.json', (string) json_encode(['version' => '0.58.1', 'born' => ['version' => '0.58.1', 'at' => '', 'files' => $files]]));
    }

    /** The house as Composer would leave it, where every `coa update` since runtime 0.202 boots it. */
    private function staged(): string
    {
        $stage = $this->root . '/var/boot-candidates/0a1b2c3d4e5f';
        mkdir($stage, 0o777, true);
        exec('cp -a ' . implode(' ', array_map(fn (string $d): string => escapeshellarg($this->root . '/' . $d), ['config', 'public', 'src', 'vendor'])) . ' ' . escapeshellarg($stage));

        return $stage;
    }

    public function testTheStageOfAnUpdateThatWouldAnswer404IsRefusedWithTheOrderThatWorks(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.6.0');
        $stage = $this->staged();
        self::assertNull((new BootProbe())->whyNot($stage), 'control: what the update does not break boots');

        self::http($stage, 'v0.8.1', true);
        $why = (string) (new BootProbe())->whyNot($stage);

        self::assertStringContainsString('with milpa/http v0.8.1 every route of public/index.php would answer 404', $why);
        self::assertStringEndsWith('`php bin/coa update milpa/app-runtime`, `php bin/coa framework:apply --version=0.60.0 --sign`, `php bin/coa update`. If you edited that file: `php bin/coa doctor`', $why, 'the runtimes already published cut a reason at 300 characters: this one arrives whole');
        self::assertNull((new BootProbe())->whyNot($this->root), 'the house itself is never refused: it is what answers');
    }

    public function testBothEntriesStillFitInWhatAnOldRuntimeShows(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::put($this->root, 'public/worker.php', self::BEFORE);
        self::http($this->root, 'v0.6.0');
        $stage = $this->staged();
        self::http($stage, '1.10.10-beta10', true);

        self::assertStringEndsWith('`php bin/coa doctor`', (string) (new BootProbe())->whyNot($stage));
    }

    /** A house that already answers 404 has to be able to install, repair and take the template. */
    public function testAHouseAlreadyBrokenIsNotRefusedAnything(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.7.0');
        $stage = $this->staged();
        self::http($stage, 'v0.8.1', true);

        self::assertNull((new BootProbe())->whyNot($stage));
    }

    /** Measured: 0.64's factory extends a class of milpa/http 0.8, and `GET /` ends in a fatal the boot never meets. */
    public function testATemplateNewerThanTheInstalledHttpIsRefusedToo(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.6.0');
        $candidate = $this->staged();
        self::put($candidate, 'public/index.php', self::AFTER);
        self::put($candidate, 'src/Http/IncomingRequestFactory.php', self::FACTORY_060);
        self::assertNull((new BootProbe())->whyNot($candidate), 'control: the template of 0.60 works with that milpa/http');

        self::put($candidate, 'src/Http/IncomingRequestFactory.php', self::FACTORY_064);
        $why = (string) (new BootProbe())->whyNot($candidate);
        self::assertStringContainsString('needs milpa/http 0.8, and this house has v0.6.0', $why);
        self::assertStringEndsWith('`php bin/coa framework:apply --version=0.60.0 --sign`, `php bin/coa update`', $why);

        self::http($candidate, 'v0.8.1', true);
        self::assertNull((new BootProbe())->whyNot($candidate), 'control: with the package that ships the class it boots');
    }

    /** @return iterable<string, array{string}> */
    public static function entriesNobodyCanCallBroken(): iterable
    {
        yield 'the template of 0.60, which names the old line in a comment' => [self::AFTER];
        yield 'a factory of the house' => ['<?php $psr17 = new Psr17Factory(); $c = new ServerRequestCreator(new OneHost($psr17), $psr17, $psr17, $psr17);'];
        yield 'a Host taken off afterwards' => [self::BEFORE . ' $request = $request->withoutHeader("Host");'];
        yield 'factories that are not Nyholm\'s' => ['<?php $psr17 = new OurFactory(); $c = new ServerRequestCreator($psr17, $psr17, $psr17, $psr17);'];
        yield 'another creator' => ['<?php $request = ServerRequest::fromGlobals();'];
    }

    /** The refusal is for the line every release carried; what a house wrote may well answer, and stopping it would be a lie. */
    #[DataProvider('entriesNobodyCanCallBroken')]
    public function testAnEntryTheHouseAdaptedIsNeverRefused(string $entry): void
    {
        self::put($this->root, 'public/index.php', $entry);
        self::http($this->root, 'v0.6.0');
        $stage = $this->staged();
        self::http($stage, 'v0.8.1', true);

        self::assertNull((new BootProbe())->whyNot($stage));
    }

    public function testBeforeTheUpdateTheUntouchedEntryIsNamedWithItsWayForwardAndItsWayBack(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::put($this->root, 'public/worker.php', self::BEFORE);
        self::http($this->root, 'v0.6.0');
        $this->bornWith(['public/index.php', 'public/worker.php']);

        $said = HttpTemplates::warnings($this->root);

        self::assertCount(1, $said, 'two files of one cause are one warning');
        self::assertStringStartsWith('public/index.php and public/worker.php answer with the installed milpa/http v0.6.0 and would answer 404 on every route from 0.7', $said[0]);
        self::assertStringContainsString('`php bin/coa framework:apply --version=0.60.0 --sign`, then `php bin/coa update`', $said[0]);
        self::assertStringContainsString('git keeps the file as it was', $said[0]);
        self::assertStringNotContainsString('by hand', $said[0]);
    }

    public function testAnEntryTheHouseChangedIsMendedByHandBecauseApplyLeavesIt(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.6.0');
        $this->bornWith(['public/index.php']);
        self::put($this->root, 'public/index.php', self::BEFORE . "\n// ours");

        $said = implode("\n", HttpTemplates::warnings($this->root));

        self::assertStringContainsString('framework:apply leaves public/index.php as this house wrote it', $said);
        self::assertStringContainsString('`App\Http\IncomingRequestFactory::creator($psr17)->fromGlobals()`', $said);
    }

    public function testAHouseWithNoBirthRecordIsNotSentToAnOperationThatRefusesIt(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.6.0');

        $said = implode("\n", HttpTemplates::warnings($this->root));

        self::assertStringContainsString('has no birth record, so framework:apply takes nothing', $said);
        self::assertStringContainsString('copy src/Http/IncomingRequestFactory.php from milpa/framework 0.60.0', $said);
        self::assertStringNotContainsString('--sign', $said);
    }

    public function testAnAdaptedEntryIsAQuestionAndNotAVerdict(): void
    {
        self::put($this->root, 'public/index.php', '<?php $c = new ServerRequestCreator(new OneHost($psr17), $psr17, $psr17, $psr17);');
        self::http($this->root, 'v0.6.0');

        $said = implode("\n", HttpTemplates::warnings($this->root));

        self::assertStringContainsString('public/index.php builds its request with ServerRequestCreator in a way of its own', $said);
        self::assertStringContainsString('check that a request reaches the router with one Host', $said);
        self::assertStringNotContainsString('would answer 404 on every route', $said);
    }

    /** From 0.7 on it is milpa/devtools that says it (AppDoctor): one voice at a time. */
    public function testOnceTheUpdateLandedTheEntryIsTheDoctorsToName(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        foreach (['v0.7.0', 'v0.8.1', '1.0.0', 'dev-main'] as $version) {
            self::http($this->root, $version);
            self::assertSame([], HttpTemplates::warnings($this->root), $version);
        }
        self::http($this->root, 'v0.6.9');
        self::assertCount(1, HttpTemplates::warnings($this->root), 'control');
    }

    public function testThePluginThatReadsTheWholeCatalogueIsNamed(): void
    {
        self::put($this->root, HttpTemplates::OPERATIONS_PLUGIN, self::PLUGIN_063);
        self::http($this->root, 'v0.8.1', true);
        $this->bornWith([HttpTemplates::OPERATIONS_PLUGIN]);

        $said = HttpTemplates::warnings($this->root);

        self::assertCount(1, $said);
        self::assertStringStartsWith(HttpTemplates::OPERATIONS_PLUGIN . ' builds every operation of the house on each request', $said[0]);
        self::assertStringContainsString('`php bin/coa framework:apply --sign`', $said[0]);

        self::put($this->root, HttpTemplates::OPERATIONS_PLUGIN, self::PLUGIN_063 . ' // ours');
        self::assertStringContainsString('Operations::declaredForNames()', HttpTemplates::warnings($this->root)[0], 'changed by the house: by hand');
        self::assertStringNotContainsString('--sign', HttpTemplates::warnings($this->root)[0]);
    }

    /** The template that has it needs milpa/http 0.8, so with an older one the update comes first. */
    public function testThePluginWaitsForTheUpdateWhenHttpIsOld(): void
    {
        self::put($this->root, HttpTemplates::OPERATIONS_PLUGIN, self::PLUGIN_063);
        self::http($this->root, 'v0.7.0');
        $this->bornWith([HttpTemplates::OPERATIONS_PLUGIN]);

        self::assertStringContainsString('`php bin/coa update`, then `php bin/coa framework:apply --sign`', HttpTemplates::warnings($this->root)[0]);
    }

    public function testAHouseThatIsUpToDateOrHasNeitherFileHearsNothing(): void
    {
        self::assertSame([], HttpTemplates::warnings($this->root));

        self::put($this->root, 'public/index.php', self::AFTER);
        self::put($this->root, HttpTemplates::OPERATIONS_PLUGIN, self::PLUGIN_064);
        self::http($this->root, 'v0.6.0');
        self::assertSame([], HttpTemplates::warnings($this->root));

        self::put($this->root, HttpTemplates::OPERATIONS_PLUGIN, '<?php // Operations::declared($c, $d, $root) was here' . "\n" . 'return [];');
        self::assertSame([], HttpTemplates::warnings($this->root), 'a comment is not the code');
    }
}
