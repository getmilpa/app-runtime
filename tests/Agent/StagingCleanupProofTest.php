<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\{EffectObservation, SessionStore};
use Milpa\AppRuntime\Agent\{CandidateState, DeliveryExpectation, DeliveryScope, ObservedExecutor, TrialCallOutcome, TrialRun, TrialWorkspace};
use Milpa\EventStore\{Event, InMemoryEventStore};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Native diffs, success payloads and workspace files with synthetic producer events. */
final class StagingCleanupProofTest extends TestCase
{
    private const ID = 'w1234567890abcdef';
    private const PATH = 'src/Plugins/Owned/Board.php';
    private const PART = self::PATH . '.milpa-part';
    private const FINAL = "<?php\nnamespace App\\Plugins\\Owned;\nfinal class Board {}\n";
    private const SOURCE = '<?php final class Board {}';

    private string $root;
    private InMemoryEventStore $events;
    private TrialWorkspace $ws;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-cleanup-proof-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/' . dirname(self::PATH), 0755, true);
        file_put_contents($this->root . '/input', 'recorded');
        $this->events = new InMemoryEventStore();
        (new SessionStore($this->events))->start('s', 'Build');
        DeliveryExpectation::record($this->events, 's', DeliveryExpectationTest::target(), ObservedExecutor::unknown());
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function landings(): iterable
    {
        foreach (['replaced', 'consumed'] as $action) {
            foreach (['baseline', 'modified', 'added'] as $source) {
                foreach (['new', 'changed', 'identical'] as $php) {
                    yield "$action $source $php" => [$action, $source, $php];
                }
            }
        }
    }

    #[DataProvider('landings')]
    public function testIndependentHashesAndExactDelta(string $action, string $source, string $php): void
    {
        $this->land($source, $php, $action);
        $pending = CandidateState::read($this->root, $this->rows(), self::ID);
        self::assertSame($pending, CandidateState::read($this->root, $this->rows(), self::ID));
        self::assertSame('not_evaluated', $pending['authorization']);
        self::assertFileDoesNotExist($this->ws->copy . '/' . self::PART);
        if ($php === 'identical' && $source === 'added') {
            self::assertSame([], $this->ws->diff());
            self::assertSame('indeterminate', $pending['state']);
            self::assertSame('no_pending_change', $pending['reason']);
            self::assertNull($pending['next']);
            self::assertNull($pending['artifact']);
            return;
        }

        self::assertSame('pending', $pending['state'], $pending['reason']);
        self::assertSame(self::ID, $pending['next']['arguments']['workspace']);
        self::assertTrue($pending['next']['requiresRecheck']);
        self::assertSame(['path' => self::PATH, 'sha256' => hash('sha256', self::FINAL)], $pending['artifact']);
        $this->promote();
        $actual = CandidateState::read($this->root, $this->rows(), self::ID);
        self::assertSame('promoted', $actual['state'], $actual['reason']);
        self::assertSame($pending['artifact'], $actual['artifact']);
        self::assertNull($actual['next']);
        self::assertSame('retained_member', CandidateState::retainedMember($this->root, $this->rows(), self::ID)['state']);
        $this->bind();
        $rows = $this->rows();
        $this->bind();
        self::assertSame($rows, $this->rows());
        self::assertSame($pending['artifact'], DeliveryScope::read($rows, 's')['binding']['candidate']['artifact']);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidProofs(): iterable
    {
        foreach (['absent', 'null', 'schema', 'wrong-action', 'wrong-part', 'not-deleted', 'extra', 'before', 'landed', 'malformed',
            'before-upper', 'landed-short', 'wrong-guard', 'null-guard', 'finish-guard', 'wrong-mode', 'edit', 'wrong-changed',
            'workspace-delta', 'other-deletion', 'missing-deletion', 'wrong-deletion', 'changed-instead', 'consumed-null',
            'consumed-preimage', 'consumed-action', 'missing-prior', 'prior-changed', 'prior-baseline', 'prior-reset',
            'prior-invalid', 'prior-extra', 'prior-deleted', 'prior-null', 'prior-other-workspace', 'missing-reversion',
            'false-reversion', 'identical-hash', 'empty-unproven', 'empty-forged', 'empty-absent'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('invalidProofs')]
    public function testNoFallbackToLegacyOrOtherPaths(string $case): void
    {
        $source = match (true) {
            str_starts_with($case, 'prior-'), $case === 'false-reversion' => 'modified',
            str_starts_with($case, 'empty-'), in_array($case, ['missing-prior', 'missing-reversion'], true) => 'added',
            default => 'baseline',
        };
        $this->land(
            $source,
            str_starts_with($case, 'empty-') || $case === 'identical-hash' ? 'identical' : 'changed',
            str_starts_with($case, 'consumed-') || $case === 'finish-guard' ? 'consumed' : 'replaced'
        );
        $this->assertUnproven($this->tamper($case));
    }

    public function testNoNetChangeCannotProvideAnyKindOfPromotion(): void
    {
        $this->land('added', 'identical', 'replaced');
        foreach (['applies', 'to_apply'] as $case) {
            $actual = CandidateState::read($this->root, $this->tamper($case), self::ID);
            self::assertSame('continuation_mismatch', $actual['reason']);
            self::assertNull($actual['next']);
        }
        $this->promote();
        $observed = CandidateState::read($this->root, $this->rows(), self::ID);
        self::assertSame('promotion_receipt_mismatch', $observed['reason']);
        self::assertNull($observed['artifact']);
    }

    public function testExplicitReplacementHashMustBindTheCurrentPreimage(): void
    {
        $this->land('modified', 'changed', 'replaced');
        self::assertSame('pending', CandidateState::read($this->root, $this->tamper('matching-guard'), self::ID)['state']);
    }

    public function testPendingAndPromotedStagingMustRemainAbsentEvenWhenItWasNeverOnHost(): void
    {
        $this->land('added', 'changed', 'replaced');
        $part = $this->ws->copy . '/' . self::PART;
        mkdir($part);
        self::assertSame('contradicted', CandidateState::read($this->root, $this->rows(), self::ID)['state']);
        rmdir($part);
        $this->promote();
        file_put_contents($this->root . '/' . self::PART, self::SOURCE);
        self::assertSame('consumed_staging_reappeared', CandidateState::read($this->root, $this->rows(), self::ID)['reason']);
        unlink($this->root . '/' . self::PART);
        symlink('missing', $this->root . '/' . self::PART);
        self::assertSame('unsafe_path', CandidateState::retainedMember($this->root, $this->rows(), self::ID)['reason']);
    }

    public function testAnIdenticalArtifactStillNeedsPhysicalBytesAndTheExactDeletionReceipt(): void
    {
        $this->land('baseline', 'identical', 'replaced');
        $this->promote();
        file_put_contents($this->root . '/' . self::PATH, 'external');
        self::assertSame('promoted_bytes_changed', CandidateState::read($this->root, $this->rows(), self::ID)['reason']);
        file_put_contents($this->root . '/' . self::PATH, self::FINAL);
        file_put_contents($this->ws->baseDirectory() . '/promoted.json', '[]');
        self::assertSame('promotion_receipt_mismatch', CandidateState::read($this->root, $this->rows(), self::ID)['reason']);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidBindings(): iterable
    {
        foreach (['absent', 'null', 'wrong-action', 'wrong-part', 'wrong-mode', 'edit', 'landed', 'wrong-changed', 'other-deletion',
            'wrong-deletion', 'prior-changed', 'prior-invalid', 'workspace-delta', 'arguments', 'truncated', 'exit', 'producer', 'output-path',
            'verification', 'continuation', 'applied'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('invalidBindings')]
    public function testBindingCannotRehydrateWithAnUnrelatedProducer(string $case): void
    {
        $this->land('modified', 'identical', 'replaced');
        $this->promote();
        $this->bind();
        $rows = $this->tamper($case);
        $this->expectException(\UnexpectedValueException::class);
        DeliveryScope::read($rows, 's');
    }

    /** Model an earlier try, the latest native staging report, and an unrelated workspace between steps. */
    private function land(string $source, string $php, string $action): void
    {
        if ($php !== 'new') {
            file_put_contents($this->root . '/' . self::PATH, $php === 'identical' ? self::FINAL : '<?php // before');
        }
        if ($source !== 'added') {
            file_put_contents($this->root . '/' . self::PART, $source === 'baseline' ? self::SOURCE : 'original');
        }
        $this->ws = TrialWorkspace::materialize($this->root, self::ID, dirname(__DIR__, 2) . '/resources/trial-run.php');
        $part = $this->ws->copy . '/' . self::PART;
        if ($source !== 'baseline') {
            file_put_contents($part, 'earlier');
            $this->append('session.trial_run_recorded', ['workspace' => self::ID, 'report' => $this->ws->diff(), 'exit' => 0]);
            file_put_contents($part, self::SOURCE);
            $this->append('session.trial_run_recorded', ['workspace' => self::ID, 'report' => $this->ws->diff(), 'exit' => 0]);
        }
        $this->append('session.trial_run_recorded', ['workspace' => 'w1111111111111111', 'report' => []]);
        $before = $this->ws->diff();
        $sha = hash_file('sha256', $part);
        file_put_contents($this->ws->copy . '/' . self::PATH, self::FINAL);
        unlink($part);
        $report = $this->ws->diff();
        $args = ['plugin' => 'Owned', 'class' => 'Board'] + ($action === 'consumed' ? ['mode' => 'finish'] : ['content' => self::FINAL]);
        $out = ['ok' => true, 'file' => self::PATH, 'class' => 'Board', 'verified' => 'syntax',
            'staging_cleanup' => ['schema' => 'milpa.staging-cleanup/v1', 'staging' => self::PART,
                'action' => $action, 'before_sha256' => $sha, 'landed_sha256' => hash('sha256', self::FINAL), 'deleted' => true]];
        $run = new TrialRun(0, $out, '', '', ['fs' => 'copy', 'net' => 'none', 'pid' => 'private'], $report);
        $data = TrialCallOutcome::baseSuccessPayload(
            self::ID,
            $run,
            $before,
            TrialCallOutcome::stepDelta($before, $report),
            TrialCallOutcome::stepDelta([], $report),
            null
        );
        if ($report !== []) {
            $data['to_apply'] = ['operation' => 'sandbox:promote', 'arguments' => ['workspace' => self::ID]];
        }
        $this->append('session.trial_run_recorded', ['workspace' => self::ID, 'operation' => 'implement', 'exit' => 0,
            'arguments_digest' => EffectObservation::argumentsDigest($args), 'report' => $report]);
        $raw = json_encode($data, JSON_THROW_ON_ERROR);
        $this->append('session.tool_called', ['tool' => 'implement', 'arguments' => $args, 'result' => $raw,
            'resultChars' => mb_strlen($raw), 'ok' => true, 'awaitingConfirmation' => false]);
    }

    private function promote(): void
    {
        file_put_contents($this->ws->baseDirectory() . '/promoted.json', json_encode($this->ws->diff(), JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/' . self::PATH, self::FINAL);
        if (is_file($this->root . '/' . self::PART)) {
            unlink($this->root . '/' . self::PART);
        }
        $this->ws->collapse();
    }

    private function bind(): void
    {
        DeliveryScope::recordCandidate($this->events, 's', $this->root, self::ID, ObservedExecutor::unknown());
    }

    /** @param list<Event> $rows */
    private function assertUnproven(array $rows): void
    {
        $state = CandidateState::read($this->root, $rows, self::ID);
        self::assertSame('indeterminate', $state['state'], $state['reason']);
        self::assertSame('staging_cleanup_unproven', $state['reason']);
        self::assertNull($state['next']);
        self::assertNull($state['artifact']);
    }

    /** @param array<string,mixed> $payload */
    private function append(string $type, array $payload): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', $type, $payload, $this->events->nextSeq()));
    }

    /** @return list<Event> */
    private function rows(): array
    {
        return (new SessionStore($this->events))->stream('s');
    }

    /** Corrupt one fact while keeping the surrounding stream and native length and digest coherent.
     * @return list<Event>
     */
    private function tamper(string $case): array
    {
        $rows = $this->rows();
        $index = array_search('session.tool_called', array_column($rows, 'type'), true);
        $call = $rows[$index]->payload;
        $run = $rows[$index - 1]->payload;
        $data = json_decode($call['result'], true, flags: JSON_THROW_ON_ERROR);
        $this->changeProof($case, $data, $call);
        $this->changeReport($case, $run, $data);
        $call['result'] = json_encode($data, JSON_THROW_ON_ERROR);
        $call['resultChars'] = mb_strlen($call['result']) + (int) ($case === 'truncated');
        $run['arguments_digest'] = $case === 'arguments' ? 'foreign' : EffectObservation::argumentsDigest($call['arguments']);
        $patch = [$index => $call, $index - 1 => $run];
        if (str_starts_with($case, 'prior-')) {
            $patch[$index - 3] = $this->changePrior($case, $rows[$index - 3]->payload);
        }
        foreach ($patch as $position => $payload) {
            $row = $rows[$position];
            $rows[$position] = new Event($row->streamId, $row->type, $payload, $row->seq);
        }
        if ($case === 'missing-prior') {
            array_splice($rows, $index - 4, 2);
        }
        return $rows;
    }

    /** @param array<string,mixed> $prior
     * @return array<string,mixed>
     */
    private function changePrior(string $case, array $prior): array
    {
        $row = &$prior['report'][self::PART];
        match ($case) {
            'prior-changed' => $row['sha256'] = hash('sha256', 'another'),
            'prior-baseline' => $row['sha256'] = hash('sha256', 'original'),
            'prior-invalid' => $row['status'] = [],
            'prior-deleted' => $row = ['status' => 'deleted', 'sha256' => null],
            'prior-null' => $prior['report'] = null,
            'prior-reset' => $prior['report'] = [],
            'prior-other-workspace' => $prior['workspace'] = 'w9999999999999999',
            'prior-extra' => $prior['report']['other'] = $row,
        };
        return $prior;
    }

    /** @param array<string,mixed> $data
     * @param array<string,mixed> $call
     */
    private function changeProof(string $case, array &$data, array &$call): void
    {
        $p = &$data['output']['staging_cleanup'];
        if ($case === 'absent' || $case === 'empty-absent') {
            unset($data['output']['staging_cleanup']);
            return;
        }
        match ($case) {
            'null', 'consumed-null' => $p = null,
            'schema' => $p['schema'] = 'milpa.staging-cleanup/v2',
            'wrong-action' => $p['action'] = 'consumed',
            'consumed-action' => $p['action'] = 'replaced',
            'wrong-part' => $p['staging'] = 'other.php.milpa-part',
            'not-deleted' => $p['deleted'] = 1,
            'before', 'empty-unproven' => $p['before_sha256'] = hash('sha256', 'wrong'),
            'landed', 'identical-hash', 'empty-forged' => $p['landed_sha256'] = hash('sha256', 'wrong'),
            'consumed-preimage' => $p['before_sha256'] = $p['landed_sha256'],
            'malformed' => $p['before_sha256'] = [],
            'before-upper' => $p['before_sha256'] = strtoupper($p['before_sha256']),
            'landed-short' => $p['landed_sha256'] = 'aa',
            'extra' => $p['another'] = true,
            'wrong-guard' => $call['arguments']['replace_staging_sha256'] = hash('sha256', 'other'),
            'null-guard' => $call['arguments']['replace_staging_sha256'] = null,
            'applies', 'to_apply' => $data[$case] = ['operation' => 'sandbox:promote', 'arguments' => ['workspace' => self::ID]],
            'matching-guard', 'finish-guard' => $call['arguments']['replace_staging_sha256'] = $p['before_sha256'],
            'wrong-mode' => $call['arguments']['mode'] = 'amend',
            'edit' => $call['tool'] = 'edit',
            'verification' => $data['output']['verified'] = '',
            'output-path' => $data['output']['file'] = 'src/other.php',
            'continuation' => $data['to_apply'] = null,
            'applied' => $data['applied'] = true,
            default => null,
        };
    }

    /** @param array<string,mixed> $run
     * @param array<string,mixed> $data
     */
    private function changeReport(string $case, array &$run, array &$data): void
    {
        if ($case === 'missing-deletion') {
            unset($run['report'][self::PART], $data['changed'][self::PART]);
        }
        match ($case) {
            'wrong-changed', 'missing-reversion' => $data['changed'] = [],
            'workspace-delta' => $data['workspace_changed'] = ['other' => 'deleted'],
            'other-deletion' => $run['report']['other'] = $run['report'][self::PART],
            'wrong-deletion' => $run['report'][self::PART]['sha256'] = 'invalid',
            'changed-instead' => $run['report'][self::PART]['status'] = 'modified',
            'false-reversion' => $data['changed'][self::PART] = 'reverted',
            'exit' => $run['exit'] = 1,
            'producer', 'edit' => $run['operation'] = 'edit',
            default => null,
        };
    }
}
