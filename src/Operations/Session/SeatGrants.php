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

namespace Milpa\AppRuntime\Operations\Session;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\OpenedWorks;
use Milpa\AppRuntime\Agent\SeatFrontier;
use Milpa\AppRuntime\Identity\IdentityEnrollment;
use Milpa\AppRuntime\Identity\IdentityInvitations;
use Milpa\AppRuntime\Identity\IdentityNotRooted;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * A person grants a seat the scope one of its recorded refusals names (greenhouse decisions/0493).
 *
 * A missing scope stays a refusal (decisions/0317); this is the human deciding it. Three things must hold. WHO: a
 * principal proven for THIS call ({@see CallDecider}). WHICH SEAT: the verified key that opened the session, live in
 * the ledger, and one that principal answers for. WHAT: the scope the authoring policy still refuses for the recorded
 * call, judged again now — never a scope the caller names. The seat is re-recognized with that one scope added.
 *
 * @phpstan-import-type SeatRefusal from SeatFrontier
 */
final readonly class SeatGrants
{
    /** Hold the house, the judge of who decides, the admission of a built verb and what the session is told. */
    public function __construct(
        private SessionHouse $house,
        private CallDecider $decider,
        private VerbAdmission $admission,
        private GrantNotice $notice,
    ) {
    }

    /**
     * Grant what one open refusal lacks — or refuse, having written nothing.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function grant(array $input, ?ToolContext $authority): array
    {
        $request = GrantRequest::read($input);
        if (\is_array($request)) {
            return $request;
        }
        $decider = $this->decider->of('identity:grant', $request->call(), $request->session, $input['assertion'] ?? null, $authority, 'granted');
        if (\is_array($decider)) {
            return $decider;
        }
        $kernel = $this->house->kernel();
        $store = $this->house->sessions();
        if ($kernel === null || $store === null) {
            return ['ok' => false, 'error' => 'this app has no ledger or session store to judge a grant against'];
        }

        $frontier = SeatFrontier::forRoot($kernel->root(), $store, BuiltCapabilities::of($kernel));
        $why = self::nothingToDecide($frontier, $decider, $request->session);
        if ($why !== null) {
            return ['ok' => false, 'error' => $why];
        }
        $refusal = $frontier->refusal($request->session, $request->seq);
        if ($refusal === null) {
            return ['ok' => false, 'error' => 'that call is not an open refusal — nothing it lacks remains to grant; nothing was granted'];
        }
        if (($refusal['kind'] ?? null) === 'capability') {
            return $this->admission->admit($refusal, $decider, $request, $kernel->root(), $store);
        }
        $why = self::notApprovedKnowingly($refusal, $request);

        return $why !== null
            ? ['ok' => false, 'error' => $why]
            : $this->widen($refusal, $decider, $kernel->root(), $store, $request->session);
    }

    /**
     * «THIS SESSION HAS NO SEAT» AND «YOU ARE NOT OF ITS LINE» ARE TWO FACTS (greenhouse decisions/0609, I3). The key
     * that founded a house was told the second of a session a person had opened (evidence/1175): the sentence for a
     * stranger, about a seat that does not exist. Neither grants anything; each says what is true.
     */
    private static function nothingToDecide(SeatFrontier $frontier, string $decider, string $session): ?string
    {
        return match (true) {
            $frontier->seatOf($session) !== null => $frontier->answersFor($decider, $session)
                ? null
                : 'you do not answer for this session\'s seat — only the line that enrolled it may decide its frontier; nothing was granted',
            $frontier->openedByAPerson($session) => \sprintf(
                'session «%s» has no seat — a person opened it, with a passkey, and a grant is given to a seat: there is nothing here to grant, for anyone.'
                    . ' What works today: seat a resident, and grant it the scope when it asks; nothing was granted',
                $session,
            ),
            default => \sprintf('session «%s» has no seat — no verified key of an enrolled seat opened it, and a grant is given to a seat: there is nothing here to grant; nothing was granted', $session),
        };
    }

    /**
     * Write over work the house already has is an informed act, never one touch (decisions/0510): the decider repeats
     * the plugin's name, and that name travelled inside what the passkey or the signature approved. And what else it
     * does (decisions/0590, rule 10): over a capability persons admitted, it reopens the works.
     *
     * @param SeatRefusal $refusal
     */
    private static function notApprovedKnowingly(array $refusal, GrantRequest $request): ?string
    {
        if ($request->admits !== null) {
            return \sprintf('call #%d (%s) was refused a scope of authoring, and `admits` admits nothing about that; nothing was granted', $refusal['seq'], $refusal['tool']);
        }
        $plugin = (string) $refusal['plugin'];
        $suspends = \count($refusal['suspends'] ?? []);

        return match (true) {
            $refusal['consent'] === 'informed' && $request->existing !== $refusal['plugin'] => \sprintf(
                // WHAT WILL NO LONGER BE ASKED IS SAID BEFORE THE ACT (greenhouse decisions/0602): a consent that
                // covers more than the person read is not a consent.
                'granting «%s» opens write over the existing plugin «%s» — all of its work, not only call #%d (%s)%s%s. In this session the house will then write inside «%s» without asking you again about each piece; approve it knowingly with existing=%s; nothing was granted',
                $refusal['permission'],
                $plugin,
                $refusal['seq'],
                $refusal['tool'],
                $refusal['named'] ? '' : ', and the task does not name it',
                $suspends === 0 ? '' : \sprintf(
                    '. «%s» is admitted to %d %s: what was admitted is suspended while that permit stands, and the next admission closes it',
                    $plugin,
                    $suspends,
                    $suspends === 1 ? 'seat' : 'seats',
                ),
                $plugin,
                $plugin,
            ),
            $refusal['consent'] === 'touch' && $request->existing !== null => \sprintf('«%s» is not a plugin this refusal would open existing work in; nothing was granted', $request->existing),
            default => null,
        };
    }

    /**
     * Re-recognize the seat with the one scope the refusal names; the ledger keeps the state it replaces.
     *
     * @param SeatRefusal $refusal
     *
     * @return array<string, mixed>
     */
    private function widen(array $refusal, string $decider, string $root, SessionStore $store, string $session): array
    {
        $ledger = SessionHouse::ledger($root);
        $scopes = [...($ledger->scopesFor($refusal['seat']) ?? []), $refusal['permission']];
        try {
            $enrolled = (new IdentityEnrollment(IdentityInvitations::rootFor($root)))
                ->enroll($refusal['seat'], array_values(array_unique($scopes)), $decider);
            // One more scope for a standing seat is not a list somebody typed: what persons admitted to it stays.
            $ledger->recordAndReport($enrolled, keepAdmissions: true);
        } catch (IdentityNotRooted $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was granted: ' . $e->getMessage()];
        }

        $plugin = $refusal['plugin'];
        $this->notice->leave(
            $store,
            $session,
            $refusal['seq'],
            $refusal['permission'],
            $enrolled->authorizedBy,
            // OVER EXISTING WORK, WHAT IT OPENED (greenhouse decisions/0602): the plugin, the seat, and how many
            // times that seat's permit had been closed — all the intent contract reads later.
            static fn (): array => $refusal['consent'] === 'informed' && $plugin !== null ? OpenedWorks::fact($ledger, $refusal['seat'], $plugin) : [],
            sprintf(
                ' granted this seat the scope «%s». Your call #%d (%s) was refused for lacking it; that same call can run now. Nothing else changed.',
                $refusal['permission'],
                $refusal['seq'],
                $refusal['tool'] . ($plugin === null ? '' : ' plugin=' . $plugin),
            ),
        );

        return [
            'ok' => true,
            'fingerprint' => $enrolled->fingerprint,
            'granted' => $refusal['permission'],
            'scopes' => $enrolled->scopes,
            'authorized_by' => $enrolled->authorizedBy,
            'session_told' => true,
            'suspended' => $refusal['suspends'] ?? [],
        ];
    }
}
