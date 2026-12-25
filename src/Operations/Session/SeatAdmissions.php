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

use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\BuiltVerb;
use Milpa\AppRuntime\Agent\CapabilityAdmissions;
use Milpa\AppRuntime\Agent\MissingAdmission;
use Milpa\AppRuntime\Identity\EnrollmentLine;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityKey;
use Milpa\AppRuntime\Identity\ResidentSeat;
use Milpa\ToolRuntime\Contracts\ToolContext;

/** What persons admitted to a seat of the capabilities built here: read it, add one, take one back (greenhouse decisions/0590). */
final readonly class SeatAdmissions
{
    /** Hold the house whose ledger is written and the judge of who decides. */
    public function __construct(private SessionHouse $house, private CallDecider $decider)
    {
    }

    /**
     * Admit to a seat one scope of a built capability with no refusal in front — or refuse (greenhouse
     * decisions/0597).
     *
     * WHO: a principal proven for THIS call. WHICH SEAT: a live key of the ledger that principal answers for — and
     * never the principal's own key. WHAT: the one scope of one capability whose contract, as the house has it NOW,
     * gives the digest `admits`. Nothing else is read from the caller: no capability, no scope.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function admit(array $input, ?ToolContext $authority): array
    {
        $seat = CallInput::text($input, 'seat');
        $admits = CallInput::text($input, 'admits');
        if ($seat === '' || $admits === '') {
            return ['ok' => false, 'error' => 'which seat, and the digest of which contract? `seat` and `admits` are required — `identity:seats` shows both; nothing was admitted'];
        }
        $decider = $this->decider->of('identity:admit', ['seat' => $seat, 'admits' => $admits], CapabilityAdmissions::INTENT_SESSION, $input['assertion'] ?? null, $authority, 'admitted');
        if (\is_array($decider)) {
            return $decider;
        }
        $kernel = $this->house->kernel();
        if ($kernel === null) {
            return ['ok' => false, 'error' => 'this app has no ledger to admit anything in; nothing was admitted'];
        }

        $ledger = SessionHouse::ledger($kernel->root());
        try {
            return self::seatRefusal($ledger, $seat, $decider, 'admitted')
                ?? self::admitByDigest($ledger, new CapabilityAdmissions($ledger, BuiltCapabilities::of($kernel)), $seat, $admits, $decider);
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was admitted: ' . $e->getMessage()];
        }
    }

    /**
     * Take ONE admission back from a seat — or refuse (greenhouse decisions/0590, rule 12).
     *
     * It only removes authority, so it asks no reading and no digest: it names what the seat HOLDS, as
     * `identity:seats` lists it. The seat's own scopes and its other admissions are not touched, and the ledger keeps
     * who withdrew, when, and which verbs it had opened.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function withdraw(array $input, ?ToolContext $authority): array
    {
        $seat = CallInput::text($input, 'seat');
        $capability = CallInput::text($input, 'capability');
        $scope = CallInput::text($input, 'scope');
        if ($seat === '' || $capability === '' || $scope === '') {
            return ['ok' => false, 'error' => 'which admission? `seat`, `capability` and `scope` are required — `identity:seats` lists what each seat holds; nothing was withdrawn'];
        }
        $decider = $this->decider->of('identity:withdraw', ['seat' => $seat, 'capability' => $capability, 'scope' => $scope], CapabilityAdmissions::WITHDRAW_INTENT_SESSION, $input['assertion'] ?? null, $authority, 'withdrawn');
        if (\is_array($decider)) {
            return $decider;
        }
        $kernel = $this->house->kernel();
        if ($kernel === null) {
            return ['ok' => false, 'error' => 'this app has no ledger to withdraw anything from; nothing was withdrawn'];
        }

        $ledger = SessionHouse::ledger($kernel->root());
        // A verb admitted by itself is listed as «(no scope) <verb>» and kept under another spelling: both name it.
        $spelled = '(no scope) ';
        $key = str_starts_with($scope, $spelled) ? BuiltVerb::ITSELF . substr($scope, \strlen($spelled)) : $scope;
        try {
            $refused = self::seatRefusal($ledger, $seat, $decider, 'withdrawn');
            if ($refused !== null) {
                return $refused;
            }
            $taken = $ledger->withdraw($seat, $capability, $key, $decider);
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'nothing was withdrawn: ' . $e->getMessage()];
        }

        return $taken === null
            ? ['ok' => false, 'error' => \sprintf('«%s» of «%s» is not admitted to that seat — `identity:seats` lists what it holds; nothing was withdrawn', $scope, $capability)]
            : [
                'ok' => true,
                'fingerprint' => $seat,
                'capability' => $capability,
                'withdrawn' => MissingAdmission::spelled($key),
                'verbs' => $taken['verbs'],
                'authorized_by' => $decider,
                'at' => $taken['at'],
            ];
    }

    /**
     * The seats the caller answers for, with what each holds. The terminal's operator — whoever holds every scope —
     * reads them all; a person reads the line they enrolled.
     *
     * @return array{ok: bool, seats?: list<array<string, mixed>>, error?: string}
     */
    public function seats(?ToolContext $authority): array
    {
        $kernel = $this->house->kernel();
        if ($kernel === null) {
            return ['ok' => false, 'error' => 'this app has no kernel, so it has no ledger of seats to read'];
        }
        $principal = $authority === null || $authority->hasScope('*') ? null : (string) $authority->principal;
        try {
            return ['ok' => true, 'seats' => ResidentSeat::holdings($kernel->root(), $principal, BuiltCapabilities::of($kernel))];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => 'the seats could not be read: ' . $e->getMessage()];
        }
    }

    /** @return array<string, mixed> */
    private static function admitByDigest(FileEnrollmentStore $ledger, CapabilityAdmissions $admissions, string $seat, string $admits, string $decider): array
    {
        $group = $admissions->groupByDigest($admits);
        if ($group === null) {
            return ['ok' => false, 'error' => \sprintf(
                '«%s» is the digest of no scope of a capability this house has now — its contract moved since it was read, or it was never one; read it again with identity:seats; nothing was admitted',
                $admits,
            )];
        }
        $permission = MissingAdmission::spelled($group['scope']);
        $notAdmissible = $admissions->card($seat, $group['capability'], $group['scope'])['not_admissible'] ?? null;
        if ($notAdmissible !== null) {
            return ['ok' => false, 'error' => VerbAdmission::notAdmissible($notAdmissible, $permission, $group['capability'])];
        }
        // In works or admitted, never both (rule 10): who holds the building permit now loses it in that write.
        $closed = $ledger->permitHolders($group['capability']);
        if (!$ledger->admit($seat, $group['capability'], $group['scope'], $group['verbs'], $decider)) {
            return ['ok' => false, 'error' => 'the seat has no live recognition to admit anything to; nothing was admitted'];
        }

        return [
            'ok' => true,
            'fingerprint' => $seat,
            'capability' => $group['capability'],
            'granted' => $permission,
            'admitted' => array_keys($group['verbs']),
            'contract' => $group['contract'],
            // Read after the write: an admission gives the seat no word, and takes one — its building permit.
            'scopes' => $ledger->scopesFor($seat) ?? [],
            'authorized_by' => $decider,
            'closed' => $closed,
        ];
    }

    /**
     * Why this principal decides nothing about that seat, or null when they answer for it.
     *
     * @param 'admitted'|'withdrawn' $action
     *
     * @return array{ok: false, error: string}|null
     */
    private static function seatRefusal(FileEnrollmentStore $ledger, string $seat, string $decider, string $action): ?array
    {
        if (!IdentityKey::isFingerprint($seat) || $ledger->scopesFor($seat) === null) {
            return ['ok' => false, 'error' => sprintf('«%s» is no seat of this house — a live key its ledger enrolled; nothing was %s', $seat, $action)];
        }
        $own = EnrollmentLine::keyOf($decider);
        $itself = $own !== null && IdentityKey::normalize($own) === IdentityKey::normalize($seat);

        return match (true) {
            !$itself && (new EnrollmentLine($ledger))->answersFor($decider, $seat) => null,
            $action === 'admitted' => ['ok' => false, 'error' => 'you do not answer for that seat — only the line that enrolled it admits to it, and a seat does not admit itself; nothing was admitted'],
            default => ['ok' => false, 'error' => 'you do not answer for that seat — only the line that enrolled it decides what it holds, and a seat does not decide it for itself; nothing was withdrawn'],
        };
    }
}
