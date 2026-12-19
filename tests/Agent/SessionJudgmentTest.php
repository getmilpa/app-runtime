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

use Milpa\Agent\ModelCallIntake;
use Milpa\Agent\SessionFile;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AnswerVerdict;
use Milpa\AppRuntime\Agent\SessionDiagnosticJudge;
use Milpa\AppRuntime\Agent\SessionJudgment;
use Milpa\AppRuntime\Agent\SessionReportTaskJudge;
use Milpa\AppRuntime\Agent\SessionStores;
use Milpa\Container\DIContainer;
use Milpa\EventStore\CorruptEventException;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use PHPUnit\Framework\TestCase;

final class SessionJudgmentTest extends TestCase
{
    private const CANDIDATE = "  Bogotá 🌱\n";

    public function testNeitherJudgeMayRecordOverCorruptPhysicalEvidence(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'judge-');
        try {
            $writer = SessionFile::open($file, writeV2: true);
            $payload = ['messages' => [str_repeat('context', 128)]];
            $writer->append(new Event('agent-session:s', 'session.model_called', $payload, 1));
            $writer->append(new Event('agent-session:s', 'session.model_called', $payload, 2));
            [$literal, $delta] = file($file);
            $row = json_decode($delta, true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('delta', $row['codec']['messages']['mode']);
            $row['codec']['messages']['result_sha256'] = str_repeat('0', 64);
            $bad = $literal . json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
            file_put_contents($file, $bad);
            $events = SessionFile::open($file);
            foreach ([new SessionDiagnosticJudge($events, 's'), new SessionReportTaskJudge($events, 's', 0)] as $judge) {
                self::assertCorrupt($judge->judge(self::CANDIDATE));
                self::assertSame($bad, file_get_contents($file));
            }
        } finally {
            unlink($file);
        }
    }

    public function testReadFailureStopsBeforeDerivationSequenceOrAppend(): void
    {
        $events = $this->createMock(EventStoreInterface::class);
        $events->expects(self::exactly(2))->method('replay')->with('agent-session:s')->willThrowException(new CorruptEventException());
        $events->expects(self::never())->method('nextSeq');
        $events->expects(self::never())->method('append');
        self::assertCorrupt((new SessionDiagnosticJudge($events, 's'))->judge(self::CANDIDATE));
        self::assertCorrupt((new SessionReportTaskJudge($events, 's', 0))->judge(self::CANDIDATE));
    }

    public function testALaterCorruptReadCannotAcceptOrTriggerARetry(): void
    {
        foreach (['nextSeq', 'append'] as $stage) {
            $events = $this->createMock(EventStoreInterface::class);
            $events->expects(self::once())->method('replay')->willReturn([]);
            if ($stage === 'nextSeq') {
                $events->expects(self::once())->method('nextSeq')->willThrowException(new CorruptEventException());
                $events->expects(self::never())->method('append');
            } else {
                $events->expects(self::once())->method('nextSeq')->willReturn(1);
                $events->expects(self::once())->method('append')->willThrowException(new CorruptEventException());
            }
            $derive = static fn (array $rows): AnswerVerdict => new AnswerVerdict('accepted', hash('sha256', self::CANDIDATE), 'passed');
            self::assertCorrupt(SessionJudgment::record($events, 's', 'judged', self::CANDIDATE, $derive));
        }
    }

    public function testUnrelatedStorageFailuresStillPropagate(): void
    {
        $events = $this->createMock(EventStoreInterface::class);
        $events->expects(self::once())->method('replay')->willThrowException(new \RuntimeException('unavailable'));
        $events->expects(self::never())->method('append');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unavailable');
        (new SessionDiagnosticJudge($events, 's'))->judge(self::CANDIDATE);
    }

    public function testRuntimeReadsMixedEvidenceButOnlyAppendsV1(): void
    {
        $root = sys_get_temp_dir() . '/session-fallback-' . bin2hex(random_bytes(8));
        $path = $root . '/var/agent-sessions.jsonl';
        try {
            $writer = SessionFile::open($path, writeV2: true);
            (new SessionStore($writer))->start('s', 'test');
            $input = ['messages' => [str_repeat('ü', 512)]];
            $writer->append(new Event('agent-session:s', 'session.model_called', $input, 2));
            $writer->append(new Event('agent-session:s', 'session.model_called', $input, 3));
            $original = file_get_contents($path);
            self::assertStringContainsString('"mode":"delta"', $original);
            $session = SessionStores::forPromotion(new DIContainer(), $root);
            self::assertSame($input, $session->stream('s')[2]->payload);
            $messages = [['role' => 'user', 'content' => 'Read']];
            $session->recordModelCall('s', ModelCallIntake::fromChannelPayload('http://fixture.invalid', ['model' => 'fixture', 'messages' => $messages]));
            $after = file_get_contents($path);
            self::assertStringStartsWith($original, $after);
            $last = json_decode(trim(substr($after, \strlen($original))), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('session.model_called', $last['type']);
            self::assertSame($messages, $last['payload']['messages']);
            self::assertArrayNotHasKey('v', $last);
            self::assertArrayNotHasKey('codec', $last);
        } finally {
            unlink($path);
            rmdir(dirname($path));
            rmdir($root);
        }
    }

    private static function assertCorrupt(AnswerVerdict $verdict): void
    {
        self::assertSame('indeterminate', $verdict->status);
        self::assertSame('corrupt_event_evidence', $verdict->reason);
        self::assertSame(hash('sha256', self::CANDIDATE), $verdict->candidateSha256);
        self::assertSame([], $verdict->evidence);
    }
}
