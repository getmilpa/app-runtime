<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialStagingState;
use Milpa\Command\Effect\{Authority, EffectProfile, Externality, Mutation, Reversibility, Subject};
use Milpa\Command\Operation;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Trial feedback locates a partial without changing producer output or applying its bytes. */
final class TrialPartialContinuationTest extends TestCase
{
    private string $root;
    private string $bwrap;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-partial-note-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Plugins/Owned/Services', 0755, true);
        file_put_contents($this->root . '/src/Plugins/Owned/Services/Renderer.php', '<?php // Live source');
        $this->bwrap = $this->root . '-bwrap';
        file_put_contents(
            $this->bwrap,
            <<<'SH'
#!/bin/sh
while [ "$1" != "--" ] && [ $# -gt 0 ]; do shift; done
shift
exec "$@"
SH
        );
        chmod($this->bwrap, 0755);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
        unlink($this->bwrap);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function cases(): iterable
    {
        foreach (['start', 'append', 'amend', 'reset'] as $mode) {
            yield $mode => [$mode, true];
        }
        foreach (['other-operation', 'inline', 'finish', 'empty-partial', 'missing-partial', 'verified',
            'wrong-path', 'wrong-file', 'missing-file', 'bad-hash', 'missing-hash', 'different-hash',
            'no-change', 'extra-change', 'deleted', 'missing-output'] as $case) {
            yield $case => [$case, false];
        }
    }

    #[DataProvider('cases')]
    public function testOnlyAnUnambiguousPartialGetsTheContinuationNote(string $case, bool $expected): void
    {
        $file = 'src/Plugins/Owned/Services/Renderer.php';
        $staging = $file . '.milpa-part';
        if (in_array($case, ['append', 'amend', 'reset', 'deleted'], true)) {
            file_put_contents($this->root . '/' . $staging, $case === 'append' ? '<?php // ' : 'Earlier part');
        }
        $before = is_file($this->root . '/' . $staging) ? file_get_contents($this->root . '/' . $staging) : null;
        $operation = $case === 'other-operation' ? 'edit' : 'implement';
        $input = ['fixture' => $case, 'mode' => in_array($case, ['append', 'amend', 'reset', 'finish'], true) ? $case : 'start'];
        if ($case === 'inline') {
            unset($input['mode']);
        }
        $input += ['plugin' => 'Owned', 'class' => 'Renderer'] + match ($case) {
            'reset' => [],
            'amend' => ['expected_sha256' => hash('sha256', 'Earlier part'),
                'edits' => [['find' => 'Earlier part', 'replace' => "<?php // Partial renderer\n"]]],
            'append' => ['content' => "Partial renderer\n"],
            default => ['content' => "<?php // Partial renderer\n"],
        };
        $registry = $this->registry($operation);
        $result = $registry->call($operation, $input);

        self::assertSame('<?php // Live source', file_get_contents($this->root . '/' . $file));
        self::assertSame($before, is_file($this->root . '/' . $staging) ? file_get_contents($this->root . '/' . $staging) : null);
        if (!$expected) {
            self::assertFalse($result->success);
            if (in_array($case, ['finish', 'deleted'], true)) {
                self::assertSame('clean_ready', $result->data['staging_state']);
                self::assertArrayNotHasKey('trial', $result->meta);
                return;
            }
            self::assertSame('pending_corrupt', $result->data['staging_state']);
            self::assertStringContainsString('workspace=new', (string) $result->error);
            self::assertStringNotContainsString('mode=finish', (string) $result->error);
            self::assertArrayNotHasKey('to_apply', $result->data);
            self::assertArrayNotHasKey('applies', $result->data);
            self::assertSame(0, $result->meta['trial']['exit']);
            return;
        }
        self::assertTrue($result->success, (string) $result->error);
        self::assertTrue($result->data['ran_in_trial']);
        self::assertFalse($result->data['applied']);
        $note = $result->data['note'];
        self::assertSame('active_standalone_part', $result->data['staging_state']);
        self::assertStringStartsWith('The accepted part exists only in this trial.', $note);
        self::assertSame(
            ['amend', 'append', 'finish', 'reset', ...(TrialStagingState::supportsDiscard() ? ['discard'] : []), ...($case === 'reset' ? ['start'] : [])],
            array_column(array_column($result->data['allowed_next'], 'args'), 'mode'),
        );
        self::assertSame(['operation' => 'sandbox:promote', 'arguments' => ['workspace' => $result->data['workspace']]], $result->data['to_apply']);
        self::assertSame('sandbox:discard', $result->data['to_discard']['operation']);
        self::assertSame(['ok' => true, 'file' => $file, 'staging' => $staging,
            'sha256' => hash('sha256', $case === 'reset' ? '<?php // Live source' : "<?php // Partial renderer\n"), 'partial' => 'Producer says append next'], $result->data['output']);
        if ($case === 'start') {
            self::assertTrue($result->data['composable']);
            self::assertStringContainsString('mode=append', $note);
            self::assertStringContainsString('mode=finish', $note);
            self::assertStringContainsString('sandbox:discard', $note);
            self::assertArrayNotHasKey('applies', $result->data);
        } else {
            self::assertStringContainsString('manual handoff', $note);
            self::assertStringContainsString('check that its domain result succeeded', $note);
            self::assertStringContainsString('unchanged and unverified', $note);
            self::assertStringContainsString('expected_sha256=' . $result->data['output']['sha256'], $note);
        }
        self::assertArrayNotHasKey('verified', $result->data['output']);
        self::assertArrayNotHasKey('authorization', $result->data);
        self::assertSame($result->data['output']['sha256'], $result->meta['trial']['report'][$staging]['sha256']);
    }

    public function testAFailedProducerNeverReceivesTheSuccessfulPartialNote(): void
    {
        $result = $this->registry('implement')->call('implement', ['fixture' => 'failed', 'mode' => 'start']);
        self::assertFalse($result->success);
        // The refusal travels with its reason (evidence/1002), and the success note does not ride it.
        self::assertStringContainsString('Producer refused the part', (string) $result->error);
        self::assertStringNotContainsString('Producer says append next', (string) $result->error);
        self::assertArrayNotHasKey('note', $result->data);
        self::assertArrayNotHasKey('to_apply', $result->data);
        self::assertFileDoesNotExist($this->root . '/src/Plugins/Owned/Services/Renderer.php.milpa-part');
    }

    private function registry(string $name): TrialAwareRegistry
    {
        $inner = new ToolRegistry(new NullLogger());
        $inner->register($name, 'Fixture authoring', ['type' => 'object'], static function (): never {
            throw new \RuntimeException('The host handler must not run');
        });
        $operation = new Operation(
            name: $name,
            description: 'Fixture authoring',
            handler: static fn (): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable
            )
        );
        $router = new TrialRouter($this->root, new TrialRunner(bwrap: $this->bwrap), dirname(__DIR__) . '/Fixtures/trial-partial-runner.php');

        return new TrialAwareRegistry($inner, $router, [$operation]);
    }
}
