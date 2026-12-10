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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * The house does not ask for a withdrawn promotion, attributes house-raised questions to itself,
 * warns that saying no discards the trial, and records `session.trial_discarded` on no
 * (greenhouse decisions/0641, A + B + C + D; evidence/1270).
 */
final class ThePromotionQuestionTellsWhatNoDoesTest extends TestCase
{
    private const WS = 'w88d3b3403d11ea0e';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-0641-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/config', 0o775, true);
        file_put_contents($this->root . '/config/app.php', "<?php return [];\n");
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    /** R1: with `sandbox_promote` withdrawn on the option table, 0473 does not ask and the trial stays alive. */
    public function testR1WithdrawnPromotionIsNotAskedAndTrialRemainsAlive(): void
    {
        $this->trialWithChange();
        [$gate, $store] = $this->gate(withdrawn: ['sandbox_promote']);

        $line = $gate->askWhatTheAnswerNames('Candidate ready in trial ' . self::WS . '. Not promoting.');

        self::assertNull($line);
        self::assertNull($store->load('s-1')?->question);
        self::assertNotNull(TrialWorkspace::open($this->root, self::WS), 'trial must remain alive');
    }

    /** R1b: canonical operation name `sandbox:promote` withdrawn also prevents 0473 from asking. */
    public function testR1bWithdrawnCanonicalNameAlsoSuppressesQuestion(): void
    {
        $this->trialWithChange();
        [$gate, $store] = $this->gate(withdrawn: ['sandbox:promote']);

        self::assertNull($gate->askWhatTheAnswerNames('Candidate ready in trial ' . self::WS . '.'));
        self::assertNull($store->load('s-1')?->question);
        self::assertNotNull(TrialWorkspace::open($this->root, self::WS));
    }

    /** R2: without withdrawal, 0473 attributes the question to the house and states what no does. */
    public function testR2HouseRaisedQuestionSaysItIsTheHousesAndWarnsAboutNo(): void
    {
        $this->trialWithChange();
        [$gate, $store] = $this->gate();

        $line = $gate->askWhatTheAnswerNames('Candidate ready in trial ' . self::WS . '.');

        self::assertNotNull($line);
        $question = $store->load('s-1')?->question;
        self::assertNotNull($question);
        self::assertSame('perm:sandbox:promote', $question->id);
        self::assertStringContainsString('The answer names trial «' . self::WS . '», which is not promoted', $question->question);
        self::assertStringNotContainsString('The agent wants to promote', $question->question);
        self::assertStringContainsString('If you say no, the trial is discarded.', $question->question);
    }

    /** R3: when the model calls sandbox_promote, the question states what no does and answering no records trial_discarded. */
    public function testR3ModelCalledPromotionWarnsAboutNoAndAnsweringNoRecordsTrialDiscarded(): void
    {
        $trial = $this->trialWithChange();
        $digest = WhatAPromotionLands::digest($trial);

        [$gate, $store, $events] = $this->gate();
        $gate->refuse('sandbox_promote', ['workspace' => self::WS]);

        $question = $store->load('s-1')?->question;
        self::assertNotNull($question);
        self::assertStringContainsString('The agent wants to promote trial «' . self::WS . '» into the house', $question->question);
        self::assertStringContainsString('If you say no, the trial is discarded.', $question->question);

        // Answer "no" with the digest through agent:answer (SessionOperations), which discards the trial and writes trial_discarded.
        $container = new DIContainer();
        $container->registerService(SessionStore::class, $store);
        $kernel = (new \ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        foreach (['root' => $this->root, 'commands' => []] as $prop => $val) {
            $r = new \ReflectionProperty(Kernel::class, $prop);
            $r->setAccessible(true);
            $r->setValue($kernel, $val);
        }
        $container->registerService(Kernel::class, $kernel);

        $answerOp = null;
        foreach ((new SessionOperations($container))->operations() as $op) {
            if ($op->name === 'agent:answer') {
                $answerOp = $op;
                break;
            }
        }
        self::assertInstanceOf(Operation::class, $answerOp);

        $result = ($answerOp->handler)(['session' => 's-1', 'answer' => 'no', 'digest' => $digest]);
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertNull(TrialWorkspace::open($this->root, self::WS), 'answering no discards the trial');

        $discards = array_values(array_filter(
            $events->replay('agent-session:s-1'),
            static fn (Event $e): bool => $e->type === 'session.trial_discarded',
        ));
        self::assertCount(1, $discards, 'answering no must record session.trial_discarded');
        self::assertSame(self::WS, $discards[0]->payload['workspace'] ?? null);
    }

    /** R4: an answer without a trial id raises no question. */
    public function testR4AnswerWithoutTrialIdRaisesNoQuestion(): void
    {
        $this->trialWithChange();
        [$gate, $store] = $this->gate();

        self::assertNull($gate->askWhatTheAnswerNames('Finished inspecting the configuration.'));
        self::assertNull($store->load('s-1')?->question);
    }

    private function trialWithChange(): TrialWorkspace
    {
        $ws = TrialWorkspace::materialize($this->root, self::WS, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        file_put_contents($ws->copy . '/config/extra.php', "<?php return ['a' => 1];\n");

        return $ws;
    }

    /**
     * @param list<string> $withdrawn
     *
     * @return array{0: SessionToolGate, 1: SessionStore, 2: InMemoryEventStore}
     */
    private function gate(array $withdrawn = []): array
    {
        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s-1', 'goal', AutonomyMode::Ask);
        $store->recordToolCall('s-1', 'edit', ['file' => 'config/extra.php'], '{"ran_in_trial":true,"workspace":"' . self::WS . '"}');
        foreach ($withdrawn as $option) {
            $store->removeOption('s-1', $option, 'denied-by-operator', 'excluded by operator');
        }
        $session = $store->load('s-1');
        self::assertNotNull($session);

        $bwrap = $this->root . '/fake-bwrap';
        file_put_contents($bwrap, "#!/bin/sh\nexit 0\n");
        chmod($bwrap, 0o755);
        $router = new TrialRouter($this->root, new TrialRunner(bwrap: $bwrap), \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        $ops = (new TrialOperations(new DIContainer(), $store, $this->root))->operations();

        return [new SessionToolGate($store, $session, $ops, trialRouter: $router, houseRoot: $this->root), $store, $events];
    }
}
