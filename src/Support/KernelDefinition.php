<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Support;

use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretOverlay;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * What a booted kernel was defined by — so a process that outlives one request knows when it went stale.
 *
 * ── THE DEFECT, MEASURED (greenhouse evidence/1035, W1/W2; decisions/0505) ──────────────────────
 *
 * A FrankenPHP worker boots the kernel once and serves many requests with it. On fresh cattle, a
 * plugin installed THROUGH that worker answered 404 on 12 of 12 later requests, and a model written
 * through its own `/workspace/config` was unknown to the next turn — until the process restarted. It is
 * the defect of decisions/0494 (the process that promotes booted before the plugin existed), spread to
 * the whole server.
 *
 * ── DERIVED, NOT DECLARED ───────────────────────────────────────────────────────────────────────
 *
 * Nobody bumps a counter. The writers of what defines a kernel are many — `capabilities:enable`,
 * `plugins:*`, `sandbox:promote`, `config:set`, the wizards that write secrets, a person with an
 * editor — and the first one that forgot would leave a stale process nobody sees. Instead the process
 * remembers what it READ and asks whether it is still the same:
 *
 *   - the overlays the boot reads that are not code: `storage/plugins.json`, `.milpa/agent.json`,
 *     `.milpa/secrets.json`, and `vendor/composer/installed.php` (Composer rewrites it on every
 *     `require`, `update` and `remove`) — fingerprinted by {@see before()}, ahead of the boot;
 *   - every PHP file of the app the process included (`config/*.php`, `src/`, the front controller) —
 *     taken from `get_included_files()`, outside `vendor/`: what the boot included right after the boot
 *     ({@see takeInIncluded()}), what a request loads later at the next check.
 *
 * The fingerprint is the CONTENT (`xxh128`; absent is a state too), never a clock: `filemtime` has a
 * one-second resolution, and a same-size write in the second of the boot would pass. An identical
 * rewrite — enabling a plugin that is already on — changes nothing and recycles nothing.
 *
 * ── WHAT A STALE PROCESS DOES: IT DOES NOT SERVE ────────────────────────────────────────────────
 *
 * Re-booting in the same process is not a new kernel: PHP never redefines a loaded class, and the
 * Composer autoloader in memory holds the maps from before the install — which in 1035 had moved
 * milpa/app-runtime itself to another version. So the host answers the request it cannot serve with
 * {@see retryHere()} and leaves its loop; the supervisor starts a clean process (0505 §3).
 */
final class KernelDefinition
{
    /** The overlays the boot reads that are not PHP — relative to the app root. */
    public const OVERLAYS = [
        'storage/plugins.json',
        MachineOverlay::RUTA,
        SecretOverlay::RUTA,
        'vendor/composer/installed.php',
    ];

    /** @var array<string, string> relative path → content fingerprint ('' when the file is absent) */
    private array $seen = [];

    /** @var array<string, true> relative paths whose content no longer matches what was read */
    private array $changed = [];

    /** A digest of the CURRENT content of every input, as the last {@see staleBecause()} read it. */
    private string $now = '';

    /** Whether `$this->now` matches the exact unmodified `$this->seen` baseline (portable steady-state cache). */
    private bool $steady = false;

    /** Last generation token observed when exclusive-generation mode is active; null means portable mode. */
    private ?string $generation = null;

    /** @var array{0: string, 1: ?string, 2: float}|null the digest a boot was last probed for, what the probe said, and when */
    private ?array $probed = null;

    /**
     * While held, how often a broken verdict is asked again even if nothing this process read changed.
     *
     * The digest covers only what this kernel READ. The file that breaks the boot is usually one it
     * never included — the promoted plugin's own class — and the fix is usually a write to that same
     * file: keyed by the digest alone, the process would stay held forever after the house was fixed
     * (found by this class's own test, decisions/0506). One boot in a child every few seconds per held
     * process is the price, and only while the house is broken.
     */
    public const RECHECK_SECONDS = 5;

    /** What `Milpa-House-Does-Not-Boot` carries when the house is not in `app.debug` (decisions/0512, Rod 2026-09-29). */
    public const HIDDEN_REASON = 'reason hidden; app.debug shows it';

    private function __construct(
        private readonly string $root,
        private readonly string $vendor,
        private readonly bool $exclusiveGeneration = false,
    ) {
    }

    /**
     * Fingerprint the overlays of the app at `$root` — call it BEFORE the kernel boots.
     *
     * Taken ahead of the boot so a write that lands while the kernel is booting reads as a change,
     * never as the state the kernel was built from.
     *
     * When `$exclusiveGeneration` is enabled (or `MILPA_EXCLUSIVE_KERNEL_GENERATION=1` is set) AND a
     * valid atomic {@see KernelGeneration} marker exists, steady-state checks read that marker before
     * rehashing every file; if the marker is missing or corrupt, checks fall back automatically to full
     * portable content hashing (greenhouse decisions/0675).
     */
    public static function before(string $root, ?bool $exclusiveGeneration = null): self
    {
        $real = rtrim((string) (realpath($root) ?: $root), '/');
        $exclusive = $exclusiveGeneration ?? KernelGeneration::isExclusiveEnabled();
        $definition = new self($real, $real . '/vendor/', $exclusive);
        foreach (self::OVERLAYS as $overlay) {
            $relative = ltrim($overlay, '/');
            $definition->seen[$relative] = self::fingerprint($real . '/' . $relative);
        }
        if ($exclusive) {
            $definition->generation = KernelGeneration::read($real);
        }

        return $definition;
    }

    /**
     * The first input that changed since this kernel read it, as a path relative to the root — or null.
     *
     * Every call first takes in the app's PHP files the process included since the last one, at their
     * current content, then compares everything it holds. A host calls it when a request starts (another
     * process changed the house) and when it ends (this request did).
     *
     * @phpstan-impure it reads the disk: two calls in a row can answer differently.
     */
    public function staleBecause(): ?string
    {
        $beforeCount = \count($this->seen);
        $this->takeInIncluded();
        $addedIncluded = \count($this->seen) !== $beforeCount;

        $generationChanged = false;
        if ($this->exclusiveGeneration && $this->generation !== null && $this->changed === []) {
            $currentGeneration = KernelGeneration::read($this->root);
            if ($currentGeneration === null) {
                // Exclusive marker disappeared or became unreadable: fall back automatically to portable content hashing.
                $this->generation = null;
            } elseif (hash_equals($this->generation, $currentGeneration)) {
                if (!$addedIncluded && $this->steady) {
                    return null;
                }
            } else {
                $generationChanged = true;
            }
        }

        clearstatcache();
        $prefix = $this->root . '/';

        $first = null;
        $anyDiff = false;
        $now = [];
        foreach ($this->seen as $relative => $fingerprint) {
            $current = self::fingerprint($prefix . $relative);
            $now[$relative] = $current;
            if (isset($this->changed[$relative]) || $current !== $fingerprint) {
                $this->changed[$relative] = true;
                $first ??= $relative;
                $anyDiff = true;
            }
        }

        if ($generationChanged && $first === null) {
            $this->changed[KernelGeneration::FILE] = true;
            $first = KernelGeneration::FILE;
            $anyDiff = true;
        }

        // Phase 1 portable optimization (greenhouse decisions/0675): on steady state with no new
        // included files and no changed fingerprints, `$this->now` is already identical; skip `ksort/serialize`.
        if ($addedIncluded || $anyDiff || !$this->steady || $this->now === '') {
            ksort($now);
            $this->now = hash('xxh128', serialize($now));
        }

        $this->steady = !$anyDiff && $this->changed === [];

        return $first;
    }

    /**
     * Why a fresh worker would NOT serve the house as it is now — or null when it would. Call it once stale, before leaving.
     *
     * A stale process leaves so a clean one takes its place (0505 §3). If the change broke the boot, the
     * clean one dies before its first request and the supervisor starts another that dies the same way:
     * measured on FrankenPHP (greenhouse evidence/1038, n5), 224 → 320 crashes and requests that waited
     * with no answer, while the naive worker that never left kept serving. So the process asks FIRST, in
     * a child of its own ({@see BootProbe}), and a house that does not boot is not left for: the process stays
     * and answers {@see houseDoesNotBoot()} — never the old kernel's answer (Rod, 2026-09-28; decisions/0506).
     *
     * The child also says what would stop a WORKER on that house ({@see BootProbe::whyNotAsWorker()}): a middleware of
     * `config/http.php` that is not there kills the replacement as a broken plugin does, and the kernel boots without
     * reading it (greenhouse decisions/0675).
     *
     * Asked once per distinct content of the inputs: a held process checks at every request, and a
     * probe per request would boot the house on every request. The verdict is kept for the digest the
     * last {@see staleBecause()} read, so a NEW write to what it read (an undo) asks again at once; a
     * «does not boot» is also asked again after {@see RECHECK_SECONDS}, for the fix written elsewhere.
     */
    public function nextBootFails(BootProbe $probe = new BootProbe(), int $recheckSeconds = self::RECHECK_SECONDS): ?string
    {
        if ($this->now === '') {
            $this->staleBecause();
        }
        $at = microtime(true);
        if ($this->probed === null || $this->probed[0] !== $this->now
            || ($this->probed[1] !== null && $at - $this->probed[2] >= $recheckSeconds)) {
            $this->probed = [$this->now, $probe->whyNotAsWorker($this->root), $at];
        }

        return $this->probed[1];
    }

    /**
     * Take in the app's PHP files this process included so far, at their current content — call it right after the boot.
     *
     * Measured in greenhouse evidence/1038 (m3b): taken in only at the first request, a worker that sat
     * idle while a promotion rewrote `config/plugins.php` recorded the NEW content as what it had read,
     * and answered 404 for the promoted plugin without ever knowing it was stale. {@see staleBecause()}
     * calls this too, for the files a request loads later.
     */
    public function takeInIncluded(): void
    {
        $prefix = $this->root . '/';
        $beforeCount = \count($this->seen);
        foreach (get_included_files() as $file) {
            if (!str_starts_with($file, $prefix) || str_starts_with($file, $this->vendor)) {
                continue;
            }
            $relative = substr($file, \strlen($prefix));
            if (!isset($this->seen[$relative])) {
                $this->seen[$relative] = self::fingerprint($file);
            }
        }
        if (\count($this->seen) !== $beforeCount) {
            $this->steady = false;
        }
    }

    /**
     * The inputs this process holds, relative to the root, sorted — what it would notice change.
     *
     * @return list<string>
     */
    public function inputs(): array
    {
        $inputs = array_keys($this->seen);
        sort($inputs);

        return $inputs;
    }

    /**
     * Let the NEXT process compile what changed — call it before a stale process leaves.
     *
     * OPcache revalidates a file at most every `opcache.revalidate_freq` seconds (2 by default), and a
     * worker's replacement shares its cache: without this, the clean process could run the bytecode of
     * a file that just changed. The app files this process saw change are invalidated by force (their
     * content moved even if their mtime did not); every other cached script is invalidated only if its
     * file is newer than its bytecode — which is how the files Composer rewrote under `vendor/` are
     * found without knowing their names. Nothing happens without OPcache.
     *
     * NEVER `opcache_reset()`. Measured under FrankenPHP 1.12.7 (greenhouse evidence/1038, o2): it
     * restarts EVERY worker, and a request in flight in another one — a resident's turn — was killed
     * after 8 s and answered 200 with a fatal. `opcache_invalidate()` restarted nothing and let a 12 s
     * request finish (o3).
     */
    public function forgetCompiled(): void
    {
        if (!\function_exists('opcache_invalidate') || !(bool) \ini_get('opcache.enable')) {
            return;
        }
        foreach (array_keys($this->changed) as $relative) {
            if (str_ends_with($relative, '.php')) {
                opcache_invalidate($this->root . '/' . $relative, true);
            }
        }
        $status = \function_exists('opcache_get_status') ? opcache_get_status(true) : false;
        foreach (\is_array($status) && \is_array($status['scripts'] ?? null) ? array_keys($status['scripts']) : [] as $script) {
            opcache_invalidate((string) $script, false);
        }
    }

    /**
     * The answer to a request a stale process must not serve: go again, to the same place.
     *
     * `307` keeps the method and the body, and a browser or `fetch` repeats it on its own — the panel is
     * a browser, and `fetch` never retries a 503. The retry reaches a process whose kernel is current.
     * The location is the request's own path and query, with its leading slashes collapsed to one, so a
     * request for `//elsewhere` can never be turned into a redirect off this host.
     */
    public static function retryHere(ServerRequestInterface $request, ResponseFactoryInterface $factory): ResponseInterface
    {
        $uri = $request->getUri();
        $location = '/' . ltrim($uri->getPath(), '/');
        if ($uri->getQuery() !== '') {
            $location .= '?' . $uri->getQuery();
        }

        return $factory->createResponse(307)
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Retry-After', '0')
            ->withHeader('Connection', 'close');
    }

    /**
     * The answer while the house does not boot: a refusal that says why — never the old kernel's answer.
     *
     * Rod decided it (2026-09-28, greenhouse decisions/0506 and 0507 alike): when the house does not boot, a
     * long-lived server STOPS HONESTLY and says why. Serving with the kernel from before would answer for a
     * house that no longer exists — a promotion undone in appearance only, a plugin switched off that still
     * answers. Leaving is no answer either: the replacement dies at boot, in a loop, and requests hang
     * (evidence/1038, n5). So the process stays, answers every request with this, and leaves the moment the
     * house boots again. `503` with `Retry-After`: this is a state of the house, not of the request.
     * The reason is in the answer only when `$showReason` (the house's `app.debug`) — decisions/0512.
     */
    public static function houseDoesNotBoot(string $why, ResponseFactoryInterface $factory, bool $showReason = false): ResponseInterface
    {
        $response = $factory->createResponse(503)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Retry-After', (string) self::RECHECK_SECONDS)
            ->withHeader('Milpa-House-Does-Not-Boot', self::doesNotBootHeader($why, $showReason));
        $response->getBody()->write(self::doesNotBootText($why, $showReason));

        return $response;
    }

    /**
     * The `Milpa-House-Does-Not-Boot` value: the reason on one printable line with `app.debug`, a fixed sentence without it.
     *
     * Rod accepted 0512 with one change (2026-09-29): a class name and a house path are for whoever runs the
     * house, not for whoever asks the page. The header stays either way — a client can still tell «this house
     * does not boot» from any other 503 — but only a house in debug says why. The log always says why.
     */
    public static function doesNotBootHeader(string $why, bool $showReason = false): string
    {
        return $showReason ? (string) preg_replace('/[^\x20-\x7E]/', '?', $why) : self::HIDDEN_REASON;
    }

    /**
     * The body of a `503` for a house that does not boot — one text for every server that answers it.
     *
     * A worker answers it with the kernel it holds; a front controller whose own boot failed answers it from a
     * shutdown function ({@see BrokenBootAnswer}, greenhouse decisions/0512). Both say the same thing. Without
     * `app.debug` ({@see $showReason} false) it is one generic line: no class name, no path.
     */
    public static function doesNotBootText(string $why, bool $showReason = false): string
    {
        if (!$showReason) {
            return "This house does not boot; it answers again as soon as it does.\n";
        }

        return "This house does not boot: {$why}\n\n"
            . 'Nothing was served with the kernel from before the change. Undo it from a terminal (`' . Capabilities::cli() . " sandbox:undo --workspace=<trial>`,\n"
            . 'or `' . Capabilities::cli() . " plugins:disable-unsafe --name=<plugin> --sign`) or fix it; this server answers again as soon as the house boots.\n";
    }

    private static function fingerprint(string $file): string
    {
        return is_file($file) ? (string) hash_file('xxh128', $file) : '';
    }
}
