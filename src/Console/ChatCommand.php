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

namespace Milpa\AppRuntime\Console;

use Milpa\AppRuntime\Agent\StepWatcher;
use Milpa\AppRuntime\Agent\SurfaceComposition;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\AppRuntime\Support\KernelDefinition;
use Milpa\AppRuntime\Tui\AgentScreen;
use Milpa\Container\DIContainer;

/**
 * `coa chat`: the agent, in a session that outlives the process.
 *
 * THE CHAT OUTLIVES WHAT DEFINES IT (greenhouse decisions/0519): a person keeps one open for an afternoon, and the
 * kernel it booted offered the agent the same tools and the same model all along. On a terminal the process the person
 * sees holds no kernel; a child does, and when it goes stale a clean one opens on the SAME session, with what the
 * person was typing.
 */
final readonly class ChatCommand
{
    /**
     * Hold the house, the screen's host, the sessions a person picks from and how the chat runs an operation.
     *
     * @param \Closure(): ?string                                                                    $last    the last session touched
     * @param \Closure(): list<array{id: string, goal: string, turns: int, state: string, seq: int}> $choices the sessions `/sessions` shows
     * @param \Closure(string, array<string, mixed>): ?array<string, mixed>                          $run     an operation by its name, through the chat's door
     */
    public function __construct(
        private ConsoleHouse $house,
        private ScreenHost $host,
        private \Closure $last,
        private \Closure $choices,
        private \Closure $run,
    ) {
    }

    /**
     * Open the chat: supervised when a person is at the terminal, on this process's own kernel when it is the child.
     *
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $child = \in_array('--child', $argv, true);
        if (!$child && $this->host->interactive()) {
            $asked = \array_slice($argv, 2);

            return $this->host->supervise('chat', static function (?string $handed) use ($asked): array {
                $session = ChatHandoff::decode($handed)?->session;

                return ['chat', ...($session !== null ? [$session] : $asked)];
            }, held: ChatHandoff::lostOnClose(...));
        }

        $definition = $child ? KernelDefinition::before($this->house->root) : null;
        $handed = $definition !== null ? ChatHandoff::decode(KernelSupervisor::handedOver()) : null;
        $asked = \is_string($argv[2] ?? null) ? trim($argv[2]) : '';
        $conversation = new ChatConversation($this->house, ChatSessions::opened($asked, $this->last), $this->run);

        // THE WATCHER IS REGISTERED BEFORE THE CHAT OPENS, and only here: it is what lets the person say «stop» in the
        // middle of a turn. It goes in the container because the screen has no handle on the operation. Only in `chat`:
        // a run of `coa agent` from a script has nobody watching, and a watcher reading its STDIN would eat the pipe.
        $size = $this->host->size();
        $container = $this->house->container();
        $container->registerService(StepWatcher::class, new StepWatcher());
        $chat = $this->screen($conversation, $size, $definition !== null, $handed, !ChatSessions::continues($asked) && $handed === null);

        // THE SCREEN REGISTERS AS A SURFACE, which is how it receives what the agent does while it does it: the store is
        // built with `BroadcastingEventStore` as soon as a `SurfaceBroadcaster` is in the container. AND IT NEVER
        // REGISTERS ALONE: the screen and whatever transport the app declared are audiences of the same fact, so
        // {@see SurfaceComposition} fans them out (greenhouse evidence/0294). It goes BEFORE running: the store is built
        // on the first question, and a broadcaster registered later would be late to its own session.
        if ($container instanceof DIContainer) {
            SurfaceComposition::compose($container, $chat);
        }
        $definition?->takeInIncluded();

        return $this->host->show($chat, $definition, static fn (): string => (new ChatHandoff(
            $conversation->session,
            $chat->borrador(),
            $chat->retenida(),
            $chat->contraofertaRetenida(),
        ))->encode());
    }

    /** @param array{0: int, 1: int} $size */
    private function screen(ChatConversation $conversation, array $size, bool $supervised, ?ChatHandoff $handed, bool $new): AgentScreen
    {
        return new AgentScreen(
            $conversation->ask(...),
            $conversation->session(...),
            $conversation->answer(...),
            $size[0],
            $size[1],
            bienvenida: [
                // What one is working with, answered BEFORE anybody types, from the same sources the agent uses: the
                // governed configuration and the catalogue. A banner that read the environment alone told whoever had
                // configured their agent that they had configured nothing (greenhouse evidence/0165).
                'model' => AgentEndpoint::describe($this->house->config()),
                'tools' => \count($this->house->operations()),
                'session' => $conversation->session,
                'nueva' => $new,
            ],
            catalogo: $this->choices,
            continuar: $conversation->continue(...),
            preguntaDeHijo: $conversation->childQuestion(...),
            contestarHijo: $conversation->answerChild(...),
            contraofertar: $conversation->counter(...),
            apretar: $conversation->tighten(...),
            tablero: $conversation->board(...),
            vigente: $supervised ? $this->host->current(...) : null,
            borrador: $handed->draft ?? '',
            enviarAlAbrir: $handed->send ?? false,
            contraoferta: $handed->counter ?? false,
        );
    }
}
