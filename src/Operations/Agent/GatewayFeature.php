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

use Milpa\Agent\ModelCallIntake;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\StructuredOutput;

/**
 * What an INSTALLED gateway and agent package may or may not be able to carry.
 *
 * Asked of the constructors and classes themselves: a version number answers what a manifest wanted, and only the code
 * answers what the vendor has. An app lives with whatever vendor its owner installed, and a named argument an older
 * constructor does not declare is a fatal on every turn, even when its value is null.
 */
enum GatewayFeature
{
    /** A MiniMax thinking profile, transmitted AND recorded. */
    case MiniMaxThinking;

    /** Ollama Cloud's explicit reasoning profile. */
    case OllamaReasoningEffort;

    /** A local chat template's explicit thinking switch. */
    case OpenAiThinking;

    /** An explicit output budget carried by the loop. */
    case OutputTokens;

    /** The same budget, recorded by the intake with the call it was sent with. */
    case OutputBudgetRecord;

    /** A typed judgment of the final answer, consumed by the loop. */
    case AnswerJudge;

    /** The declared context window, governed by the loop inside one leg. */
    case ContextTokens;

    /** A declared output format, transmitted AND durably observable. */
    case StructuredOutput;

    /** The model's output heard piece by piece. */
    case Streaming;

    /** Whether the packages in this vendor can carry it. */
    public function isInstalled(): bool
    {
        return match ($this) {
            self::MiniMaxThinking => self::clientHas('withMiniMaxThinking') && property_exists(ModelCallIntake::class, 'thinking'),
            self::OllamaReasoningEffort => self::clientHas('withOllamaReasoningEffort'),
            self::OpenAiThinking => self::clientHas('withOpenAiThinking'),
            self::OutputTokens => self::declares(AgentOrchestrator::class, 'outputTokens'),
            self::OutputBudgetRecord => property_exists(ModelCallIntake::class, 'outputBudget'),
            self::AnswerJudge => self::declares(AgentOrchestrator::class, 'answerJudge'),
            self::ContextTokens => self::declares(AgentOrchestrator::class, 'contextTokens'),
            self::StructuredOutput => class_exists(StructuredOutput::class)
                && self::clientHas('withStructuredOutput')
                && property_exists(ModelCallIntake::class, 'responseFormat'),
            self::Streaming => self::declares(LlmService::class, 'onStreamChunk'),
        };
    }

    private static function clientHas(string $method): bool
    {
        return (new \ReflectionClass(LlmService::class))->hasMethod($method);
    }

    /**
     * Whether a class's constructor declares a parameter of this name.
     *
     * @param class-string $class
     */
    private static function declares(string $class, string $parameter): bool
    {
        foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $declared) {
            if ($declared->getName() === $parameter) {
                return true;
            }
        }

        return false;
    }
}
