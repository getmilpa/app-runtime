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

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Operations\Session\CallDecider;
use Milpa\AppRuntime\Operations\Session\CallSignature;
use Milpa\AppRuntime\Operations\Session\EnvelopeAnswer;
use Milpa\AppRuntime\Operations\Session\GrantNotice;
use Milpa\AppRuntime\Operations\Session\IdentityDescriptors;
use Milpa\AppRuntime\Operations\Session\IdentityInvites;
use Milpa\AppRuntime\Operations\Session\IdentityRecognitions;
use Milpa\AppRuntime\Operations\Session\SeatAdmissions;
use Milpa\AppRuntime\Operations\Session\SeatDescriptors;
use Milpa\AppRuntime\Operations\Session\SeatGrants;
use Milpa\AppRuntime\Operations\Session\SessionActDescriptors;
use Milpa\AppRuntime\Operations\Session\SessionAnswers;
use Milpa\AppRuntime\Operations\Session\SessionBoard;
use Milpa\AppRuntime\Operations\Session\SessionContinuation;
use Milpa\AppRuntime\Operations\Session\SessionHouse;
use Milpa\AppRuntime\Operations\Session\SessionOwnership;
use Milpa\AppRuntime\Operations\Session\SessionPages;
use Milpa\AppRuntime\Operations\Session\SessionReadDescriptors;
use Milpa\AppRuntime\Operations\Session\SessionReadings;
use Milpa\AppRuntime\Operations\Session\SessionSettings;
use Milpa\AppRuntime\Operations\Session\SessionTarget;
use Milpa\AppRuntime\Operations\Session\VerbAdmission;
use Milpa\AppRuntime\Operations\Session\WhoAnswers;
use Milpa\AppRuntime\Standing\StandingOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Command\CommandProvider;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;

/**
 * The other side of the pause: see the sessions, read one, and ANSWER it (P16.4/P16.5) — and decide whom the house
 * recognizes, which is what gives an answer its name.
 *
 * What this class owns is the CATALOGUE: which operations the group brings and in what order. Each one is declared in
 * a descriptor under `Session/`, and what it runs lives in the collaborator the descriptor names.
 */
final class SessionOperations implements CommandProvider
{
    /** The operations of this provider that need nothing of `milpa/agent` (greenhouse decisions/0498). */
    private const array WITHOUT_THE_AGENT = ['identity:enroll', 'identity:revoke', 'identity:bootstrap', 'identity:invite'];

    /** Hold the app's container; nothing is read from it until an operation runs. */
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /**
     * The session operations this group brings to the registry.
     *
     * They are returned instead of registering themselves: whoever assembles the registry decides which groups enter
     * and with what authority, and a group that registered itself would take that decision away.
     *
     * WHAT CANNOT BE DONE IS NOT OFFERED. `milpa/agent` is opt-in, and announcing an operation that can only answer
     * «this app does not have…» teaches that the listing lies; `coa capabilities` is where what is MISSING is seen.
     * EXCEPT IDENTITY (greenhouse decisions/0498): recognizing, revoking and inviting read and write the identity
     * ledger and nothing of the agent's — gating them made a fresh house install the agent before anybody could be
     * enrolled (evidence/1024, B3). AND STANDING GRANTS, for the same reason (greenhouse decisions/0615).
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        $operations = $this->declared();

        return [
            ...(Capabilities::installed('agent') ? $operations : self::withoutTheAgent($operations)),
            ...(new StandingOperations($this->container))->operations(),
        ];
    }

    /**
     * What this provider offers a house without `milpa/agent`: the identity operations, and nothing that
     * needs a session (greenhouse decisions/0498).
     *
     * @param list<Operation> $operations
     *
     * @return list<Operation>
     */
    public static function withoutTheAgent(array $operations): array
    {
        return array_values(array_filter(
            $operations,
            static fn (Operation $op): bool => \in_array($op->name, self::WITHOUT_THE_AGENT, true),
        ));
    }

    /** @return list<Operation> in the order the catalogue lists them */
    private function declared(): array
    {
        $house = new SessionHouse($this->container);
        $signature = new CallSignature($house);
        $decider = new CallDecider($house, $signature);
        [$read, $act] = self::ofSessions($house, $signature);
        $invites = new IdentityInvites($house, $signature, $decider);
        $identity = new IdentityDescriptors(new IdentityRecognitions($house, $signature), $invites);
        $notice = new GrantNotice($house);
        $seat = new SeatDescriptors(new SeatGrants($house, $decider, new VerbAdmission($notice), $notice), new SeatAdmissions($house, $decider), $invites);

        return [
            $read->sessions(),
            $read->show(),
            $act->mode(),
            $act->goal(),
            $read->timeline(),
            $read->observe(),
            $read->argument(),
            $read->result(),
            $act->answer(),
            $read->board(),
            $act->discard(),
            $act->own(),
            $identity->enroll(),
            $seat->grant(),
            $identity->revoke(),
            $identity->bootstrap(),
            $identity->invite(),
            $seat->seat(),
            $seat->admit(),
            $seat->withdraw(),
            $seat->seats(),
            $seat->accept(),
        ];
    }

    /** @return array{0: SessionReadDescriptors, 1: SessionActDescriptors} the reads and the acts of a session */
    private static function ofSessions(SessionHouse $house, CallSignature $signature): array
    {
        $target = new SessionTarget($house);
        $who = new WhoAnswers($house);
        $continuation = new SessionContinuation($house);

        return [
            new SessionReadDescriptors(new SessionReadings($house, $target), new SessionPages($house), new SessionBoard($target)),
            new SessionActDescriptors(
                new SessionSettings($target),
                new SessionAnswers($house, $target, $who, $continuation, new EnvelopeAnswer($who, $continuation)),
                new SessionOwnership($house, $signature),
            ),
        ];
    }
}
