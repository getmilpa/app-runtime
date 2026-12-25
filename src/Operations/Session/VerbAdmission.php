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
use Milpa\AppRuntime\Agent\SeatFrontier;

/**
 * Admit to a seat one scope of a capability built in this house, from the refusal that names it — the verbs it opens,
 * each pinned by the contract it has now (greenhouse decisions/0590).
 *
 * The caller already proved who decides and that they answer for the seat. What is left is WHAT they approved:
 * `admits` must be the digest of the contract the frontier shows for this refusal, judged again now. A touch for the
 * plain grant admits nothing; a digest of what the card showed admits nothing once the contract moved; a scope with a
 * verb that does not say what it does is not admitted at all. The seat's scopes do not move.
 *
 * @phpstan-import-type SeatRefusal from SeatFrontier
 */
final readonly class VerbAdmission
{
    /** Hold what the seat's session is told afterwards. */
    public function __construct(private GrantNotice $notice)
    {
    }

    /**
     * Admit what an open refusal of kind `capability` names — or refuse, having written nothing.
     *
     * @param SeatRefusal $refusal the open refusal, with its seat
     *
     * @return array<string, mixed>
     */
    public function admit(array $refusal, string $decider, GrantRequest $request, string $root, SessionStore $store): array
    {
        $capability = (string) ($refusal['capability'] ?? '');
        $contract = (string) ($refusal['contract'] ?? '');
        $verbs = array_column($refusal['opens'] ?? [], 'digest', 'verb');
        $names = implode(', ', array_keys($verbs));
        $why = self::notApproved($refusal, $request, $capability, $contract, $names);
        if ($why !== null) {
            return ['ok' => false, 'error' => $why];
        }

        $seat = $refusal['seat'];
        $ledger = SessionHouse::ledger($root);
        try {
            // In works or admitted, never both (rule 10): who holds the building permit now loses it in that write.
            $closed = $ledger->permitHolders($capability);
            if (!$ledger->admit($seat, $capability, (string) ($refusal['scope'] ?? ''), $verbs, $decider)) {
                return ['ok' => false, 'error' => 'the seat has no live recognition to admit anything to; nothing was admitted'];
            }
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was admitted: ' . $e->getMessage()];
        }

        // The fact resumes the call (decisions/0600): the verb of a built capability does not land by itself, it runs
        // confined to the state it declares, so the seat's next leg opens with it.
        $this->notice->leave(
            $store,
            $request->session,
            $refusal['seq'],
            $refusal['permission'],
            $decider,
            static fn (): array => ['capability' => $capability, 'contract' => $contract],
            \sprintf(
                ' admitted «%s» of the capability «%s» for this seat: its verbs %s, with the contract each has now. Your call #%d (%s) was refused for lacking that; that same call can run now.%s A verb of «%s» that is added or whose contract changes is not admitted until a person admits it.',
                $refusal['permission'],
                $capability,
                $names,
                $refusal['seq'],
                $refusal['tool'],
                // The seat is told what the admission took from it (rule 10): unsaid, it would find out at its next
                // authoring call and read a refusal where it had a permit.
                \in_array($seat, $closed, true)
                    ? \sprintf(' It also closed this seat\'s building permit of «%s»: the capability is admitted now, and changing it takes a person\'s grant over the existing plugin.', $capability)
                    : '',
                $capability,
            ),
        );

        return [
            'ok' => true,
            'fingerprint' => $seat,
            'granted' => $refusal['permission'],
            'capability' => $capability,
            'admitted' => array_keys($verbs),
            'contract' => $contract,
            'scopes' => $ledger->scopesFor($seat) ?? [],
            'authorized_by' => $decider,
            'session_told' => true,
            'closed' => $closed,
        ];
    }

    /** @param SeatRefusal $refusal */
    private static function notApproved(array $refusal, GrantRequest $request, string $capability, string $contract, string $names): ?string
    {
        $permission = $refusal['permission'];

        return match (true) {
            $request->existing !== null => \sprintf('call #%d (%s) was refused a verb of the capability «%s», and `existing` approves write over a plugin — not that; nothing was admitted', $refusal['seq'], $refusal['tool'], $capability),
            $request->admits === null => \sprintf(
                'this admits «%s» of the capability «%s» for the seat — its verbs %s, with the contract each has now, not only call #%d (%s); read what the frontier shows for it and approve it knowingly with admits=%s; nothing was admitted',
                $permission,
                $capability,
                $names,
                $refusal['seq'],
                $refusal['tool'],
                $contract,
            ),
            $request->admits !== $contract => \sprintf(
                '«%s» is not the contract «%s» of «%s» has now (%s: %s) — it moved since it was shown, or it was never this one; read it again; nothing was admitted',
                $request->admits,
                $permission,
                $capability,
                $contract,
                $names,
            ),
            ($refusal['not_admissible'] ?? null) !== null => self::notAdmissible($refusal['not_admissible'], $permission, $capability),
            default => null,
        };
    }

    /** A scope of a capability is admitted whole, so one verb that does not say what it does holds all of it. */
    public static function notAdmissible(string $why, string $permission, string $capability): string
    {
        return \sprintf('%s, and a scope of a capability is admitted whole: «%s» of «%s» cannot be admitted until it does; nothing was admitted', $why, $permission, $capability);
    }
}
