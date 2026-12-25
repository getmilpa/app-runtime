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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AppRuntime\Agent\EffectClasses;
use Milpa\AppRuntime\Agent\FatalTermination;
use Milpa\AppRuntime\Agent\LaunchGrants;
use Milpa\AppRuntime\Agent\LegMemory;
use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SessionLine;
use Milpa\Command\InvocationContext;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * Who may run a leg, and whether what it asks can be served — decided before any session changes.
 *
 * Every refusal here leaves the log exactly as it was. The order is part of the contract: whoever may not continue a
 * session learns nothing about it, and a leg with no one to ask returns without reading its session.
 */
final readonly class LegEntry
{
    /** Hold the seams of the leg, and the readers its session and its flags are judged by. */
    public function __construct(
        private AgentHost $host,
        private HouseAccess $house,
        private SessionClosure $closure,
        private SessionTools $sessionTools,
        private TurnMemo $memo,
    ) {
    }

    /**
     * Admit the leg, or answer in its place.
     *
     * @param array<string, mixed> $input
     *
     * @return Leg|array<string, mixed> the leg to go on with, or the answer to hand back instead
     */
    public function admit(array $input, ?InvocationContext $caller, ?ToolContext $authority): Leg|array
    {
        // WHO CALLED THE TURN, kept for the tools it runs (greenhouse evidence/0561): over HTTP the actor is the passkey
        // the door verified, and every effect the agent materialises on this turn is theirs.
        $this->host->enter($this->host->scope()->calledBy($caller, $authority));
        // THE ONE QUESTION, where a leg is made (greenhouse decisions/0615): in a house that keeps a book of standing
        // grants and does not judge them, none is made for a key that is not a person.
        $kernel = $this->house->kernel();
        $closed = $authority === null || $kernel === null ? null : PluginAuthoringPolicy::closedTo($this->house->container, $kernel->root(), $authority);
        if ($closed !== null) {
            return ['ok' => false, 'error' => $closed];
        }
        // THE LEG'S MEMORY IS THE HOUSE'S, declared before the first read of its session (greenhouse decisions/0511).
        $memory = LegMemory::declare();
        if ($caller?->channel === 'web' && $authority === null) {
            return ['ok' => false, 'error' => 'The web invocation did not carry tool authority. Upgrade milpa/console; a web caller cannot inherit the local wildcard.'];
        }
        $prompt = \is_string($input['prompt'] ?? null) ? trim($input['prompt']) : '';
        if ($prompt === '') {
            return ['ok' => false, 'error' => 'missing `prompt`: what you want it to do'];
        }
        // A TURN THAT CONTINUES A SESSION DECIDES ON IT (greenhouse decisions/0497): judged first, before the provider is
        // even looked for.
        $outsider = $this->holdTheLine($input, $caller);
        if ($outsider !== null) {
            return $outsider;
        }
        $credential = $this->whomToAsk();
        if (!$credential instanceof ModelCredential) {
            return $credential;
        }

        // A SESSION THE HOUSE ALREADY VERIFIED DOES NOT PAY THE MODEL TO SAY SO AGAIN (greenhouse decisions/0529).
        return $this->closure->answerWithoutTheModel($input)
            ?? $this->prepare($input, $caller, $prompt, $memory, $credential);
    }

    /**
     * Judge everything the caller asked of the leg, and put it together.
     *
     * @param array<string, mixed>                                            $input
     * @param array{declared: string, before: string, effective: string}|null $memory
     *
     * @return Leg|array<string, mixed>
     */
    private function prepare(array $input, ?InvocationContext $caller, string $prompt, ?array $memory, ModelCredential $credential): Leg|array
    {
        // THE LEG'S SHARE OF THE WINDOW (greenhouse decisions/0538): the history it inherits is composed against a fifth of
        // its input limit, and an AUTO leg takes its steps from it. Null when no window is known.
        $window = LegWindow::of($this->house->config());

        // LAUNCH GRANTS (greenhouse evidence/0442) are parsed before anything mutates and refused whole on the first
        // malformed entry: accepting the good half in silence would leave its author believing the whole brief landed.
        $grants = LaunchGrants::parse($input['grant'] ?? null);
        if (\is_string($grants)) {
            return ['ok' => false, 'error' => $grants, 'hint' => 'write grant entries as `op` or `op:key=value[;key2=value2]`, comma-separated'];
        }

        $store = $this->host->sessions();
        $refused = $this->unservable($input, $store);
        if ($refused !== null) {
            return $refused;
        }

        // WITHOUT A SESSION THE FIRST TURN COULD NOT PLAN: `plan` and `todo` are bound to a session, so one is named here
        // (greenhouse evidence/0172). Every run leaves a session behind, which is what makes it inspectable.
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        if ($session === '' && $store !== null) {
            $session = 'run-' . date('md-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        }

        try {
            $declared = LegDeclarations::judge($input, $session, $store, $this->host, $this->house, $credential);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        return new Leg($input, $caller, $prompt, $memory, $credential, $window, LegWindow::steps($input['steps'] ?? null, null, $window), $grants, $store, $session, $declared);
    }

    /**
     * What the caller asked for and this app cannot honour, said before anything starts — or null.
     *
     * A withdrawal, a grant or a delivery with nowhere to be recorded is refused rather than ignored: whoever typed it
     * would walk away believing it holds. That is why nothing after this asks again whether there is a session for one.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>|null
     */
    private function unservable(array $input, ?SessionStore $store): ?array
    {
        if ($store === null && array_intersect(['diagnostic', 'delivery', 'expectation', 'deliveryCandidate', 'deny', 'denyEffects', 'grant'], array_keys($input)) !== []) {
            return ['ok' => false, 'error' => 'Delivery, withdrawals and launch grants require a session store.'];
        }
        $unknown = EffectClasses::unknownIn($input['denyEffects'] ?? null);
        if ($unknown !== []) {
            return ['ok' => false, 'error' => EffectClasses::refusal($unknown), 'hint' => 'name the tools with --deny instead, or use one of the classes above'];
        }

        // A TOOL NAMED BY THE OPERATOR IS RESOLVED BEFORE ANYTHING STARTS (greenhouse decisions/0550). Only an OBLIGATION
        // naming a tool the session is not offered is refused: nobody could meet it. A WITHDRAWAL is not (decisions/0553):
        // a capability can be enabled mid-session, and the withdrawal has to hold the moment its tool appears.
        $this->memo->offered = $this->sessionTools->offered($store);

        return $this->memo->offered?->refusal('first', $input['first'] ?? null);
    }

    /**
     * The provider, the key and the model — or what is missing to have them.
     *
     * @return ModelCredential|array{ok: false, error: string, hint: string}
     */
    private function whomToAsk(): ModelCredential|array
    {
        if (!class_exists(AgentOrchestrator::class) || !class_exists(ToolRegistry::class)) {
            return [
                'ok' => false,
                'error' => 'esta app no tiene la superficie de agente instalada',
                'hint' => 'composer require milpa/ai-gateway milpa/tool-runtime',
            ];
        }

        return $this->host->credential() ?? [
            'ok' => false,
            'error' => 'no API key is configured, so there is no one to ask',
            'hint' => 'export ANTHROPIC_API_KEY or OPENAI_API_KEY for a public provider, or MILPA_AGENT_BASE_URL '
                . '(and MILPA_AGENT_API_KEY if it asks for a key) for an endpoint of your own; then run it again',
        ];
    }

    /**
     * The line's refusal for a turn that continues someone else's session, or null (greenhouse decisions/0497) — and,
     * once the line passes, the leg ARMED to record its own death (decisions/0517).
     *
     * The check reads the session's OPENING event only: a session too big to fold once died right here, before anything
     * was armed (evidence/1045 §3). Arming before the check would let a caller the line refuses write a termination into
     * someone else's session.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: false, error: string, hint: string}|null
     */
    private function holdTheLine(array $input, ?InvocationContext $caller): ?array
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        $store = $session !== '' ? $this->host->sessions() : null;
        if ($store === null || $store->opening($session) === null) {
            return null;
        }
        $refusal = SessionLine::refusal($store, $session, $caller, 'run', $this->house->kernel()?->root());
        if ($refusal !== null) {
            return $refusal;
        }
        FatalTermination::arm(static function (array $termination) use ($store, $session): void {
            $store->recordRunTermination($session, $termination);
        });

        return null;
    }
}
