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
use Milpa\AppRuntime\Agent\TrialInputAttempt;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRun;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialStagingAttribution;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\TrialWriteBoundary;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Operations\TrialPromotionStagingGuard;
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

    /**
     * R5 (greenhouse decisions/0655): an unfinished `.milpa-part` draft (`active_standalone_part`) is manual-only
     * and must NEVER be offered for promotion automatically from answer prose — even when the answer names the
     * workspace. An explicit `sandbox:promote` call still preserves the 0655 manual handoff path.
     */
    public function testR5AnswerNamingAnUnfinishedStandalonePartRaisesNoPromotionQuestion(): void
    {
        $partWs = 'wdea73251b0573661';
        $this->standalonePartTrial($partWs);
        [$gate, $store] = $this->gate(seen: [$partWs]);
        $streamBefore = count($store->stream('s-1'));

        $line = $gate->askWhatTheAnswerNames("I cannot finish in {$partWs} and will not promote it.");

        self::assertNull($line);
        self::assertNull($store->load('s-1')?->question, 'prose naming a partial draft must not open perm:sandbox:promote');
        self::assertCount($streamBefore, $store->stream('s-1'), 'skipping an unpromotable workspace must append zero stream events');
        self::assertNotNull(TrialWorkspace::open($this->root, $partWs), 'partial trial stays alive');

        // When prose names an unfinished partial first and a clean ready trial second, the partial is skipped and the ready one is asked.
        $this->trialWithChange();
        [$bothGate, $bothStore] = $this->gate(seen: [$partWs, self::WS]);
        $asked = $bothGate->askWhatTheAnswerNames("Left {$partWs} unfinished; ready work is in " . self::WS . '.');
        self::assertNotNull($asked);
        self::assertStringContainsString(self::WS, (string) $bothStore->load('s-1')?->question?->question);

        // Positive control (0655 compatibility): an explicit sandbox_promote call on the attributed standalone part still pauses for manual approval.
        $manual = $gate->refuse('sandbox_promote', ['workspace' => $partWs]);
        self::assertNotNull($manual);
        self::assertSame('perm:sandbox:promote', $store->load('s-1')?->question?->id);
        self::assertStringContainsString('The agent wants to promote trial «' . $partWs . '»', (string) $store->load('s-1')?->question?->question);
    }

    /** R6: `active_composable` and `pending_corrupt` never open prose promotion; `cleaned` (finished staging) still does. */
    public function testR6ComposableAndCorruptStagingStaySilentWhileCleanedStagingStillAsks(): void
    {
        $corruptWs = 'w1122334455667788';
        $ws = TrialWorkspace::materialize($this->root, $corruptWs, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        mkdir($ws->copy . '/src/Plugins/Owned', 0o700, true);
        file_put_contents($ws->copy . '/src/Plugins/Owned/Probe.php.milpa-part', "<?php\n");

        [$gate, $store] = $this->gate(seen: [$corruptWs]);
        $beforeCorrupt = count($store->stream('s-1'));
        self::assertNull($gate->askWhatTheAnswerNames("Partial left in {$corruptWs}."));
        self::assertNull($store->load('s-1')?->question);
        self::assertCount($beforeCorrupt, $store->stream('s-1'));

        $composableWs = 'w2233445566778899';
        $composable = $this->standalonePartTrial($composableWs);
        file_put_contents($composable->copy . '/tests/Plugins/Owned/ProbeTest.php', "<?php\n");
        self::assertSame('active_composable', TrialPromotionStagingGuard::state($composable, $composable->diff())->name);

        [$compGate, $compStore] = $this->gate(seen: [$composableWs]);
        $beforeComp = count($compStore->stream('s-1'));
        self::assertNull($compGate->askWhatTheAnswerNames("Mixed partial left in {$composableWs}."));
        self::assertNull($compStore->load('s-1')?->question);
        self::assertCount($beforeComp, $compStore->stream('s-1'));

        // Positive control: once the `.milpa-part` draft is finished (`cleaned`), prose naming the workspace still offers promotion.
        $cleanedWs = 'w33445566778899aa';
        $cleaned = $this->cleanedStagingTrial($cleanedWs);
        self::assertSame('cleaned', TrialPromotionStagingGuard::state($cleaned, $cleaned->diff())->name);

        [$cleanGate, $cleanStore] = $this->gate(seen: [$cleanedWs]);
        $asked = $cleanGate->askWhatTheAnswerNames("Finished and verified in {$cleanedWs}.");
        self::assertNotNull($asked);
        self::assertSame('perm:sandbox:promote', $cleanStore->load('s-1')?->question?->id);
        self::assertStringContainsString($cleanedWs, (string) $cleanStore->load('s-1')?->question?->question);
    }

    private function cleanedStagingTrial(string $workspaceId): TrialWorkspace
    {
        $paths = ['src/Plugins/Owned', 'tests/Plugins/Owned'];
        $file = 'src/Plugins/Owned/Probe.php';
        $part = $file . '.milpa-part';
        $draft = "<?php\nnamespace App\\Plugins\\Owned;\nclass Probe {}\n";
        $live = "<?php\nnamespace App\\Plugins\\Owned;\nfinal class Probe {}\n";

        $ws = $this->standalonePartTrial($workspaceId);
        $finish = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $ws->copy, 'implement', ['plugin' => 'Owned', 'class' => 'Probe', 'mode' => 'finish']);
        $pending = TrialStagingAttribution::begin($ws, $finish, $paths);
        self::assertNotNull($pending);
        unlink($ws->copy . '/' . $part);
        file_put_contents($ws->copy . '/' . $file, $live);
        $output = [
            'ok' => true,
            'file' => $file,
            'class' => 'App\\Plugins\\Owned\\Probe',
            'verified' => 'syntax, strict_types, class, namespace',
            'staging_cleanup' => [
                'schema' => 'milpa.staging-cleanup/v1',
                'action' => 'consumed',
                'staging' => $part,
                'before_sha256' => hash('sha256', $draft),
                'landed_sha256' => hash('sha256', $live),
                'deleted' => true,
            ],
        ];
        $pending->complete(new TrialRun(0, $output, json_encode($output, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . "\n", '', TrialWriteBoundary::PLUGIN_BOUNDS, $ws->diff()));

        return $ws;
    }

    private function standalonePartTrial(string $workspaceId): TrialWorkspace
    {
        $paths = ['src/Plugins/Owned', 'tests/Plugins/Owned'];
        foreach ($paths as $dir) {
            if (!is_dir($this->root . '/' . $dir)) {
                mkdir($this->root . '/' . $dir, 0o700, true);
            }
        }
        $file = 'src/Plugins/Owned/Probe.php';
        $source = "<?php\nnamespace App\\Plugins\\Owned;\nclass Probe {}\n";
        file_put_contents($this->root . '/' . $file, $source);

        $ws = TrialWorkspace::materialize($this->root, $workspaceId, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        TrialWriteBoundary::trialBinds($ws, $paths);
        $args = ['plugin' => 'Owned', 'class' => 'Probe', 'mode' => 'reset'];
        $attempt = new TrialInputAttempt(bin2hex(random_bytes(16)), $this->root, $ws->copy, 'implement', $args);
        $pending = TrialStagingAttribution::begin($ws, $attempt, $paths);
        self::assertNotNull($pending);
        file_put_contents($ws->copy . '/' . $file . '.milpa-part', $source);
        $output = ['ok' => true, 'file' => $file, 'staging' => $file . '.milpa-part', 'partial' => 'draft', 'sha256' => hash('sha256', $source)];
        $pending->complete(new TrialRun(0, $output, json_encode($output, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . "\n", '', TrialWriteBoundary::PLUGIN_BOUNDS, $ws->diff()));
        self::assertSame('active_standalone_part', TrialPromotionStagingGuard::state($ws, $ws->diff())->name);

        return $ws;
    }

    private function trialWithChange(): TrialWorkspace
    {
        $ws = TrialWorkspace::materialize($this->root, self::WS, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        file_put_contents($ws->copy . '/config/extra.php', "<?php return ['a' => 1];\n");

        return $ws;
    }

    /**
     * @param list<string> $withdrawn
     * @param list<string> $seen
     *
     * @return array{0: SessionToolGate, 1: SessionStore, 2: InMemoryEventStore}
     */
    private function gate(array $withdrawn = [], array $seen = [self::WS]): array
    {
        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s-1', 'goal', AutonomyMode::Ask);
        foreach ($seen as $workspace) {
            $store->recordToolCall('s-1', 'edit', ['file' => 'config/extra.php'], '{"ran_in_trial":true,"workspace":"' . $workspace . '"}');
        }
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
