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

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionStore;
use Milpa\Agent\EffectObservation;
use Milpa\AppRuntime\Standing\NotAbsorbed;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ToolRuntime\ToolResult;

/**
 * The executor half of the trial contract: it asks the SAME {@see TrialRouter} the gate asked, and
 * for a call with a plan it runs the operation in the sandbox instead of on the host (greenhouse
 * decisions/0069 §11). Everything else it forwards to the registry it wraps — so a call without a
 * plan reaches its registered tool exactly as before, and the host tree never changes for a trial.
 *
 * ── WHY A DECORATOR AND NOT A SUBCLASS OF THE REAL REGISTRY ──────────────────────────────────────
 *
 * `ToolRegistry` is not `final`, so this can wrap the app's registry without touching ai-gateway
 * (0069). It extends `ToolRegistry` only to satisfy the type the gateway expects; its own tool
 * store stays empty, and every lookup is answered from the wrapped one. The forwarding is total on
 * purpose — a decorator that forgot a method would answer that one from an empty registry, which is
 * a silent lie the test `testTheDecoratorForwardsEveryPublicMethodOfTheRegistry` refuses.
 */
final class TrialAwareRegistry extends ForwardingToolRegistry
{
    /** A staged multipart part whose native trial result still needs its explicit promotion. */
    private ?string $pendingMultipartPromotion = null;

    /** What runs a work call confined in the house, when this house does ({@see runsWorkInTheHouse()}). */
    private ?ConfinedWork $confinedWork = null;

    /** @var array<string, array<string, mixed>> what the house saw of the work calls it just ran, until the receipt asks ({@see landedWork()}) */
    private array $landed = [];

    /**
     * Say that work in the domain runs in the house, and hand over what runs it (greenhouse decisions/0588).
     *
     * A work call — its operation declares `subject: data`, `externality: none`, and a state the house can name —
     * is no longer rehearsed in a copy that was born without that state. It runs once, against the house,
     * confined to its state, after the same gates as any call.
     */
    public function runsWorkInTheHouse(HouseWork $work, ConfinedWork $confined): void
    {
        $this->router->runsWorkInTheHouse($work);
        $this->confinedWork = $confined;
    }

    /**
     * What THIS registry saw of the work call it just ran — where it ran, and what its state was and is — or null.
     * Asked once: the answer is spent (greenhouse decisions/0588, rule 5).
     *
     * The receipt of an execution is written by another hand, after the call. What a tool answers is data, so that
     * hand does not read the receipt's facts out of a result: it asks here, where the call was run and its state
     * digested.
     *
     * @param array<string, mixed> $args
     *
     * @return array{environment: string, confined: bool, state: list<array{path: string, before: ?string, after: ?string}>, changed: bool, pre_image: ?string}|null
     */
    public function landedWork(string $tool, array $args): ?array
    {
        $key = $tool . '#' . EffectObservation::argumentsDigest($args);
        $landed = $this->landed[$key] ?? null;
        unset($this->landed[$key]);

        /** @var array{environment: string, confined: bool, state: list<array{path: string, before: ?string, after: ?string}>, changed: bool, pre_image: ?string}|null */
        return $landed;
    }

    /**
     * Run one work call in the house and answer with the handler's output and the house's account of its state.
     *
     * @param array<string, mixed> $args
     */
    private function workInTheHouse(string $name, WorkPlan $plan, array $args, Operation $operation, ?ToolContext $ctx): ToolResult
    {
        $confined = $this->confinedWork;
        if ($confined === null) {
            return ToolResult::error("«{$plan->operation}» is work in the domain and this house has nothing to run it confined with; nothing ran");
        }
        $ran = false;
        try {
            $outcome = $this->acrossTheJudge($ctx, $operation, $args, static function () use ($confined, $plan, $args, &$ran): WorkOutcome {
                $outcome = $confined->run($plan, $args);
                $ran = true;

                return $outcome;
            }, static fn (WorkOutcome $outcome): mixed => $outcome->run->output);
        } catch (\RuntimeException $refused) {
            // The judge's refusal and the house's own are both «nothing ran». What the judge could not write down
            // AFTER the act is not: the act ran, and the sentence must not say otherwise.
            return ToolResult::error($refused->getMessage() . ($ran ? '' : ' Nothing ran.'));
        }
        $this->landed[$name . '#' . EffectObservation::argumentsDigest($args)] = [
            'environment' => 'house',
            'confined' => true,
            'state' => $outcome->state,
            'changed' => $outcome->changed,
            'pre_image' => $outcome->preImage,
        ];
        $house = ['ran_in_house' => true, 'changed' => $outcome->changed, 'state' => $outcome->state, 'pre_image' => $outcome->preImage];
        $meta = ['work' => ['exit' => $outcome->run->exit, 'bounds' => $outcome->run->bounds, 'state' => $outcome->state, 'pre_image' => $outcome->preImage]];
        if (! $outcome->run->ok()) {
            // A REFUSAL OF THE DOMAIN KEEPS ITS REASON, and the house says beside it what it saw of its state.
            $output = \is_array($outcome->run->output) ? $outcome->run->output : ['error' => trim($outcome->run->stderr) !== '' ? trim($outcome->run->stderr) : 'the call did not succeed'];

            return ToolResult::error((string) json_encode(
                ['ok' => false, ...$house, ...array_diff_key($output, ['ok' => 1])],
                \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE,
            ), $outcome->run->output, $meta);
        }
        $data = [...$house, 'output' => $outcome->run->output, 'note' => $outcome->changed
            ? 'This ran in the house, confined to its state, and the state changed: it is done. There is nothing to promote.'
            : 'This ran in the house and its state did not change: whatever it answered, nothing of it is in the house.'];

        return ToolResult::success($data, $outcome->changed ? 'ran in the house; its state changed' : 'ran in the house; its state did not change', $meta);
    }

    /**
     * One run that leaves this process — a trial in a copy, work confined in the house — taken across the boundary of
     * the judge of standing grants (greenhouse decisions/0615, «Lo que la segunda revisión encontró», 1).
     *
     * The process that runs it is handed no caller, so its own boundary says nothing: without this, an act a grant
     * covers ran on a leg with nothing written before it, no judgment under the lock and no look afterwards. The
     * house's policy is asked with the run in hand ({@see PluginAuthoringPolicy::crossing()}).
     *
     * THE JUDGE IS THE ONE THIS LEG WAS HANDED, NOT WHATEVER ITS GATE HOLDS (the fifth review, 5-M4): whoever builds
     * a leg hands it the house's judge. A house that keeps a book and has none makes no leg for a seat at all
     * ({@see PluginAuthoringPolicy::closedTo()} — the sixth review, 6-M4).
     *
     * @template T
     *
     * @param array<string, mixed> $args
     * @param \Closure(): T        $run
     * @param \Closure(T): mixed   $answered what the act itself answered, read out of the run
     *
     * @return T
     *
     * @throws NotAbsorbed the judge's refusal: nothing ran
     */
    private function acrossTheJudge(?ToolContext $ctx, Operation $operation, array $args, \Closure $run, \Closure $answered): mixed
    {
        // A leg in a house that does not judge is not made for a seat at all ({@see PluginAuthoringPolicy::closedTo()}).
        if ($this->judge !== null) {
            return $this->judge->crossing($ctx, $operation, $args, $run, $answered);
        }
        return $run();
    }

    /** The house's list, when this leg's loop plays the promotion of an admitted operation's trial ({@see houseApplies()}). */
    private ?AppliedTrials $applied = null;

    /** @var list<string> what the house had admitted when the leg began: what its catalogue says, for the whole leg */
    private array $admittedAtStart = [];

    /** @var array<string, string> the trials this registry said the house applies, each with its admitted operation, until the leg asks ({@see saidItApplies()}) */
    private array $applies = [];

    /**
     * Say that the leg this registry serves continues the verified trial of an admitted operation with its
     * promotion, and hand it the house's list (greenhouse decisions/0586).
     *
     * Only then does the catalogue say it and a trial's result promise it: a registry never promises what its loop
     * cannot do. What the catalogue says is the list as it stood when the leg began, so what a leg sends does not
     * change under the model; whether a trial is applied is asked of the list again when that trial verifies. An
     * admission holds from the next leg, a withdrawal from the next call.
     */
    public function houseApplies(AppliedTrials $admitted): void
    {
        $this->applied = $admitted;
        $this->admittedAtStart = array_keys($admitted->admitted());
    }

    /**
     * The admitted operation whose trial THIS registry just ran, saw verify and said the house applies — or null.
     * Asked once: the answer is spent (greenhouse decisions/0586).
     *
     * What a tool answers is data. A result shaped like a verified trial — from a tool no trial confines, naming a
     * trial of another session or of an operation nobody admitted — must not make the house promote anything, so
     * the leg asks here, where the trial was run, and not the result.
     */
    public function saidItApplies(string $workspace): ?string
    {
        $key = $this->applies[$workspace] ?? null;
        unset($this->applies[$workspace]);

        return $key;
    }

    /**
     * The admitted operation this call is — admitted when the leg began, and still — or null.
     *
     * @param array<string, mixed> $args
     */
    private function admittedCall(string $operation, array $args): ?string
    {
        if ($this->applied === null) {
            return null;
        }
        $key = AppliedTrials::key($operation, $args);

        return $key !== null && \in_array($key, $this->admittedAtStart, true) && $this->applied->admits($key) ? $key : null;
    }

    /**
     * @param list<Operation>                  $operations
     * @param (\Closure(): ?ScreenDrafts)|null $screenDrafts
     */
    public function __construct(
        ToolRegistry $inner,
        private readonly TrialRouter $router,
        private readonly array $operations,
        private readonly ?SessionStore $sessions = null,
        private readonly ?string $sessionId = null,
        private readonly ?\Closure $screenDrafts = null,
        private readonly ?PluginAuthoringPolicy $judge = null,
    ) {
        parent::__construct($inner);
        $this->pendingMultipartPromotion = $this->recordedMultipartPromotion();
    }

    /**
     * Route a planned call into the trial; forward everything else to the wrapped registry.
     *
     * A call with a plan runs in the sandbox and never reaches the registered handler; the result
     * carries the trial's output and, in `meta.trial`, the workspace, exit and the host-computed diff.
     */
    public function call(string $name, array $args, ?ToolContext $ctx = null): ToolResult
    {
        $definition = $this->inner->getDefinition($name);
        if ($definition !== null) {
            $admission = $this->inner->getPolicyGate()->authorizeCall($ctx ?? ToolContext::cli(), $definition, $args);
            if (!$admission->allowed) {
                return ToolResult::error((string) $admission->reason);
            }
        }
        $operation = $this->operationFor($name);
        $prepared = null;
        if ($operation !== null && RecordedEdit::usesSource($operation, $args)) {
            if ($this->sessions === null) {
                return ToolResult::error('Recorded repair requires the host session store.');
            }
            try {
                $prepared = (new RecordedEdit($this->router->root(), $this->sessions))->prepare($args, $ctx ?? ToolContext::cli());
            } catch (\RuntimeException $error) {
                return ToolResult::error($error->getMessage());
            }
        }
        // WORK IN THE DOMAIN RUNS IN THE HOUSE, NOT IN A COPY (greenhouse decisions/0588). The gates above and
        // before this door are the same; what changes is where the admitted call runs. A state that is not a
        // place for state never runs; a call the house cannot confine runs where it always did — a person was
        // asked first.
        $work = $operation === null || $prepared !== null ? null : $this->router->workFor($operation);
        if ($work !== null) {
            if ($work->refused !== null) {
                return ToolResult::error($work->refused);
            }

            return $work->confined ? $this->workInTheHouse($name, $work, $args, $operation, $ctx) : $this->inner->call($name, $args, $ctx);
        }
        // Fail closed when a composable call supplies an invalid, closed, stale, or cross-plugin workspace:
        // never fall through to live host execution on a rejected workspace selector.
        $workspaceError = $operation === null ? null : $this->router->workspaceError($operation, $args, TrialRouter::targetPlugin($operation, $args));
        if ($workspaceError !== null) {
            return ToolResult::error($workspaceError);
        }
        $plan = $operation === null ? null : $this->router->planFor($operation, $args);
        if ($prepared !== null && $plan === null) {
            return ToolResult::error('Recorded repair requires an available confined trial.');
        }
        if ($operation === null || $plan === null) {
            if ($operation?->name === 'screen:draft' && $this->sessions !== null && $this->sessionId !== null) {
                $observation = ScreenDraftObservation::prepare($this->screenDrafts, $args);
                $result = $this->inner->call($name, $args, $ctx);
                $this->recordEffect($name, $args, $observation->observe($result));
                return $result;
            }
            if ($operation?->name !== 'sandbox:promote' || $this->sessions === null || $this->sessionId === null) {
                return $this->inner->call($name, $args, $ctx);
            }
            $workspace = is_string($args['workspace'] ?? null) ? $this->router->workspace($args['workspace']) : null;
            $paths = $workspace === null ? [] : array_keys($workspace->diff());
            $before = $workspace === null ? null : FileEffectObserver::hostSnapshot($workspace->root, $paths);
            $result = $this->inner->call($name, $args, $ctx);
            $after = $workspace === null ? null : FileEffectObserver::hostSnapshot($workspace->root, $paths);
            $this->recordEffect($name, $args, FileEffectObserver::compare($before, $after, 'applied'));
            if ($result->success && ($result->data['ok'] ?? null) === true
                && ($args['workspace'] ?? null) === $this->pendingMultipartPromotion) {
                $this->pendingMultipartPromotion = null;
            }
            return $result;
        }

        // THE CALL RUNS IN THE COPY, NOT ON THE HOST. The registered handler is never reached; what
        // the human gets back is the trial's output and, in the meta, the confinement and the diff.
        // The house's policy BEHIND whatever the gate holds — the same question every door of a leg asks (greenhouse
        // decisions/0615, the sweep of «are you the house's policy?»). This one asked it of the gate's policy itself:
        // with one operation typed by `permission` in the catalogue the gate holds the console's guard around the
        // house's, the answer was no, and a build call's write set was not named — the whole copy was writable.
        $policy = PluginAuthoringPolicy::behind($this->inner->getPolicyGate()->getCallPolicy());
        // A custom registry policy cannot turn a source repair's named write set into a whole-copy write.
        if ($prepared !== null && $policy === null) {
            $policy = new PluginAuthoringPolicy($this->router->root());
        }
        $paths = $policy !== null && in_array($name, PluginAuthoringPolicy::BUILD, true)
            ? $policy->writePaths($ctx ?? ToolContext::cli(), $name, $args) : null;
        $observe = $this->sessions !== null && $this->sessionId !== null;
        $before = $observe ? FileEffectObserver::trialSnapshot($plan->workspace) : null;
        $diffBefore = $plan->workspace->diff();
        $explicitWorkspace = TrialRouter::hasExplicitWorkspace($operation, $args);
        $executionName = $prepared === null ? $operation->name : 'implement';
        $executionInput = $prepared['input'] ?? TrialRouter::stripWorkspace($args);
        $observedArgs = $args;
        if ($executionName === 'test' && (!is_string($executionInput['path'] ?? null) || trim($executionInput['path']) === '')) {
            if ($policy !== null && !($ctx ?? ToolContext::cli())->hasScope('*')) {
                [, $inferredPath] = $policy->resolveScopedTestTarget($args, $ctx ?? ToolContext::cli());
            } else {
                $bound = TrialRouter::boundPlugin($plan->workspace);
                $inferredPath = $bound !== null ? 'tests/Plugins/' . $bound : null;
            }
            if ($inferredPath !== null) {
                $executionInput['path'] = $inferredPath;
                unset($executionInput['plugin']);
                $observedArgs['path'] = $inferredPath;
            }
        }
        if ($prepared !== null) {
            try {
                RecordedEdit::assertBaseline($plan->workspace->copy, $prepared['provenance']['subject'], $prepared['provenance']['baseline_sha256']);
            } catch (\RuntimeException $error) {
                return ToolResult::error($error->getMessage());
            }
        }
        $authoring = AuthoringDiagnostic::prepare($executionName, $executionInput, $plan->workspace, $before, $paths);
        try {
            $run = $this->acrossTheJudge(
                $ctx,
                $operation,
                $args,
                fn (): TrialRun => $this->router->runner()->run($plan->workspace, $executionName, $executionInput, $paths),
                static fn (TrialRun $run): mixed => $run->output,
            );
        } catch (NotAbsorbed $refused) {
            return ToolResult::error($refused->getMessage());
        }
        if ($this->sessionId !== null) {
            $this->router->recordInputCall($this->sessionId, $name, $args, $run->inputWitness);
        }
        $execution = $prepared === null ? null : ['operation' => $executionName,
            'arguments_digest' => EffectObservation::argumentsDigest($executionInput), 'repair' => $prepared['provenance']];
        $this->record($plan, $operation->name, $args, $run, $execution);
        // Whether `edit` with `source` will take this rejection: asked of that door, with the witness it will
        // read, before the hint that names it is written (greenhouse decisions/0571).
        $recorded = false;
        if ($observe) {
            $after = FileEffectObserver::trialSnapshot($plan->workspace);
            $evidence = FileEffectObserver::testEvidence($name, $observedArgs, $after, $run->output);
            $diagnostics = $run->exit === 1 && $before !== null && $before === $after
                ? FileEffectObserver::testDiagnostics($name, $observedArgs, $after, $run->output) : [];
            $diagnostics = [...$diagnostics, ...($authoring?->identities($before, $after, $run->output, $run->exit) ?? [])];
            $this->recordEffect($name, $args, FileEffectObserver::compare($before, $after, 'proposal', $evidence, $diagnostics));
            $recorded = $executionName === 'implement' && RecordedEdit::admits($executionInput, $run->output, $run->exit, $diagnostics);
        }

        $meta = [
            'trial' => [
                'workspace' => $plan->workspace->id,
                'exit' => $run->exit,
                'bounds' => $run->bounds,
                'report' => $run->report,
            ],
        ];

        if (! $run->ok()) {
            return TrialCallOutcome::failure($operation, $executionName, $executionInput, $plan, $run, $prepared, $recorded, $meta);
        }

        // THE RESULT IS SELF-DESCRIBING, and that is not decoration — it is the difference between a
        // trial that gets promoted and one silently dropped (greenhouse evidence/0274, decisions/0463).
        $workspaceChanged = array_map(static fn (array $info): string => $info['status'], $run->report);
        $changed = TrialCallOutcome::stepDelta($diffBefore, $run->report);
        $ws = $plan->workspace->id;

        $data = TrialCallOutcome::baseSuccessPayload($ws, $run, $diffBefore, $changed, $workspaceChanged, $prepared);
        if ($workspaceChanged === []) {
            $data['note'] = 'This ran in a disposable trial and changed nothing on disk; there is nothing to apply.';

            return ToolResult::success($data, 'ran in a trial; it changed nothing', $meta);
        }

        $data['to_apply'] = ['operation' => 'sandbox:promote', 'arguments' => ['workspace' => $ws]];
        $data['to_discard'] = ['operation' => 'sandbox:discard', 'arguments' => ['workspace' => $ws]];
        if ($changed === []) {
            $data['note'] = sprintf(
                'This ran inside open trial workspace "%s" and added no new file changes; the workspace still holds pending changes not yet applied to the app. '
                . 'Keep passing workspace="%s" for further steps, or call sandbox:promote with {"workspace":"%s"} once the slice is ready.',
                $ws,
                $ws,
                $ws,
            );

            return ToolResult::success($data, 'ran inside open trial workspace; pending changes remain unpromoted', $meta);
        }
        $isMultipartStage = TrialCallOutcome::isMultipartStage($operation, $args, $run, $changed);
        if ($isMultipartStage && !$explicitWorkspace) {
            $this->pendingMultipartPromotion = $ws;
        }
        $data['note'] = TrialCallOutcome::changeNote($ws, $explicitWorkspace, $isMultipartStage, $run->output['staging'] ?? null);

        $partial = $explicitWorkspace ? null : TrialCallOutcome::partialTrialNote($executionName, $executionInput, $run->output, $run->report);
        // THE HOUSE APPLIES THE VERIFIED TRIAL OF AN OPERATION A PERSON ADMITTED (greenhouse decisions/0586).
        $contract = !$explicitWorkspace && AppliedTrials::verified($data) ? $this->admittedCall($operation->name, $args) : null;
        if ($contract !== null) {
            $data['applies'] = $data['to_apply'];
            unset($data['to_apply'], $data['to_discard']);
            $this->applies[$ws] = $contract;
            $data['note'] = \sprintf(
                'This ran in a disposable TRIAL and verified. The house applies the verified trial of %s — a person of '
                . 'this house admitted it: it calls sandbox:promote for it next, under the same checks as if you had, '
                . 'and its result follows. Do not call it yourself.',
                $contract,
            );

            return ToolResult::success($data, 'ran in a trial and verified — the house applies it next', $meta);
        }
        if ($partial !== null) {
            $data['note'] = $partial . ' ' . $data['note'];
        }

        return ToolResult::success($data, 'ran in a trial — call sandbox:promote to apply it, or sandbox:discard to throw it away', $meta);
    }

    /**
     * Give the next step one actionable transition while a multipart part remains in a trial.
     * This narrows the model's offer only; the existing gate still judges the exact workspace,
     * authority and domain result. Without an offered promotion tool, preserve the catalogue.
     */
    public function getToolSummaries(): array
    {
        $tools = $this->inner->getToolSummaries();
        // Expose optional `workspace` selector on composable authoring tools so the model can keep
        // one multi-step trial open before promoting a cohesive slice once (greenhouse evidence/1285).
        foreach (array_keys($tools) as $i) {
            $operation = $this->operationFor($tools[$i]['name']);
            if ($operation === null) {
                continue;
            }
            if ($this->router->isComposable($operation)) {
                $schema = $tools[$i]['inputSchema'];
                $properties = $schema['properties'] ?? [];
                if ($properties instanceof \stdClass) {
                    $properties = (array) $properties;
                }
                if (\is_array($properties) && ! isset($properties['workspace'])) {
                    $properties['workspace'] = [
                        'type' => 'string',
                        'description' => 'Optional trial workspace id. Pass "new" to start a composable trial without immediate auto-promotion, or pass the returned workspace id (w...) to keep authoring, registering, and testing inside the same trial copy before one sandbox:promote.',
                    ];
                    $schema['properties'] = $properties;
                    $tools[$i]['inputSchema'] = $schema;
                }
            }
            // THE CATALOGUE SAYS IT WHERE THE HOUSE WILL HONOUR IT (greenhouse decisions/0586): one sentence on the
            // operations a person admitted, as the list stood when the leg began. No parameter, and nothing in a house
            // where nobody admitted anything.
            if ($this->admittedAtStart !== []) {
                $says = AppliedTrials::says($operation->name, $this->admittedAtStart);
                if ($says !== null && $this->router->eligible($operation)) {
                    $tools[$i]['description'] = rtrim((string) $tools[$i]['description']) . ' ' . $says;
                }
            }
        }
        if ($this->pendingMultipartPromotion !== null) {
            $workspace = $this->router->workspace($this->pendingMultipartPromotion);
            if ($workspace === null || $workspace->stale() !== []) {
                $this->pendingMultipartPromotion = null;
            }
        }
        if ($this->pendingMultipartPromotion === null) {
            return $tools;
        }
        $promotion = array_values(array_filter($tools, static fn (array $tool): bool => $tool['name'] === 'sandbox_promote'));
        return count($promotion) === 1 ? $promotion : $tools;
    }

    /**
     * Recover the last unconsumed multipart promotion from the durable session ledger.
     *
     * A model may create an accepted part on its final step. The next `agent` invocation builds a
     * new registry, so the in-memory pointer above cannot be the source of truth across that
     * boundary. `session.tool_called` already records both the exact trial receipt and every later
     * promote/discard result; folding those facts restores only a still-actionable workspace.
     */
    private function recordedMultipartPromotion(): ?string
    {
        if ($this->sessions === null || $this->sessionId === null) {
            return null;
        }

        $pending = null;
        foreach ($this->sessions->stream($this->sessionId) as $event) {
            if ($event->type !== 'session.tool_called' || ($event->payload['ok'] ?? null) !== true
                || ($event->payload['awaitingConfirmation'] ?? false) === true
                || !is_string($event->payload['result'] ?? null)) {
                continue;
            }
            $result = json_decode($event->payload['result'], true);
            if (!is_array($result)) {
                continue;
            }
            $tool = $event->payload['tool'] ?? null;
            $arguments = is_array($event->payload['arguments'] ?? null) ? $event->payload['arguments'] : [];
            $hasExplicitWorkspace = is_string($arguments['workspace'] ?? null) && trim($arguments['workspace']) !== '';
            if (!$hasExplicitWorkspace
                && $tool === 'implement' && in_array($arguments['mode'] ?? null, ['start', 'append', 'amend', 'reset'], true)
                && ($result['ran_in_trial'] ?? null) === true && ($result['applied'] ?? null) === false
                && ($result['to_apply']['operation'] ?? null) === 'sandbox:promote'
                && is_string($result['to_apply']['arguments']['workspace'] ?? null)
                && is_string($result['output']['file'] ?? null)
                && ($result['output']['staging'] ?? null) === $result['output']['file'] . '.milpa-part'
                && is_string($result['output']['partial'] ?? null) && trim($result['output']['partial']) !== '') {
                $pending = $result['to_apply']['arguments']['workspace'];
                continue;
            }
            if (in_array($tool, ['sandbox_promote', 'sandbox_discard'], true)
                && ($arguments['workspace'] ?? null) === $pending && ($result['ok'] ?? null) === true) {
                $pending = null;
            }
        }

        $workspace = $pending === null ? null : $this->router->workspace($pending);

        return $workspace !== null && $workspace->stale() === [] ? $pending : null;
    }

    /** The observer writes facts; tool output never supplies this trusted channel.
     * @param array<string, mixed> $arguments
     */
    private function recordEffect(string $tool, array $arguments, EffectObservation $observation): void
    {
        if ($this->sessions !== null && $this->sessionId !== null) {
            $this->sessions->recordEffectObservation($this->sessionId, $tool, $arguments, $observation);
        }
    }

    /** @param array<string, mixed> $args
     * @param array<string, mixed>|null $execution
     */
    private function record(TrialPlan $plan, string $operation, array $args, TrialRun $run, ?array $execution = null): void
    {
        if ($this->sessions === null || $this->sessionId === null) {
            return;
        }

        $this->sessions->recordTrialRun($this->sessionId, [
            'workspace' => $plan->workspace->id,
            'operation' => $operation,
            'arguments_digest' => $plan->confinement->argumentsDigest,
            'bounds' => $run->bounds,
            'exit' => $run->exit,
            'report' => $run->report,
            'output_digest' => hash('sha256', $run->stdout),
            ...($execution === null ? [] : ['execution' => $execution]),
            ...($run->inputWitness === null ? [] : ['input_witness' => [
                'attempt' => $run->inputWitness->attempt->id,
                'scope' => TrialInputWitness::SCOPE,
                'status' => $run->inputWitness->status,
                'identity' => $run->inputWitness->status === 'known' ? $run->inputWitness->identity() : null,
                'complete_execution_inputs' => false,
            ]]),
        ]);
    }

    private function operationFor(string $tool): ?Operation
    {
        foreach ($this->operations as $operation) {
            if (\Milpa\Console\McpProjector::toolName($operation->name) === $tool) {
                return $operation;
            }
        }

        return null;
    }
}
