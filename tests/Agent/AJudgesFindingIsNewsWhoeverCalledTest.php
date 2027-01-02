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
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\RecordedEdit;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What a judge finds is news for the progress guard whoever made the call (greenhouse evidence/1324).
 *
 * A resident with no finite write set was rejected four times, each time for another reason, and the guard ended the
 * leg with `newDiagnostics: 0`. The four receipts were complete. Their witness was thrown away twice over: for every
 * caller whose trial had no finite write set, and for every `edit`. These cases run the installed landing gate behind
 * the real trial door; only the external judges are stand-ins.
 */
final class AJudgesFindingIsNewsWhoeverCalledTest extends TestCase
{
    private const SESSION = 's-findings';
    private const SUBJECT = 'src/Plugins/Blog/Services/Posts.php';
    private const UNRESTRICTED = ['*'];
    private const SEAT = ['agent:read', 'plugins.Blog:write'];

    private string $root;
    private InMemoryEventStore $events;
    private SessionStore $sessions;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-findings-' . bin2hex(random_bytes(5));
        foreach ([self::SUBJECT => 'App\\Plugins\\Blog\\Services;final class Posts', 'tests/Plugins/Blog/PostsTest.php' => 'App\\Tests\\Plugins\\Blog;final class PostsTest'] as $path => $declares) {
            mkdir(\dirname($this->root . '/' . $path), 0o700, true);
            file_put_contents($this->root . '/' . $path, "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . str_replace(';', ";\n\n", $declares) . "\n{\n    // body\n}\n");
        }
        mkdir($this->root . '-judges', 0o700);
        // A finding for each `// RED:<name>` of the file, and a failing test for `// FAILS`.
        file_put_contents($this->root . '-judges/static.php', <<<'PHP'
            <?php
            $file = $argv[$argc - 1];
            preg_match_all('~// RED:(\w+)~', (string) file_get_contents($file), $red);
            $messages = array_map(static fn (string $name): array => ['message' => "Class {$name} not found.", 'line' => 9, 'ignorable' => true, 'identifier' => 'class.notFound'], $red[1]);
            echo json_encode(['totals' => ['errors' => 0, 'file_errors' => count($messages)], 'errors' => [], 'files' => $messages === [] ? [] : [$file => ['errors' => count($messages), 'messages' => $messages]]]), "\n";
            exit($messages === [] ? 0 : 1);
            PHP);
        file_put_contents($this->root . '-judges/behavior.php', <<<'PHP'
            <?php
            $red = str_contains((string) file_get_contents(dirname($argv[$argc - 1], 4) . '/src/Plugins/Blog/Services/Posts.php'), '// FAILS');
            echo $red ? "ERRORS!\nTests: 3, Assertions: 0, Errors: 3.\n" : "OK (1 test, 1 assertion)\n";
            exit($red ? 2 : 0);
            PHP);
        file_put_contents($this->root . '-judges/trial-run.php', '<?php
            chdir(__DIR__);
            require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
            $judges = ' . var_export($this->root . '-judges', true) . ';
            $gate = new Milpa\DevTools\Operations\ImplementHandler(
                new Milpa\DevTools\Support\RootResolver(__DIR__),
                escapeshellarg(PHP_BINARY) . " " . escapeshellarg($judges . "/static.php"),
                escapeshellarg(PHP_BINARY) . " " . escapeshellarg($judges . "/behavior.php"),
            );
            $input = json_decode($argv[2], true);
            $result = $argv[1] === "edit" ? $gate->edit($input) : $gate->handle($input);
            if (is_file($judges . "/rewrite.php")) { $result = (require $judges . "/rewrite.php")($result, __DIR__); }
            echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
            exit(($result["ok"] ?? false) === true ? 0 : 1);
        ');
        file_put_contents($this->root . '-judges/bwrap', "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do [ \"$1\" = \"--setenv\" ] && { export \"$2=$3\"; shift 2; }; shift; done\nshift\nexec \"$@\"\n");
        chmod($this->root . '-judges/bwrap', 0o700);
        $this->events = new InMemoryEventStore();
        $this->sessions = new SessionStore($this->events);
        $this->sessions->start(self::SESSION, 'build the blog', AutonomyMode::Auto);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '-judges'));
    }

    private static function body(string $mark): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Services;\n\nfinal class Posts\n{\n    {$mark}\n}\n";
    }

    /** @return array{string, array<string, mixed>} */
    private static function implement(string $mark): array
    {
        return ['implement', ['plugin' => 'Blog', 'class' => 'Posts', 'content' => self::body($mark)]];
    }

    /** @return array{string, array<string, mixed>} */
    private static function edit(string $mark): array
    {
        return ['edit', ['plugin' => 'Blog', 'class' => 'Posts', 'edits' => [['find' => '// body', 'replace' => $mark]]]];
    }

    /**
     * Make the calls in order, each recorded the way the session gate does, and ask the guard after each one.
     *
     * @param list<array{string, array<string, mixed>}> $calls
     * @param list<string>                              $scopes
     *
     * @return array{ProgressReceipt, array<string, mixed>|null, list<int>} the receipt, the stall the guard declared, and the calls' positions
     */
    private function leg(array $calls, array $scopes, bool $withPolicy = true): array
    {
        $inner = new ToolRegistry(new NullLogger());
        if ($withPolicy) {
            $inner->getPolicyGate()->setCallPolicy(new PluginAuthoringPolicy($this->root));
        }
        $operations = [];
        foreach (['implement' => ImplementHandler::class, 'edit' => EditHandler::class] as $name => $handler) {
            $inner->register($name, $name, ['type' => 'object'], static fn (): array => ['reached_the_host' => true]);
            $operations[] = RecordedEdit::operation(new Operation(
                name: $name,
                description: $name,
                handler: [$handler, 'handle'],
                mutating: true,
                effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Executable),
            ));
        }
        $router = new TrialRouter($this->root, new TrialRunner(bwrap: $this->root . '-judges/bwrap'), $this->root . '-judges/trial-run.php');
        $door = new TrialAwareRegistry($inner, $router, $operations, $this->sessions, self::SESSION);
        $probe = new SessionProgressProbe($this->events, self::SESSION);
        $from = $this->last();
        $said = null;
        $positions = [];
        foreach ($calls as $step => [$tool, $arguments]) {
            $before = $this->last();
            $this->events->append(new Event(SessionStore::PREFIX . self::SESSION, 'session.model_called', ['model' => 'fixture'], $this->events->nextSeq()));
            $result = $door->call($tool, $arguments, new ToolContext(principal: 'resident', channel: 'cli', scopes: $scopes));
            self::assertFalse($result->success, "call {$step} is one the judges reject");
            $witness = null;
            foreach ($this->sessions->stream(self::SESSION) as $event) {
                $witness = $event->seq > $before && $event->type === 'session.effect_observed' ? $event->seq : $witness;
            }
            $positions[] = $this->sessions->recordToolCall(self::SESSION, $tool, $arguments, (string) $result->error, false, true, resultChars: mb_strlen((string) $result->error), awaitingConfirmation: false, effectObservationSeq: $witness);
            $answer = $probe->afterStep($step);
            $said = ($answer['stalled'] ?? false) === true ? $answer : $said;
        }

        return [ProgressReceipt::of($this->sessions->stream(self::SESSION), $from, $this->last()), $said, $positions];
    }

    private function answered(int $seq): string
    {
        foreach ($this->sessions->stream(self::SESSION) as $event) {
            if ($event->seq === $seq) {
                return (string) $event->payload['result'];
            }
        }
        self::fail("no call at {$seq}");
    }

    private function last(): int
    {
        $events = $this->sessions->stream(self::SESSION);

        return $events === [] ? 0 : $events[array_key_last($events)]->seq;
    }

    /** @return iterable<string, array{list<string>}> */
    public static function callers(): iterable
    {
        yield 'a caller with no finite write set' => [self::UNRESTRICTED];
        yield 'a seat' => [self::SEAT];
    }

    /** The window that ended the leg of evidence/1324: two rejected bodies, then two rejected edits, all of them different. */
    #[DataProvider('callers')]
    public function testFourDifferentRejectionsAreFourFindings(array $scopes): void
    {
        [$receipt, $said] = $this->leg([self::implement('// RED:Clock'), self::implement('// FAILS'), self::edit('// RED:Mailer'), self::edit('// RED:Mailer // RED:Queue')], $scopes);

        self::assertSame(4, $receipt->calls);
        self::assertSame(4, $receipt->newDiagnostics);
        self::assertSame(ProgressReceipt::ADVANCING, $receipt->progress);
        self::assertSame([0, 0], [$receipt->newArtifacts, $receipt->newEvidence], 'a finding certifies nothing');
        self::assertNull($said, 'and the guard does not end the leg');
    }

    /** The control: what the guard is for still ends the leg, with either tool. */
    #[DataProvider('callers')]
    public function testTheSameFindingAgainIsNotNews(array $scopes): void
    {
        [$receipt, $said] = $this->leg([self::implement('// RED:Clock'), self::implement("// RED:Clock\n    // another body"), self::edit('// RED:Clock'), self::edit("// RED:Clock\n    // and another"), self::edit('// RED:Clock')], $scopes);

        self::assertSame(1, $receipt->newDiagnostics, 'another body with the same findings on the same tree, through either tool, is the same finding');
        self::assertNotNull($said);
        self::assertSame(0, $said['receipt']['newDiagnostics']);
    }

    /** @return iterable<string, array{string}> */
    public static function receiptsNobodyCanAttribute(): iterable
    {
        yield 'of another file' => ['$said["diagnostic"]["subject"] = "src/Plugins/Blog/Blog.php";'];
        yield 'of other bytes' => ['$said["diagnostic"]["submitted_sha256"] = hash("sha256", "other");'];
        yield 'with findings it does not add up' => ['$said["diagnostic"]["result"]["fingerprint"] = hash("sha256", "other");'];
        yield 'that did not put the file back' => ['$said["diagnostic"]["rolled_back"] = false;'];
        yield 'of a run that left something' => ['file_put_contents($copy . "/left.txt", "x");'];
        yield 'prose only' => ['unset($said["diagnostic"]);'];
    }

    #[DataProvider('receiptsNobodyCanAttribute')]
    public function testAReceiptThatDoesNotBindToTheCallIsNotNews(string $change): void
    {
        file_put_contents($this->root . '-judges/rewrite.php', '<?php return static function (array $said, string $copy): array { ' . $change . ' return $said; };');

        [$receipt] = $this->leg([self::implement('// RED:Clock'), self::edit('// RED:Mailer')], self::UNRESTRICTED);

        self::assertSame(0, $receipt->newDiagnostics);
    }

    /** A finding-only observation (plain edit or a call without an authoring policy) never opens a recorded edit. */
    public function testAFindingAloneIsNotASourceToEditFrom(): void
    {
        [, , [$unpoliciedImplement]] = $this->leg([self::implement('// RED:Clock')], self::UNRESTRICTED, withPolicy: false);
        [, , [$unrestrictedImplement, $edit]] = $this->leg([self::implement('// RED:Clock'), self::edit('// RED:Mailer')], self::UNRESTRICTED);
        $door = new RecordedEdit($this->root, $this->sessions);
        foreach ([$unpoliciedImplement => self::body('// RED:Clock'), $edit => self::body('// RED:Mailer')] as $seq => $content) {
            try {
                $door->prepare(['plugin' => 'Blog', 'class' => 'Posts', 'source' => ['session' => self::SESSION, 'seq' => $seq, 'sha256' => hash('sha256', $content)],
                    'edits' => [['find' => '// RED', 'replace' => '// GREEN']]], new ToolContext(principal: 'resident', channel: 'cli', scopes: self::UNRESTRICTED));
                self::fail('the recorded door opened for a finding');
            } catch (\RuntimeException $refused) {
                self::assertSame('Recorded producer has no attributable rejection diagnostic.', $refused->getMessage());
            }
        }

        self::assertStringContainsString('This rejection is not a recorded source', $this->answered($unpoliciedImplement), 'and the answer does not send the caller to a door that would refuse it');

        // Controls: both an unrestricted caller with the authoring policy active and a scoped seat produce recorded sources.
        self::assertStringContainsString('Repair the recorded proposal with edit', $this->answered($unrestrictedImplement));
        self::assertSame(self::body('// GREEN:Clock'), $door->prepare(['plugin' => 'Blog', 'class' => 'Posts', 'source' => ['session' => self::SESSION, 'seq' => $unrestrictedImplement, 'sha256' => hash('sha256', self::body('// RED:Clock'))],
            'edits' => [['find' => '// RED', 'replace' => '// GREEN']]], new ToolContext(principal: 'resident', channel: 'cli', scopes: self::UNRESTRICTED))['input']['content']);

        [, , [$bound]] = $this->leg([self::implement('// RED:Clock')], self::SEAT);
        self::assertStringContainsString('Repair the recorded proposal with edit', $this->answered($bound));
        self::assertSame(self::body('// GREEN:Clock'), $door->prepare(['plugin' => 'Blog', 'class' => 'Posts', 'source' => ['session' => self::SESSION, 'seq' => $bound, 'sha256' => hash('sha256', self::body('// RED:Clock'))],
            'edits' => [['find' => '// RED', 'replace' => '// GREEN']]], new ToolContext(principal: 'seat', channel: 'cli', scopes: self::SEAT))['input']['content']);
    }
}
