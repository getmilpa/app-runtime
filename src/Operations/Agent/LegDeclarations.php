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
use Milpa\AiGateway\LlmService;
use Milpa\AppRuntime\Agent\DeliveryExpectation;
use Milpa\AppRuntime\Agent\DeliveryScope;
use Milpa\AppRuntime\Agent\DiagnosticContract;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\ReportTaskContract;
use Milpa\AppRuntime\Support\AppRoot;
use Milpa\Command\InvocationContext;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;

/**
 * What a caller declares its session must produce: a report task, a diagnosis, a delivery.
 *
 * Judged whole before any session changes and before the provider is called, and recorded only once the session is
 * open. Scope belongs to the caller, never to answer prose or to the arguments of the model's last evidence read.
 */
final readonly class LegDeclarations
{
    /** The declarations that cannot share a session with a diagnosis or a report task. */
    private const DELIVERY = ['delivery', 'expectation', 'deliveryCandidate'];

    /**
     * @param array<string, mixed>|null $diagnostic    the criterion declared now
     * @param array<string, mixed>|null $expectation   the expected delivery declared now
     * @param string|null               $candidate     the workspace bound now to that expectation
     * @param string                    $candidateRoot the app that workspace belongs to
     * @param array<string, mixed>|null $delivery      the complete delivery scope declared now, when none stands
     */
    private function __construct(
        private string $session,
        private ?array $diagnostic,
        private ?array $expectation,
        private ?string $candidate,
        private string $candidateRoot,
        private ?array $delivery,
    ) {
    }

    /**
     * Judge everything this leg declares against what its session already stands on.
     *
     * @param array<string, mixed> $input
     *
     * @throws \Throwable with the sentence to hand the caller, when a declaration cannot stand
     */
    public static function judge(array $input, string $session, ?SessionStore $store, AgentHost $host, HouseAccess $house, ModelCredential $credential): self
    {
        if (self::declares($input, ['expectation', 'deliveryCandidate'])) {
            self::events($host);
        }
        $rows = $store === null ? [] : $store->stream($session);
        self::judgeReportTask($input, $rows, $session, $host);
        $diagnostic = self::judgeDiagnostic($input, $rows, $session, $host, $credential);

        $standing = DeliveryExpectation::read($rows, $session);
        $expected = \array_key_exists('expectation', $input) ? DeliveryExpectation::validate($rows, $session, $input['expectation']) : null;
        $candidate = null;
        $root = '';
        if (\array_key_exists('deliveryCandidate', $input)) {
            $candidate = $input['deliveryCandidate'];
            if (!\is_string($candidate) || preg_match('/\Aw[a-f0-9]{12,32}\z/', $candidate) !== 1) {
                throw new \InvalidArgumentException('deliveryCandidate requires a native workspace identifier.');
            }
            $root = AppRoot::of($house->container, 'agent');
            DeliveryScope::forCandidate($root, $rows, $session, $candidate);
        }
        if (\array_key_exists('delivery', $input) && ($standing !== null || $expected !== null || $candidate !== null)) {
            throw new \InvalidArgumentException('Use expectation and deliveryCandidate, or a complete legacy delivery; do not mix them.');
        }

        return new self($session, $diagnostic, $expected, $candidate, $root, self::judgeDelivery($input, $rows, $session, $host));
    }

    /**
     * Write down what was judged, in the session it was judged for.
     */
    public function record(AgentHost $host, ?InvocationContext $caller): void
    {
        $by = ObservedExecutor::fromContext($caller);
        $task = $host->reportTask();
        if ($task !== null) {
            ReportTaskContract::record(self::events($host), $task, $by);
        }
        if ($this->diagnostic !== null) {
            DiagnosticContract::record(self::events($host), $this->session, $this->diagnostic, $by);
        }
        if ($this->expectation !== null) {
            DeliveryExpectation::record(self::events($host), $this->session, $this->expectation, $by);
        }
        if ($this->candidate !== null) {
            DeliveryScope::recordCandidate(self::events($host), $this->session, $this->candidateRoot, $this->candidate, $by);
        }
        if ($this->delivery !== null) {
            DeliveryScope::record(self::events($host), $this->session, $this->delivery, $by);
        }
    }

    /**
     * A session opened as a report task continues only through its trusted host, and mixes with nothing else.
     *
     * @param array<string, mixed> $input
     * @param list<Event>          $rows
     */
    private static function judgeReportTask(array $input, array $rows, string $session, AgentHost $host): void
    {
        $standing = ReportTaskContract::read($rows, $session);
        $task = $host->reportTask();
        if ($task === null) {
            if ($standing !== null) {
                throw new \InvalidArgumentException('report_task_requires_host_entry');
            }

            return;
        }
        if ($host->events() === null || !$host->admits(GatewayFeature::AnswerJudge)) {
            throw new \RuntimeException('report_task_requires_store_and_judge');
        }
        if ($task->session !== $session) {
            throw new \InvalidArgumentException('report_task_foreign_session');
        }
        if (self::declares($input, ['diagnostic', ...self::DELIVERY])) {
            throw new \InvalidArgumentException('report_task_mixed_contract');
        }
        ReportTaskContract::validate($rows, $task);
    }

    /**
     * The diagnostic criterion declared now, or null — judged with whatever the session already stands on.
     *
     * @param array<string, mixed> $input
     * @param list<Event>          $rows
     *
     * @return array<string, mixed>|null
     */
    private static function judgeDiagnostic(array $input, array $rows, string $session, AgentHost $host, ModelCredential $credential): ?array
    {
        $standing = DiagnosticContract::read($rows, $session);
        $asked = \array_key_exists('diagnostic', $input) ? DiagnosticContract::validate($rows, $session, $input['diagnostic']) : null;
        $criterion = $asked ?? $standing['criterion'] ?? null;
        if ($criterion === null) {
            return null;
        }
        if ($host->events() === null || !$host->admits(GatewayFeature::AnswerJudge)) {
            throw new \RuntimeException('A diagnostic requires a durable event store and an answer-judge capable gateway.');
        }
        if (self::declares($input, self::DELIVERY)) {
            throw new \InvalidArgumentException('Use a separate session for diagnosis and work delivery.');
        }
        if (isset($criterion['output'])) {
            if (!$host->admits(GatewayFeature::StructuredOutput)) {
                throw new \RuntimeException('Diagnostic output requires a structured-output gateway and a format-aware agent intake.');
            }
            // The provider's effective support is judged before any session change or model call.
            $format = DiagnosticContract::outputFormat($criterion)
                ?? throw new \RuntimeException('The declared diagnostic output format is unavailable.');
            (new LlmService($credential->key, $credential->model, $credential->provider))->withStructuredOutput($format);
        }

        return $asked;
    }

    /**
     * The delivery scope declared now, or null when none is or the same one already stands.
     *
     * @param array<string, mixed> $input
     * @param list<Event>          $rows
     *
     * @return array<string, mixed>|null
     */
    private static function judgeDelivery(array $input, array $rows, string $session, AgentHost $host): ?array
    {
        $asked = \array_key_exists('delivery', $input) ? DeliveryScope::parse($input['delivery']) : null;
        $standing = DeliveryScope::read($rows, $session);
        if ($asked !== null && $host->events() === null) {
            throw new \RuntimeException('A delivery declaration requires a durable session event store.');
        }
        if ($asked !== null && $standing !== null && $asked !== $standing['scope']) {
            throw new \InvalidArgumentException('The delivery scope is immutable; use a new session for another delivery.');
        }

        return $standing === null ? $asked : null;
    }

    /** The log a declaration is written to, or the refusal of one that has nowhere to be written. */
    private static function events(AgentHost $host): EventStoreInterface
    {
        return $host->events()
            ?? throw new \RuntimeException('A delivery expectation or binding requires a durable session event store.');
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $names
     */
    private static function declares(array $input, array $names): bool
    {
        return array_intersect($names, array_keys($input)) !== [];
    }
}
