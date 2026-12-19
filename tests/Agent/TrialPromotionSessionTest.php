<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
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
use Milpa\Agent\EffectObservation;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\TrialPromotionSession;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\TrialWriteBoundary;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\ApprovedPromotion;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ResultBudget;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Recovery uses one identified stream, the native pair and the old
 * workspace's independent write boundary. No receipt is authorization.
 *
 * @guards the upgrade path of individual multipart handoffs (0655)
 *
 * @refuses session substitution, incomplete evidence and fallback from damaged host records
 *
 * @subject-in milpa/app-runtime, milpa/agent
 */
final class TrialPromotionSessionTest extends TestCase
{
    private const SESSION = 's-staging';
    private const FILE = 'src/Plugins/Owned/Probe.php';
    private const PART = self::FILE . '.milpa-part';
    private const BYTES = "<?php\n// café\n";
    private SessionStore $sessions;
    private TrialWorkspace $ws;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/milpa-stage-session-' . bin2hex(random_bytes(5));
        mkdir($root . '/src/Plugins/Owned', 0o700, true);
        file_put_contents($root . '/' . self::FILE, '<?php');
        $this->ws = TrialWorkspace::materialize($root, 'w00000011abcd22ff', dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        TrialWriteBoundary::trialBinds($this->ws, ['src/Plugins/Owned', 'tests/Plugins/Owned']);
        file_put_contents($this->ws->copy . '/' . self::PART, self::BYTES);
        $this->sessions = new SessionStore(new InMemoryEventStore());
        $this->sessions->start(self::SESSION, 'trial', AutonomyMode::Ask);
        $this->sessions->start('s-other', 'another session', AutonomyMode::Ask);
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->ws->root);
    }

    /** @return iterable<string, array{string}> */
    public static function cases(): iterable
    {
        foreach (['direct', 'internal', 'same-session', 'different-session', 'no-context', 'no-store', 'space', 'unrelated-session',
            'injected-array', 'injected-id', 'missing-tool', 'missing-run', 'reversed', 'later-run', 'other-workspace',
            'wrong-tool', 'operation', 'bad-arguments', 'bad-output', 'bad-status', 'bad-report', 'truncated', 'confirm',
            'bad-mode', 'failed', 'exit', 'context-split', 'mutable', 'wrong-class', 'scope', 'no-binding', 'other-binding',
            'marker', 'pending', 'marker-link', 'binding-link', 'wrong-selector', 'new-selector', 'exact-selector', 'null-selector',
            'reused-new', 'wrong-aggregate', 'wrong-continuation', 'other-session-pair',
            'verified', 'arbitrary-output', 'wrong-content', 'other-path', 'extra-diff', 'other-arguments'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('cases')]
    public function testOnlyAnIntactPairInThisSessionCanRecoverAProposal(string $case): void
    {
        $this->record($case);
        $this->tamper($case);
        $bound = in_array($case, ['internal', 'same-session', 'different-session', 'context-split'], true);
        $session = match ($case) {
            'space' => ' ' . self::SESSION,
            'different-session', 'unrelated-session' => 's-other',
            'internal', 'no-context', 'injected-array', 'injected-id' => null,
            default => self::SESSION,
        };
        $extra = match ($case) {
            'injected-array' => [TrialPromotionSession::class => ['id' => self::SESSION]],
            'injected-id' => [TrialPromotionSession::class => self::SESSION],
            default => [],
        };
        $caller = new ToolContext(channel: 'cli', scopes: ['plugins.Owned:write'], extra: $extra);
        if ($bound) {
            $caller = TrialPromotionSession::attach($caller, $this->sessions, $case === 'context-split' ? 's-other' : self::SESSION);
        }
        $op = (new TrialOperations(new DIContainer(), $case === 'no-store' ? null : $this->sessions, $this->ws->root, bootProbe: null))->operations()[0];
        $input = ['workspace' => $this->ws->id] + ($session === null ? [] : ['session' => $session]);
        $approved = ApprovedPromotion::of($caller, $this->ws->root, $this->ws->id);
        $result = ($op->handler)($input, null, $approved);
        $allowed = in_array($case, ['direct', 'internal', 'same-session', 'new-selector', 'exact-selector'], true);
        self::assertSame($allowed, $result['ok'], (string) json_encode($result));
        if ($allowed) {
            self::assertSame(self::BYTES, file_get_contents($this->ws->root . '/' . self::PART));
            self::assertDirectoryDoesNotExist($this->ws->copy);
        } else {
            self::assertFileDoesNotExist($this->ws->root . '/' . self::PART);
            self::assertDirectoryExists($this->ws->copy);
        }
    }

    private function record(string $case): void
    {
        $id = $this->ws->id;
        $args = ['mode' => 'start', 'plugin' => 'Owned', 'class' => 'Probe', 'content' => self::BYTES];
        $out = ['ok' => true, 'partial' => 'started', 'file' => self::FILE,
            'staging' => self::PART, 'sha256' => hash('sha256', self::BYTES)];
        match ($case) {
            'wrong-class' => $args['class'] = 'Other',
            'bad-mode' => $args['mode'] = 'finish',
            'new-selector', 'reused-new' => $args['workspace'] = 'new',
            'exact-selector' => $args['workspace'] = $id,
            'null-selector' => $args['workspace'] = null,
            'wrong-selector' => $args['workspace'] = 'w0000000000000000',
            'wrong-content' => $args['content'] = 'wrong',
            'other-path' => $out['file'] = 'src/Plugins/Other/Probe.php',
            'verified' => $out['verified'] = 'not a part',
            'arbitrary-output' => $out['ok'] = false,
            default => null,
        };
        $run = [
            'workspace' => $case === 'other-workspace' ? 'w0' : $id,
            'operation' => $case === 'operation' ? 'make' : 'implement',
            'bounds' => $case === 'scope' ? [] : TrialWriteBoundary::PLUGIN_BOUNDS,
            'arguments_digest' => EffectObservation::argumentsDigest($case === 'bad-arguments' ? [] : $args),
            'exit' => $case === 'exit' ? 1 : 0,
            'report' => $case === 'bad-report' ? [] : $this->ws->diff(),
            'output_digest' => hash('sha256', $case === 'bad-output' ? 'different' :
                json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"),
        ];
        $result = ['workspace' => $id, 'ran_in_trial' => true, 'applied' => false, 'output' => $out,
            'changed' => [self::PART => $case === 'bad-status' ? 'modified' : 'added'],
            'to_apply' => ['operation' => 'sandbox:promote', 'arguments' => ['workspace' => $case === 'wrong-continuation' ? 'w0' : $id]]];
        if ($case === 'reused-new') {
            $this->sessions->recordTrialRun(self::SESSION, ['report' => []] + $run);
        }
        if ($case === 'wrong-aggregate') {
            $result['workspace_changed'] = [];
        }
        $text = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (!in_array($case, ['missing-run', 'reversed'], true)) {
            $this->sessions->recordTrialRun(self::SESSION, $run);
        }
        if ($case !== 'missing-tool') {
            $this->sessions->recordToolCall(
                $case === 'other-session-pair' ? 's-other' : self::SESSION,
                $case === 'wrong-tool' ? 'edit' : 'implement',
                $case === 'other-arguments' ? [] : $args,
                $text,
                $case !== 'failed',
                $case !== 'mutable',
                mb_strlen($text) + (int) ($case === 'truncated'),
                $case === 'confirm',
            );
        }
        if (in_array($case, ['later-run', 'reversed'], true)) {
            $this->sessions->recordTrialRun(self::SESSION, $run);
        }
    }

    private function tamper(string $case): void
    {
        $marker = $this->ws->baseDirectory() . '/staging-attribution.json';
        $binding = $this->ws->baseDirectory() . '/authoring.json';
        if ($case === 'binding-link') {
            rename($binding, $binding . '.saved');
            symlink($binding . '.saved', $binding);
        }
        match ($case) {
            'no-binding' => unlink($binding),
            'other-binding' => file_put_contents($binding, '{"plugin":"Other","write_paths":[]}'),
            'marker' => file_put_contents($marker, '{'),
            'pending' => file_put_contents($marker, '{"pending":true}'),
            'marker-link' => symlink('missing', $marker),
            'extra-diff' => file_put_contents($this->ws->copy . '/extra', 'foreign'),
            default => null,
        };
    }

    public function testSessionTransportPreservesTheWholeContextAndNeverAddsAuthority(): void
    {
        $caller = new ToolContext(
            principal: 'worker',
            channel: 'web',
            scopes: [],
            request_id: 'request',
            ip: '127.0.0.1',
            userAgent: 'test',
            extra: ['consent.arguments' => ['workspace' => $this->ws->id]],
            mode: 'plan',
            resultBudget: ResultBudget::json(128)
        );
        $bound = TrialPromotionSession::attach($caller, $this->sessions, self::SESSION);
        foreach (['principal', 'channel', 'scopes', 'request_id', 'ip', 'userAgent', 'mode', 'resultBudget'] as $field) {
            self::assertSame($caller->$field, $bound->$field);
        }
        self::assertSame($caller->extra, array_diff_key($bound->extra, [TrialPromotionSession::class => true]));
        self::assertStringNotContainsString(self::SESSION, json_encode($bound->extra, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey(TrialOperations::APPROVED_PROMOTION, $bound->extra);
    }
}
