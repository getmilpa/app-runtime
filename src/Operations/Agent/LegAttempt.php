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

use Milpa\AiGateway\OutputTruncatedException;
use Milpa\AiGateway\RunEnd;
use Milpa\AiGateway\RunInterrupted;
use Milpa\AiGateway\RunTermination;
use Milpa\AppRuntime\Agent\FatalTermination;
use Milpa\AppRuntime\Agent\StepWatcher;
use Milpa\AppRuntime\Agent\TruncatedOutput;
use Milpa\AppRuntime\Support\Operations;

/**
 * The one attempt of a leg that reaches the model — and the record of how it ended, whichever way it left.
 */
final readonly class LegAttempt
{
    /** Hold the seams of the leg, the app, and the provider whose refusals it explains. */
    public function __construct(private AgentHost $host, private HouseAccess $house, private ProviderAccess $provider)
    {
    }

    /**
     * Ask the model, and leave its answer on the leg.
     *
     * @return array<string, mixed>|null the result of an attempt that did not end in an answer, or null when it did
     */
    public function run(Leg $leg, SeatedTools $tools): ?array
    {
        // THE WATCHER LOOKS AT THE KEYBOARD BETWEEN STEPS, when the app registered one.
        $watcher = $this->house->container->has(StepWatcher::class) ? $this->house->container->get(StepWatcher::class) : null;
        $watcher = $watcher instanceof StepWatcher ? $watcher : null;
        $store = $leg->store;
        $session = $leg->session;

        $this->host->terminate(null);
        // A LEG THAT DIES STILL SAYS SO (greenhouse decisions/0509 §6): a fatal error never reaches the `finally` below, so
        // a shutdown function records the termination while this run is armed.
        if ($store !== null) {
            FatalTermination::arm(static function (array $termination) use ($store, $session): void {
                $store->recordRunTermination($session, $termination);
            });
        }
        $readOnly = $this->host->scope()->readOnly;
        try {
            $this->enter($leg);
            $judgments = AnswerJudgments::owedBy($store, $session, $this->host->reportTask() !== null);
            $leg->answer = $this->host->ask(new TurnRequest(
                $leg->prompt,
                $leg->steps,
                $tools->registry,
                $leg->credential,
                static function () use ($leg, $watcher): void {
                    ++$leg->taken;
                    $watcher?->paso($leg->taken);
                },
                $leg->history,
                $leg->gate,
                $leg->table,
                $leg->sessionGate,
                $this->host->planBoard($session, $store),
            ));
            if (\in_array($this->host->termination()?->reason, [null, RunEnd::FinalAnswer], true)) {
                $judgments->require($leg->answer, $this->host->observedTermination()['answerVerdict'] ?? null);
            }

            return null;
        } catch (RunInterrupted) {
            return $this->interrupted($leg, $tools);
        } catch (OutputTruncatedException $e) {
            return TruncatedOutput::report($e, $this->host->observedTermination(), $store !== null ? $session : null);
        } catch (\Throwable $e) {
            // The provider's own sentence: an invalid key, a model that does not exist, the network. Whoever reads it needs
            // that one, not a rewording.
            $hint = $this->provider->keyHint($e);

            return ['ok' => false, 'error' => $e->getMessage(), 'termination' => $this->host->observedTermination()]
                + ($hint === null ? [] : ['hint' => $hint]);
        } finally {
            $this->host->enter($this->host->scope()->readingOnly($readOnly));
            ($tools->giveBack)();
            FatalTermination::disarm();
            // THE STORE WRITES IT, because it is the one writer that always reaches the session's log (greenhouse
            // decisions/0466): a host that registers a store without exposing its log used to lose this fact.
            $store?->recordRunTermination($session, $this->host->observedTermination());
        }
    }

    /**
     * Put what THIS session consented to where the run reads it.
     *
     * The declared catalogue travels with the decisions (greenhouse decisions/0184): a confirmed intent derives a grant only
     * under its operation's DECLARED ceiling. The session is folded again: a `--mode` on this run was appended after the
     * first load, and the prompt must speak for the mode the gate judges by (decisions/0202).
     */
    private function enter(Leg $leg): void
    {
        $kernel = $this->house->kernel();
        $session = $leg->session !== '' ? $leg->session : null;
        $this->host->enter($this->host->scope()
            ->governedBy($session, $leg->decisions, $kernel === null ? [] : Operations::all($kernel, $kernel->root()))
            ->readingOnly($leg->classifier === 'reads')
            ->speakingFor($session, $leg->declaredWindow, $leg->store?->load($leg->session)));
    }

    /**
     * INTERRUPTING IS NOT FAILING. The work done so far is in the stream, so the session stays alive and can be taken up
     * again: calling it an error would suggest something to fix, and what there is is a person's decision.
     *
     * THE EXCEPTION IS THE PROOF (greenhouse decisions/0466): an orchestrator that does not report its own end left the fact
     * as `unknown`, while the interruption was never in doubt.
     *
     * @return array<string, mixed>
     */
    private function interrupted(Leg $leg, SeatedTools $tools): array
    {
        if ($this->host->termination()?->reason !== RunEnd::Interrupted) {
            $this->host->terminate(new RunTermination(RunEnd::Interrupted, null));
        }

        return [
            'ok' => true,
            'answer' => 'The run was interrupted.',
            'interrupted' => true,
            'termination' => $this->host->observedTermination(),
            'steps' => $leg->taken,
            'tools' => \count($tools->registry->getToolDefinitions()),
            // A session nobody wrote is not named (greenhouse evidence/0091): it would teach its reader a false fact.
            'session' => $leg->store !== null ? $leg->session : null,
            'hint' => 'tell it what changed and ask it to continue',
        ];
    }
}
