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

use Milpa\AiGateway\ProviderRefusedException;
use Milpa\AppRuntime\Operations\Agent\ProviderAccess;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use PHPUnit\Framework\TestCase;

/**
 * Whom the agent asks and with which key — and never one provider's key to somebody else's host.
 */
final class ProviderAccessTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    private const array VARIABLES = ['OPENAI_API_KEY', 'ANTHROPIC_API_KEY', 'MILPA_AGENT_API_KEY', 'MILPA_AGENT_BASE_URL', 'MILPA_AGENT_MODEL', 'MILPA_AGENT_BASIC_AUTH'];

    /** @var array<string, string|false> */
    private array $inherited = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->inherited[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function assertPostConditions(): void
    {
        foreach ($this->inherited as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    public function testADeclaredEndpointIsNeverSentTheKeyOfAProvider(): void
    {
        putenv('OPENAI_API_KEY=FAKE-openai');
        putenv('ANTHROPIC_API_KEY=FAKE-anthropic');
        $local = new ProviderAccess($this->house(['baseUrl' => 'http://127.0.0.1:9', 'model' => 'fixture'])->access());

        self::assertSame(['openai', 'local', 'fixture'], $local->credential());
        self::assertNotNull($local->client());
        self::assertSame(['anthropic', 'FAKE-anthropic', 'claude-sonnet-4-6'], (new ProviderAccess($this->house()->access()))->credential());
        self::assertSame(['anthropic', 'FAKE-anthropic', 'mine'], (new ProviderAccess($this->house(['model' => 'mine'])->access()))->credential());
    }

    public function testWithNobodyToAskThereIsNoClient(): void
    {
        $access = new ProviderAccess($this->house()->access());

        self::assertNull($access->credential());
        self::assertNull($access->client());
        self::assertSame([], $access->headers());
        putenv('MILPA_AGENT_BASIC_AUTH=FAKE:pass');
        self::assertSame(['Authorization' => 'Basic ' . base64_encode('FAKE:pass')], $access->headers());
    }

    /** The hint names the variable to set, and never prints a value. */
    public function testAnEndpointThatRefusesItsKeyIsToldApartFromAnyOtherFailure(): void
    {
        $house = $this->house(['baseUrl' => 'http://127.0.0.1:9', 'model' => 'fixture']);
        $access = new ProviderAccess($house->access());

        $bare = (string) $access->keyHint(self::refused(401));
        self::assertStringContainsString('MILPA_AGENT_API_KEY', $bare);
        self::assertStringNotContainsString('OPENAI_API_KEY', $bare);

        putenv('OPENAI_API_KEY=FAKE-openai');
        $withAnother = (string) $access->keyHint(self::refused(403));
        self::assertStringContainsString('OPENAI_API_KEY', $withAnother);
        self::assertStringNotContainsString('ANTHROPIC_API_KEY', $withAnother);

        putenv('MILPA_AGENT_API_KEY=FAKE-own');
        $own = (string) $access->keyHint(self::refused(401));
        self::assertStringContainsString('refused MILPA_AGENT_API_KEY (401)', $own);
        foreach ([$bare, $withAnother, $own] as $hint) {
            self::assertStringNotContainsString('FAKE', $hint);
        }

        self::assertNull($access->keyHint(self::refused(500)));
        self::assertNull($access->keyHint(new \RuntimeException('no route')));
        self::assertNull((new ProviderAccess($this->house()->access()))->keyHint(self::refused(401)), 'a public provider names its own key');
    }

    private static function refused(int $status): ProviderRefusedException
    {
        return new ProviderRefusedException('refused', $status, 'http://127.0.0.1:9');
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
