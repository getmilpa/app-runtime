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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\DiagnosticContract;
use Milpa\AppRuntime\Agent\ReportTaskContract;
use Milpa\AppRuntime\Agent\SessionDiagnosticJudge;
use Milpa\AppRuntime\Agent\SessionReportTaskJudge;

/**
 * The native judgments a final answer must carry: one per contract its session declared, made of THIS answer in THIS run.
 */
final readonly class AnswerJudgments
{
    /**
     * @param list<array{contract: array<string, mixed>, event: string, missing: string}> $owed
     * @param int                                                                         $since the last event before the run
     */
    private function __construct(private ?SessionStore $store, private string $session, private array $owed, private int $since)
    {
    }

    /** Read what the session declares before the run starts. */
    public static function owedBy(?SessionStore $store, string $session, bool $reportTask): self
    {
        $rows = $store === null ? [] : $store->stream($session);
        $diagnostic = DiagnosticContract::read($rows, $session);
        $task = $reportTask ? ReportTaskContract::read($rows, $session) : null;
        $owed = [];
        if ($task !== null) {
            $owed[] = ['contract' => $task, 'event' => SessionReportTaskJudge::EVENT, 'missing' => 'report_task_missing_current_judgment'];
        }
        if ($diagnostic !== null) {
            $owed[] = ['contract' => $diagnostic, 'event' => SessionDiagnosticJudge::EVENT, 'missing' => 'The diagnostic has no current native answer judgment.'];
        }

        return new self($store, $session, $owed, $rows === [] ? 0 : $rows[array_key_last($rows)]->seq);
    }

    /**
     * Require each one: exactly one judgment since the run started, accepted, of these exact bytes and that criterion.
     *
     * @param array<string, mixed>|null $verdict what the producer reported about this answer
     *
     * @throws \RuntimeException naming the judgment that is missing
     */
    public function require(string $answer, ?array $verdict): void
    {
        foreach ($this->owed as $owed) {
            $judged = array_values(array_filter(
                $this->store?->stream($this->session) ?? [],
                fn (object $event): bool => $event->seq > $this->since && $event->type === $owed['event'],
            ));
            if (\count($judged) !== 1 || ($verdict['status'] ?? null) !== 'accepted'
                || $judged[0]->payload !== ['candidate' => $answer, 'verdict' => $verdict]
                || ($verdict['candidateSha256'] ?? null) !== hash('sha256', $answer)
                || ($verdict['evidence']['criterionSha256'] ?? null) !== $owed['contract']['sha256']) {
                throw new \RuntimeException($owed['missing']);
            }
        }
    }
}
