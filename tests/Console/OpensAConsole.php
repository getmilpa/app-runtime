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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Auth\ApiToken;
use Milpa\AppRuntime\Auth\TokenVerifier;
use Milpa\AppRuntime\Console\ConsoleHouse;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Data\InMemoryRepository;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;

/** A house on disk whose kernel really boots, and the console opened on it in this process. */
trait OpensAConsole
{
    /** A token this house minted, by what it holds. */
    private const TOKENS = ['tk-write' => ['shelf:write'], 'tk-none' => []];

    private string $root = '';

    private ?SessionStore $sessions = null;

    private ?Kernel $kernel = null;

    private string|false $token = false;

    protected function setUp(): void
    {
        $this->token = getenv('MILPA_TOKEN');
        putenv('MILPA_TOKEN');
        $this->root = sys_get_temp_dir() . '/milpa-console-' . bin2hex(random_bytes(5));
        foreach (['config', 'bin', 'var', 'storage'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o777, true);
        }
        file_put_contents($this->root . '/config/app.php', '<?php return [];');
        $this->boots();
        $this->sessions = new SessionStore(new InMemoryEventStore());
    }

    protected function tearDown(): void
    {
        $this->token === false ? putenv('MILPA_TOKEN') : putenv('MILPA_TOKEN=' . $this->token);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** What this house boots: its container, and the plugins named. */
    private function boots(string ...$plugins): void
    {
        file_put_contents($this->root . '/config/boot.php', '<?php return ["container" => \\' . self::class . '::container(), "plugins" => ' . var_export($plugins, true) . '];');
    }

    /** The container of the house, with the tokens it minted. */
    public static function container(): DIContainer
    {
        $minted = new InMemoryRepository(ApiToken::class);
        foreach (self::TOKENS as $token => $scopes) {
            $minted->save(new ApiToken(hash: TokenVerifier::hash($token), actor: 'actor-' . $token, scopes: $scopes, createdAt: '2026-12-01T00:00:00+00:00'));
        }
        $container = new DIContainer();
        $container->registerService(TokenVerifier::class . '.repository', $minted);

        return $container;
    }

    private function house(Operation ...$operations): ConsoleHouse
    {
        return new ConsoleHouse(
            $this->root,
            fn (): Kernel => $this->kernel ??= AppKernel::boot($this->root),
            static fn (): array => array_values($operations),
            fn (): ?SessionStore => $this->sessions,
        );
    }

    /** An operation that writes down each input it ran with, in `$ran`. */
    private function operation(string $name, bool $lasting = false, ?\Closure $handler = null, bool $confirmed = false): Operation
    {
        return new Operation(
            name: $name,
            description: 'What ' . $name . ' does.',
            handler: $handler ?? static fn (array $input = []): array => ['ok' => true, 'ran' => $name, 'in' => $input],
            mutating: $lasting,
            requiresConfirmation: $confirmed,
            effects: $lasting
                ? new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::None)
                : EffectProfile::readOnly(),
        );
    }

    /**
     * What an act gave back, and what it printed meanwhile.
     *
     * @template T
     *
     * @param \Closure(): T $act
     *
     * @return array{0: T, 1: string}
     */
    private function said(\Closure $act): array
    {
        ob_start();
        try {
            $given = $act();

            return [$given, (string) ob_get_contents()];
        } finally {
            ob_end_clean();
        }
    }

    /** A `bin/coa` that writes down how it was started and leaves with that code — a child a supervisor starts. */
    private function child(string $body = 'exit(0);'): void
    {
        file_put_contents($this->root . '/bin/coa', '<?php file_put_contents(__DIR__ . "/../var/argv.log", json_encode(array_slice($argv, 1)) . "\n", FILE_APPEND); ' . $body);
    }

    /** @return list<list<string>> how each child was started */
    private function started(): array
    {
        $log = @file($this->root . '/var/argv.log', \FILE_IGNORE_NEW_LINES);

        return array_map(static fn (string $line): array => json_decode($line, true), $log === false ? [] : $log);
    }
}
