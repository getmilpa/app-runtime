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

namespace Milpa\AppRuntime\Tests\Proposals;

use Milpa\AppRuntime\Agent\AgentTable;
use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Identity\ResidentSeat;
use Milpa\AppRuntime\Operations\ProposalOperations;
use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Support\AppRoot;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolDefinition;
use PHPUnit\Framework\TestCase;

final class WaveEProposalChannelTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-app-runtime-proposals-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testRaiseListResolveLifecycleIsAppendOnlyRedactedAndIdempotent(): void
    {
        file_put_contents($this->root . '/.env', "OPENAI_API_KEY=sk-top-secret-999999999999\n");

        $store = new ProposalStore($this->root);
        $payload = [
            'category' => 'api_ergonomics',
            'title' => 'Expose pagination meta helper on FilteredQueries',
            'summary' => 'Every list operation repeats pagination math; leaked key sk-top-secret-999999999999 should be scrubbed',
            'affectedRef' => 'milpa/filtered-queries',
            'observedEvidence' => 'Repeated 18 lines of pagination meta across 4 operations with sk-top-secret-999999999999',
            'proposedChange' => 'Add PageResult::toMeta() helper returning page/perPage/total/totalPages',
            'tradeoff' => 'Small surface increase on PageResult VO',
            'workaroundUsed' => 'Built meta array manually in each operation handler',
        ];

        $first = $store->raise($payload, 'resident-agent');
        self::assertTrue($first['ok']);
        self::assertFalse($first['duplicate']);
        $id = $first['proposal']['id'];
        self::assertStringStartsWith('prop-', $id);
        self::assertSame('open', $first['proposal']['status']);

        $rawFile = (string) file_get_contents($store->path());
        self::assertStringNotContainsString('sk-top-secret-999999999999', $rawFile, 'Secrets must be redacted before storage');

        // Exact duplicate of an open proposal is idempotent and appends no extra line.
        $linesBefore = \count(array_filter(explode("\n", trim($rawFile))));
        $dup = $store->raise($payload, 'resident-agent');
        self::assertTrue($dup['ok']);
        self::assertTrue($dup['duplicate']);
        self::assertSame($id, $dup['proposal']['id']);
        $linesAfter = \count(array_filter(explode("\n", trim((string) file_get_contents($store->path())))));
        self::assertSame($linesBefore, $linesAfter);

        // Human resolves the proposal; original line remains intact in append-only JSONL.
        $resolved = $store->resolve($id, 'accepted', 'Added to Wave F backlog', 'decisions/0651', 'rod');
        self::assertTrue($resolved['ok']);
        self::assertSame('accepted', $resolved['proposal']['status']);
        self::assertSame('Added to Wave F backlog', $resolved['proposal']['resolution']['reason']);
        self::assertSame('decisions/0651', $resolved['proposal']['resolution']['reference']);

        $linesResolved = \count(array_filter(explode("\n", trim((string) file_get_contents($store->path())))));
        self::assertSame($linesBefore + 1, $linesResolved, 'Resolution must append a new line without mutating prior lines');

        $listed = $store->list(status: 'accepted', category: 'api_ergonomics');
        self::assertSame(0, $listed['counts']['open']);
        self::assertSame(1, $listed['counts']['accepted']);
        self::assertCount(1, $listed['proposals']);
        self::assertSame($id, $listed['proposals'][0]['id']);

        $summary = $store->summary();
        self::assertSame(0, $summary['open']);
        self::assertSame(1, $summary['accepted']);
        self::assertSame('Added to Wave F backlog', $summary['recent'][0]['resolutionReason']);
        self::assertSame('decisions/0651', $summary['recent'][0]['resolutionReference']);
    }

    public function testOpenLimitFailsClosedAndUnknownResolutionRefuses(): void
    {
        $store = new ProposalStore($this->root, maxOpen: 1);
        $r1 = $store->raise([
            'category' => 'contract_gap',
            'title' => 'First gap',
            'summary' => 'Gap 1',
            'affectedRef' => 'milpa/core',
            'observedEvidence' => 'Error 1',
            'proposedChange' => 'Fix 1',
            'tradeoff' => 'None',
            'workaroundUsed' => 'Manual',
        ]);
        self::assertTrue($r1['ok']);

        $r2 = $store->raise([
            'category' => 'contract_gap',
            'title' => 'Second gap',
            'summary' => 'Gap 2',
            'affectedRef' => 'milpa/core',
            'observedEvidence' => 'Error 2',
            'proposedChange' => 'Fix 2',
            'tradeoff' => 'None',
            'workaroundUsed' => 'Manual',
        ]);
        self::assertFalse($r2['ok']);
        self::assertSame('proposals_open_limit_reached', $r2['code']);

        $missing = $store->resolve('prop-doesnotexist', 'declined', 'Not found');
        self::assertFalse($missing['ok']);
        self::assertSame('proposal_not_found', $missing['code']);
    }

    public function testAnInvocationWithoutAnActorUsesTheProposalDefaults(): void
    {
        $container = new DIContainer();
        $container->registerService(AppRoot::class, new AppRoot($this->root));
        $operations = array_column((new ProposalOperations($container))->operations(), null, 'name');
        $context = new InvocationContext();

        $raised = ($operations['proposal:raise']->handler)([
            'category' => 'missing_primitive',
            'title' => 'Add a money value object',
            'summary' => 'Three plugins implement the same currency rules.',
            'affectedRef' => 'milpa/data',
            'observedEvidence' => 'Three local implementations',
            'proposedChange' => 'Share one Money type',
            'tradeoff' => 'One extra class',
            'workaroundUsed' => 'Integer cents',
        ], $context);
        self::assertSame('agent', $raised['proposal']['actor']);

        $resolved = ($operations['proposal:resolve']->handler)([
            'id' => $raised['proposal']['id'], 'status' => 'deferred', 'reason' => 'Revisit at the next release',
        ], $context);
        self::assertSame('human', $resolved['proposal']['resolution']['resolvedBy']);
    }

    public function testGovernanceInvariantsZeroAuthorityForRaiseAndHumanOnlyForResolve(): void
    {
        $container = new DIContainer();
        $container->registerService(AppRoot::class, new AppRoot($this->root));

        $ops = [];
        foreach ((new ProposalOperations($container))->operations() as $op) {
            $ops[$op->name] = $op;
        }

        self::assertArrayHasKey('proposal:raise', $ops);
        self::assertArrayHasKey('proposals:list', $ops);
        self::assertArrayHasKey('proposal:resolve', $ops);

        /** @var Operation $raise */
        $raise = $ops['proposal:raise'];
        self::assertTrue(AgentTable::offers($raise), 'proposal:raise must be offered to the agent');
        self::assertFalse(HouseWork::declaresWork($raise), 'proposal:raise is house self-log, never domain work');
        self::assertFalse((new TrialRouter($this->root, new TrialRunner(), ''))->eligible($raise), 'proposal:raise appends directly to the house inbox, never into a disposable trial');
        self::assertSame(['agent:run'], $raise->scopes, 'finite resident seats hold agent:run');
        self::assertFalse($raise->requiresConfirmation);
        self::assertSame(Authority::None, $raise->effectCeiling()->authority);
        self::assertSame(Externality::None, $raise->effectCeiling()->externality);
        self::assertSame(Subject::Data, $raise->effectCeiling()->subject);
        self::assertNotContains('http', $raise->surfaces ?? [], 'proposal:raise must not expose HTTP by default');

        // A seated resident (finite principal, no wildcard) is authorized to raise proposals, never to resolve them.
        $policy = new PluginAuthoringPolicy($this->root);
        $seatContext = new ToolContext('key:CCCC3333DDDD4444EEEE5555FFFF6666AAAA7777', 'cli', ResidentSeat::SCOPES);
        $raiseTool = new ToolDefinition(
            McpProjector::toolName($raise->name),
            $raise->description,
            $raise->inputSchema ?? [],
            $raise->handler,
            scopes: $raise->scopes,
            mutating: $raise->mutating,
        );
        self::assertTrue($policy->authorize($seatContext, $raiseTool, [])->allowed, 'seated resident must be allowed to call proposal:raise');

        /** @var Operation $list */
        $list = $ops['proposals:list'];
        self::assertTrue(AgentTable::offers($list));
        self::assertFalse($list->mutating);

        /** @var Operation $resolve */
        $resolve = $ops['proposal:resolve'];
        self::assertFalse(AgentTable::offers($resolve), 'proposal:resolve MUST NEVER be offered to the agent');
        self::assertSame([], $resolve->scopes);
        self::assertSame(['cli'], $resolve->surfaces);
        self::assertSame(Authority::Privileged, $resolve->effectCeiling()->authority);
        self::assertSame('id', $resolve->namedTarget);
        $resolveTool = new ToolDefinition(
            McpProjector::toolName($resolve->name),
            $resolve->description,
            $resolve->inputSchema ?? [],
            $resolve->handler,
            scopes: $resolve->scopes,
            mutating: $resolve->mutating,
        );
        self::assertFalse($policy->authorize($seatContext, $resolveTool, ['id' => 'prop-1'])->allowed, 'seated resident must be refused proposal:resolve');

        // Proposals ledger is withheld from trial copies so promotions never overwrite raised proposals.
        self::assertTrue(SecretFiles::withheldFromCopy(ProposalStore::RELATIVE_PATH));

        // End-to-end invocation through ProposalOperations handlers.
        $res = ($raise->handler)([
            'category' => 'missing_primitive',
            'title' => 'Add money VO',
            'summary' => 'Apps repeat integer cents + currency code',
            'affectedRef' => 'milpa/data',
            'observedEvidence' => 'Duplicated in 3 plugins',
            'proposedChange' => 'Provide optional Money value object',
            'tradeoff' => 'One extra VO class',
            'workaroundUsed' => 'Used int cents property',
        ], new InvocationContext(actor: 'test-agent'));
        self::assertTrue($res['ok']);

        $resolved = ($resolve->handler)([
            'id' => $res['proposal']['id'],
            'status' => 'deferred',
            'reason' => 'Revisit after muscul.io billing slice',
        ], new InvocationContext(actor: 'rod'));
        self::assertTrue($resolved['ok']);
        self::assertSame('deferred', $resolved['proposal']['status']);
    }
}
