<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AppliedTrials;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Auth\ApiToken;
use Milpa\AppRuntime\Auth\TokenVerifier;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Operations\ConfigOperations;
use Milpa\AppRuntime\Operations\FoundationOperations;
use Milpa\AppRuntime\Operations\FrameworkOperations;
use Milpa\AppRuntime\Operations\HttpExposureOperations;
use Milpa\AppRuntime\Operations\ProposalOperations;
use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\AppRuntime\Operations\TokenOperations;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\AppRuntime\Standing\StandingOperations;
use Milpa\AppRuntime\Support\Foundation;
use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\Auth\Credential;
use Milpa\Auth\CredentialType;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Data\InMemoryRepository;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Plugin\Contracts\AppRoot;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use PHPUnit\Framework\TestCase;

/**
 * What the operations of this runtime that write DECLARE about themselves is what they do (greenhouse decisions/0183).
 *
 * A caller reads the contract instead of the code, so a condition nothing enforces, or a way back that does not go
 * back, is a lie told to whoever cannot check it. Here each one is run.
 */
final class WhatAnOperationDeclaresItKeepsTest extends TestCase
{
    use KeepsWhatItDeclares;

    /** The operations with a condition, each held to it: here, or in the test of its own group. */
    private const HELD = [
        'agent:role:declare', 'capabilities:enable', 'config:set', 'foundation:found', 'framework:apply', 'http:expose', 'http:openapi', 'http:unexpose',
        'proposal:raise', 'proposal:resolve', 'provider:declare', 'recipe:apply', 'sandbox:admit', 'sandbox:discard', 'sandbox:promote', 'sandbox:undo',
        'sandbox:withdraw', 'standing:grant', 'standing:reinstate', 'standing:revoke', 'standing:suspend', 'token.new', 'token.revoke',
    ];

    private const PERSON = '1111111111111111111111111111111111111111';

    private string $root;

    private DIContainer $container;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-contract-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/config', 0o755, true);
        file_put_contents($this->root . '/config/x.php', "<?php return ['x' => 1];\n");
        $this->container = new DIContainer();
        $this->container->registerService(AppRoot::class, new AppRoot($this->root));
        $this->container->registerService(TokenVerifier::class . '.repository', new InMemoryRepository(ApiToken::class));
        $this->container->registerService(Kernel::class, Kernel::boot(['root' => $this->root, 'plugins' => [], 'config' => [], 'container' => $this->container]));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return array<string, Operation> every operation of the groups this runtime ships in `config/operations.php` */
    private function operations(): array
    {
        $all = [];
        foreach ([
            new AgentOperations($this->container), new CapabilityOperations(), ConfigOperations::para($this->root), new FoundationOperations(), new FrameworkOperations(),
            new HttpExposureOperations($this->container, $this->root), new ProposalOperations($this->container), new RecipeOperations($this->container),
            new SessionOperations($this->container), new StandingOperations($this->container, $this->root), new TokenOperations($this->container),
            new TrialOperations($this->container, new SessionStore(new InMemoryEventStore()), $this->root),
        ] as $provider) {
            foreach ($provider->operations() as $operation) {
                $all[$operation->name] = $operation;
            }
        }
        ksort($all);

        return $all;
    }

    private function operation(string $name): Operation
    {
        return $this->operations()[$name] ?? self::fail("{$name} is not offered");
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function called(string $name, array $input, ?ToolContext $authority = null): array
    {
        $handler = $this->operation($name)->handler;
        self::assertIsCallable($handler);

        return $authority === null ? $handler($input) : $handler($input, null, $authority);
    }

    /**
     * The same, under a person's signature over exactly this call.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function signed(string $name, array $input): array
    {
        $authorization = new OperationAuthorization(operation: $name, arguments: $input, host: 'lab-host', issuedAt: '2026-10-07T00:00:00+00:00', nonce: 'n-1');
        $granted = new GrantedAuthorization(authorization: $authorization, signer: new VerifiedSigner(self::PERSON, 'Lab <lab@example.invalid>'), payload: $authorization->canonical(), signature: 'exact-signature-bytes');
        $this->container->replaceService(GrantedAuthorization::class, $granted);
        try {
            return $this->called($name, $input);
        } finally {
            $this->container->replaceService(GrantedAuthorization::class, new \stdClass());
        }
    }

    public function testNoOperationDeclaresAConditionThatNobodyHoldsItTo(): void
    {
        $declaring = array_filter($this->operations(), static fn (Operation $operation): bool => $operation->preconditions !== [] || $operation->postconditions !== []);

        self::assertSame(self::HELD, array_keys($declaring));
        foreach ($declaring as $operation) {
            self::assertNotNull($operation->observableEvidence, $operation->name . ' says where what it did can be seen');
        }
    }

    /**
     * An operation that says it can be compensated says how: by an operation of this house, called with the arguments
     * of the call it undoes, or in words, when what undoes it needs something else.
     */
    public function testWhateverCanBeCompensatedSaysHowAndNamesOnlyOperationsThatExist(): void
    {
        $operations = $this->operations();
        $exists = static fn (string $name): bool => array_filter(array_keys($operations), static fn (string $known): bool => OperationId::canonizar($known) === OperationId::canonizar($name)) !== [];
        $compensated = array_filter($operations, static fn (Operation $operation): bool => $operation->effects?->reversibility === Reversibility::Compensatable);
        self::assertGreaterThan(10, \count($compensated), 'control: there is something to look at');

        foreach ($compensated as $name => $operation) {
            if ($name === 'config:set') {
                continue; // it borrows its ceiling from the whole catalogue ({@see ConfigOperations})
            }
            $contract = $operation->effects?->rollbackContract;
            self::assertNotNull($contract, "{$name} can be compensated, and does not say how");
            $by = $operation->effects?->rollbackOperation();
            if ($by !== null) {
                self::assertTrue($exists($by->canonical), "{$name} is compensated by {$by->canonical}, which does not exist");
                self::assertSame([], array_diff($operation->inputSchema['required'] ?? [], array_keys($operations[$by->forCli()]->inputSchema['properties'] ?? [])), "{$by->forCli()} takes what {$name} was called with");
                continue;
            }
            self::assertSame(1, preg_match_all('/`([a-z]+(?::[a-z]+)+)`/', $contract, $named) > 0 ? 1 : 0, "{$name} says which operation: {$contract}");
            foreach ($named[1] as $one) {
                self::assertTrue($exists($one), "{$name} names {$one}, which does not exist");
            }
        }
    }

    public function testFoundingAHouse(): void
    {
        $found = fn (array $input = []): array => Foundation::found($input + ['domain' => 'Community library', 'objective' => 'Lend books to neighbours'], $this->root);
        $file = $this->root . '/.milpa/foundation.json';

        $this->keepsWhatItDeclares($this->operation('foundation:found'), [
            'house-not-founded' => [function () use ($found, $file): array {
                mkdir(\dirname($file), 0o755, true);
                file_put_contents($file, '{"schema": "nobody knows this one"}');
                $answer = $found();
                self::assertSame('{"schema": "nobody knows this one"}', file_get_contents($file));
                unlink($file);

                return $answer;
            }, 'refusing to touch it'],
            'domain-and-objective-said' => [static fn (): array => $found(['domain' => '…']), 'domain'],
            'authorities-are-human' => [static fn (): array => $found(['authorities' => ['product' => 'the-agent']]), 'human'],
        ], [
            'house-is-founded' => function () use ($found, $file): void {
                self::assertFileDoesNotExist($file, 'nothing that was refused wrote it');
                $written = $found();
                self::assertTrue($written['ok']);
                self::assertSame('founded', Foundation::verdict($this->root)['verdict']);
                self::assertContains($file, $written['wrote']);
                self::assertStringContainsString('already founded', (string) $found()['error']);
            },
        ]);
    }

    public function testWritingTheConfiguration(): void
    {
        $file = $this->root . MachineOverlay::RUTA;
        $this->keepsWhatItDeclares($this->operation('config:set'), [
            'key-named' => [fn (): array => $this->called('config:set', ['value' => 'x']), 'a key is required'],
            'key-kept-in-this-file' => [fn (): array => $this->called('config:set', ['key' => 'http.expose', 'value' => ['a']]), 'owned by config/http.php'],
            'value-fits-the-key' => [fn (): array => $this->called('config:set', ['key' => 'agent.contextTokens', 'value' => ['no']]), 'agent.contextTokens'],
        ], [
            'value-written-alone' => function () use ($file): void {
                self::assertFileDoesNotExist($file, 'nothing that was refused wrote it');
                self::assertTrue($this->called('config:set', ['key' => 'agent.instructions', 'value' => 'be brief'])['ok']);
                $second = $this->called('config:set', ['key' => 'shelf.size', 'value' => 7]);
                self::assertSame('/' . $second['written_to'], MachineOverlay::RUTA);
                self::assertSame(['agent' => ['instructions' => 'be brief'], 'shelf' => ['size' => 7]], json_decode((string) file_get_contents($file), true));
            },
        ]);
    }

    public function testDeclaringACredential(): void
    {
        $declare = fn (array $input): array => $this->called('provider:declare', $input);
        $this->keepsWhatItDeclares($this->operation('provider:declare'), [
            'key-is-a-path' => [static fn (): array => $declare(['key' => '../x', 'value' => 'FAKE']), 'dotted configuration path'],
            'secrets-file-ignored-by-git' => [function () use ($declare): array {
                mkdir($this->root . '/.git');
                $answer = $declare(['key' => 'agent.apiKey', 'value' => 'FAKE']);
                rmdir($this->root . '/.git');

                return $answer;
            }, 'would commit its secrets file'],
            'one-credential-given' => [static fn (): array => $declare(['key' => 'agent.apiKey']), 'is required unless `forget` is true'],
        ], [
            'credential-never-repeated' => function () use ($declare): void {
                self::assertFileDoesNotExist($this->root . SecretOverlay::RUTA, 'nothing that was refused wrote it');
                $answer = $declare(['key' => 'agent.apiKey', 'value' => 'FAKE-not-a-key']);
                self::assertTrue($answer['ok']);
                self::assertStringContainsString('agent.apiKey', (string) json_encode($answer['holds']));
                self::assertStringNotContainsString('FAKE-not-a-key', (string) json_encode($answer));
                self::assertStringContainsString('FAKE-not-a-key', (string) file_get_contents($this->root . SecretOverlay::RUTA), 'control: it was written');
            },
        ]);
        self::assertStringContainsString('not both', (string) $declare(['key' => 'agent.apiKey', 'value' => 'FAKE', 'file' => '/x'])['error']);
    }

    /** @return array<string, string> */
    private static function proposal(string $title = 'Expose a pagination helper'): array
    {
        return ['category' => 'api_ergonomics', 'title' => $title, 'summary' => 'Every list repeats the same arithmetic', 'affectedRef' => 'milpa/filtered-queries', 'observedEvidence' => 'Eighteen lines', 'proposedChange' => $title, 'tradeoff' => 'One more method', 'workaroundUsed' => 'Built by hand'];
    }

    public function testAProposalAndItsAnswer(): void
    {
        $raise = fn (array $change = []): array => $this->called('proposal:raise', $change + self::proposal());
        $read = fn (): array => $this->called('proposals:list', [])['proposals'];
        $id = $raise()['proposal']['id'];
        $resolve = fn (array $change = []): array => $this->called('proposal:resolve', $change + ['id' => $id, 'status' => 'declined', 'reason' => 'not now']);

        $this->keepsWhatItDeclares($this->operation('proposal:resolve'), [
            'proposal-known' => [static fn (): array => $resolve(['id' => 'prop-none']), 'no proposal found'],
            'answer-has-a-reason' => [static fn (): array => $resolve(['reason' => ' ']), 'reason cannot be empty'],
        ], [
            'answer-kept' => static function () use ($resolve, $read): void {
                self::assertSame('open', $read()[0]['status'], 'nothing that was refused answered it');
                self::assertTrue($resolve()['ok']);
                self::assertSame(['declined', 'not now'], [$read()[0]['status'], $read()[0]['resolution']['reason']]);
                // Its way back: another answer, over the first, and never open again.
                self::assertTrue($resolve(['status' => 'deferred', 'reason' => 'later'])['ok']);
                self::assertSame('deferred', $read()[0]['status']);
            },
        ]);

        $full = new ProposalStore($this->root, 0);
        $this->keepsWhatItDeclares($this->operation('proposal:raise'), [
            'category-known' => [static fn (): array => $raise(['category' => 'gossip']), 'category must be one of'],
            'every-field-said' => [static fn (): array => $raise(['tradeoff' => '']), "required field 'tradeoff' cannot be empty"],
            'not-answered-before' => [static fn (): array => $raise(), 'raising it again does not reopen it'],
            'inbox-has-room' => [static fn (): array => $full->raise(self::proposal('Another')), 'open proposal limit'],
        ], [
            'recorded-open' => function () use ($raise, $read): void {
                self::assertCount(1, $read(), 'nothing that was refused was recorded');
                $raised = $raise(self::proposal('Another'));
                self::assertSame([$raised['proposal']['id'], 'open'], [$read()[0]['id'] === $raised['proposal']['id'] ? $read()[0]['id'] : $read()[1]['id'], $raised['proposal']['status']]);
                // Its way back: a person closes it, and the inbox keeps it.
                self::assertTrue($this->called('proposal:resolve', ['id' => $raised['proposal']['id'], 'status' => 'declined', 'reason' => 'no'])['ok']);
                self::assertCount(2, $read());
            },
            'credentials-masked' => function () use ($raise): void {
                file_put_contents($this->root . '/.env', "SHELF_API_KEY=FAKE-not-a-key-000\n");
                $answer = $raise(['observedEvidence' => 'it answered FAKE-not-a-key-000'] + self::proposal('A third'));
                self::assertTrue($answer['ok']);
                self::assertStringNotContainsString('FAKE-not-a-key-000', json_encode($answer) . file_get_contents($this->root . '/storage/proposals/proposals.jsonl'));
            },
        ]);
    }

    public function testATokenAndItsRevocation(): void
    {
        $known = fn (string $secret): bool => (new TokenVerifier($this->container->get(TokenVerifier::class . '.repository')))->verify(new Credential($secret, CredentialType::Bearer))->isAuthenticated();
        $listed = fn (): array => $this->called('token.list', [])['tokens'];

        $this->keepsWhatItDeclares($this->operation('token.new'), [
            'actor-named' => [fn (): array => $this->called('token.new', ['actor' => ' ', 'scopes' => ['a']]), 'actor'],
            'scopes-named' => [fn (): array => $this->called('token.new', ['actor' => 'ci', 'scopes' => ['']]), 'missing `scopes`'],
        ], [
            'only-its-hash-kept' => function () use ($listed, $known): void {
                self::assertSame([], $listed(), 'nothing that was refused was minted');
                $minted = $this->called('token.new', ['actor' => 'ci', 'scopes' => ['shelf:read']]);
                self::assertTrue($known($minted['token']));
                self::assertStringNotContainsString($minted['token'], serialize([$listed(), $this->container->get(TokenVerifier::class . '.repository')->all()]));
            },
        ]);
        $second = $this->called('token.new', ['actor' => 'other', 'scopes' => ['shelf:read']]);
        $this->keepsWhatItDeclares($this->operation('token.revoke'), [
            'token-known' => [fn (): array => $this->called('token.revoke', ['id' => 'none']), 'no hay ningún token'],
        ], [
            'token-stops-working' => function () use ($second, $listed, $known): void {
                self::assertTrue($known($second['token']), 'control: it worked');
                self::assertTrue($this->called('token.revoke', ['id' => $second['id']])['ok']);
                self::assertFalse($known($second['token']));
                self::assertSame(['ci'], array_column($listed(), 'actor'), 'and no other token went with it');
            },
        ]);
    }

    /** A trial of this house that changes one file. */
    private function trial(string $id): void
    {
        $trial = TrialWorkspace::materialize($this->root, $id, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        file_put_contents($trial->copy . '/config/x.php', "<?php return ['x' => 2];\n");
    }

    public function testATrialGoesInAndComesBackOut(): void
    {
        $house = $this->root . '/config/x.php';
        $before = (string) file_get_contents($house);
        $moved = function (string $operation) use ($house): array {
            $bytes = (string) file_get_contents($house);
            file_put_contents($house, "<?php return ['x' => 9];\n");
            $answer = $this->called($operation, ['workspace' => 'w1']);
            file_put_contents($house, $bytes);

            return $answer;
        };
        $this->trial('w1');

        $this->keepsWhatItDeclares($this->operation('sandbox:promote'), [
            'trial-open' => [fn (): array => $this->called('sandbox:promote', ['workspace' => 'none']), 'no trial «none» to promote'],
            'person-agreed' => [fn (): array => $this->called('sandbox:promote', ['workspace' => 'w1'], new ToolContext(principal: 'key:SEAT', channel: 'mcp', scopes: ['*'])), 'needs a person\'s yes'],
            'house-has-not-moved' => [static fn (): array => $moved('sandbox:promote'), 'moved'],
        ], [
            'changes-landed' => function () use ($house, $before): void {
                self::assertSame($before, file_get_contents($house), 'nothing that was refused landed');
                self::assertSame(['config/x.php'], $this->called('sandbox:promote', ['workspace' => 'w1'])['promoted']);
                self::assertSame("<?php return ['x' => 2];\n", file_get_contents($house));
            },
        ]);
        $this->keepsWhatItDeclares($this->operation('sandbox:undo'), [
            'promotion-kept' => [fn (): array => $this->called('sandbox:undo', ['workspace' => 'none']), 'No recorded promotion to undo'],
            'house-has-not-moved' => [static fn (): array => $moved('sandbox:undo'), 'the target moved since the promotion'],
        ], [
            'house-as-it-was' => function () use ($house, $before): void {
                self::assertSame(['config/x.php'], $this->called('sandbox:undo', ['workspace' => 'w1'])['undone']);
                self::assertSame($before, file_get_contents($house));
            },
        ]);
        $this->trial('w2');
        $this->keepsWhatItDeclares($this->operation('sandbox:discard'), [
            'trial-open' => [fn (): array => $this->called('sandbox:discard', ['workspace' => 'none']), 'no trial «none» to discard'],
        ], [
            'trial-gone' => function () use ($house, $before): void {
                self::assertSame(['w2'], array_column($this->called('sandbox:list', [])['trials'], 'workspace'), 'control: it was open');
                self::assertSame('w2', $this->called('sandbox:discard', ['workspace' => 'w2'])['discarded']);
                self::assertSame([], $this->called('sandbox:list', [])['trials']);
                self::assertSame($before, file_get_contents($house));
            },
        ]);
    }

    public function testWhatTheHouseAppliesOnItsOwn(): void
    {
        $page = ['operation' => 'make', 'what' => 'page'];
        $standing = fn (): array => array_keys($this->called('sandbox:admitted', [])['admitted']);

        $this->keepsWhatItDeclares($this->operation('sandbox:admit'), [
            'operation-admissible' => [fn (): array => $this->signed('sandbox:admit', ['operation' => 'config:set']), 'cannot be admitted'],
            'signed-by-a-person' => [fn (): array => $this->called('sandbox:admit', $page), 'requires the signature'],
            'not-admitted-yet' => [function (): array {
                AppliedTrials::forRoot($this->root)->admit('entity:seed', 'key:' . self::PERSON, '2026-10-07T00:00:00+00:00');

                return $this->signed('sandbox:admit', ['operation' => 'entity:seed']);
            }, 'already admitted'],
        ], [
            'on-the-list' => function () use ($page, $standing): void {
                self::assertSame(['entity:seed'], $standing(), 'nothing that was refused was admitted');
                self::assertSame('key:' . self::PERSON, $this->signed('sandbox:admit', $page)['admitted_by']);
                self::assertContains('make what=page', $standing());
            },
        ]);
        $this->keepsWhatItDeclares($this->operation('sandbox:withdraw'), [
            'signed-by-a-person' => [fn (): array => $this->called('sandbox:withdraw', $page), 'requires the signature'],
            'admitted-now' => [fn (): array => $this->signed('sandbox:withdraw', ['operation' => 'plugins.register']), 'is not admitted'],
        ], [
            'off-the-list-and-remembered' => function () use ($page, $standing): void {
                self::assertTrue($this->signed('sandbox:withdraw', $page)['ok']);
                self::assertSame(['entity:seed'], $standing());
                self::assertSame('key:' . self::PERSON, $this->called('sandbox:admitted', [])['withdrawn']['make what=page']['withdrawn_by']);
                // Its way back, by the operation it names, with the very arguments of the call.
                $back = $this->operation('sandbox:withdraw')->effects?->rollbackOperation();
                self::assertNotNull($back);
                self::assertTrue($this->signed($back->forCli(), $page)['ok']);
                self::assertContains('make what=page', $standing());
            },
        ]);
    }

    public function testARoleOfAnAgent(): void
    {
        $declare = fn (array $change = []): array => $this->called('agent:role:declare', $change + ['name' => 'critic', 'prompt' => 'You review.']);
        $this->keepsWhatItDeclares($this->operation('agent:role:declare'), [
            'name-is-a-name' => [static fn (): array => $declare(['name' => '../x']), 'name must be'],
            'brief-said' => [static fn (): array => $declare(['prompt' => ' ']), 'a role needs a brief'],
        ], [
            'role-reads-back' => function () use ($declare): void {
                self::assertSame([], array_column($this->called('agent:role:list', [])['roles'], 'name'), 'nothing that was refused was written');
                self::assertSame('.milpa/agents/critic.md', $declare()['path']);
                self::assertSame(['critic'], array_column($this->called('agent:role:list', [])['roles'], 'name'));
                $first = file_get_contents($this->root . '/.milpa/agents/critic.md');
                // Its way back: declared again as it was.
                $declare(['prompt' => 'You cook.']);
                self::assertNotSame($first, file_get_contents($this->root . '/.milpa/agents/critic.md'));
                $declare();
                self::assertSame($first, file_get_contents($this->root . '/.milpa/agents/critic.md'));
            },
        ]);
    }

    public function testARecipe(): void
    {
        mkdir($this->root . '/recipes');
        file_put_contents($this->root . '/recipes/broken.json', '{');
        $apply = fn (string $recipe): array => $this->called('recipe:apply', ['recipe' => $recipe]);

        $this->keepsWhatItDeclares($this->operation('recipe:apply'), [
            'recipe-named' => [static fn (): array => $apply('../../etc/x'), 'a recipe is named, not located'],
            'recipe-readable' => [static fn (): array => $apply('broken'), 'is not valid JSON'],
        ], []);
        self::assertStringContainsString('no recipe at recipes/none.json', (string) $apply('none')['error']);
        self::assertStringContainsString('a recipe is named, not located', (string) $apply('a..b')['error'], 'without a slash too');
    }
}
