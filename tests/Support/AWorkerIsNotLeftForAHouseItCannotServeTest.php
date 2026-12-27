<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Support;

use Composer\Autoload\ClassLoader;
use Milpa\AppRuntime\Framework\HttpTemplates;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A worker asks whether the next one would SERVE, not only whether the kernel boots (greenhouse decisions/0675).
 *
 * `public/worker.php` reads the middleware of `config/http.php` as it starts and refuses a class that is not there, and
 * the boot of a console never reads that list. So a stale worker heard «it boots», left, and every replacement died on
 * its first lines. And the worker cannot answer for itself: a class it loaded still exists for it after its file is gone.
 *
 * @guards the question about the HTTP pipeline, asked in a process of its own, once per content
 *
 * @refuses holding a worker for what only `public/index.php` stops on
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(KernelDefinition::class)]
#[CoversClass(BootProbe::class)]
#[CoversClass(HttpTemplates::class)]
final class AWorkerIsNotLeftForAHouseItCannotServeTest extends TestCase
{
    private string $root;

    /** The autoloader of that house, in this process too: without it nobody here may say that a class is missing. */
    private ClassLoader $here;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create('Blog');
        $autoload = $this->root . '/vendor/autoload.php';
        file_put_contents($autoload, str_replace(
            "\nreturn \$loader;",
            "\n(new \\Composer\\Autoload\\ClassLoader(__DIR__))->register();\nreturn \$loader;",
            (string) file_get_contents($autoload),
        ));
        $this->here = new ClassLoader($this->root . '/vendor');
        $this->here->register();
    }

    protected function tearDown(): void
    {
        $this->here->unregister();
        TinyHouse::remove($this->root);
    }

    public function testAMiddlewareThatDoesNotExistIsSaid(): void
    {
        $this->middleware('App\Http\Nowhere');

        self::assertNull((new BootProbe())->whyNot($this->root), 'the kernel boots: that is what hid it');
        $why = $this->nextBootFails();
        self::assertNotNull($why, 'the worker stays');
        self::assertStringStartsWith("config/http.php 'middleware'[0] names App\\Http\\Nowhere, which is no class this house can load", $why);
        self::assertStringNotContainsString($this->root, $why);
    }

    /** The class is loaded HERE and its file is gone: this process still finds nothing wrong, a new one does. */
    public function testAClassThisProcessAlreadyLoadedIsAskedOfAFreshOne(): void
    {
        $name = 'Loaded' . bin2hex(random_bytes(4));
        $file = $this->pass($name);
        $this->middleware("App\\Http\\{$name}");
        self::assertNull($this->nextBootFails(), 'the control: with its file there, the worker may leave');
        require $file;
        self::assertTrue(class_exists("App\\Http\\{$name}", false));

        unlink($file);

        self::assertSame([], HttpTemplates::serviceIssues($this->root), 'asked in this process, nothing is wrong');
        self::assertNull(HttpTemplates::workerIssue($this->root));
        self::assertStringContainsString("names App\\Http\\{$name}, which is no class", (string) $this->nextBootFails());

        // The control of that silence: a class this process never loaded is missed here as well.
        $this->middleware('App\Http\Never' . $name);
        self::assertStringContainsString("names App\\Http\\Never{$name}", (string) HttpTemplates::workerIssue($this->root));
    }

    /** A middleware PHP cannot even compile kills whoever loads it, and that is read from outside. */
    public function testAMiddlewareThatIsAFatalIsSaid(): void
    {
        mkdir($this->root . '/src/Http', 0o777, true);
        file_put_contents($this->root . '/src/Http/Half.php', "<?php\nnamespace App\\Http;\nfinal class Half implements \\Psr\\Http\\Server\\MiddlewareInterface {}\n");
        $this->middleware('App\Http\Half');

        self::assertStringStartsWith('Fatal error: Class App\Http\Half contains 1 abstract method', (string) $this->nextBootFails());
        self::assertNull((new BootProbe())->whyNot($this->root), 'the question every other door asks is the one it was');
    }

    public function testAHealthyListLetsTheWorkerLeave(): void
    {
        self::assertNull($this->nextBootFails(), 'no config/http.php');
        $this->pass('Pass');
        $this->middleware('App\Http\Pass');
        self::assertNull($this->nextBootFails(), 'a list the worker takes');
        file_put_contents($this->root . '/config/http.php', "<?php return ['expose' => []];\n");
        self::assertNull($this->nextBootFails(), 'no list at all');
    }

    /** An entry point that answers 404 to everything holds the worker when it is the worker's, and not when it is the other. */
    public function testOnlyTheEntryOfTheWorkerHoldsTheWorker(): void
    {
        mkdir($this->root . '/vendor/composer', 0o777, true);
        file_put_contents($this->root . '/vendor/composer/installed.json', '{"packages":[{"name":"milpa/http","version":"0.8.2"}]}');
        $old = "<?php\nuse Nyholm\\Psr7\\Factory\\Psr17Factory;\nuse Nyholm\\Psr7Server\\ServerRequestCreator;\n\$psr17 = new Psr17Factory();\n\$creator = new ServerRequestCreator(\$psr17, \$psr17, \$psr17, \$psr17);\n\$request = \$creator->fromGlobals();\n";

        file_put_contents($this->root . '/public/index.php', $old);
        self::assertSame(['public/index.php'], array_column(HttpTemplates::serviceIssues($this->root), 'file'), 'the control: it is a service issue');
        self::assertNull($this->nextBootFails(), 'a worker does not run public/index.php');

        file_put_contents($this->root . '/public/worker.php', $old);
        self::assertStringStartsWith('public/worker.php builds its request with ServerRequestCreator alone', (string) $this->nextBootFails());
    }

    /** One child per content, as before: a held worker asks at every request. */
    public function testTheSameContentIsAskedOnce(): void
    {
        $count = $this->root . '/var/asked';
        $this->pass('Pass');
        file_put_contents($this->root . '/config/http.php', '<?php file_put_contents(' . var_export($count, true) . ", 'x', FILE_APPEND); return ['middleware' => ['App\\Http\\Pass']];\n");
        $definition = KernelDefinition::before($this->root);
        self::assertNull($definition->nextBootFails());
        $first = \strlen((string) file_get_contents($count));
        self::assertGreaterThan(0, $first, 'it was asked');

        foreach (range(1, 5) as $_) {
            $definition->staleBecause();
            self::assertNull($definition->nextBootFails());
        }

        self::assertSame($first, \strlen((string) file_get_contents($count)));
    }

    /** A runtime that does not know the question boots and says nothing of it: that is not a reason to hold. */
    public function testAnAnswerWithoutTheQuestionIsTheBootAlone(): void
    {
        $script = $this->root . '/var/older.php';
        file_put_contents($script, '<?php echo "@@house-observe " . json_encode(["ok" => true]) . "\n";');

        self::assertNull(KernelDefinition::before($this->root)->nextBootFails(new BootProbe(script: $script)));
    }

    private function nextBootFails(): ?string
    {
        return KernelDefinition::before($this->root)->nextBootFails();
    }

    private function middleware(string ...$classes): void
    {
        file_put_contents($this->root . '/config/http.php', '<?php return ' . var_export(['middleware' => $classes], true) . ";\n");
    }

    /** A middleware that lets everything through; the file it is in. */
    private function pass(string $name): string
    {
        @mkdir($this->root . '/src/Http', 0o777, true);
        $file = $this->root . "/src/Http/{$name}.php";
        file_put_contents($file, "<?php\nnamespace App\\Http;\nfinal class {$name} implements \\Psr\\Http\\Server\\MiddlewareInterface\n{\n"
            . "    public function process(\\Psr\\Http\\Message\\ServerRequestInterface \$request, \\Psr\\Http\\Server\\RequestHandlerInterface \$handler): \\Psr\\Http\\Message\\ResponseInterface\n"
            . "    {\n        return \$handler->handle(\$request);\n    }\n}\n");

        return $file;
    }
}
