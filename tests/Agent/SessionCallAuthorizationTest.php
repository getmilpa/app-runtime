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
