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

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\Agent\Compactor;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\OptionTable;
use Milpa\AiGateway\RunTermination;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Operations\Agent\AgentHost;
use Milpa\AppRuntime\Operations\Agent\AgentParts;
use Milpa\AppRuntime\Operations\Agent\GatewayFeature;
use Milpa\AppRuntime\Operations\Agent\HouseAccess;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\Agent\SeatDoor;
use Milpa\AppRuntime\Operations\Agent\SeatIdentity;
use Milpa\AppRuntime\Operations\Agent\SeatWiring;
use Milpa\AppRuntime\Operations\Agent\SystemPromptDraft;
use Milpa\AppRuntime\Operations\Agent\TurnMemo;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use Psr\Log\NullLogger;

/**
 * A house on disk with a real kernel, a real session log and a declared `agent.*` — for the collaborators of the agent
 * operation, each of which is handed a way into the app instead of the app.
 */
final class AgentHouse
{
    public readonly string $root;
    public readonly DIContainer $container;
    public readonly InMemoryEventStore $events;
    public readonly SessionStore $sessions;

    /** What the leg in progress carries, as the operation would hold it. */
    public LegScope $scope;

    /**
     * @param array<string, mixed>  $agent   the `agent.*` this house declares
     * @param list<class-string>    $plugins the plugins its kernel boots
     * @param array<string, string> $files   what it has on disk, by relative path
     * @param bool                  $kernel  whether it has one at all
     */
    public function __construct(array $agent = [], array $plugins = [AgentToolsPlugin::class], array $files = [], bool $kernel = true)
    {
        $this->root = sys_get_temp_dir() . '/milpa-agent-house-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o777, true);
        foreach ($files as $path => $content) {
            @mkdir(\dirname($this->root . '/' . $path), 0o777, true);
            file_put_contents($this->root . '/' . $path, $content);
        }
        $this->events = new InMemoryEventStore();
        $this->sessions = new SessionStore($this->events);
        $this->scope = new LegScope();
        $this->container = new DIContainer();
        $this->container->registerService(Config::class, new Config(['agent' => $agent]));
        if ($kernel) {
            $this->container->registerService(Kernel::class, Kernel::boot([
                'root' => $this->root,
                'container' => $this->container,
                'toolRegistry' => new ToolRegistry(new NullLogger()),
                'plugins' => $plugins,
            ]));
        }
    }

    /** The way in its collaborators are handed. */
    public function access(): HouseAccess
    {
        return new HouseAccess($this->container);
    }

    /**
     * What the operation lends them, with any seam replaced by name.
     *
     * @param array<string, \Closure> $seams
     */
    public function host(array $seams = []): AgentHost
    {
        $unasked = static fn (): never => throw new \LogicException('this seam was not expected to be asked');

        return new AgentHost(...[
            'sessions' => fn (): SessionStore => $this->sessions,
            'sessionStore' => fn (): SessionStore => $this->sessions,
            'events' => fn (): InMemoryEventStore => $this->events,
            'scope' => fn (): LegScope => $this->scope,
            'enter' => function (LegScope $scope): void {
                $this->scope = $scope;
            },
            'termination' => static fn (): ?RunTermination => null,
            'terminate' => static fn (): mixed => null,
            'reportTask' => static fn (): mixed => null,
            'trialRouter' => static fn (): mixed => null,
            'redactRoot' => fn (): string => $this->root,
            'redactedAnswer' => static fn (string $answer): string => $answer,
            'sterileLoopGuard' => static fn (): mixed => null,
            'standingObligation' => static fn (): array => [],
            'compactor' => static fn (): Compactor => new Compactor(),
            'planBoard' => static fn (): mixed => null,
            'judge' => static fn (): mixed => null,
            'admits' => static fn (GatewayFeature $feature): bool => true,
            'credential' => static fn (): mixed => null,
            'parked' => static fn (string $session, PendingQuestion $question): array => ['paused' => true],
            'ask' => $unasked,
            'intake' => static fn (): mixed => null,
            'pulse' => static fn (): mixed => null,
            'systemPrompt' => static fn (): SystemPromptDraft => new SystemPromptDraft('prompt', null),
            'orchestrator' => $unasked,
            ...$seams,
        ]);
    }

    /**
     * Its collaborators put together, with the seat wired the way the operation wires it.
     *
     * @param array<string, \Closure> $seams
     */
    public function parts(array $seams = [], ?TurnMemo $memo = null): AgentParts
    {
        /** @var AgentParts|null $parts the seat reaches it only once a leg runs, when it is already built */
        $parts = null;
        $built = static function () use (&$parts): AgentParts {
            return $parts ?? throw new \LogicException('its parts were asked for before they were put together');
        };
        $door = static fn (): never => throw new \LogicException('nothing here calls the model');
        $seat = new SeatWiring(
            gate: static fn (SessionStore $store, Kernel $kernel, Session $session, string $petition, array $runFirst): SessionToolGate => $built()->gates()->gate($store, $kernel, $session, $petition, $runFirst),
            tools: static fn (array $extra, bool $readOnly, bool $ownRegistry): ?ToolRegistry => $built()->table()->assemble($extra, $readOnly, $ownRegistry),
            door: $door,
            probe: static fn (): mixed => null,
            optionTable: static fn (?SessionStore $store, string $session, array $denied): ?OptionTable => $built()->optionTables()->of($store, $session, $denied),
            policy: SeatDoor::seatThePolicy(...),
        );

        return $parts = new AgentParts($this->access(), $memo ?? new TurnMemo(), $this->host($seams), $seat, SeatIdentity::at(...));
    }

    /** Take it off the disk. */
    public function demolish(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }
}
