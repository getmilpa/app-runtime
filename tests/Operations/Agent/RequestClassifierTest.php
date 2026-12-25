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

namespace Milpa\AppRuntime\Tests\Operations\Agent;

use Milpa\AiGateway\LlmService;
use Milpa\AppRuntime\Operations\Agent\LegSettings;
use Milpa\AppRuntime\Operations\Agent\RequestClassifier;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every outcome of the first judgment keeps its own name, so an unreachable judge is never read as a verdict.
 */
final class RequestClassifierTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function answers(): iterable
    {
        yield 'a read' => ['READS', 'reads'];
        yield 'in any case, inside a sentence' => ['It only reads.', 'reads'];
        yield 'a change' => ['CHANGES', 'changes'];
        yield 'both words' => ['READS, but it CHANGES', 'no-verdict'];
        yield 'neither word' => ['I would rather not say', 'no-verdict'];
        yield 'part of another word' => ['spreads', 'no-verdict'];
        yield 'no text at all' => [null, 'no-verdict'];
    }

    #[DataProvider('answers')]
    public function testTheVerdictIsTheWordItAnsweredWith(mixed $content, string $expected): void
    {
        $judge = $this->createMock(LlmService::class);
        $judge->expects(self::once())->method('generateResponse')
            ->with(self::stringContains('«What stops working if I disable it?»'), [], [], 20)
            ->willReturn(['role' => 'assistant', 'content' => $content]);

        self::assertSame($expected, $this->classifier(static fn (): LlmService => $judge)->classify('What stops working if I disable it?'));
    }

    public function testAJudgeThatIsDownIsUnreachableAndNotAVerdict(): void
    {
        $judge = $this->createStub(LlmService::class);
        $judge->method('generateResponse')->willThrowException(new \RuntimeException('no route'));

        self::assertSame('unreachable', $this->classifier(static fn (): LlmService => $judge)->classify('Read it'));
    }

    public function testNobodyIsAskedUnlessTheAppAskedForIt(): void
    {
        $unasked = static fn (): never => throw new \LogicException('the judge was not to be asked for');

        self::assertSame('off', (new RequestClassifier(new LegSettings($this->house()->access()), $unasked))->classify('Read it'));
        self::assertSame('no-judge', $this->classifier(static fn (): null => null)->classify('Read it'));
    }

    /** @param \Closure(): ?LlmService $judge */
    private function classifier(\Closure $judge): RequestClassifier
    {
        return new RequestClassifier(new LegSettings($this->house(['conditionalCatalog' => true])->access()), $judge);
    }

    /**
     * @param array<string, mixed>  $agent
     * @param array<string, string> $files
     * @param list<class-string>    $plugins
     */
    private function house(array $agent = [], array $files = [], array $plugins = [AgentToolsPlugin::class], bool $kernel = true): AgentHouse
    {
        return $this->houses[] = new AgentHouse($agent, $plugins, $files, $kernel);
    }
}
