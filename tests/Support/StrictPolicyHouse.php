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

use App\ReadingSession\ReadingSessionPlugin;
use App\ReadingSession\ReadingSessionRenderer;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionStore as AgentSessions;
use Milpa\AppRuntime\Identity\EnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityEnrolled;
use Milpa\AppRuntime\Web\BoardPlugin;
use Milpa\AppRuntime\Web\LivePageProvider;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\PasskeyGateMiddleware;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Auth\Actor;
use Milpa\Auth\ActorType;
use Milpa\Auth\AuthContext;
use Milpa\Auth\Http\AuthenticateMiddleware;
use Milpa\Command\Operation;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Container\DIContainer;
use Milpa\EventStore\FileEventStore;
use Milpa\Http\HttpMethod;
use Milpa\Live\Theme\SafeThemeMorph;
use Milpa\Runtime\Config;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A house with every page this package serves, answered as the router answers: by the routes its plugins declare, through
 * the controllers they registered. PHPUnit asks it in process; `tests/browser/house.php` puts it behind a server.
 *
 * Its state is files under `$root`, so two requests of two processes see one house.
 */
final class StrictPolicyHouse
{
    public readonly DIContainer $container;

    /** @var list<RouteProviderInterface> */
    private array $plugins = [];

    public function __construct(string $root, string $origin = 'http://localhost:8000')
    {
        if (!is_dir($root . '/config')) {
            mkdir($root . '/config', 0o775, true);
        }
        $this->container = new DIContainer();
        $this->container->registerService(Config::class, new Config([
            'live' => ['secret' => str_repeat('k', 32)],
            'passkey' => ['rpId' => 'localhost', 'origins' => [$origin]],
        ]));
        $this->container->registerService(LivePageProvider::class, new class () implements LivePageProvider {
            public function propsFor(string $component, ServerRequestInterface $request): ?array
            {
                return match ($component) {
                    'stack' => StrictPolicyHouse::tree(),
                    'reading-session' => ['title' => 'Before lunch', 'locale' => 'en'],
                    default => null,
                };
            }
        });
        $kernel = (new \ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        foreach (['root' => $root, 'commands' => []] as $name => $value) {
            (new \ReflectionProperty(Kernel::class, $name))->setValue($kernel, $value);
        }
        $this->container->registerService(Kernel::class, $kernel);
        $theme = ThemeStore::forRoot($root);
        if (!$theme->isCustomized()) {
            $theme->save(SafeThemeMorph::fromArray(['mode' => 'light', 'palette' => ['accentHue' => 150, 'accentChroma' => 'vivid']]));
        }
        $sessions = new AgentSessions(new FileEventStore($root . '/agent'));
        $this->container->registerService(AgentSessions::class, $sessions);
        if (!is_file($root . '/started')) {
            touch($root . '/started');
            $sessions->start('s1', 'build the blog');
            $sessions->recordTurn('s1', 'user', 'look around');
            $sessions->recordToolCall('s1', 'plugins_list', [], 'ok');
            $sessions->ask('s1', new PendingQuestion('perm:make', 'May I run make?', ['yes', 'no'], reason: 'permission'));
        }
        $this->container->registerService(OperationHttpPolicy::class, new class () implements OperationHttpPolicy {
            public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
            {
                return null;
            }
        });
        foreach ([new LivePlugin($this->container), new BoardPlugin($this->container), new PasskeyPlugin($this->container)] as $plugin) {
            $plugin->boot();
            $this->plugins[] = $plugin;
        }
        self::sample($root);
        (new ReadingSessionPlugin($this->container))->boot();
    }

    /** The screen the `milpa-ui-composition` skill teaches, as its reader is told to assemble it. */
    private static function sample(string $root): void
    {
        $skill = \dirname(__DIR__, 2) . '/resources/skills/milpa-ui-composition';
        if (class_exists(ReadingSessionRenderer::class, false)) {
            return;
        }
        if (preg_match('/^```php\n(.*?)^```$/ms', (string) file_get_contents($skill . '/SKILL.md'), $renderer) !== 1) {
            throw new \LogicException('the skill carries no renderer');
        }
        file_put_contents($root . '/ReadingSessionRenderer.' . getmypid() . '.php', $renderer[1]);
        require $root . '/ReadingSessionRenderer.' . getmypid() . '.php';
        require $skill . '/references/reading-session/ReadingSession.php';
        require $skill . '/references/reading-session/ReadingSessionPlugin.php';
    }

    /** @return array<string, mixed> a screen with a component that brings its own stylesheet and one that takes actions */
    public static function tree(): array
    {
        return ['children' => [
            ['type' => 'brand-mark', 'props' => ['state' => 'sown', 'label' => 'Milpa']],
            ['type' => 'progress', 'props' => ['value' => 42, 'label' => 'Harvest']],
            ['type' => 'data-table', 'props' => ['columns' => [['key' => 'n', 'label' => 'Name', 'sortable' => true]], 'rows' => [['id' => 'a', 'n' => 'Zea'], ['id' => 'b', 'n' => 'Acme']]]],
        ]];
    }

    /** The router's answer, or a 404 that says no plugin declares a route for it. */
    public function answer(ServerRequestInterface $request): ResponseInterface
    {
        parse_str($request->getUri()->getQuery(), $query);
        $request = $request->withQueryParams($query)->withAttribute(
            AuthenticateMiddleware::ATTRIBUTE,
            AuthContext::authenticated(new Actor('rod', ActorType::Service, ['milpa:component:screen-review:*', 'milpa:component:stack:*', 'milpa:component:reading-session:*', 'milpa:component:data-table:*'])),
        );
        foreach ($this->plugins as $plugin) {
            foreach ($plugin->routes() as $route) {
                $pattern = '#^' . preg_replace('/\\\\\{\w+\\\\\}/', '[^/]+', preg_quote($route->path, '#')) . '$#';
                if ($route->handler !== null && \in_array(HttpMethod::from($request->getMethod()), $route->methods, true) && preg_match($pattern, $request->getUri()->getPath()) === 1) {
                    return $this->container->get($route->handler->controller)->{$route->handler->method}($request);
                }
            }
        }

        return new Response(404, [], 'no route answers ' . $request->getUri()->getPath());
    }

    /** What the panel's door answers to `$request`, with nothing behind it but a page that says it opened. */
    public function door(ServerRequestInterface $request): ResponseInterface
    {
        return $this->container->get(PasskeyGateMiddleware::class)->process($request, new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><title>open</title><p id="open">the door opened</p>');
            }
        });
    }

    /** @param list<string> $scopes */
    public function enroll(string $credentialId, array $scopes): void
    {
        $this->container->get(EnrollmentStore::class)->record(new IdentityEnrolled($credentialId, $scopes, 'key:TEST'));
    }
}
