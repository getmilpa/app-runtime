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

namespace Milpa\AppRuntime\Tests\Operations\Session;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Operations\Session\CallInput;
use Milpa\AppRuntime\Operations\Session\CallSignature;
use Milpa\AppRuntime\Operations\Session\SessionHouse;
use Milpa\AppRuntime\Operations\Session\SessionTarget;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use PHPUnit\Framework\TestCase;

/** What the session operations read of the house, and what they answer when it has none of it. */
final class SessionHouseTest extends TestCase
{
    use SignedHouse;

    public function testAnEmptyAppHasNothingAndSaysSo(): void
    {
        $house = new SessionHouse(new DIContainer());

        self::assertNull($house->kernel());
        self::assertNull($house->sessions());
        self::assertNull($house->log());
        self::assertNull($house->service(CallPolicy::class));
    }

    public function testAServiceOfAnotherTypeIsNotHandedOver(): void
    {
        $c = new DIContainer();
        $c->registerService(CallPolicy::class, new \stdClass());

        self::assertNull((new SessionHouse($c))->service(CallPolicy::class));
    }

    public function testTheStoreAndItsLogAreTheAppsOwn(): void
    {
        $c = $this->app($this->root());
        $house = new SessionHouse($c);
        $house->sessions()?->start('s1', 'g');

        self::assertInstanceOf(Kernel::class, $house->kernel());
        self::assertSame(['agent-session:s1'], $house->log()?->streams());
        self::assertSame('g', $this->store($c)->load('s1')?->goal);
    }

    public function testTheFieldsOfACallAreReadWithoutTrustingTheirType(): void
    {
        self::assertSame('x', CallInput::text(['a' => ' x '], 'a'));
        self::assertSame('', CallInput::text(['a' => 7], 'a'));
        self::assertSame('', CallInput::text([], 'a'));
        self::assertSame(['a', 'b'], CallInput::scopes([' a ', '', 7, null, 'b']));
        self::assertSame([], CallInput::scopes('a'));
    }

    public function testACallThatNamesNoSessionIsToldWhichFieldIsMissing(): void
    {
        $handle = static fn (SessionStore $store, string $id): array => ['ok' => true, 'id' => $id];

        self::assertSame(SessionTarget::NO_STORE, (new SessionTarget(new SessionHouse(new DIContainer())))->named(['session' => 's1'], $handle));
        $target = new SessionTarget(new SessionHouse($this->app()));
        self::assertSame(['ok' => false, 'error' => 'falta `session`: cuál'], $target->named(['session' => ' '], $handle));
        self::assertSame(['ok' => true, 'id' => 's1'], $target->named(['session' => ' s1 '], $handle));
        self::assertSame(SessionTarget::missing('s1'), $target->projected(['session' => 's1'], static fn (): array => ['ok' => true]));
    }

    public function testASignatureCoversItsOperationAndEveryClaimOrNothing(): void
    {
        $c = $this->signed($this->app(), 'identity:enroll', ['fingerprint' => 'A', 'scopes' => ['x']]);
        $signature = new CallSignature(new SessionHouse($c));

        self::assertSame($signature->granted(), $signature->covering('identity:enroll', ['fingerprint' => 'A'], 'missing', 'mismatch'));
        self::assertSame(['ok' => false, 'error' => 'mismatch'], $signature->covering('identity:enroll', ['fingerprint' => 'B'], 'missing', 'mismatch'));
        self::assertSame(['ok' => false, 'error' => 'mismatch'], $signature->covering('identity:enroll', ['fingerprint' => 'A', 'other' => 'x'], 'missing', 'mismatch'));
        self::assertSame(['ok' => false, 'error' => 'mismatch'], $signature->covering('identity:revoke', ['fingerprint' => 'A'], 'missing', 'mismatch'));
        self::assertSame(['ok' => false, 'error' => 'missing'], (new CallSignature(new SessionHouse($this->app())))->covering('identity:enroll', [], 'missing', 'mismatch'));
    }
}
