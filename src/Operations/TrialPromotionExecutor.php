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

namespace Milpa\AppRuntime\Operations;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SessionStores;
use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\RouteRegression;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\CompiledCode;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Support\ShellArgument;
use Milpa\Command\InvocationContext;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;

/**
 * Verify consent, apply a judged trial through the boot witness and keep its undo record.
 *
 * @internal
 */
final readonly class TrialPromotionExecutor
{
    public function __construct(
        private DIContainerInterface $container,
        private string $root,
        private ?SessionStore $sessions,
        private ?HouseRouteObserver $observer,
        private ?BootProbe $bootProbe,
        private bool $probeBeforeWriting,
        private ?RouteRegression $routes,
    ) {
    }

    /**
     * Bind the current trial to the approval and record only a completed application.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function execute(array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        $id = \is_string($input['workspace'] ?? null) ? $input['workspace'] : '';
        $ws = $id === '' ? null : TrialWorkspace::open($this->root, $id);
        if ($ws === null) {
            return $this->closedTrial($id);
        }

        $diff = $ws->diff();
        $approved = $authority?->extra[TrialOperations::APPROVED_PROMOTION] ?? null;
        $plan = $this->refusal($ws, $diff, $input, $authority, $approved)
            ?? TrialPromotionPlan::prepare($ws, $diff, $authority);
        if (!$plan instanceof TrialPromotionPlan) {
            return $plan;
        }

        $routes = ['regressed' => [], 'unjudged' => []];
        $failure = $this->applyToHost($plan, $routes);
        if ($failure !== null) {
            return $failure;
        }

        // ONE WRITER PER DOOR (greenhouse decisions/0640, A2 + C): on the agent's door (`$approved` closure
        // present) the gate records `trial_promoted` in its own session; on direct doors (CLI, MCP, HTTP)
        // the handler records it in the signed `session` argument using the same digest format and reports
        // explicitly when no record was written (F14).
        $directRecord = $approved instanceof \Closure
            ? []
            : $this->recordPromotion($plan, $input, $authority);

        // What sandbox:undo reads to reverse this: the diff, whose sha256 per path is exactly the
        // content the promotion just wrote to the host (0069). It outlives collapse() with the pre-image.
        $this->write($ws->baseDirectory() . '/promoted.json', (string) json_encode($plan->diff, \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT));

        // DISCARD-ON-PROMOTE (decisions/0071): the consequence has crossed the door (0068); the copy
        // is spent. Collapse it — free the ~656 KB, keep the tiny pre-image for manual undo (0069).
        $ws->collapse();

        return TrialPromotionReceipt::describe($plan, $this->observer, $routes, $directRecord);
    }

    /**
     * An admitted operation may already have landed. A repeated request reports
     * the earlier paths without issuing another receipt (decisions/0586).
     *
     * @return array<string, mixed>
     */
    private function closedTrial(string $id): array
    {
        $paths = $id === '' ? null : TrialWorkspace::promotedPaths($this->root, $id);

        return $paths === null ? ['ok' => false, 'error' => "no trial «{$id}» to promote"] : [
            'ok' => true,
            TrialOperations::ALREADY_PROMOTED => true,
            'workspace' => $id,
            'paths' => $paths,
            'note' => 'This trial was already promoted into the house; nothing was written again.',
        ];
    }

    /**
     * @param array<string, array{status: string, sha256: ?string}> $diff
     * @param array<string, mixed>                                  $input
     *
     * @return array{ok: false, error: string}|null
     */
    private function refusal(TrialWorkspace $ws, array $diff, array $input, ?ToolContext $authority, mixed $approved): ?array
    {
        // THE BYTES A PERSON SAID YES TO ARE THE BYTES THAT LAND (greenhouse decisions/0628; the first independent
        // review, L2). On the agent's door the gate admitted a digest of this trial's diff; if the trial changed since,
        // this is not what anyone said yes to. Every file read below is checked against this same diff, so the copy is
        // bound to the digest end to end. A surfaced call without this gate is admitted only by the signature of
        // a person, never by a seat or a bearer token (greenhouse decisions/0628, C12 H-1).
        if ($approved instanceof \Closure && $approved($ws->id) !== WhatAPromotionLands::digestOf($diff)) {
            return ['ok' => false, 'error' => "trial «{$ws->id}» is not what a person said yes to: it changed after the question was asked, so ask again; nothing was promoted"];
        }
        if ($authority !== null && !$approved instanceof \Closure) {
            try {
                $person = $this->personSignedPromotion($this->root, $input);
            } catch (\RuntimeException $error) {
                return ['ok' => false, 'error' => $error->getMessage() . '; nothing was promoted'];
            }
            if (!$person) {
                return ['ok' => false, 'error' => "trial «{$ws->id}» needs a person's yes to its current digest; nothing was promoted. Read the promotion with agent:show and answer with agent:answer in its session, then resume it; or a person signs sandbox:promote from the terminal"];
            }
        }

        return null;
    }

    /**
     * A direct promotion's signature names this call and belongs to a key the house never seated. The verified
     * grant is installed by the console, not read from an operation's input. A token cannot supply one. A broken
     * enrollment ledger refuses rather than mistaking an unreadable seat for a person's key.
     *
     * @param array<string, mixed> $input
     */
    private function personSignedPromotion(string $root, array $input): bool
    {
        $granted = $this->container->has(GrantedAuthorization::class) ? $this->container->get(GrantedAuthorization::class) : null;

        return $granted instanceof GrantedAuthorization
            && (new \Milpa\Command\Consent\OperationId('sandbox:promote'))->is($granted->authorization->operation)
            && $granted->authorization->arguments == $input
            && !(new \Milpa\AppRuntime\Identity\FileEnrollmentStore($root . '/storage/identity/enrollments.json'))->contains($granted->signer->fingerprint);
    }

    /**
     * Judge precisely the payload that would be applied. A refusal leaves the trial open.
     *
     * @param array{regressed: list<array<string, mixed>>, unjudged: list<array<string, mixed>>, room?: string} $routes
     *
     * @return array<string, mixed>|null
     */
    private function applyToHost(TrialPromotionPlan $plan, array &$routes): ?array
    {
        $root = $this->root;
        $paths = $plan->paths;
        $preDir = $plan->workspace->baseDirectory() . '/pre';
        // ONE RULE, IN ONE PLACE (greenhouse decisions/0515, Rod's answer 4). The promotion writes through the same
        // witness as every other writer of what the kernel boots from:
        //   - BEFORE the write (0512): the house AS IT WOULD BE is built beside it and booted; a promotion it cannot
        //     boot with never touches the live tree — for the ~0.1–0.3 s 0506's witness took, the broken file was
        //     on disk and a server that revalidates every request served one fatal answer in ~60 (evidence/1039, B5);
        //   - AFTER the write (0506): the house is asked in a process of its own — measured on the published train
        //     (evidence/1036, R1, seq 442), a promotion the house could not boot with answered `ok: true` and from
        //     then on EVERY `coa` died at boot; if it does not boot now, what was written is put back.
        // `probeBeforeWriting: false` is 0506's order, kept as the positive control of the window.
        $land = function () use ($root, $paths, $plan, $preDir): void {
            foreach ($paths as $rel) {
                $hostFile = $root . '/' . $rel;
                // THE PRE-IMAGE: what the house had, kept before we overwrite it, so a promotion can be
                // undone (the reversibility we declared is manual, and this is the material).
                if (is_file($hostFile)) {
                    $this->write($preDir . '/' . $rel, (string) file_get_contents($hostFile));
                }
                if (!isset($plan->writes[$rel])) {
                    @unlink($hostFile);
                    continue;
                }
                // WRITE-THEN-RENAME: the house never sees a half-written file.
                $this->write($hostFile, $plan->writes[$rel]);
            }
            // THE NEXT REQUEST RUNS WHAT LANDED (0506): when this process is the server, its OPcache would otherwise
            // serve the old bytecode for up to `revalidate_freq` seconds (evidence/1038, o4).
            CompiledCode::forget($root, $paths);
        };
        // A ROUTE IT BREAKS IS A REFUSAL TOO (greenhouse decisions/0540). The house booted with this promotion in the copy
        // — and in that same copy, before the write, the touched plugins' GET routes are requested. Measured in Rod's
        // first live run (evidence/1071, B3, seq 291): the house booted, GET /blog went 200 → 500, and the receipt said
        // `ok: true`. A route that answered without the promotion and answers 5xx with it — or is new and born 5xx —
        // is the promotion's doing: nothing is written.
        $judge = $this->routes === null ? null : function (string $candidate) use ($root, $paths, &$routes): ?string {
            $routes = $this->routes->judge($root, $candidate, $paths);

            return $routes['regressed'] === [] ? null : RouteRegression::sentence($routes['regressed']);
        };
        if ($this->bootProbe === null) {
            $land();
        } else {
            $boot = (new HouseBootWitness($root, $this->bootProbe, $this->probeBeforeWriting))
                ->writeIfItBoots($plan->writes, $land, recovery: false, deletes: $plan->deletes, judge: $judge);

            return $this->bootFailure($paths, $preDir, $boot, $routes);
        }

        return null;
    }

    /**
     * @param list<string>                                                                                      $paths
     * @param array{refused: ?string, said: array<string, mixed>}                                               $boot
     * @param array{regressed: list<array<string, mixed>>, unjudged: list<array<string, mixed>>, room?: string} $routes
     *
     * @return array<string, mixed>|null
     */
    private function bootFailure(array $paths, string $preDir, array $boot, array $routes): ?array
    {
        if (isset($boot['said']['judged'])) {
            return $this->refuseBrokenRoutes($paths, $routes['regressed'], $routes['room'] ?? null);
        }
        if ($boot['refused'] !== null && ($boot['said']['boot_room'] ?? null) === BootProbe::FALSE_ROOM) {
            // Nothing was booted to judge (greenhouse decisions/0631): say why, not that the house does not boot.
            return ['ok' => false, 'error' => $boot['refused'], 'unwritten' => $paths, 'boot_room' => BootProbe::FALSE_ROOM];
        }

        return $boot['refused'] === null ? null : $this->refuseBoot($preDir, $paths, $boot['said']);
    }

    /**
     * Refusal in the candidate leaves the live files alone. A failed boot after the
     * commit needs a fresh preimage on retry once the witness has restored the house.
     *
     * @param list<string>         $paths
     * @param array<string, mixed> $said
     *
     * @return array<string, mixed>
     */
    private function refuseBoot(string $preDir, array $paths, array $said): array
    {
        $rolledBack = isset($said['rolled_back']);
        if ($rolledBack) {
            exec('rm -rf ' . ShellArgument::quote($preDir));
        }
        $boots = ($said['house_boots'] ?? false) === true;

        return [
            'ok' => false,
            'error' => 'the house does not boot with this promotion: ' . (string) ($said['reason'] ?? 'unknown'),
            ($rolledBack ? 'rolled_back' : 'unwritten') => $paths,
            'house_boots' => $boots,
            'note' => $rolledBack
                ? 'Nothing landed: every file this promotion wrote is back as it was, and the trial is kept — fix it '
                    . 'there and promote again.' . ($boots ? ' The house boots as it did before.' : ' The house did not boot before this promotion either.')
                : 'Nothing was written: the house was booted as it would be, beside it, and did not boot — the live '
                    . 'files were never touched. The trial is kept; fix it there and promote again.'
                    . ($boots ? ' The house boots as it is.' : ' The house does not boot as it is either.'),
        ];
    }

    /**
     * Refuse a promotion that breaks a route of the house — it boots with it, and nothing was written (decisions/0540).
     *
     * @param list<string>               $paths
     * @param list<array<string, mixed>> $regressed rows of {@see RouteRegression::compare()}
     * @param null|string                $room      where the routes were asked ({@see RouteRegression::room()})
     *
     * @return array<string, mixed>
     */
    private function refuseBrokenRoutes(array $paths, array $regressed, ?string $room = null): array
    {
        return [
            'ok' => false,
            'error' => RouteRegression::sentence($regressed),
            'regressed' => $regressed,
            ...($room !== null ? ['route_room' => $room] : []),
            'unwritten' => $paths,
            'house_boots' => true,
            'note' => 'Nothing was written: the house was built as it would be, beside it, and it booted — but the routes '
                . 'this promotion touches were requested there, and one it did not break before answers a server error with '
                . 'it. The trial is kept; fix it there and promote again.',
        ];
    }

    /**
     * Record a direct-door promotion in the signed session, using the same `diff:` digest format as the
     * agent gate and the surface's `by` (greenhouse decisions/0640, C). When no session is named or no
     * store can be resolved, say so explicitly (`recorded: false`) rather than staying silent (F14).
     *
     * @param array<string, mixed> $input
     *
     * @return array{recorded: bool, record_reason?: string}
     */
    private function recordPromotion(TrialPromotionPlan $plan, array $input, ?ToolContext $authority): array
    {
        $session = \is_string($input['session'] ?? null) ? trim($input['session']) : '';
        if ($session === '') {
            return ['recorded' => false, 'record_reason' => 'no session named'];
        }

        $store =  $this->sessions ?? SessionStores::forPromotion($this->container, $this->root);
        if ($store === null) {
            return ['recorded' => false, 'record_reason' => 'no session store available'];
        }

        $store->recordTrialPromotion($session, [
            'workspace' => $plan->workspace->id,
            'paths' => $plan->paths,
            'diff_digest' => WhatAPromotionLands::digestOf($plan->diff),
            'by' => $authority !== null && $authority->channel !== '' ? $authority->channel : self::surface($input['by'] ?? null),
        ]);

        return ['recorded' => true];
    }

    private static function surface(mixed $by): string
    {
        return is_string($by) && $by !== '' ? $by : 'cli';
    }

    private function write(string $path, string $contents): void
    {
        $dir = \dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        $tmp = $path . '.trial-tmp';
        file_put_contents($tmp, $contents);
        rename($tmp, $path);
    }
}
