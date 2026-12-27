<?php

/**
 * This file is part of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Framework;

use Milpa\AppRuntime\Framework\FrameworkApply;
use Milpa\AppRuntime\Framework\FrameworkReconciliation;
use Milpa\AppRuntime\Framework\FrameworkStamp;
use Milpa\AppRuntime\Framework\FrameworkUpdate;
use Milpa\AppRuntime\Operations\FrameworkOperations;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Console\OperationRunner;
use Milpa\AppRuntime\Tests\Operations\KeepsWhatItDeclares;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * APPLYING TAKES `offered` AND `added`, AND NOTHING ELSE — the safety story of the whole arc.
 *
 * `offered` is «the skeleton moved this file and the house did not»: the bytes being replaced are the
 * ones the skeleton handed over, so taking the new ones loses nothing. Everything else is left, and the
 * two that are left BY NAME are the dangerous ones — `conflicted`, where overwriting destroys the
 * house's work, and `unrecorded`, which is the same risk without the evidence to see it
 * (greenhouse decisions/0294, 0295).
 */
#[CoversClass(FrameworkApply::class)]
#[CoversClass(FrameworkUpdate::class)]
#[CoversClass(FrameworkOperations::class)]
final class ApplyingTakesOnlyWhatIsSafeTest extends TestCase
{
    use KeepsWhatItDeclares;

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            foreach (glob($dir . '/{,*/,*/*/}*', \GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            exec('rm -rf ' . escapeshellarg($dir . '/.git'));
            foreach (['config', 'public', '.milpa', 'tools', 'bin', 'storage/framework-releases', 'storage'] as $d) {
                @rmdir($dir . '/' . $d);
            }
            @rmdir($dir);
        }
    }

    private function dir(string $tag): string
    {
        $dir = sys_get_temp_dir() . '/milpa-' . $tag . '-' . uniqid('', true);
        foreach (['config', 'public', '.milpa', 'tools'] as $d) {
            mkdir($dir . '/' . $d, 0o777, true);
        }
        $this->dirs[] = $dir;

        return $dir;
    }

    /** It writes the paths it was given, and skips one the release does not carry. */
    public function testItWritesWhatItIsGivenAndSkipsWhatTheReleaseDoesNotCarry(): void
    {
        $tree = $this->dir('release');
        $house = $this->dir('house');
        file_put_contents($tree . '/public/index.php', "<?php // the newer entry\n");
        file_put_contents($tree . '/tools/new.php', "<?php // grew\n");
        file_put_contents($house . '/public/index.php', "<?php // the older entry\n");

        $written = FrameworkApply::take($tree, $house, ['public/index.php', 'tools/new.php', 'config/gone.php']);

        self::assertSame(['public/index.php', 'tools/new.php'], $written, 'a path the release does not carry is skipped, not reported as written');
        self::assertSame("<?php // the newer entry\n", file_get_contents($house . '/public/index.php'));
        self::assertFileExists($house . '/tools/new.php', 'an added file is created');
        self::assertFileDoesNotExist($house . '/config/gone.php');
    }

    /** A path it was not given is never touched, however tempting the diff looks. */
    public function testItTouchesNothingItWasNotGiven(): void
    {
        $tree = $this->dir('release');
        $house = $this->dir('house');
        file_put_contents($tree . '/config/app.php', "<?php return ['theirs' => true];\n");
        file_put_contents($house . '/config/app.php', "<?php return ['mine' => true];\n");

        FrameworkApply::take($tree, $house, []);

        self::assertSame("<?php return ['mine' => true];\n", file_get_contents($house . '/config/app.php'), 'the house keeps its own bytes');
    }

    /**
     * 🚨 THE ROWS THE OPERATION WOULD TAKE ARE EXACTLY `offered` AND `added`.
     *
     * Asserted against the reconciliation's own answers rather than by re-deriving them, because two
     * places deciding what is safe to overwrite is one place too many — and the one that would be wrong
     * is whichever was written second.
     */
    public function testOnlyOfferedAndAddedAreEverConsideredSafe(): void
    {
        $house = $this->dir('house');
        $birth = [
            'composer.json' => "{\"name\":\"milpa/framework\"}\n",
            'public/index.php' => "<?php // entry\n",
            'config/app.php' => "<?php return [];\n",
        ];
        foreach ($birth as $path => $bytes) {
            file_put_contents($house . '/' . $path, $bytes);
        }
        file_put_contents($house . '/tools/kept.php', "<?php // present, unrecorded\n");
        file_put_contents($house . '/' . FrameworkStamp::PATH, (string) json_encode([
            'version' => '0.48.1',
            'born' => ['version' => '0.48.1', 'at' => 'now', 'files' => array_map(
                static fn (string $b): string => hash('sha256', $b),
                $birth,
            )],
        ]));
        // the house moved config/app.php, so the skeleton moving it too is a conflict
        file_put_contents($house . '/config/app.php', "<?php return ['mine' => true];\n");

        $ships = array_map(static fn (string $b): string => hash('sha256', $b), $birth);
        $ships['public/index.php'] = hash('sha256', "<?php // newer entry\n");   // offered
        $ships['config/app.php'] = hash('sha256', "<?php return ['theirs' => true];\n"); // conflicted
        $ships['tools/kept.php'] = hash('sha256', "<?php // theirs\n");          // unrecorded (on disk)
        $ships['tools/brand-new.php'] = hash('sha256', "<?php // added\n");      // added (not on disk)

        $rows = FrameworkReconciliation::rows($house, $ships);
        self::assertNotNull($rows);
        $byStatus = [];
        foreach ($rows as $row) {
            $byStatus[$row['status']][] = $row['path'];
        }

        self::assertSame(['public/index.php'], $byStatus[FrameworkReconciliation::OFFERED] ?? []);
        self::assertSame(['tools/brand-new.php'], $byStatus[FrameworkReconciliation::ADDED] ?? []);
        self::assertSame(['config/app.php'], $byStatus[FrameworkReconciliation::CONFLICTED] ?? [], 'never taken');
        self::assertSame(['tools/kept.php'], $byStatus[FrameworkReconciliation::UNRECORDED] ?? [], 'never taken either');
    }

    /** The act declares what it is: privileged, persistent, on something executable, and scoped. */
    public function testTheActDeclaresItselfPrivilegedAndScoped(): void
    {
        $apply = null;
        foreach ((new FrameworkOperations())->operations() as $operation) {
            if ($operation->name === 'framework:apply') {
                $apply = $operation;
            }
        }

        self::assertInstanceOf(Operation::class, $apply);
        self::assertSame(Mutation::Persistent, $apply->effects?->mutation);
        self::assertSame(Authority::Privileged, $apply->effects?->authority, 'it rewrites the files this app boots from');
        self::assertSame(\Milpa\Command\Effect\Reversibility::ManualRecovery, $apply->effects?->reversibility, 'git is the way back, and the operation refuses when git cannot be it');
        self::assertSame(Subject::Executable, $apply->effects?->subject);
        self::assertSame(['framework:apply'], $apply->scopes, 'a scope, so no host can expose it over HTTP without a judge');
        self::assertTrue($apply->mutating);
    }

    /** And the two readers next to it declare that they read. */
    public function testTheReadersDeclareThatTheyRead(): void
    {
        $names = [];
        foreach ((new FrameworkOperations())->operations() as $operation) {
            $names[$operation->name] = $operation;
        }

        self::assertSame(Mutation::None, $names['framework:provenance']->effects?->mutation, 'this one really does write nothing');
        // 🚨 `None` IS TRUE ONLY BECAUSE THE READ WAS MADE NOT TO PERSIST. It first declared None while
        // caching a release's hashes — and None means «leaves nothing a LATER RUN could observe», which
        // a file under storage/ plainly is. Then Ephemeral, whose words are «dies with the process». It
        // was neither. `Persistent` would have been true and would have demanded `--sign` to ask a
        // question, so the read stopped writing instead (greenhouse decisions/0296).
        self::assertSame(Mutation::None, $names['framework:diff']->effects?->mutation);
        self::assertFalse($names['framework:diff']->mutating, 'and the flag agrees, which is what the signature gate reads');
        self::assertSame([], $names['framework:diff']->scopes, 'reading a public registry needs no scope');
        self::assertFalse($names['framework:provenance']->mutating);
    }

    /**
     * 🚨 GIT MUST BE ABLE TO BE THE WAY BACK, and «tracked» is not the same as «clean».
     *
     * `Reversibility::ManualRecovery` is a promise that a person can get back, and git is how. The first
     * guard asked `git status --porcelain`, which answers EMPTY for a file git has never seen — an
     * untracked or ignored one — and empty reads exactly like clean.
     *
     * Measured in the real lab layout, where a cattle app sits inside this house's own repository under
     * a gitignored `var/lab/`: `rev-parse` said yes, `status` said clean, and git held no copy of a
     * single file. The guard would have declared a way back that did not exist
     * (greenhouse decisions/0295, evidence/0621).
     *
     * Run here rather than read out of the source: these three refusals are what a person is told, and
     * the earlier version of this test asserted them by grepping the file — which passes just as well
     * when the sentence has moved somewhere it can no longer be reached.
     */
    public function testItRefusesWhenGitCannotBeTheWayBack(): void
    {
        $house = $this->houseWithAnOfferedFile();

        $noRepo = FrameworkUpdate::apply($house, self::AGAINST);
        self::assertSame([], $noRepo['applied']);
        self::assertStringContainsString('not a git repository', (string) $noRepo['refused']);

        $this->git($house, 'init -q');
        $untracked = FrameworkUpdate::apply($house, self::AGAINST);
        self::assertSame([], $untracked['applied']);
        self::assertStringContainsString('git has never seen these files', (string) $untracked['refused'], 'the refusal `git status` alone could never make');
        self::assertStringContainsString('composer.json', (string) $untracked['refused'], 'and it names which');

        // THE DIRTY ARM NEEDS A FILE THAT IS STILL `offered`. Editing the file to make git see a change
        // also makes the HOUSE the one who moved it, which turns it `conflicted` — and «nothing is safe
        // to take» then fires before the git guard is ever reached. So the commit carries OTHER bytes
        // and the birth bytes are written back: born == now, and git still sees a modification. The two
        // views are independent, which is the point of asking git at all.
        $birth = (string) file_get_contents($house . '/composer.json');
        file_put_contents($house . '/composer.json', "{\"name\":\"committed/other\"}\n");
        $this->git($house, 'add -A');
        $this->git($house, '-c user.email=t@t -c user.name=t commit -qm other');
        file_put_contents($house . '/composer.json', $birth);

        $dirty = FrameworkUpdate::apply($house, self::AGAINST);
        self::assertSame([], $dirty['applied']);
        self::assertStringContainsString('uncommitted changes', (string) $dirty['refused'], 'an uncommitted edit is not overwritten, even where the reconciliation says the file is safe');

        self::rmGit($house);
    }

    /** What `framework:apply` declares about itself is what it does (greenhouse decisions/0183). */
    public function testItKeepsWhatItDeclares(): void
    {
        $apply = array_column((new FrameworkOperations())->operations(), null, 'name')['framework:apply'];
        $in = fn (bool $stamped = true, bool $offered = true): array => FrameworkUpdate::apply($this->houseWithAnOfferedFile(stamped: $stamped, offered: $offered), self::AGAINST);

        $this->keepsWhatItDeclares($apply, [
            'birth-record-kept' => [static fn (): array => $in(stamped: false), 'no birth record'],
            'something-safe-to-take' => [static fn (): array => $in(offered: false), 'nothing is safe to take'],
            'git-is-the-way-back' => [static fn (): array => $in(), 'not a git repository'],
        ], [
            // The handler hands the house's own witness to this very step; here one that says no.
            'house-boots-with-it' => function (): void {
                [$tree, $house] = [$this->dir('release'), $this->dir('house')];
                file_put_contents($tree . '/public/index.php', '<?php // the newer entry');
                file_put_contents($house . '/public/index.php', '<?php // the older entry');
                $says = static fn (?string $no): BootWitnessInterface => new class ($no) implements BootWitnessInterface {
                    public function __construct(private readonly ?string $no)
                    {
                    }

                    public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
                    {
                        if ($this->no === null) {
                            $commit();
                        }

                        return ['refused' => $this->no, 'said' => []];
                    }
                };

                $refused = FrameworkApply::takeIfItBoots($tree, $house, ['public/index.php'], $says('it does not boot'));
                self::assertSame([[], 'it does not boot'], [$refused['applied'], $refused['refused']]);
                self::assertSame('<?php // the older entry', file_get_contents($house . '/public/index.php'));
                self::assertSame(['public/index.php'], FrameworkApply::takeIfItBoots($tree, $house, ['public/index.php'], $says(null))['applied'], 'control: with a yes it lands');
            },
        ]);
    }

    /**
     * Measured on a house without git: nothing was written, `refused` said why, and the command ended in 0. The exit code,
     * the HTTP status and the MCP error all come from this one verdict, and an answer without `ok` is taken for a yes.
     */
    public function testARefusalIsAFailureOnEverySurface(): void
    {
        $noRecord = FrameworkUpdate::apply($this->houseWithAnOfferedFile(stamped: false), self::AGAINST);
        $noGit = FrameworkUpdate::apply($this->houseWithAnOfferedFile(), self::AGAINST);

        self::assertFalse(OperationRunner::verdict($noRecord), (string) $noRecord['refused']);
        self::assertFalse(OperationRunner::verdict($noGit), (string) $noGit['refused']);
    }

    /**
     * What composer answers, without a registry: a release with this composer.json, or none when it is null.
     *
     * @template T
     *
     * @param \Closure(): T $during
     *
     * @return T
     */
    private function whileComposerGives(?string $manifest, \Closure $during): mixed
    {
        $bin = $this->dir('composer');
        $script = $manifest === null ? 'exit 1' : 'for tree; do :; done; mkdir -p "$tree" && printf %s ' . escapeshellarg($manifest) . ' > "$tree/composer.json"';
        file_put_contents($bin . '/composer', "#!/bin/sh\n{$script}\n");
        chmod($bin . '/composer', 0o755);
        $path = (string) getenv('PATH');
        putenv("PATH={$bin}:{$path}");
        try {
            return $during();
        } finally {
            putenv("PATH={$path}");
        }
    }

    /** The same verdict once git can be the way back: the release does not come, or the house does not boot with it. */
    public function testARefusalAfterGitIsAFailureToo(): void
    {
        $house = $this->houseWithAnOfferedFile();
        $this->git($house, 'init -q');
        $this->git($house, 'add -A');
        $this->git($house, '-c user.email=t@t -c user.name=t -c commit.gpgsign=false commit -qm born');
        $says = static fn (?string $no): BootWitnessInterface => new class ($no) implements BootWitnessInterface {
            public function __construct(private readonly ?string $no)
            {
            }

            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                if ($this->no === null) {
                    $commit();
                }

                return ['refused' => $this->no, 'said' => ['house_boots' => true]];
            }
        };
        $newer = "{\"name\":\"milpa/framework\",\"newer\":true}\n";
        $born = file_get_contents($house . '/composer.json');

        $unknown = $this->whileComposerGives(null, static fn (): array => FrameworkUpdate::apply($house, '9.9.8'));
        self::assertStringContainsString('release 9.9.8 could not be fetched', (string) $unknown['refused']);
        self::assertFalse(OperationRunner::verdict($unknown));

        $noBytes = $this->whileComposerGives(null, static fn (): array => FrameworkUpdate::apply($house, self::AGAINST));
        self::assertStringContainsString('could not be fetched to take its bytes', (string) $noBytes['refused']);
        self::assertFalse(OperationRunner::verdict($noBytes));

        $noBoot = $this->whileComposerGives($newer, static fn (): array => FrameworkUpdate::apply($house, self::AGAINST, $says('it does not boot')));
        self::assertSame(['it does not boot', true], [$noBoot['refused'], $noBoot['house_boots']], 'the house that boots is the one it has');
        self::assertFalse(OperationRunner::verdict($noBoot));
        self::assertSame($born, file_get_contents($house . '/composer.json'));

        $taken = $this->whileComposerGives($newer, static fn (): array => FrameworkUpdate::apply($house, self::AGAINST, $says(null)));
        self::assertSame([['composer.json'], true], [$taken['applied'], OperationRunner::verdict($taken)], 'control: with a yes it lands, and it is a success');
        self::assertSame($newer, file_get_contents($house . '/composer.json'));

        self::rmGit($house);
    }

    /** The four steps of an upgrade can be run again: a house that has it all is not one where something failed. */
    public function testNothingLeftToTakeIsNotAFailure(): void
    {
        self::assertTrue(OperationRunner::verdict(FrameworkUpdate::apply($this->houseWithAnOfferedFile(offered: false), self::AGAINST)));
    }

    /** Without a birth record nothing can be judged safe, so nothing is written. */
    public function testItRefusesWithoutABirthRecord(): void
    {
        $house = $this->houseWithAnOfferedFile(stamped: false);

        $answer = FrameworkUpdate::apply($house, self::AGAINST);

        self::assertSame([], $answer['applied']);
        self::assertStringContainsString('no birth record', (string) $answer['refused']);
    }

    /** And it says so when every file is one of the ones it must leave. */
    public function testItSaysSoWhenNothingIsSafeToTake(): void
    {
        $house = $this->houseWithAnOfferedFile(offered: false);

        $answer = FrameworkUpdate::apply($house, self::AGAINST);

        self::assertSame([], $answer['applied']);
        self::assertStringContainsString('nothing is safe to take', (string) $answer['refused']);
        self::assertNotSame([], $answer['left'], 'and the ones it left are named, with why');
    }

    /** `provenance` reads without a network, and says «cannot say» rather than zero. */
    public function testProvenanceReadsTheRecordAndSaysWhenThereIsNone(): void
    {
        $with = FrameworkUpdate::provenance($this->houseWithAnOfferedFile());
        self::assertSame('0.48.1', $with['born']);
        self::assertArrayNotHasKey('cannot_say', $with);

        $without = FrameworkUpdate::provenance($this->houseWithAnOfferedFile(stamped: false));
        self::assertNull($without['born']);
        self::assertStringContainsString('no birth record', (string) $without['cannot_say']);
        self::assertSame(0, $without['customized'], 'zeros ARE returned, but next to the sentence that says they mean nothing');
    }

    /** `diff` answers from the cache alone — the version is given, so nothing is asked of the registry. */
    public function testDiffReadsTheCachedReleaseAndNamesWhatWouldNeedADecision(): void
    {
        $house = $this->houseWithAnOfferedFile();

        $answer = FrameworkUpdate::diff($house, self::AGAINST);

        self::assertSame(self::AGAINST, $answer['against']);
        self::assertSame(1, $answer['actionable']);
        self::assertSame([['path' => 'composer.json', 'status' => FrameworkReconciliation::OFFERED]], $answer['files']);
    }

    /** The release this fixture compares against — cached, so no test reaches the network. */
    private const string AGAINST = '9.9.9';

    /**
     * A house born from 0.48.1 whose `composer.json` the release moved and the house did not.
     *
     * The `ships` cache is SEEDED, which is what keeps every test above offline: `FrameworkRelease`
     * reads a release's hashes from `storage/framework-releases/<version>.json` before fetching
     * anything, so a seeded file is a release that was already asked about.
     */
    private function houseWithAnOfferedFile(bool $stamped = true, bool $offered = true): string
    {
        $house = $this->dir('house');
        $birth = ['composer.json' => "{\"name\":\"milpa/framework\"}\n"];
        file_put_contents($house . '/composer.json', $birth['composer.json']);
        if (!$offered) {
            // the house moved it too, so the same release makes it CONFLICTED and nothing is safe
            file_put_contents($house . '/composer.json', "{\"name\":\"my/app\"}\n");
        }
        if ($stamped) {
            file_put_contents($house . '/' . FrameworkStamp::PATH, (string) json_encode([
                'version' => '0.48.1',
                'born' => ['version' => '0.48.1', 'at' => 'now', 'files' => array_map(
                    static fn (string $b): string => hash('sha256', $b),
                    $birth,
                )],
            ]));
        } else {
            file_put_contents($house . '/' . FrameworkStamp::PATH, (string) json_encode(['version' => '0.48.1']));
        }

        mkdir($house . '/storage/framework-releases', 0o777, true);
        file_put_contents(
            $house . '/storage/framework-releases/' . self::AGAINST . '.json',
            (string) json_encode(['composer.json' => hash('sha256', "{\"name\":\"milpa/framework\",\"newer\":true}\n")]),
        );

        return $house;
    }

    /**
     * Git, and it must have done what it was asked: a commit that failed and was not looked at left this test passing
     * on a staged file instead of a committed one (greenhouse evidence/1110).
     */
    private function git(string $house, string $arguments): void
    {
        exec('git -C ' . escapeshellarg($house) . ' ' . $arguments . ' 2>&1', $said, $code);
        self::assertSame(0, $code, "git {$arguments}: " . implode("\n", $said));
    }

    /** `git init` leaves a tree phpunit's tearDown will not clear on its own. */
    private static function rmGit(string $house): void
    {
        exec('rm -rf ' . escapeshellarg($house . '/.git'));
    }
}
