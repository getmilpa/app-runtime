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

use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\ScreenDraftOperations;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\Auth\Actor;
use Milpa\Auth\ActorType;
use Milpa\Auth\AuthContext;
use Milpa\Auth\Http\AuthenticateMiddleware;
use Milpa\Container\DIContainer;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RequestHandler;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;

/**
 * A house on disk that knows words, asked the way it is asked in production: every call and every request boots a
 * kernel of its own, and a request goes through the router — so a screen that was stored and never mounted is a 404 here.
 */
trait AHouseThatKnowsWords
{
    private string $house = '';

    /** @var list<class-string<PluginInterface>> */
    private array $plugins = [LivePlugin::class];

    protected function setUp(): void
    {
        $this->house = sys_get_temp_dir() . '/milpa-words-' . bin2hex(random_bytes(6));
        mkdir($this->house . '/config', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->house, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->house);
    }

    private function boot(): Kernel
    {
        $container = new DIContainer();
        $kernel = Kernel::boot(['root' => $this->house, 'container' => $container, 'plugins' => $this->plugins, 'config' => ['live' => ['secret' => str_repeat('w', 32)]]]);
        $container->registerService(Kernel::class, $kernel);

        return $kernel;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function call(string $operation, array $input): array
    {
        $kernel = $this->boot();
        $offered = $kernel->container()->get(ScreenDraftOperations::class)->operations();
        foreach ($kernel->plugins() as $plugin) {
            array_push($offered, ...($plugin instanceof LivePlugin ? $plugin->operations() : []));
        }
        foreach ($offered as $candidate) {
            if ($candidate->name === $operation) {
                return ($candidate->handler)($input);
            }
        }
        self::fail("no operation {$operation}");
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function done(string $operation, array $input): array
    {
        $result = $this->call($operation, $input);
        self::assertTrue($result['ok'] ?? null, $operation . ': ' . json_encode($result));

        return $result;
    }

    /**
     * @param list<string>|null         $scopes null: nobody signed in
     * @param array<string, mixed>|null $body   null: a GET
     */
    private function get(string $path, ?array $scopes = null, ?array $body = null): ResponseInterface
    {
        parse_str((string) parse_url($path, \PHP_URL_QUERY), $query);
        $request = (new ServerRequest($body === null ? 'GET' : 'POST', 'http://localhost' . $path, [], $body === null ? '' : (string) json_encode($body)))
            ->withQueryParams($query)->withParsedBody($body);
        if ($scopes !== null) {
            $request = $request->withAttribute(AuthenticateMiddleware::ATTRIBUTE, AuthContext::authenticated(new Actor('someone', ActorType::User, $scopes)));
        }

        return (new RequestHandler($this->boot(), new Psr17Factory()))->handle($request);
    }

    /** @param list<string>|null $scopes */
    private function page(string $path, ?array $scopes = null): string
    {
        $response = $this->get($path, $scopes);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getBody());

        return (string) $response->getBody();
    }

    /** @return array<string, mixed> the declarations as they are on disk */
    private function stored(): array
    {
        $file = $this->house . '/' . ScreenStore::DEFAULT_PATH;

        return is_file($file) ? json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR) : [];
    }

    /** `pill`: one badge that says its label. */
    private function learnPill(string $tone = 'accent'): void
    {
        $this->done('component:define', ['name' => 'pill', 'summary' => 'A short state.', 'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'badge', 'props' => ['label' => '$label', 'tone' => $tone]]]);
    }

    /** `claim`: a stack, with a word inside it and a part only an auditor sees. */
    private function learnClaim(): void
    {
        $this->learnPill();
        $this->done('component:define', ['name' => 'claim', 'summary' => 'A claim and its state.',
            'inputs' => ['title' => ['type' => 'string'], 'open' => ['type' => 'boolean', 'default' => true]],
            'composition' => ['type' => 'stack', 'props' => ['children' => [
                ['type' => 'pill', 'props' => ['label' => '$title']],
                ['type' => 'badge', 'visibleWhen' => ['eq' => [['var' => 'open'], true]], 'props' => ['label' => 'Still open']],
                ['type' => 'badge', 'visibleWhen' => ['hasScope' => 'claims:audit'], 'props' => ['label' => 'Audit trail']],
            ]]]]);
    }

    /** `listing`: a table that leaves its data to the screen. */
    private function learnListing(): void
    {
        $this->done('component:define', ['name' => 'listing', 'summary' => 'A table with a caption.', 'inputs' => ['caption' => ['type' => 'string']],
            'composition' => ['type' => 'data-table', 'props' => ['caption' => '$caption']]]);
    }
}
