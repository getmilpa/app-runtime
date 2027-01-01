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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\SessionPolicy;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AffirmativeAnswer;
use Milpa\AppRuntime\Agent\SessionCallAuthorization;
use Milpa\AppRuntime\Agent\SessionGateQuestions;
use Milpa\AppRuntime\Agent\SessionToolIntent;
use Milpa\AppRuntime\Agent\SessionWorkspaceEvidence;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\ProfileComposition;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * A named target identifies a proposal while authorization covers the arguments and the effective profile.
 */
final class SessionCallAuthorizationTest extends TestCase
{
    private SessionStore $store;
    private Operation $operation;

    protected function setUp(): void
    {
        $this->store = new SessionStore(new InMemoryEventStore());
        $this->store->start('s', 'Archive Notes.');
        $this->operation = new Operation(
            'notes:archive',
            'Archive a note.',
            static fn (): array => [],
            mutating: true,
            namedTarget: 'name',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Compensatable,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );
    }

    public function testIntentChecksTheCurrentPetitionStandingGoalAndDeclaredDeliveryBeforeAsking(): void
    {
        [$intent] = $this->judges();
        self::assertSame('name', $intent->namedTarget($this->operation));
        self::assertNull($intent->namedTarget(new \stdClass()));
        self::assertNull($intent->unconfirmedTarget($this->operation, ['name' => 'Notes']));
        self::assertNull($intent->unconfirmedTarget($this->operation, ['name' => 'Ledger']));
        self::assertNull($intent->unconfirmedTarget($this->operation, ['name' => 'Report'], 'Report'));
        self::assertSame(' Report ', $intent->unconfirmedTarget($this->operation, ['name' => ' Report ']));
        self::assertNull($intent->unconfirmedTarget($this->operation, ['name' => ' ']));
        self::assertNull($intent->unconfirmedTarget($this->operation, ['name' => 23]));
        self::assertNull($intent->unconfirmedTarget($this->operation, []));
        self::assertNull($this->store->load('s')?->question);
    }

    public function testTheSameIntentCanAnswerAnExactCallButCannotAuthorizeAChangedArgument(): void
    {
        $args = ['name' => 'Report', 'year' => 2025];
        [$intent, , $questions] = $this->judges();
        self::assertSame('Report', $intent->unconfirmedTarget($this->operation, $args));
        $question = $questions->target($this->operation, $args, 'Report');
        $questions->pause($question);
        $this->store->answer('s', $question->id, AffirmativeAnswer::YES);

        [$confirmed, $authorization] = $this->judges();
        $profile = $this->operation->effectCeiling();
        $composition = new ProfileComposition($profile, []);
        self::assertTrue($confirmed->exact($this->operation, $args));
        self::assertTrue($confirmed->admits($this->operation, $args, $profile));
        self::assertFalse($confirmed->admits($this->operation, $args, EffectProfile::unclassified()));
        self::assertNull($authorization->decide($this->operation, $args, $composition, null, [$this->operation]));
        self::assertNull($this->store->load('s')?->question);

        $changed = ['name' => 'Report', 'year' => 2026];
        self::assertNull($confirmed->unconfirmedTarget($this->operation, $changed));
        self::assertFalse($confirmed->exact($this->operation, $changed));
        self::assertNotNull($authorization->decide($this->operation, $changed, $composition, null, [$this->operation]));
        $pending = $this->store->load('s')?->question;
        self::assertSame('permission', $pending?->reason);
        self::assertSame($changed, json_decode((string) $pending?->why, true, flags: \JSON_THROW_ON_ERROR)['arguments']);
    }

    public function testOnlyTheComposedMutationIsComparedWithTheCurrentPolicy(): void
    {
        [, $authorization] = $this->judges();
        $args = ['name' => 'Ledger'];
        self::assertFalse($authorization->capabilityConfirmed($args, [$this->operation]));
        self::assertNull($authorization->decide($this->operation, $args, new ProfileComposition(EffectProfile::readOnly(), []), null, [$this->operation]));
        self::assertNull($this->store->load('s')?->question);
        $persistent = new ProfileComposition($this->operation->effectCeiling(), []);
        self::assertNotNull($authorization->decide($this->operation, $args, $persistent, null, [$this->operation]));
        self::assertSame('perm:notes:archive', $this->store->load('s')?->question?->id);
    }

    public function testPluralTargetsFailClosedRequireEveryItemAndReplayWithoutLooping(): void
    {
        $batchOp = new Operation(
            'notes:archive',
            'Archive one or more notes.',
            static fn (): array => [],
            mutating: true,
            namedTarget: 'operation',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Compensatable,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );

        [$intent, , $questions] = $this->judges();

        // Plural argument MUST NOT bypass unconfirmedTarget when singular key is absent.
        $args = ['operations' => ['a:one', 'b:two']];
        self::assertSame('a:one, b:two', $intent->unconfirmedTarget($batchOp, $args));

        // Partial standing match only asks about the unnamed item(s).
        self::assertSame('b:two', $intent->unconfirmedTarget($batchOp, ['operations' => ['Ledger', 'b:two']]));

        // Confirm the exact batch once.
        $question = $questions->target($batchOp, $args, 'a:one, b:two');
        $questions->pause($question);
        $this->store->answer('s', $question->id, AffirmativeAnswer::YES);

        [$confirmed, $authorization] = $this->judges();
        $profile = $batchOp->effectCeiling();
        $composition = new ProfileComposition($profile, []);

        // Exact batch replay clears both intent and consent (no loop / no double-ask).
        self::assertNull($confirmed->unconfirmedTarget($batchOp, $args));
        self::assertTrue($confirmed->admits($batchOp, $args, $profile));
        self::assertNull($authorization->decide($batchOp, $args, $composition, null, [$batchOp]));
        self::assertNull($this->store->load('s')?->question);

        // Single-target follow-up for one of the already-confirmed items is covered by the batch claim.
        self::assertNull($confirmed->unconfirmedTarget($batchOp, ['operation' => 'a:one']));

        // Adding ONE unconfirmed operation MUST still fail closed naming only the new target.
        $expanded = ['operations' => ['a:one', 'b:two', 'c:three']];
        self::assertSame('c:three', $confirmed->unconfirmedTarget($batchOp, $expanded));
        self::assertFalse($confirmed->admits($batchOp, $expanded, $profile));
    }

    public function testPrivilegedBatchOperationNeverBypassesTargetConfirmation(): void
    {
        $privilegedBatchOp = new Operation(
            'http:expose',
            'Expose operations over HTTP.',
            static fn (): array => [],
            mutating: true,
            namedTarget: 'operation',
            createsNamedTarget: true,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Guaranteed,
                Authority::Privileged,
                subject: Subject::Executable,
                rollbackContract: 'http:unexpose',
            ),
        );

        [$intent, , $questions] = $this->judges();
        $args = ['operations' => ['demo:one', 'demo:two']];

        // Privileged (NEVER tier) must still demand target confirmation even with createsNamedTarget=true.
        self::assertSame('demo:one, demo:two', $intent->unconfirmedTarget($privilegedBatchOp, $args));

        // Confirmed singular claim does NOT cover an additional unconfirmed plural item.
        $singleQ = $questions->target($privilegedBatchOp, ['operation' => 'demo:one'], 'demo:one');
        $questions->pause($singleQ);
        $this->store->answer('s', $singleQ->id, AffirmativeAnswer::YES);

        [$afterSingle] = $this->judges();
        self::assertNull($afterSingle->unconfirmedTarget($privilegedBatchOp, ['operation' => 'demo:one']));
        self::assertSame('demo:two', $afterSingle->unconfirmedTarget($privilegedBatchOp, $args));

        // Confirming the batch clears replay of the batch while still blocking an added third item.
        $batchQ = $questions->target($privilegedBatchOp, $args, 'demo:two');
        $questions->pause($batchQ);
        $this->store->answer('s', $batchQ->id, AffirmativeAnswer::YES);

        [$afterBatch] = $this->judges();
        self::assertNull($afterBatch->unconfirmedTarget($privilegedBatchOp, $args));
        self::assertSame('demo:three', $afterBatch->unconfirmedTarget($privilegedBatchOp, ['operations' => ['demo:one', 'demo:two', 'demo:three']]));
        self::assertFalse($afterBatch->admits($privilegedBatchOp, $args, $privilegedBatchOp->effectCeiling()));
    }

    public function testSessionToolGatePausesOnceForBatchTargetsAndReplaysCleanlyAfterYes(): void
    {
        $batchOp = new Operation(
            'notes:archive',
            'Archive one or more notes.',
            static fn (): array => [],
            mutating: true,
            namedTarget: 'operation',
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Compensatable,
                Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $gate = new \Milpa\AppRuntime\Agent\SessionToolGate($this->store, $session, [$batchOp], petition: 'Archive the reports.');

        $args = ['operations' => ['a:one', 'b:two']];
        $paused = $gate->refuse('notes_archive', $args);
        self::assertNotNull($paused);
        $pending = $this->store->load('s')?->question;
        self::assertNotNull($pending);
        self::assertSame('target_not_named', $pending->reason);
        self::assertStringContainsString('a:one, b:two', $pending->question);
        $why = json_decode((string) $pending->why, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($args, $why['arguments']);

        $this->store->answer('s', $pending->id, AffirmativeAnswer::YES);
        $reloaded = $this->store->load('s');
        self::assertNotNull($reloaded);
        $replayedGate = new \Milpa\AppRuntime\Agent\SessionToolGate($this->store, $reloaded, [$batchOp], petition: 'Archive the reports.');
        self::assertNull($replayedGate->refuse('notes_archive', $args));

        // Adding a third unconfirmed item MUST pause again for 'c:three'.
        $expandedPause = $replayedGate->refuse('notes_archive', ['operations' => ['a:one', 'b:two', 'c:three']]);
        self::assertNotNull($expandedPause);
        $pendingExpanded = $this->store->load('s')?->question;
        self::assertSame('target_not_named', $pendingExpanded?->reason);
        self::assertStringContainsString('c:three', (string) $pendingExpanded?->question);
    }

    /** @return array{SessionToolIntent, SessionCallAuthorization, SessionGateQuestions} */
    private function judges(): array
    {
        $session = $this->store->load('s');
        self::assertNotNull($session);
        $policy = new SessionPolicy();
        $questions = new SessionGateQuestions($this->store, $session, $policy);
        $workspace = new SessionWorkspaceEvidence($this->store, $session, null);
        $intent = new SessionToolIntent($session, 'Continue with Ledger.', $workspace);
        $authorization = new SessionCallAuthorization($this->store, $session, $policy, $questions, $intent);

        return [$intent, $authorization, $questions];
    }
}
