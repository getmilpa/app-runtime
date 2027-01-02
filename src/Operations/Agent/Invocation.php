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
use Milpa\AppRuntime\Agent\HouseGoesOn;
use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Agent\OpenTrials;
use Milpa\Command\InvocationContext;
use Milpa\EventStore\Event;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * An invocation of the agent: the leg the caller asked for, and the ones the house runs after it on its own account.
 */
final readonly class Invocation
{
    /** @param \Closure(array<string, mixed>, ?InvocationContext, ?ToolContext): array<string, mixed> $leg runs one leg ({@see LegRunner}) */
    public function __construct(private AgentHost $host, private HouseAccess $house, private TurnMemo $memo, private \Closure $leg)
    {
    }

    /**
     * Run it, and give back the lease it took whichever way it left (greenhouse decisions/0513 §3).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function run(array $input, ?InvocationContext $caller, ?ToolContext $authority): array
    {
        try {
            return $this->goOn($input, $caller, $authority);
        } finally {
            $this->memo->lease?->release();
            $this->memo->lease = null;
        }
    }

    /**
     * AFTER A PAUSE FOR WINDOW OR FOR STEPS THE HOUSE GOES ON BY ITSELF, UNDER ITS WRITTEN CAP (greenhouse decisions/0604,
     * rule A; {@see HouseGoesOn}): a whole leg of the same session, told why it follows and recorded as the house's before it
     * starts. The pause is not an end, and nothing of it is taken for one. EVERY STEP OF THE INVOCATION COUNTS; what the total
     * bounds is the house going on.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function goOn(array $input, ?InvocationContext $caller, ?ToolContext $authority): array
    {
        $spent = 0;
        $result = $this->resumeAnEcho($input, $caller, $authority, $spent);
        for ($times = 1; ($left = $this->stepsLeft($result, $input['steps'] ?? null, $spent, $times - 1)) !== null; ++$times) {
            $session = (string) $result['session'];
            $why = HouseGoesOn::pause($result);
            $store = $this->host->sessionStore();
            $openTrials = $store === null ? [] : OpenTrials::forSession($store, $session, $this->house->kernel()?->root() ?? $this->house->root());
            $notice = HouseGoesOn::notice($why, $openTrials);
            $events = $this->host->events();
            $events?->append(new Event(
                streamId: SessionStore::PREFIX . $session,
                type: HouseGoesOn::EVENT,
                payload: [
                    'after' => $why,
                    'steps_before' => $spent,
                    'steps_left' => $left,
                    'time' => $times,
                    'cap' => HouseGoesOn::cap($this->house->config()),
                    'by' => 'house',
                    'notice_sha256' => hash('sha256', $notice),
                ],
                seq: $events->nextSeq(),
            ));
            $before = $spent;
            $result = ($this->leg)(['prompt' => $notice, 'session' => $session, 'steps' => $left], $caller, $authority);
            $spent += self::stepsOf($result);
            $result['wentOn'] = ['times' => $times, 'after' => $why, 'stepsBefore' => $before, 'stepsInAll' => $spent];
        }

        return $result;
    }

    /**
     * What is left for the house to go on with after this result, or null when it does not.
     *
     * @param array<string, mixed> $result
     */
    private function stepsLeft(array $result, mixed $asked, int $spent, int $times): ?int
    {
        $session = \is_string($result['session'] ?? null) ? $result['session'] : '';
        $state = $session === '' ? null : $this->host->sessionStore()?->load($session);
        if ($state === null) {
            return null;
        }
        $config = $this->house->config();

        return HouseGoesOn::stepsLeft(
            $result,
            $state->mode,
            $state->question !== null,
            $asked,
            LegWindow::steps($asked, $state->mode, LegWindow::of($config)),
            $spent,
            $times,
            $config,
        );
    }

    /**
     * A turn whose final answer is the house's voice is resumed ONCE (greenhouse decisions/0475).
     *
     * Removing the history's data from the window cured the echo at +52% output and a blind regression (evidence/1010), so the
     * context stays and the echo is caught where it lands. Never with a question pending — that one is a person's — and never
     * twice: a second echo ends the turn with it in view.
     *
     * @param array<string, mixed> $input
     * @param int                  $spent gains the steps of every run made here
     *
     * @return array<string, mixed>
     */
    private function resumeAnEcho(array $input, ?InvocationContext $caller, ?ToolContext $authority, int &$spent): array
    {
        $result = ($this->leg)($input, $caller, $authority);
        $spent += self::stepsOf($result);
        $session = \is_string($result['session'] ?? null) ? $result['session'] : '';
        if ($session === '' || !self::echoes($result)
            || ($result['paused'] ?? false) === true || ($result['termination']['reason'] ?? null) !== 'final_answer'
        ) {
            return $result;
        }

        $again = ($this->leg)(['prompt' => HouseVoice::NUDGE, 'session' => $session] + array_intersect_key($input, ['steps' => true]), $caller, $authority);
        $spent += self::stepsOf($again);
        $again['houseVoiceResumed'] = true;
        if (self::echoes($again)) {
            $again['houseVoiceTwice'] = true;
        }

        return $again;
    }

    /** @param array<string, mixed> $result */
    private static function echoes(array $result): bool
    {
        return \is_string($result['answer'] ?? null) && HouseVoice::speaksIn($result['answer']);
    }

    /** @param array<string, mixed> $result */
    private static function stepsOf(array $result): int
    {
        return \is_int($result['steps'] ?? null) ? $result['steps'] : 0;
    }
}
