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

namespace Milpa\AppRuntime\Operations;

use Milpa\Agent\AutonomyMode;
use Milpa\AppRuntime\Recipe\Recipe;
use Milpa\AppRuntime\Recipe\RecipeDriver;
use Milpa\AppRuntime\Recipe\RecipePlan;
use Milpa\AppRuntime\Recipe\RecipePreview;
use Milpa\AppRuntime\Recipe\SignedRecipe;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Sequence\GovernedDoor;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\Foundation;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Read a declared recipe and expose the exact work a person can authorize in one signature.
 * A signed plan has its own grant for this invocation. The session path remains governed by
 * {@see RecipeDriver} and keeps its pause, consent and resumption semantics (0076).
 */
final class RecipeOperations implements CommandProvider
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /**
     * The operations this group contributes: `recipe:apply`, `recipe:plan`, `recipe:try` and `recipe:list`.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'recipe:apply',
                effects: new EffectProfile(
                    // THE CEILING OF WHAT IT ORIGINATES, not of any single step. A recipe can found a
                    // domain, install packages off a registry, and make durable artifacts — so this
                    // declares the widest reach any of those reach, and the per-step gate still judges
                    // each call on its own effects as the sequence runs.
                    Mutation::Persistent,
                    // It can install a capability, which downloads code from a package registry.
                    Externality::ThirdParty,
                    // `composer remove` and a founded `.milpa/` are not tested inverses: recovery is
                    // manual, so the ceiling says so.
                    Reversibility::ManualRecovery,
                    // It can change WHAT THIS APP CAN DO, the same authority `capabilities:enable` spends.
                    Authority::Privileged,
                    subject: Subject::Executable,
                ),
                description: 'Apply a signed recipe plan or run the step-by-step sequence with consent pauses',
                handler: fn (array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array => $this->apply($input, $context, $authority),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'recipe' => [
                            'type' => 'string',
                            'description' => 'The recipe to apply — read from recipes/<recipe>.json under the app root',
                        ],
                        'plan' => [
                            'type' => 'string',
                            'pattern' => '^sha256:[0-9a-f]{64}$',
                            'description' => 'The current recipe:plan digest. Sign this exact call at the terminal.',
                        ],
                        'session' => [
                            'type' => 'string',
                            'description' => 'Continue (or resume) this session — without it, a stable id derived from the recipe name is used',
                        ],
                    ],
                    'required' => ['recipe'],
                ],
                // MUTATING, AND THE HUMAN NAMES THE TARGET. Applying a recipe changes the app exactly
                // as `repair` and `capabilities:enable` do, so it carries their contract of intent: the
                // recipe the request applies must be named in the request, not chosen for the operator.
                mutating: true,
                namedTarget: 'recipe',
                preconditions: Conditions::of([
                    'recipe-named' => '`recipe` is the name of one, never a path',
                    'recipe-readable' => 'recipes/<recipe>.json exists in this app and declares a recipe',
                ]),
                observableEvidence: '`applied`, `paused` and `executed_count` say how far it went, and `remaining` what its steps left to do',
                // The scope, for the reason `capabilities:enable` carries one: applying a recipe writes
                // code into the app, its consent is DERIVED from its ceiling rather than declared, and
                // a policy can only judge what an operation declares. It opts into no http surface
                // today — the scope is what keeps that true if it ever does
                // (greenhouse decisions/0278).
                scopes: ['recipe:apply'],
                surfaces: ['cli', 'tui', 'mcp'],
                // ITS SEQUENCE IS THE SESSION IT PAUSES IN — the one named, or `recipe:<name>` — so the
                // resume after each answer cites the signature that opened it instead of asking for
                // a new one (greenhouse decisions/0458: eight signatures for one blog, now one).
                // Signing a complete plan never cites or creates a session receipt.
                continues: static fn (array $arguments): ?string => match (true) {
                    \array_key_exists('plan', $arguments) => null,
                    \is_string($arguments['session'] ?? null) && trim($arguments['session']) !== '' => $arguments['session'],
                    \is_string($arguments['recipe'] ?? null) && trim($arguments['recipe']) !== '' => self::sessionIdFor(trim($arguments['recipe'])),
                    default => null,
                },
            ),
            // 🚨 THE PLAN IS A READ, AND ASKING FOR IT MUST NOT COST A CEREMONY.
            //
            // Measured on fresh cattle: Rod spent two signatures and each one bought a PREREQUISITE —
            // «unknown capability», then «no session store». A physical touch is the most expensive
            // thing this house can ask of a person, and it was being spent to learn what the
            // operation needed before it could even start.
            //
            // A DESCENT WAS THE WRONG ANSWER, and trying it is what proved it: `Descent` exists for
            // exactly «a rehearsal is not the act» (decisions/0029), but `holds()` requires a SIGNED
            // certificate, bound to the handler digest, for every axis below `authority` — because
            // whoever declares a descent badly is not punished, they are EXEMPTED (decisions/0053,
            // 0054). Declared without one it never holds: shipping it would have been a promise that
            // reads as a feature and lowers nothing.
            //
            // So this asks for no exemption. It is a read that only reads: the recipe file, what
            // Composer says is installed, and the foundation verdict. Nothing to certify, nothing to
            // sign, and the answer is free every time (greenhouse decisions/0457).
            new Operation(
                name: 'recipe:plan',
                effects: EffectProfile::readOnly(),
                description: 'What a recipe would do and what it needs first — free, before any signature',
                handler: fn (array $input): ?array => $this->planFor($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'recipe' => [
                            'type' => 'string',
                            'description' => 'The recipe to read — from recipes/<recipe>.json under the app root',
                        ],
                    ],
                    'required' => ['recipe'],
                ],
                // The same surfaces its sibling opts into, and for the same reason: the plan names
                // which packages are missing, which is a map of what this app is not yet — read by a
                // stranger it is a hint about the host, so it stays where `recipe:apply` stays.
                scopes: ['recipe:plan'],
                surfaces: ['cli', 'tui', 'mcp'],
            ),
            new Operation(
                name: 'recipe:list',
                effects: EffectProfile::readOnly(),
                description: 'List every declared starter recipe under recipes/*.json with its domain, required capabilities, and readiness — free, before any signature',
                handler: fn (array $input): array => $this->listRecipes(),
                inputSchema: [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
                scopes: ['recipe:list'],
                surfaces: ['cli', 'tui', 'mcp'],
            ),
            new Operation(
                name: 'recipe:try',
                effects: new EffectProfile(
                    Mutation::Ephemeral,
                    Externality::None,
                    // No operation undoes it: a person deletes the preview directory the answer names.
                    Reversibility::ManualRecovery,
                    Authority::None,
                    subject: Subject::Data,
                ),
                description: 'Run a disposable keyless sandbox preview of a starter recipe without modifying the real app; promoting requires --sign',
                handler: fn (array $input): array => $this->tryRecipe($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'recipe' => [
                            'type' => 'string',
                            'description' => 'The recipe to preview in a disposable sandbox — read from recipes/<recipe>.json',
                        ],
                    ],
                    'required' => ['recipe'],
                ],
                // It writes a preview nobody keeps: ephemeral, so no surface asks for a signature
                // (`Consent::demanded()` reads the ceiling), and still a write, so it is not listed as a read.
                mutating: true,
                namedTarget: 'recipe',
                scopes: ['recipe:plan'],
                surfaces: ['cli', 'tui', 'mcp'],
            ),
        ];
    }

    /**
     * The session a recipe governs itself in.
     *
     * 🚨 IT IS A METHOD BECAUSE THE SHAPE HAD TWO READERS AND NO OWNER. `agent:answer` printed «pick
     * it up with `agent "continue"`» to a session this operation had opened — a MODEL turn offered as
     * the way to continue something a human was driving, which would have spent provider requests on
     * a sequence that resumes with one signed call. It could not know better: the id was built here
     * as a string and read nowhere (greenhouse decisions/0457).
     */
    public static function sessionIdFor(string $recipe): string
    {
        return 'recipe:' . $recipe;
    }

    /**
     * The recipe a session belongs to, or null when it belongs to no recipe.
     *
     * The inverse of {@see sessionIdFor()}, and the reason both exist: whoever needs to name how a
     * paused session continues asks HERE instead of rebuilding the convention.
     */
    public static function recipeInSession(string $sessionId): ?string
    {
        $name = str_starts_with($sessionId, 'recipe:') ? substr($sessionId, \strlen('recipe:')) : '';

        return $name === '' ? null : $name;
    }

    /**
     * The line that resumes a sequence paused inside a session, typed as a person runs it.
     *
     * 🚨 A RECIPE CAN PAUSE INSIDE A SESSION THAT IS NOT `recipe:<name>`. When the agent calls `recipe_apply`, the
     * sequence runs — and pauses — in the agent's own session, and {@see recipeInSession()} reads only the name. So
     * the answer said «pick it up with `agent "continue"`», and that leg was refused because a paused sequence holds
     * the session; the refusal itself read «already ended: » with no reason (greenhouse decisions/0550). The paused
     * sequence is the fact: its id is the recipe when `recipes/<id>.json` exists, and `sequence:run`'s otherwise.
     */
    public static function resumeLine(string $root, string $sessionId, string $sequenceId): string
    {
        $recipe = self::recipeInSession($sessionId) ?? $sequenceId;
        $session = $sessionId === self::sessionIdFor($recipe) ? '' : ' --session=' . $sessionId;

        return is_file($root . '/recipes/' . $recipe . '.json')
            ? Capabilities::cli() . 'recipe:apply --recipe=' . $recipe . $session . ' --sign'
            : Capabilities::cli() . 'sequence:run --sequence=' . $sequenceId . ' --session=' . $sessionId . ' --sign';
    }

    /**
     * The refusal a name earns on its own, or null when the name is a name.
     *
     * 🚨 ASKED BEFORE THE FILESYSTEM AND BEFORE THE KERNEL, and a test says so in its own title:
     * `testANameThatIsAPathIsRefusedBeforeTheFilesystemIsTouched`. Folding this into the shared
     * reader put the kernel lookup first and the suite caught it in seven data sets — «no kernel» is
     * a true sentence about the app and the WRONG answer about the argument: it sends the caller to
     * go boot something instead of to stop naming a path.
     *
     * @return array<string, mixed>|null
     */
    private function refuseUnlessNamed(string $name): ?array
    {
        if ($name === '') {
            return ['ok' => false, 'error' => 'name a recipe: a recipe is read from recipes/<recipe>.json'];
        }

        // A RECIPE NAME IS NOT A PATH, and this concatenated one into a filename.
        //
        // `$name` comes from the request and went straight into `recipes/{$name}.json` with no
        // `basename`, no `realpath` and no test. From a shell you already own that is harmless; the
        // moment this operation reaches any surface a stranger can call, it stops being a NAME and
        // becomes a choice of which file on disk holds the list of operations to run — an upload
        // directory, `/tmp`, a JSON log. The step list is executable, so choosing it is choosing code.
        //
        // One segment, and the segment cannot be `.` or `..`. The check is on the NAME, before the
        // filesystem is touched: a path that never gets built cannot escape.
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $name) !== 1 || str_contains($name, '..')) {
            return ['ok' => false, 'error' => "«{$name}» is not a recipe name: a recipe is named, not located"];
        }

        return null;
    }

    /**
     * The named recipe, or the refusal that says why it could not be read.
     *
     * ONE READER FOR TWO DOORS: `recipe:apply` runs what `recipe:plan` reports, so both ask this.
     * Two readers would be two answers to «what does this recipe say», and the one that drifts is
     * the one nobody runs.
     *
     * @return Recipe|array<string, mixed> the recipe, or the answer to return as-is
     */
    private function load(string $name, string $root): Recipe|array
    {
        $refusal = $this->refuseUnlessNamed($name);
        if ($refusal !== null) {
            return $refusal;
        }

        $file = $root . '/recipes/' . $name . '.json';
        if (! is_file($file)) {
            return ['ok' => false, 'error' => "no recipe at recipes/{$name}.json"];
        }

        try {
            $bytes = (string) file_get_contents($file);
            $decoded = json_decode($bytes, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return ['ok' => false, 'error' => "recipes/{$name}.json is not valid JSON: " . $e->getMessage()];
        }
        if (! \is_array($decoded)) {
            return ['ok' => false, 'error' => "recipes/{$name}.json must be a JSON object"];
        }

        if (!self::validDeclaration($decoded)) {
            return ['ok' => false, 'error' => "recipes/{$name}.json has an invalid foundation, kind (starter or scaffold), capability list or work step"];
        }

        return Recipe::fromArray($name, $decoded, hash('sha256', $bytes));
    }

    /** @param array<array-key, mixed> $declaration */
    private static function validDeclaration(array $declaration): bool
    {
        $foundation = $declaration['foundation'] ?? null;

        return (!\array_key_exists('kind', $declaration) || \in_array($declaration['kind'], [Recipe::KIND_STARTER, Recipe::KIND_SCAFFOLD], true))
            && ($foundation === null || (\is_string($foundation['domain'] ?? null) && \is_string($foundation['objective'] ?? null)))
            && self::validList($declaration['requires']['capabilities'] ?? [], 'is_string')
            && self::validList($declaration['work'] ?? [], self::validStep(...));
    }

    private static function validList(mixed $value, callable $accept): bool
    {
        return \is_array($value) && array_is_list($value) && array_filter($value, $accept) === $value;
    }

    private static function validStep(mixed $step): bool
    {
        return \is_string($step['op'] ?? null) && $step['op'] !== '' && \is_array($step['args'] ?? []);
    }

    private function kernel(): ?Kernel
    {
        $kernel = $this->container->has(Kernel::class) ? $this->container->get(Kernel::class) : null;

        return $kernel instanceof Kernel ? $kernel : null;
    }

    /**
     * `recipe:list` — every declared recipe under `recipes/*.json` with readiness and missing capabilities.
     *
     * @return array<string, mixed>
     */
    private function listRecipes(): array
    {
        $kernel = $this->kernel();
        if ($kernel === null) {
            return ['ok' => false, 'error' => 'no kernel: recipe:list needs a booted app'];
        }
        $root = $kernel->root();
        $files = glob(rtrim($root, '/') . '/recipes/*.json') ?: [];
        sort($files, \SORT_STRING);

        $installed = Capabilities::installedPackages($root . '/vendor');
        $recipes = [];
        foreach ($files as $file) {
            $name = basename($file, '.json');
            $loaded = $this->load($name, $root);
            if (! $loaded instanceof Recipe) {
                $recipes[] = [
                    'name' => $name,
                    'valid' => false,
                    'error' => \is_string($loaded['error'] ?? null) ? $loaded['error'] : 'invalid recipe',
                ];
                continue;
            }

            $plan = new RecipePlan($loaded, $root, $installed);

            $recipes[] = [
                'name' => $loaded->name,
                'valid' => true,
                'kind' => $loaded->kind,
                'delivery' => $loaded->delivery(),
                'domain' => $loaded->foundation['domain'] ?? null,
                'objective' => $loaded->foundation['objective'] ?? null,
                'capabilities' => $loaded->capabilities,
                'missing' => $plan->missing,
                'ready' => $plan->report['ready'],
                'workCount' => \count($loaded->work),
                'planCommand' => Capabilities::cli() . 'recipe:plan --recipe=' . $loaded->name,
                'applyCommand' => $plan->report['next'],
            ];
        }

        return [
            'ok' => true,
            'total' => \count($recipes),
            'recipes' => $recipes,
        ];
    }

    /**
     * `recipe:try` — stages a disposable keyless sandbox preview under `var/trials/` without touching
     * the real application, returning the exact `--sign` command needed to promote (greenhouse decisions/0675).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function tryRecipe(array $input): array
    {
        $name = \is_string($input['recipe'] ?? null) ? trim($input['recipe']) : '';
        $refused = $this->refuseUnlessNamed($name);
        if ($refused !== null) {
            return $refused;
        }
        $kernel = $this->kernel();
        if ($kernel === null) {
            return ['ok' => false, 'error' => 'no kernel: recipe:try needs a booted app'];
        }
        $root = $kernel->root();
        $loaded = $this->load($name, $root);
        if (!$loaded instanceof Recipe) {
            return $loaded;
        }

        $installed = Capabilities::installedPackages($root . '/vendor');
        $plan = new RecipePlan($loaded, $root, $installed);
        $workspace = RecipePreview::workspace($loaded->name);
        $relativeDir = 'var/trials/' . $workspace;
        $previewDir = rtrim($root, '/') . '/' . $relativeDir;
        if (!is_dir($previewDir) && !@mkdir($previewDir, 0o755, true) && !is_dir($previewDir)) {
            return ['ok' => false, 'error' => 'cannot create disposable trial directory'];
        }

        $summary = [
            'disposable' => true,
            'workspace' => $workspace,
            'recipe' => $loaded->name,
            'kind' => $loaded->kind,
            'delivery' => $loaded->delivery(),
            'recipeDigest' => $loaded->sourceHash,
            'planDigest' => $plan->report['plan_digest'],
            'domain' => $loaded->foundation['domain'] ?? null,
            'objective' => $loaded->foundation['objective'] ?? null,
            'ready' => $plan->report['ready'],
            'missingCapabilities' => $plan->missing,
            'workSteps' => array_map(
                static fn (array $step): array => ['operation' => $step['op'], 'arguments' => $step['args'] ?? []],
                $loaded->work,
            ),
            'promoteCommand' => $plan->report['next'],
        ];
        $preview = json_encode($summary, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n";
        if (@file_put_contents($previewDir . '/preview.json', $preview) === false) {
            @unlink($previewDir . '/preview.json');
            @rmdir($previewDir);

            return ['ok' => false, 'error' => 'cannot write the preview of this trial under var/trials/'];
        }

        return [
            'ok' => true,
            'disposable' => true,
            'workspace' => $workspace,
            'previewDir' => $relativeDir,
            'previewFile' => $relativeDir . '/preview.json',
            'recipe' => $loaded->name,
            'kind' => $loaded->kind,
            'delivery' => $loaded->delivery(),
            'planDigest' => $plan->report['plan_digest'],
            'ready' => $plan->report['ready'],
            'missingCapabilities' => $plan->missing,
            'workCount' => \count($loaded->work),
            'promoteCommand' => $plan->report['next'],
            'note' => 'Disposable preview only: nothing in your real app changed. `' . Capabilities::cli() . 'sandbox:list` shows it, and `'
                . Capabilities::cli() . "sandbox:discard --workspace={$workspace} --sign` erases it. "
                . 'Promoting to the real app requires a cryptographic signature (--sign).',
        ];
    }

    /**
     * Return the public plan or, before the CLI spends a nonce, only a refusal.
     * Applying repeats the live read after signature verification.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>|null
     */
    public function planFor(array $input, bool $verify = false): ?array
    {
        $kernel = $this->kernel();
        if ($kernel === null) {
            return ['ok' => false, 'error' => 'no kernel: recipe:plan needs a booted app'];
        }
        $root = $kernel->root();

        $loaded = $this->load(\is_string($input['recipe'] ?? null) ? trim($input['recipe']) : '', $root);

        if (!$loaded instanceof Recipe) {
            return $loaded;
        }
        $plan = new RecipePlan($loaded, $root, Capabilities::installedPackages($root . '/vendor'));

        return $verify ? $plan->refusal($input['plan'] ?? null) : $plan->report;
    }

    /**
     * Reads the named recipe, opens (or resumes) its governed session, and drives it.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function apply(array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        $name = \is_string($input['recipe'] ?? null) ? trim($input['recipe']) : '';
        $refusal = $this->refuseUnlessNamed($name);
        if ($refusal !== null) {
            return $refusal;
        }

        $kernel = $this->kernel();
        if ($kernel === null) {
            return ['ok' => false, 'error' => 'no kernel: recipe:apply needs a booted app'];
        }
        $root = $kernel->root();

        // ONE READER FOR BOTH DOORS. `recipe:plan` reads the same file this applies, so the reading
        // lives in one place: two readers would be two answers to «what does this recipe say».
        $recipe = $this->load($name, $root);
        if (!$recipe instanceof Recipe) {
            return $recipe;
        }

        if (\array_key_exists('plan', $input)) {
            return SignedRecipe::apply($kernel, $recipe, $input, $context, $authority);
        }

        // THE SAME STORE agent sessions live in, so a pause is recorded where a session already is —
        // never a second truth about what happened (mirrors SessionOperations exactly).
        $store = (new AgentOperations($this->container))->sessionStore();
        if ($store === null) {
            return ['ok' => false, 'error' => 'no session store: a governed sequence records its pause where sessions live ('
                . Capabilities::enableCommand() . 'milpa/agent --sign). What this recipe needs, free: '
                . Capabilities::cli() . 'recipe:plan --recipe=' . $name];
        }

        $sessionId = \is_string($input['session'] ?? null) && trim($input['session']) !== ''
            ? trim($input['session'])
            : self::sessionIdFor($name);

        $petition = "apply recipe {$name}";

        $existing = $store->load($sessionId);

        if ($existing === null) {
            // AutonomyMode::Ask: the sequence pauses before any mutation until a human grants it.
            $store->start($sessionId, $petition, AutonomyMode::Ask, by: ObservedExecutor::fromContext($context)->principal);
        }

        $session = $store->load($sessionId);
        if ($session === null) {
            return ['ok' => false, 'error' => 'could not open a session to govern the recipe'];
        }

        $executor = GovernedDoor::open($kernel, $root, $store, $session, $petition, $context, $authority);
        $driver = new RecipeDriver();

        if ($existing?->pausedSequence !== null) {
            return $driver->resume($store, $sessionId, $executor);
        }

        $verdict = static function () use ($root): array {
            $v = Foundation::verdict($root);

            return ['verdict' => $v['verdict'], 'domain' => $v['foundation']['domain'] ?? null];
        };
        // SATISFIED MEANS USABLE, not merely on disk (greenhouse evidence/0993, 0995). This listed every
        // installed package, so a recipe requiring `milpa/devtools` skipped enabling it when composer had
        // landed it undeclared — and failed three steps later on «make resolves to no Operation». A
        // capability counts as done only when nothing its manifest names is still undeclared; one that is
        // installed but not declared gets its enable step, which now declares it.
        $installed = static fn (): array => array_keys(array_filter(
            Capabilities::declaredBy(),
            static fn (array $manifest): bool => Capabilities::unwired($root, $manifest) === [],
        ));

        return $driver->apply($recipe, $executor, $store, $sessionId, $verdict, $installed);
    }

    /**
     * Builds the governed door recipe:apply drives — the SAME `ConsentBridge` over a `SessionToolGate`
     * that `AgentOperations::ask` originates every tool call through.
     *
     * A private method cannot be shared across provider classes, so the wiring is reproduced here
     * rather than reached: a fresh registry carrying this app's projected operations, the session
     * gate judging against the app's declared operations under its policy and identity, and the
     * observed terminal executor materialising the effects.
     */
}
