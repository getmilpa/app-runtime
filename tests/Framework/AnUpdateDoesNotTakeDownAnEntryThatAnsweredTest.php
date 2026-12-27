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

use Milpa\AppRuntime\Framework\FrameworkApply;
use Milpa\AppRuntime\Framework\HttpTemplates;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\HouseBootWitness;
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

    /** The part of that template that asks the runtime, from AppKernel 0.248 on. */
    private const string ON_THE_KERNEL = '<?php use App\Http\IncomingRequestFactory; use Milpa\AppRuntime\Support\AppKernel; use Nyholm\Psr7\Factory\Psr17Factory;
$config = AppKernel::config($root); $kernel = AppKernel::boot($root); $request = IncomingRequestFactory::creator(new Psr17Factory())->fromGlobals();';

    /** One house wrote this for itself: the class of milpa/http when it is installed, and Nyholm's creator alone when it is not. */
    private const string GUARDED = '<?php use Milpa\Http\Server\IncomingRequestFactory; use Nyholm\Psr7\Factory\Psr17Factory; use Nyholm\Psr7Server\ServerRequestCreator;
$psr17 = new Psr17Factory();
$creator = class_exists(IncomingRequestFactory::class)
    ? IncomingRequestFactory::creator($psr17)
    : new ServerRequestCreator($psr17, $psr17, $psr17, $psr17);
$request = $creator->fromGlobals();';

    /** Every release since 0.60.0 also asks for a class that has nothing to do with the request. */
    private const string SHIPPED = self::AFTER . '
$watch = class_exists(BrokenBootAnswer::class) ? BrokenBootAnswer::watch($root) : null;';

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
        self::assertStringEndsWith('`php bin/coa update \'milpa/*\' \'milpa/http:<0.7\'`, `php bin/coa framework:apply --version=0.60.0 --sign`, `php bin/coa update`. If you edited that file: `php bin/coa doctor`', $why, 'the runtimes already published cut a reason at 300 characters: this one arrives whole');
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

    /** Write one of the entries a house can have, with the factory that goes with it. */
    private static function enters(string $root, string $variant): void
    {
        [$entry, $factory] = match ($variant) {
            'A' => [self::BEFORE, null],
            'E' => [self::GUARDED, null],
            'F' => [self::SHIPPED, self::FACTORY_060],
            'T' => [self::SHIPPED, self::FACTORY_064],
        };
        self::put($root, 'public/index.php', $entry);
        @unlink($root . '/src/Http/IncomingRequestFactory.php');
        $factory === null || self::put($root, 'src/Http/IncomingRequestFactory.php', $factory);
    }

    /** What the published packages do, asked of the router of each one with the request each entry builds. */
    private const array ANSWERS = [
        'A' => ['v0.5.0' => null, 'v0.7.0' => '404', 'v0.8.2' => '404'],
        'E' => ['v0.5.0' => null, 'v0.7.0' => '404', 'v0.8.2' => null],
        'F' => ['v0.5.0' => null, 'v0.7.0' => null, 'v0.8.2' => null],
        'T' => ['v0.5.0' => 'fatal', 'v0.7.0' => 'fatal', 'v0.8.2' => null],
    ];

    /** @return iterable<string, array{string, string, ?string}> */
    public static function everyEntryUnderEveryHttp(): iterable
    {
        foreach (self::ANSWERS as $variant => $under) {
            foreach ($under as $http => $answer) {
                yield "{$variant} under milpa/http {$http}" => [$variant, $http, $answer];
            }
        }
    }

    #[DataProvider('everyEntryUnderEveryHttp')]
    public function testEachEntryIsCalledBrokenExactlyWhereItDoesNotAnswer(string $variant, string $http, ?string $answer): void
    {
        self::enters($this->root, $variant);
        self::http($this->root, $http, $http === 'v0.8.2');

        $issues = HttpTemplates::serviceIssues($this->root);

        if ($answer === null) {
            self::assertSame([], $issues);

            return;
        }
        self::assertCount(1, $issues);
        self::assertSame(['http_entry_mismatch', 'unavailable', 'public/index.php'], [$issues[0]['code'], $issues[0]['severity'], $issues[0]['file']]);
        self::assertStringEndsWith($answer === '404' ? 'every route answers 404' : 'every route fails', $issues[0]['message']);
        self::assertStringContainsString($http, $issues[0]['message']);
        self::assertNotSame('', $issues[0]['action']);
    }

    /** The way out of a house that is broken already is not the way forward of one that still answers. */
    public function testTheOwnerOfABrokenEntryIsGivenTheStepThatGoesWithTheFileAndWithWhatIsInstalled(): void
    {
        $action = function (string $http, bool $ships = false): string {
            exec('rm -rf ' . escapeshellarg($this->root . '/vendor/milpa'));
            self::http($this->root, $http, $ships);

            return HttpTemplates::serviceIssues($this->root)[0]['action'];
        };
        self::enters($this->root, 'A');
        self::assertStringStartsWith('This house has no birth record, so framework:apply takes nothing: copy src/Http/IncomingRequestFactory.php from milpa/framework 0.60.0 and build', $action('v0.8.2', true));

        $this->bornWith(['public/index.php']);
        self::assertSame('Take the current entry point with `php bin/coa framework:apply --sign`; git keeps the file as it was', $action('v0.8.2', true));
        self::assertSame('Take the current entry point with `php bin/coa update`, then `php bin/coa framework:apply --sign`; git keeps the file as it was', $action('v0.7.0'), 'the newest template does not run on 0.7');

        self::put($this->root, 'public/index.php', self::BEFORE . ' // ours');
        self::assertStringStartsWith('Take the factory with `php bin/coa framework:apply --sign`, which leaves public/index.php as this house wrote it, and build the request there with', $action('v0.8.2', true));

        self::enters($this->root, 'E');
        self::assertSame('Take milpa/http 0.8 or later, which ships it: `php bin/coa update`', $action('v0.7.0'));
    }

    /** A method the kernel does not have takes the house down as well, and the step depends on the milpa/http it has. */
    public function testAnEntryThatCallsAKernelThatIsNotThereIsSaidToo(): void
    {
        self::put($this->root, 'public/worker.php', self::ON_THE_KERNEL);
        self::kernel($this->root, 'boot');
        foreach (['v0.6.0' => "`php bin/coa update 'milpa/*' 'milpa/http:<0.7'`", 'v0.8.2' => '`php bin/coa update`'] as $http => $step) {
            self::http($this->root, $http, $http === 'v0.8.2');

            $issues = HttpTemplates::serviceIssues($this->root);

            self::assertSame(['public/worker.php'], array_column($issues, 'file'));
            self::assertSame('public/worker.php calls AppKernel::config(), which the installed milpa/app-runtime does not have: every route fails', $issues[0]['message']);
            self::assertStringEndsWith($step, $issues[0]['action']);
        }
        self::kernel($this->root, 'boot', 'config');
        self::assertSame([], HttpTemplates::serviceIssues($this->root), 'control');
    }

    /** @return iterable<string, array{string, string, string, string, ?string}> */
    public static function everyWayAnUpdateCanGo(): iterable
    {
        foreach (self::ANSWERS as $from => $before) {
            foreach (self::ANSWERS as $to => $after) {
                foreach ($before as $installed => $answered) {
                    foreach ($after as $arrives => $wouldAnswer) {
                        // A house that is already broken is refused nothing: it needs that to get out of it.
                        yield "{$from} under {$installed} to {$to} under {$arrives}" => [$from, $installed, $to, $arrives, $answered === null ? $wouldAnswer : null];
                    }
                }
            }
        }
    }

    #[DataProvider('everyWayAnUpdateCanGo')]
    public function testAChangeIsRefusedExactlyWhenItTakesDownAnEntryThatAnswered(string $from, string $installed, string $to, string $arrives, ?string $refused): void
    {
        self::enters($this->root, $from);
        self::http($this->root, $installed, $installed === 'v0.8.2');
        $candidate = $this->root . '/var/boot-candidates/0a1b2c3d4e5f';
        self::enters($candidate, $to);
        self::http($candidate, $arrives, $arrives === 'v0.8.2');

        $why = null;
        try {
            HttpTemplates::refuseWhatStopsAnswering($candidate);
        } catch (\RuntimeException $said) {
            $why = $said->getMessage();
        }

        if ($refused === null) {
            self::assertNull($why);

            return;
        }
        self::assertStringContainsString($refused === '404' ? 'would answer 404' : 'every route would fail', (string) $why);
        self::assertLessThanOrEqual(300, mb_strlen((string) $why), 'a boot reason keeps 300 characters');
    }

    /** Measured by a house of its own: this same candidate was refused to A and to F, and to E it was said to boot. */
    public function testTheStageThatPutsTheOldLineBackIsRefusedToAHouseThatAsksForTheClassFirst(): void
    {
        self::enters($this->root, 'E');
        self::http($this->root, 'v0.5.0');
        $stage = $this->staged();
        self::http($stage, 'v0.8.2', true);
        self::assertNull((new BootProbe())->whyNot($stage), 'control: its own entry answers there');

        self::enters($stage, 'A');

        self::assertStringContainsString('with milpa/http v0.8.2 every route of public/index.php would answer 404', (string) (new BootProbe())->whyNot($stage));
    }

    /** @return iterable<string, array{string}> */
    public static function otherWaysToAskForTheClass(): iterable
    {
        yield 'by its whole name' => [str_replace(['use Milpa\Http\Server\IncomingRequestFactory;', 'IncomingRequestFactory::'], ['', '\Milpa\Http\Server\IncomingRequestFactory::'], self::GUARDED)];
        yield 'by another name' => [str_replace(['Server\IncomingRequestFactory;', '(IncomingRequestFactory::', '? IncomingRequestFactory::'], ['Server\IncomingRequestFactory as OneHost;', '(OneHost::', '? OneHost::'], self::GUARDED)];
        yield 'by its name in a string' => [str_replace('IncomingRequestFactory::class', "'Milpa\\\\Http\\\\Server\\\\IncomingRequestFactory'", self::GUARDED)];
        yield 'without the autoloader, and from the root' => [str_replace('class_exists(IncomingRequestFactory::class)', '\class_exists(IncomingRequestFactory::class, false)', self::GUARDED)];
    }

    #[DataProvider('otherWaysToAskForTheClass')]
    public function testAskingForTheClassIsHeardHoweverItIsWritten(string $entry): void
    {
        self::assertNotSame(self::GUARDED, $entry);
        self::put($this->root, 'public/index.php', $entry);
        self::http($this->root, 'v0.5.0');
        self::assertSame([], HttpTemplates::serviceIssues($this->root));

        self::http($this->root, 'v0.7.0');
        self::assertCount(1, HttpTemplates::serviceIssues($this->root), 'control: there it falls back to the two hosts');
    }

    /** @return iterable<string, array{string}> */
    public static function otherWaysToWriteTheOldLine(): iterable
    {
        yield 'as it was shipped' => [self::BEFORE];
        yield 'fully qualified, with a last comma' => ['<?php $f = new \Nyholm\Psr7\Factory\Psr17Factory(); $request = (new \Nyholm\Psr7Server\ServerRequestCreator($f, $f, $f, $f,))->fromGlobals();'];
        yield 'from a grouped import' => ['<?php use Nyholm\Psr7\{Factory\Psr17Factory}; $f = new Psr17Factory; $request = (new ServerRequestCreator($f, $f, $f, $f))->fromGlobals();'];
    }

    /** Measured on a real house: `GET /` answers 404 to each of them, so CI has to stop on each of them. */
    #[DataProvider('otherWaysToWriteTheOldLine')]
    public function testTheOldLineIsHeardHoweverItIsWritten(string $entry): void
    {
        self::put($this->root, 'public/index.php', $entry);
        self::http($this->root, 'v0.6.0');
        self::assertSame([], HttpTemplates::serviceIssues($this->root), 'control: it answers there');
        $stage = $this->staged();
        self::http($stage, 'v0.8.2', true);

        self::assertCount(1, HttpTemplates::serviceIssues($stage));
        self::assertStringContainsString('would answer 404', (string) (new BootProbe())->whyNot($stage));
    }

    /** What a house falls back to in a way of its own may well leave one Host, and it is not judged. */
    public function testAFallbackTheHouseAdaptedIsNotJudged(): void
    {
        self::put($this->root, 'public/index.php', self::GUARDED . ' $request = $request->withoutHeader("Host");');
        self::http($this->root, 'v0.7.0');

        self::assertSame([], HttpTemplates::serviceIssues($this->root));
    }

    /** The kernel of the runtime installed in a tree, with these methods. */
    private static function kernel(string $root, string ...$methods): void
    {
        self::put($root, 'vendor/milpa/app-runtime/src/Support/AppKernel.php', '<?php namespace Milpa\AppRuntime\Support; final class AppKernel { // function config() came in 0.248
' . implode("\n", array_map(static fn (string $method): string => "public static function {$method}(string \$root): array { return []; }", $methods)) . ' }');
    }

    /** What the release would write is booted in a copy, and the boot of a console never runs public/index.php. */
    private function applying(string $entry): string
    {
        $tree = $this->root . '/var/release';
        self::put($tree, 'public/index.php', $entry);
        self::put($tree, 'src/Http/IncomingRequestFactory.php', self::FACTORY_060);
        $before = file_get_contents($this->root . '/public/index.php');
        $taken = FrameworkApply::takeIfItBoots($tree, $this->root, ['public/index.php', 'src/Http/IncomingRequestFactory.php'], new HouseBootWitness($this->root));
        if ($taken['refused'] !== null) {
            self::assertSame([], $taken['applied']);
            self::assertSame($before, file_get_contents($this->root . '/public/index.php'));
            self::assertFileDoesNotExist($this->root . '/src/Http/IncomingRequestFactory.php');
        }

        return (string) $taken['refused'];
    }

    /** Measured on 0.58.1: `framework:apply --version=0.60.0` said the house boots, and `GET /` went from 200 to 503. */
    public function testATemplateThatCallsAKernelNewerThanTheInstalledOneWritesNothing(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.5.0');
        self::kernel($this->root, 'boot', 'configure');

        $why = $this->applying(self::ON_THE_KERNEL);

        self::assertStringContainsString('public/index.php calls AppKernel::config(), which the installed milpa/app-runtime does not have', $why);
        self::assertStringContainsString("First `php bin/coa update 'milpa/*' 'milpa/http:<0.7'`", $why);
    }

    public function testTheSameTemplateIsTakenOnceTheKernelHasTheMethod(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.5.0');
        self::kernel($this->root, 'boot', 'config');

        self::assertSame('', $this->applying(self::ON_THE_KERNEL));
        self::assertSame(self::ON_THE_KERNEL, file_get_contents($this->root . '/public/index.php'));
    }

    /** Holding milpa/http back is for a house that has the old one: on a newer one it would be a downgrade. */
    public function testAHouseWithACurrentHttpIsSentToAPlainUpdate(): void
    {
        self::put($this->root, 'public/index.php', self::AFTER);
        self::http($this->root, 'v0.8.1', true);
        self::kernel($this->root, 'boot', 'config');

        $why = $this->applying(self::ON_THE_KERNEL . ' AppKernel::tomorrow($root);');

        self::assertStringContainsString('calls AppKernel::tomorrow()', $why);
        self::assertStringContainsString('First `php bin/coa update`', $why);
    }

    /** @return iterable<string, array{string}> */
    public static function callsNobodyCanCallMissing(): iterable
    {
        yield 'an entry that asks first' => [self::ON_THE_KERNEL . ' if (method_exists(AppKernel::class, "config")) {}'];
        yield 'an entry that asks with is_callable' => [self::ON_THE_KERNEL . ' if (\is_callable([AppKernel::class, "config"])) {}'];
        yield 'a kernel of the house' => ['<?php use App\AppKernel; $config = AppKernel::config($root);'];
        yield 'a comment' => ['<?php use Milpa\AppRuntime\Support\AppKernel; // AppKernel::config($root)
AppKernel::boot($root);'];
        yield 'another case of the same name' => ['<?php use Milpa\AppRuntime\Support\AppKernel; AppKernel::BOOT($root);'];
        yield 'a constant' => ['<?php use Milpa\AppRuntime\Support\AppKernel; $v = AppKernel::VERSION;'];
    }

    #[DataProvider('callsNobodyCanCallMissing')]
    public function testACallThatMayWellAnswerIsNeverRefused(string $entry): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.5.0');
        self::kernel($this->root, 'boot');

        self::assertSame('', $this->applying($entry));
    }

    /** With no kernel to read there is nothing to say, and a house already broken has to be able to get out of it. */
    public function testAKernelNobodyCanReadAndAHouseAlreadyBrokenAreNotRefused(): void
    {
        self::put($this->root, 'public/index.php', self::BEFORE);
        self::http($this->root, 'v0.5.0');
        self::assertSame('', $this->applying(self::ON_THE_KERNEL));

        self::kernel($this->root, 'boot');
        self::assertSame('', $this->applying(self::ON_THE_KERNEL . ' // again'));
    }

    /** @return iterable<string, array{string}> */
    public static function entriesNobodyCanCallBroken(): iterable
    {
        yield 'the template of 0.60, which names the old line in a comment' => [self::AFTER];
        yield 'a factory of the house' => ['<?php $psr17 = new Psr17Factory(); $c = new ServerRequestCreator(new OneHost($psr17), $psr17, $psr17, $psr17);'];
        yield 'a Host taken off afterwards' => [self::BEFORE . ' $request = $request->withoutHeader("Host");'];
        yield 'a Host written over both' => [str_replace('->fromGlobals();', '->fromGlobals()->withHeader("Host", $_SERVER["HTTP_HOST"]);', self::BEFORE)];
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
