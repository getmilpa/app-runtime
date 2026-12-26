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

use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionPolicy;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AffirmativeAnswer;
use Milpa\AppRuntime\Agent\SessionGateQuestions;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * The person and the session receive the same request with the evidence needed to decide.
 */
final class SessionGateQuestionsTest extends TestCase
{
    public function testTheDeadlineAndEvidenceSurviveThePauseWithoutChangingTheArguments(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build Blog.');
        $session = $store->load('s');
        self::assertNotNull($session);
        $questions = new SessionGateQuestions($store, $session, new SessionPolicy(), new \DateInterval('PT10M'));
        $args = ['plugin' => 'Blog'];
        $original = $questions->permission('make', $args);
        $question = $questions->withFact(
            $original,
            'make',
            $args,
            ['mutation' => 'persistent'],
            ['mutation' => 'ephemeral'],
            cambios: [],
            because: 'Review the plan.',
            details: ['operation' => 'different', 'arguments' => []],
        );
        self::assertNotNull($original->expiresAt);
        self::assertSame($original->expiresAt, $question->expiresAt);
        self::assertSame('perm:make', $question->id);
        self::assertSame(AffirmativeAnswer::OPTIONS, $question->options);
        self::assertNull($store->load('s')?->question);
        self::assertSame($question->question . "\n  con: {\"plugin\":\"Blog\"}", $questions->pause($question));
        $saved = $store->load('s')?->question;
        self::assertEquals($question, $saved);
        self::assertSame([
            'operation' => 'make',
            'arguments' => $args,
            'base' => ['mutation' => 'persistent'],
            'composed' => ['mutation' => 'ephemeral'],
            'because' => 'Review the plan.',
        ], json_decode((string) $saved?->why, true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testAnUnnamedTargetHasNoDefaultDeadlineAndIsRedactedBeforeItIsShownOrSaved(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Continue.');
        $session = $store->load('s');
        self::assertNotNull($session);
        $root = sys_get_temp_dir() . '/milpa-question-' . bin2hex(random_bytes(6));
        mkdir($root, 0o700);
        $value = bin2hex(random_bytes(12));
        file_put_contents($root . '/auth.json', json_encode(['fixture' => $value], \JSON_THROW_ON_ERROR));
        try {
            $questions = new SessionGateQuestions($store, $session, new SessionPolicy(), houseRoot: $root);
            $question = $questions->target(new Operation('edit', 'Edit.', null), ['name' => $value], $value);
            self::assertNull($question->expiresAt);
            self::assertSame('target_not_named', $question->reason);
            self::assertStringStartsWith('intent-', $question->id);
            $shown = $questions->pause($question);
            self::assertStringNotContainsString($value, $shown);
            self::assertStringContainsString(SecretRedaction::REDACTED, $shown);
            self::assertStringContainsString('A yes will not run it', $shown, 'the call lost the name it was about');
            $saved = $store->load('s')?->question;
            self::assertNotNull($saved);
            self::assertStringNotContainsString($value, $saved->question);
            self::assertSame(['name' => SecretRedaction::REDACTED], json_decode((string) $saved->why, true, flags: \JSON_THROW_ON_ERROR)['arguments']);
        } finally {
            unlink($root . '/auth.json');
            rmdir($root);
        }
    }

    public function testAPauseKeepsAPlainExplanationAndOmitsAMissingOne(): void
    {
        foreach ([null, 'needs a person'] as $reason) {
            $store = new SessionStore(new InMemoryEventStore());
            $store->start('s', 'Continue.');
            $session = $store->load('s');
            self::assertNotNull($session);
            $questions = new SessionGateQuestions($store, $session, new SessionPolicy());
            $pending = new PendingQuestion('question', 'Proceed?', why: $reason);
            $line = $questions->pause($pending);
            self::assertSame($reason === null ? 'Proceed?' : "Proceed?\n  con: needs a person", $line);
            self::assertEquals($pending, $store->load('s')?->question);
        }
    }
}
