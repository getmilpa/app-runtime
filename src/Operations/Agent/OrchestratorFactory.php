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

use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\DiagnosticContract;
use Milpa\AppRuntime\Agent\ReportTaskContract;
use Milpa\AppRuntime\Agent\SessionDiagnosticJudge;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionReportTaskJudge;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Psr\Log\NullLogger;

/**
 * The one construction of a leg's orchestrator — the shape ladder, named.
 *
 * Several shapes and not one array: an argument an OLDER installed gateway does not declare breaks every turn, so each
 * newer parameter rides only when its presence is proven. And what an app declared EXPLICITLY — a thinking profile, an
 * output budget — is transmitted and recorded or refused by name, never silently ignored.
 */
final readonly class OrchestratorFactory
{
    /** Hold the way to the app's configuration, and the seams that say what its gateway can carry. */
    public function __construct(private HouseAccess $house, private AgentHost $host)
    {
    }

    /**
     * Build it for one run.
     *
     * The declared context window travels so the gateway can bound each request WITHIN a leg: the window budget governs
     * between legs, and nothing governed the sum inside one — a prompt climbed from 21,917 to 31,536 of 32,768. None
     * declared resolves to 0, unbounded. One precedence, one owner: {@see AgentEndpoint::contextTokens()}.
     */
    public function build(LlmService $client, GatedToolCalls $calls, int $steps, ?PlanBoard $board, bool $lazyTools, ?SessionProgressProbe $probe): AgentOrchestrator
    {
        $context = AgentEndpoint::contextTokens($this->house->config()) ?? 0;
        $client = $this->thinking($client);
        $output = $this->outputTokens($context);
        [$client, $judge] = $this->judged($client);

        // Only the positional prefix the installed gateway supports. A judge or an explicit output budget requires the
        // context slot even without a measured window.
        $options = match (true) {
            $judge !== null, $output !== null, $context > 0 && $this->host->admits(GatewayFeature::ContextTokens) => [
                null, $board, $lazyTools, $probe, $context,
                ...($judge !== null ? ['answerJudge' => $judge] : []),
                ...($output !== null ? ['outputTokens' => $output] : []),
            ],
            $probe !== null => [null, $board, $lazyTools, $probe],
            $lazyTools => [null, $board, true],
            $board !== null => [null, $board],
            default => [],
        };

        return new AgentOrchestrator($client, $calls, $steps, new NullLogger(), ...$options);
    }

    /** The client, carrying whichever generation profile this app declared. */
    private function thinking(LlmService $client): LlmService
    {
        $config = $this->house->config();
        $miniMax = AgentEndpoint::miniMaxThinking($config);
        if ($miniMax !== null) {
            $this->require(GatewayFeature::MiniMaxThinking, 'Explicit MiniMax thinking requires a profile-aware gateway and agent intake.');
            $client = $client->withMiniMaxThinking($miniMax);
        }
        $effort = AgentEndpoint::ollamaReasoningEffort($config);
        if ($effort !== null) {
            $this->require(GatewayFeature::OllamaReasoningEffort, 'Explicit Ollama reasoning effort requires a profile-aware gateway.');
            $client = $client->withOllamaReasoningEffort($effort);
        }
        $openAi = AgentEndpoint::openAiThinking($config);
        if ($openAi !== null) {
            $this->require(GatewayFeature::OpenAiThinking, 'Explicit OpenAI chat-template thinking requires a compatible gateway.');
            $client = $client->withOpenAiThinking($openAi);
        }

        return $client;
    }

    /**
     * The output budget: the declared one, or — where it can be carried and recorded — the one the house derives from
     * the window it governs by (greenhouse decisions/0514). Elsewhere the gateway keeps its default.
     */
    private function outputTokens(int $context): ?int
    {
        $config = $this->house->config();
        $declared = AgentEndpoint::outputTokens($config);
        $carried = ($declared !== null || $context > 0)
            && $this->host->admits(GatewayFeature::OutputTokens) && $this->host->admits(GatewayFeature::OutputBudgetRecord);
        if ($declared !== null && !$carried) {
            throw new \RuntimeException('Explicit output requires an output-budget-aware gateway and agent intake.');
        }

        return $declared ?? ($carried ? AgentEndpoint::derivedOutputTokens($config) : null);
    }

    /**
     * The client and the native judge of its final answer: for the report task a trusted host is running, or for the
     * diagnostic this session declared. Neither declared, no judge.
     *
     * @return array{0: LlmService, 1: SessionReportTaskJudge|SessionDiagnosticJudge|null}
     */
    private function judged(LlmService $client): array
    {
        if ($this->host->reportTask() !== null) {
            return [$client, $this->reportTaskJudge()];
        }
        $session = $this->host->scope()->promptSession?->id;
        if ($session === null || ($store = $this->host->sessions()) === null) {
            return [$client, null];
        }
        $diagnostic = DiagnosticContract::read($store->stream($session), $session);
        if ($diagnostic === null) {
            return [$client, null];
        }
        $events = $this->host->events();
        if ($events === null || !$this->host->admits(GatewayFeature::AnswerJudge)) {
            throw new \RuntimeException('The diagnostic answer judge is unavailable.');
        }
        $format = DiagnosticContract::outputFormat($diagnostic['criterion']);

        return [$format === null ? $client : $client->withStructuredOutput($format), new SessionDiagnosticJudge($events, $session)];
    }

    /** The judge of a report task, only when the session's own record declares exactly that task. */
    private function reportTaskJudge(): SessionReportTaskJudge
    {
        $task = $this->host->reportTask();
        $store = $this->host->sessions();
        $events = $this->host->events();
        if ($task === null || $store === null || $events === null || $this->host->scope()->promptSession?->id !== $task->session) {
            throw new \RuntimeException('report_task_factory_binding');
        }
        $rows = $store->stream($task->session);
        $declared = ReportTaskContract::read($rows, $task->session);
        if ($rows === [] || $declared === null || $declared['task'] !== $task->toArray()) {
            throw new \RuntimeException('report_task_factory_declaration');
        }

        return new SessionReportTaskJudge($events, $task->session, $rows[array_key_last($rows)]->seq);
    }

    /** Refuse by name what the app declared and its gateway cannot carry. */
    private function require(GatewayFeature $feature, string $otherwise): void
    {
        if (!$this->host->admits($feature)) {
            throw new \RuntimeException($otherwise);
        }
    }
}
