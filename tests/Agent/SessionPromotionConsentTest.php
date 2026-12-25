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

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionPolicy;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AffirmativeAnswer;
use Milpa\AppRuntime\Agent\SessionGateQuestions;
use Milpa\AppRuntime\Agent\SessionPromotionConsent;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * A promotion records approval only for the current session and the contents a person saw.
 */
final class SessionPromotionConsentTest extends TestCase
{
    public function testRepeatedJudgmentsClearAnEarlierApprovalBeforeCheckingTheSessionAndContents(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build Blog.', AutonomyMode::Auto);
        $root = sys_get_temp_dir() . '/milpa-promotion-consent-' . bin2hex(random_bytes(6));
        mkdir($root . '/src', 0o700, true);
        $router = new TrialRouter($root, new TrialRunner(), __FILE__);
        $trial = TrialWorkspace::materialize($root, 'w1', __FILE__);
        try {
            $operation = new Operation('sandbox:promote', 'Promote.', null, mutating: true);
            $args = ['workspace' => 'w1'];
            $file = $trial->copy . '/src/Post.php';
            file_put_contents($file, "<?php\n");
            $first = $this->consent($store, $router);
            $line = $first->judge($operation, $args, null, askingFromAnswer: true);
            self::assertStringStartsWith('The answer names trial', (string) $line);
            self::assertNull($first->approvedPromotion('w1'));
            $fact = json_decode((string) $store->load('s')?->question?->why, true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['src/Post.php' => 'added'], $fact['cambios']);
            self::assertSame(WhatAPromotionLands::digest($trial), $fact['digest']);

            $store->answer('s', 'perm:sandbox:promote', AffirmativeAnswer::YES, new Principal('passkey:person', verified: true), 'test');
            $approved = $this->consent($store, $router);
            self::assertNull($approved->judge($operation, $args, null));
            self::assertSame($fact['digest'], $approved->approvedPromotion('w1'));
            self::assertNotNull($approved->judge($operation, $args + ['session' => 'other'], null));
            self::assertNull($approved->approvedPromotion('w1'));
            self::assertNull($store->load('s')?->question);

            self::assertNull($approved->judge($operation, $args, null));
            self::assertSame($fact['digest'], $approved->approvedPromotion('w1'));
            file_put_contents($file, "<?php\nreturn 2;\n");
            self::assertStringStartsWith('The agent wants to promote', (string) $approved->judge($operation, $args, null));
            self::assertNull($approved->approvedPromotion('w1'));
            $next = json_decode((string) $store->load('s')?->question?->why, true, flags: \JSON_THROW_ON_ERROR);
            self::assertNotSame($fact['digest'], $next['digest']);
            self::assertSame(WhatAPromotionLands::digest($trial), $next['digest']);
        } finally {
            $trial->discard();
            rmdir($root . '/var/trials');
            rmdir($root . '/var');
            rmdir($root . '/src');
            rmdir($root);
        }
    }

    private function consent(SessionStore $store, TrialRouter $router): SessionPromotionConsent
    {
        $session = $store->load('s');
        self::assertNotNull($session);
        $questions = new SessionGateQuestions($store, $session, new SessionPolicy(), trialRouter: $router);

        return new SessionPromotionConsent($store, $session, $questions, $router);
    }
}
