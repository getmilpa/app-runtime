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

use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\RunTermination;
use Milpa\AppRuntime\Agent\RedactedLlmService;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\AppRuntime\Config\ProviderCredentials;
use Milpa\AppRuntime\Support\Capabilities;
use Psr\Log\NullLogger;

/**
 * Where the agent goes to ask, and with which key.
 *
 * A declared endpoint is sent its OWN key and only that (greenhouse decisions/0551, 0589): `OPENAI_API_KEY` and
 * `ANTHROPIC_API_KEY` belong to their providers, and handing one to whatever host an app named would send a provider's
 * secret to a third party.
 */
final readonly class ProviderAccess
{
    /** Hold the way to the app's configuration and root. */
    public function __construct(private HouseAccess $house)
    {
    }

    /** The endpoint this app declares — anything compatible with the OpenAI API — or null for a public provider. */
    public function baseUrl(): ?string
    {
        return AgentEndpoint::baseUrl($this->house->config());
    }

    /**
     * Extra headers for the endpoint: basic auth, when `MILPA_AGENT_BASIC_AUTH` carries it.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        $basic = ProviderCredentials::basicAuth();

        return $basic === null ? [] : ['Authorization' => 'Basic ' . base64_encode($basic)];
    }

    /**
     * The provider, the key and the model — or null when there is no one to ask.
     *
     * An endpoint of one's own wins: whoever pointed their agent at a local model does not want a forgotten key to send
     * it elsewhere, and be charged. Its last-resort model name is only for an endpoint that serves several or does not
     * answer (decisions/0542); a declared model wins, then the ONE model the endpoint serves.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function credential(): ?array
    {
        $config = $this->house->config();
        $declared = AgentEndpoint::model($config);
        if ($this->baseUrl() !== null) {
            return [
                'openai',
                ProviderCredentials::endpointKey($this->house->root())[0] ?? 'local',
                AgentEndpoint::requestedModel($config) ?? 'qwen3-coder:30b',
            ];
        }

        foreach (['anthropic' => 'claude-sonnet-4-6', 'openai' => 'gpt-4o'] as $provider => $model) {
            $key = ProviderCredentials::providerKey($provider);
            if ($key !== null) {
                return [$provider, $key, $declared ?? $model];
            }
        }

        return null;
    }

    /** The model that runs the agent, for whoever judges it — or null when there is no one to ask. */
    public function client(): ?LlmService
    {
        $credential = $this->credential();
        if ($credential === null || !class_exists(LlmService::class)) {
            return null;
        }
        [$provider, $key, $model] = $credential;

        return new RedactedLlmService(
            $this->house->root(),
            static fn (): array => [],
            $key,
            $model,
            $provider,
            new NullLogger(),
            baseUrl: $this->baseUrl(),
            extraHeaders: $this->headers(),
        );
    }

    /**
     * What to do when a DECLARED endpoint refused the key it was sent — or null for any other failure.
     *
     * Measured on a new house (evidence/1085): with only `OPENAI_API_KEY` exported the endpoint answered 401 and nothing
     * named the variable it wanted. The hint says which key went, names the one to set, and — when a provider's key IS
     * in the environment — that it was deliberately not sent. It never prints a value.
     */
    public function keyHint(\Throwable $failure): ?string
    {
        $base = $this->baseUrl();
        $cause = RunTermination::causeOf($failure);
        if ($base === null || $cause === null || $cause['kind'] !== 'provider_refused' || !\in_array($cause['status'], [401, 403], true)) {
            return null;
        }

        $own = ProviderCredentials::endpointKey($this->house->root());
        if ($own !== null) {
            $which = $own[1] === 'declared' ? 'the key this house declared (agent.apiKey)' : 'MILPA_AGENT_API_KEY';

            return "the endpoint {$base} refused {$which} ({$cause['status']}): check it is the key this endpoint expects";
        }

        $others = array_values(array_filter(
            ['OPENAI_API_KEY', 'ANTHROPIC_API_KEY'],
            static fn (string $v): bool => ProviderCredentials::providerKey(strtolower(substr($v, 0, -8))) !== null,
        ));
        $note = $others === []
            ? ''
            : '; ' . implode(' and ', $others) . ' ' . (\count($others) === 1 ? 'is' : 'are')
                . ' never sent to a declared endpoint — a provider key stays with its provider';

        return "the endpoint {$base} answered {$cause['status']}: it wants a key and this house sent none of its own "
            . "(none is declared and MILPA_AGENT_API_KEY is not set){$note}. Declare the endpoint's key with "
            . '`' . Capabilities::cli() . 'provider:declare --key=agent.apiKey --file=<a file outside this app> --sign`, '
            . 'or export MILPA_AGENT_API_KEY, and run it again';
    }
}
