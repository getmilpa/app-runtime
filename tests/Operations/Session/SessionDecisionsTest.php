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

use Milpa\Agent\PausedSequence;
use Milpa\Agent\Principal;
use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\AppRuntime\Operations\Session\SessionHouse;
use Milpa\AppRuntime\Operations\Session\WhoAnswers;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\TestCase;

/** What a person decides about a waiting session: the answer, the counter, the envelope, the end — and what steers it next. */
final class SessionDecisionsTest extends TestCase
{
    use SignedHouse;

    private const DIGEST = 'sha256:abababababababababababababababababababababababababababababababab';

    public function testAYesGrantsWhatTheQuestionAskedForAndNothingElse(): void
    {
        $c = $this->waiting('perm:make', ['operation' => 'make']);

        $r = $this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'sí'], $this->ana());

        self::assertSame([true, 'perm:make', 'make'], [$r['ok'], $r['answered'], $r['granted']]);
        $session = $this->store($c)->load('s1');
        self::assertSame(['make'], $session?->permissions);
        $by = $session->decisions[0]['by'] ?? null;
        self::assertInstanceOf(Principal::class, $by);
        self::assertSame(['actor:ana', true], [$by->id, $by->verified]);
    }

    public function testANoOrAQuestionThatAsksNoLeaveGrantsNothing(): void
    {
        foreach ([['perm:make', 'no'], ['q-1', 'yes']] as [$question, $answer]) {
            $c = $this->waiting($question);
            $r = $this->call($c, 'agent:answer', ['session' => 's1', 'answer' => $answer], null);

            self::assertTrue($r['ok']);
            self::assertNull($r['granted']);
            self::assertSame([], $this->store($c)->load('s1')?->permissions);
        }
    }

    public function testAnAnswerSaysExactlyOneThing(): void
    {
        $c = $this->waiting('perm:make');

        self::assertStringStartsWith('falta `answer`', (string) $this->call($c, 'agent:answer', ['session' => 's1'], null)['error']);
        self::assertStringContainsString('son excluyentes', (string) $this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'yes', 'counter' => 'x'], null)['error']);
        self::assertSame('perm:make', $this->store($c)->load('s1')?->question?->id, 'nothing was answered');
    }

    public function testAnsweringASessionThatWaitsForNothingIsRefused(): void
    {
        $c = $this->app();
        $this->store($c)->start('s1', 'g');

        $r = $this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'yes'], null);

        self::assertSame('la sesión «s1» no está esperando ninguna respuesta', $r['error']);
        self::assertStringContainsString('--session=s1', (string) $r['hint']);
    }

    public function testAnAnswerToAnotherQuestionOrToOtherBytesAnswersNothing(): void
    {
        $c = $this->waiting('perm:sandbox:promote', $this->promotion());
        $answer = fn (array $more): string => (string) ($this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'yes'] + $more, null)['error'] ?? '');

        self::assertStringContainsString('the question you were shown («old»)', $answer(['question' => 'old']));
        self::assertStringContainsString('the answer names none', $answer([]));
        self::assertStringContainsString('the changes you were shown (sha256:zz)', $answer(['digest' => 'sha256:zz']));
        self::assertNotNull($this->store($c)->load('s1')?->question);

        $r = $this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'yes', 'question' => 'perm:sandbox:promote', 'digest' => self::DIGEST], null);
        self::assertStringContainsString('of trial «w-1», exactly ' . self::DIGEST, (string) $r['granted']);
        self::assertSame([], $this->store($c)->load('s1')->permissions ?? null, 'its digest admits it; no row grants the operation');
    }

    public function testANoToAPromotionDiscardsItsTrialAndSaysSoInTheSession(): void
    {
        $root = $this->root();
        mkdir($root . '/var/trials/w-1/copy', 0o777, true);
        $c = $this->waiting('perm:sandbox:promote', $this->promotion(), $root);

        $this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'no', 'digest' => self::DIGEST], null);

        self::assertDirectoryDoesNotExist($root . '/var/trials/w-1');
        self::assertContains('session.trial_discarded', array_column($this->store($c)->stream('s1'), 'type'));
    }

    public function testANoWithoutATrialToFindCleansNothingAndThrowsNothing(): void
    {
        foreach ([[['digest' => null], $this->root()], [$this->promotion(), $this->root()], [$this->promotion(), null], [['arguments' => ['workspace' => '']], $this->root()]] as [$fact, $root]) {
            $c = $this->waiting('perm:sandbox:promote', $fact, $root);

            self::assertTrue($this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'no', 'digest' => $fact['digest'] ?? null], null)['ok']);
            self::assertNotContains('session.trial_discarded', array_column($this->store($c)->stream('s1'), 'type'));
        }
    }

    public function testACounterReProposesAndNeverGrants(): void
    {
        $c = $this->waiting('perm:make', ['operation' => 'make']);

        $r = $this->call($c, 'agent:answer', ['session' => 's1', 'counter' => 'call it Post'], null);

        self::assertSame([true, 'call it Post', null], [$r['ok'], $r['countered'], $r['granted']]);
        $session = $this->store($c)->load('s1');
        self::assertSame([], $session?->permissions);
        self::assertStringContainsString('Contraoferta a «May I?»: call it Post', (string) json_encode($session->turns ?? [], \JSON_UNESCAPED_UNICODE));
    }

    public function testAnEnvelopeGrantsTheSameCallWithLess(): void
    {
        $c = $this->waiting('perm:make', ['operation' => 'make', 'arguments' => ['plugin' => 'Blog'], 'base' => $this->ceiling()]);

        $r = $this->call($c, 'agent:answer', ['session' => 's1', 'envelope' => ['externality' => 'none', 'authority' => 'write_as_user']], null);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertSame([['externality', 'authority'], 'make', 'none'], [$r['tightened'], $r['granted'], $r['envelope']['externality']]);
        self::assertSame('third_party', $r['base']['externality']);
        self::assertSame(['make'], $this->store($c)->load('s1')?->permissions);
    }

    public function testAnEnvelopeThatCannotBeJudgedGrantsNothing(): void
    {
        $base = $this->ceiling();
        $cases = [
            ['q-1', null, ['externality' => 'none'], 'sólo aprieta una pregunta de PERMISO'],
            ['perm:make', ['operation' => 'make'], ['externality' => 'none'], 'no registró el techo declarado'],
            ['perm:make', ['operation' => 'make', 'base' => $base], ['externality' => 'zz'], 'is not a level of externality'],
            ['perm:make', ['operation' => 'make', 'base' => $base], ['externality' => 'third_party'], 'this is a plain yes'],
            ['perm:sandbox:promote', ['composed' => $base] + $this->promotion(), ['externality' => 'none'], 'what this promotion lands is wider'],
            ['perm:sandbox:promote', ['composed' => ['mutation' => 'zz']] + $this->promotion(), ['externality' => 'none'], 'what this promotion lands is wider'],
            ['perm:sandbox:promote', $this->promotion(), ['externality' => 'none'], 'what this promotion lands is wider'],
        ];
        foreach ($cases as $n => [$question, $fact, $envelope, $why]) {
            $c = $this->waiting($question, $fact);
            $r = $this->call($c, 'agent:answer', ['session' => 's1', 'envelope' => $envelope, 'digest' => self::DIGEST], null);

            self::assertFalse($r['ok'], "case {$n}");
            self::assertStringContainsString($why, (string) $r['error'], "case {$n}");
            self::assertNotNull($this->store($c)->load('s1')?->question, "case {$n}: nothing was answered");
        }
    }

    public function testAPromotionThatFitsTheEnvelopeIsAdmittedByItsBytesAlone(): void
    {
        $narrow = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Data);
        $c = $this->waiting('perm:sandbox:promote', ['composed' => $narrow->toArray()] + $this->promotion());

        $r = $this->call($c, 'agent:answer', ['session' => 's1', 'envelope' => ['externality' => 'none'], 'digest' => self::DIGEST], null);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertSame([], $this->store($c)->load('s1')?->permissions);
    }

    public function testOnAChannelThatPromisesIdentityNobodyDecidesWithoutOne(): void
    {
        $web = new InvocationContext(channel: 'web');
        $c = $this->waiting('perm:make');

        self::assertStringContainsString('contestar por «web» exige un actor verificado', (string) $this->call($c, 'agent:answer', ['session' => 's1', 'answer' => 'yes'], $web)['error']);
        self::assertStringContainsString('descartar por «web» exige un actor verificado', (string) $this->call($c, 'agent:discard', ['session' => 's1', 'because' => 'x'], $web)['error']);
        self::assertNull($this->store($c)->load('s1')?->endedBecause);
    }

    public function testDiscardingSaysWhyOrDoesNotHappen(): void
    {
        $c = $this->waiting('perm:make');

        self::assertStringContainsString('falta `because`', (string) $this->call($c, 'agent:discard', ['session' => 's1'], null)['error']);
        self::assertSame('no existe la sesión «nope»', $this->call($c, 'agent:discard', ['session' => 'nope', 'because' => 'x'], null)['error']);
        self::assertSame(['ok' => true, 'session' => 's1'], $this->call($c, 'agent:discard', ['session' => 's1', 'because' => 'not needed'], null));
        self::assertSame('not needed', $this->store($c)->load('s1')?->endedBecause);
    }

    public function testTheModeAndTheGoalAreSetOrSaidToBeWrong(): void
    {
        $c = $this->app();
        $store = $this->store($c);
        $store->start('s1', 'first');

        self::assertStringContainsString('ask, acknowledge, auto', (string) $this->call($c, 'agent:mode', ['session' => 's1', 'mode' => 'zz'], null)['error']);
        self::assertSame(['ask', 'auto'], array_values(array_intersect_key($this->call($c, 'agent:mode', ['session' => 's1', 'mode' => 'auto'], null), ['from' => 1, 'mode' => 1])));
        self::assertSame('auto', $store->load('s1')?->mode->value);
        self::assertSame("unknown session 'nope'", $this->call($c, 'agent:goal', ['session' => 'nope'], null)['error']);
        self::assertSame(['ok' => true, 'session' => 's1', 'goal' => 'first', 'changed' => false], $this->call($c, 'agent:goal', ['session' => 's1'], null));
        self::assertTrue($this->call($c, 'agent:goal', ['session' => 's1', 'goal' => ' second '], null)['changed']);
        $seq = \count($store->stream('s1'));
        self::assertFalse($this->call($c, 'agent:goal', ['session' => 's1', 'goal' => 'second'], null)['changed']);
        self::assertCount($seq, $store->stream('s1'), 'the goal that already stands appends nothing');
        self::assertStringContainsString('clears nothing', (string) $this->call($c, 'agent:goal', ['session' => 's1', 'goal' => ' '], null)['error']);
        self::assertStringContainsString('not both', (string) $this->call($c, 'agent:goal', ['session' => 's1', 'goal' => 'x', 'clear' => true], null)['error']);
        self::assertSame('', $this->call($c, 'agent:goal', ['session' => 's1', 'clear' => true], null)['goal']);
    }

    public function testOnlyTheSeatsLineMovesASessionOverAChannel(): void
    {
        $c = $this->app($this->root());
        $this->store($c)->start('s1', 'g', by: new Principal('key:' . self::SEAT, true));
        $as = static fn (string $key): InvocationContext => new InvocationContext('key:' . $key, true, 'web');

        self::assertStringContainsString('you do not answer for session', (string) $this->call($c, 'agent:mode', ['session' => 's1', 'mode' => 'auto'], $as(self::STRANGER))['error']);
        self::assertTrue($this->call($c, 'agent:mode', ['session' => 's1', 'mode' => 'auto'], $as(self::HUMAN))['ok']);
    }

    public function testTheHintNamesWhatContinuesTheSession(): void
    {
        $hint = fn (DIContainer $c, string $id): string => (string) $this->call($c, 'agent:answer', ['session' => $id, 'answer' => 'yes'], null)['hint'];
        $c = $this->waiting('q-1');
        self::assertStringEndsWith('agent "continue" --session=s1 --sign`', $hint($c, 's1'));

        $c = $this->waiting('q-1');
        $this->store($c)->authorizeSequence('s1', 'agent', ['payload' => 'p', 'signature' => 's', 'fingerprint' => self::HUMAN, 'uid' => 'u']);
        self::assertStringEndsWith('agent "continue" --session=s1`', $hint($c, 's1'), 'a receipt that stands signs for it');

        foreach ([$this->root(), null] as $root) {
            $c = $this->waiting('q-1', null, $root);
            $this->store($c)->recordSequencePaused('s1', new PausedSequence('seq-1', 'd', [], 1));
            self::assertSame('the sequence resumes where it paused: `' . RecipeOperations::resumeLine($root ?? (string) getcwd(), 's1', 'seq-1') . '`', $hint($c, 's1'));
        }
    }

    public function testARecipesSessionResumesWithItsRecipe(): void
    {
        $id = null;
        foreach (['recipe-blog', 'recipe:blog', 'recipe.blog'] as $candidate) {
            $id ??= RecipeOperations::recipeInSession($candidate) === null ? null : $candidate;
        }
        self::assertNotNull($id, 'the convention of a recipe\'s session is not one of these any more');
        $c = $this->waiting('q-1', null, null, $id);

        self::assertStringContainsString('recipe:apply --recipe=blog --sign`', (string) $this->call($c, 'agent:answer', ['session' => $id, 'answer' => 'yes'], null)['hint']);
    }

    public function testWithoutAnActorTheTerminalsUserAnswersUnverified(): void
    {
        $before = [getenv('USER'), getenv('USERNAME')];
        try {
            putenv('USER=lab');
            $who = new WhoAnswers(new SessionHouse(new DIContainer()));
            self::assertFalse($who->principal(null)->verified);
            self::assertStringContainsString('lab', $who->principal(null)->id);
            self::assertStringStartsWith('lab@', WhoAnswers::process(null));
            putenv('USER');
            putenv('USERNAME=win');
            self::assertStringStartsWith('win@', WhoAnswers::process(null));
            putenv('USERNAME');
            self::assertStringStartsWith('desconocido@', WhoAnswers::process(null));
            self::assertSame('php-fpm@lab', WhoAnswers::process($this->ana()));
            self::assertSame(['actor:ana', true], [$who->principal($this->ana())->id, $who->principal($this->ana())->verified]);
        } finally {
            foreach (['USER', 'USERNAME'] as $n => $name) {
                putenv($before[$n] === false ? $name : $name . '=' . $before[$n]);
            }
        }
    }

    /**
     * A session that waits on a question.
     *
     * @param array<string, mixed>|null $fact
     */
    private function waiting(string $question, ?array $fact = null, ?string $root = null, string $id = 's1'): DIContainer
    {
        $c = $this->app($root);
        $this->store($c)->start($id, 'g');
        $this->asks($c, $id, $question, $fact);

        return $c;
    }

    /** @return array<string, mixed> what the gate writes for a promotion's question */
    private function promotion(): array
    {
        return ['operation' => 'sandbox:promote', 'arguments' => ['workspace' => 'w-1'], 'base' => $this->ceiling(), 'digest' => self::DIGEST];
    }

    /** @return array<string, mixed> the ceiling an operation declares */
    private function ceiling(): array
    {
        return (new EffectProfile(Mutation::Persistent, Externality::ThirdParty, Reversibility::Compensatable, Authority::Privileged, subject: Subject::Data))->toArray();
    }

    private function ana(): InvocationContext
    {
        return new InvocationContext('actor:ana', true, 'web', 'php-fpm@lab');
    }
}
