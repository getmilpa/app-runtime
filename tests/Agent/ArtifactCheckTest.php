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

use Milpa\AppRuntime\Agent\Artifact\ArtifactCheck;
use Milpa\AppRuntime\Agent\Artifact\ArtifactContract;
use Milpa\AppRuntime\Agent\Artifact\ArtifactRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The orchestrator prepends a leading tool badge whenever a turn invoked tools.
 * ArtifactCheck must strip that badge before fence stripping and JSON decoding,
 * while still rejecting malformed, non-object, empty, or schema-invalid payloads.
 */
#[CoversClass(ArtifactCheck::class)]
final class ArtifactCheckTest extends TestCase
{
    private ArtifactCheck $check;
    private ArtifactContract $findings;

    protected function setUp(): void
    {
        $this->check = new ArtifactCheck();
        $contract = (new ArtifactRegistry())->get('findings');
        self::assertNotNull($contract);
        $this->findings = $contract;
    }

    /** @return iterable<string, array{string}> */
    public static function validBadgedAnswers(): iterable
    {
        yield 'raw JSON after tool badge' => ['🔧 {"findings":[]}'];
        yield 'raw JSON after badge with surrounding whitespace' => ["  🔧   {\"findings\":[]}  "];
        yield 'json fenced block after tool badge' => ["🔧 ```json\n{\"findings\":[]}\n```"];
        yield 'plain fenced block after badge and newline' => ["🔧\n```\n{\"findings\":[]}\n```"];
        yield 'plain JSON without badge' => ['{"findings":[]}'];
        yield 'fenced JSON without badge' => ["```json\n{\"findings\":[]}\n```"];
    }

    #[DataProvider('validBadgedAnswers')]
    public function testValidArtifactsWithOrWithoutToolBadgePassCheck(string $answer): void
    {
        $verdict = $this->check->check($this->findings, $answer);

        self::assertTrue($verdict['ok'], $verdict['discrepancy'] ?? '');
        self::assertSame(['findings' => []], $verdict['payload']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidAnswers(): iterable
    {
        yield 'malformed JSON after badge' => ['🔧 {"findings": [', 'not a JSON object'];
        yield 'prose after badge' => ['🔧 I checked the directory and found nothing.', 'not a JSON object'];
        yield 'JSON array after badge' => ['🔧 [{"claim":"x"}]', 'JSON array'];
        yield 'schema mismatch after badge' => ['🔧 {"wrong": 1}', 'not the «findings» artifact yet'];
        yield 'fenced schema mismatch after badge' => ["🔧 ```json\n{\"wrong\":1}\n```", 'not the «findings» artifact yet'];
        yield 'empty string' => ['', 'You returned nothing.'];
        yield 'whitespace only' => ["   \n\t  ", 'You returned nothing.'];
        yield 'bare tool badge' => ['🔧', 'You returned nothing.'];
        yield 'tool badge with trailing spaces' => ['🔧   ', 'You returned nothing.'];
        yield 'double tool badge is not blindly stripped' => ['🔧🔧 {"findings":[]}', 'not a JSON object'];
    }

    #[DataProvider('invalidAnswers')]
    public function testInvalidArtifactsStillFailWithExpectedDiscrepancy(string $answer, string $expectedFragment): void
    {
        $verdict = $this->check->check($this->findings, $answer);

        self::assertFalse($verdict['ok']);
        self::assertStringContainsString($expectedFragment, $verdict['discrepancy']);
    }
}
