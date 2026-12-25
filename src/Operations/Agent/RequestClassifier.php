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
use Milpa\AppRuntime\Support\StderrLogger;

/**
 * Whether a request is answered by looking, or asks for something to change.
 *
 * One judgment at the start, over the request — not one per call. Cheaper, and earlier: instead of refusing N times,
 * it does not offer. Every outcome keeps its NAME: a network hiccup that read as «changes» was indistinguishable from
 * the real verdict, and a measurement almost concluded over an infrastructure failure (Q-P19-J).
 */
final readonly class RequestClassifier
{
    /** @param \Closure(): ?LlmService $judge the model that runs the agent, asked for only when it must judge */
    public function __construct(private LegSettings $settings, private \Closure $judge)
    {
    }

    /**
     * `off` (the app asked for no conditional catalogue), `no-judge` (no credential), `reads`, `changes`, `no-verdict`
     * (it answered without the word, or with both) or `unreachable`. Only `reads` trims the catalogue: trimming because
     * nobody could be asked would be censoring blindly.
     */
    public function classify(string $request): string
    {
        if (!$this->settings->classifiesTheRequest()) {
            return 'off';
        }
        $judge = ($this->judge)();
        if ($judge === null) {
            return 'no-judge';
        }

        try {
            $answer = $judge->generateResponse(self::question($request), maxTokens: 20);
        } catch (\Throwable $e) {
            // A failure is SAID: a classifier that is down and silent looks exactly like one that answered CHANGES.
            (new StderrLogger())->warning('el clasificador no pudo opinar; el catálogo va completo', [
                'error' => $e->getMessage(),
            ]);

            return 'unreachable';
        }

        $text = \is_string($answer['content'] ?? null) ? $answer['content'] : '';
        $reads = preg_match('/\bREADS\b/i', $text) === 1;
        $changes = preg_match('/\bCHANGES\b/i', $text) === 1;

        return match (true) {
            $reads && !$changes => 'reads',
            $changes && !$reads => 'changes',
            default => 'no-verdict',
        };
    }

    /**
     * The question asks for the INTENT, not the mechanics: asked whether carrying it out changes anything, it answered
     * CHANGES to «what stops working if I disable X?», because the request names an action, however hypothetical.
     */
    private static function question(string $request): string
    {
        return <<<TXT
            Read this request and decide ONE thing.

            «{$request}»

            Does the person want the state of the system to be DIFFERENT after this, or do they want to
            KNOW something?

            - They want to know something  → answer READS
            - They want the system changed → answer CHANGES

            A hypothetical («what would happen if…») is a request to KNOW. Your whole answer is one word.
            TXT;
    }
}
