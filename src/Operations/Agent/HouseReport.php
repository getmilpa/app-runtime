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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\AppRuntime\Agent\BuiltCapabilities;
use Milpa\AppRuntime\Agent\Skill\Skill;
use Milpa\AppRuntime\Config\AgentEndpoint;
use Milpa\AppRuntime\Config\ProviderCredentials;
use Milpa\AppRuntime\Operations\HouseStart;
use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\AppRuntime\Support\BootedPlugins;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\EffectiveStorage;
use Milpa\AppRuntime\Support\Events;
use Milpa\AppRuntime\Support\Foundation;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Support\Routes;
use Milpa\AppRuntime\Web\ComponentDeclarations;
use Milpa\AppRuntime\Web\HouseReadings;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\Surfaces;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\DeclaredCondition;
use Milpa\Command\Operation;
use Milpa\Runtime\Kernel;

/**
 * What the house says about itself: its model, its contracts, its first steps, its tables, and all of it at once.
 *
 * Every section is read from its ONE authority, never from a second index and never from a filesystem guess. A house
 * without a kernel answers `ok: false` in words, not with an exception.
 */
final readonly class HouseReport
{
    /** Hold the way to the app and the skills it carries. */
    public function __construct(private HouseAccess $house, private SkillShelf $skills)
    {
    }

    /**
     * WHICH MODEL THIS APP CAN ACTUALLY TALK TO — declared, sourced, and asked.
     *
     * Every surface used to read the configured name and print it, so a house whose provider was down looked like one
     * talking happily (greenhouse decisions/0266). `endpoint_from` turns that red into an instruction: declare it,
     * unset the variable that is winning, or start the host you named. `serves_declared` is the arm nobody checked: a
     * provider whose catalogue lacks the configured model fails every turn, and the failure looks like the turn's.
     *
     * `ask: false` skips the wire: a caller that only wants what the house declared does not pay for a round trip.
     *
     * @param \Closure(?string): string $silence why nothing answered, for the endpoint that was (not) declared
     *
     * @return array<string, mixed>
     */
    public function model(bool $ask, \Closure $silence): array
    {
        $config = $this->house->config();
        $out = [
            'ok' => true,
            'model' => AgentEndpoint::model($config),
            'endpoint' => AgentEndpoint::baseUrl($config),
            'model_from' => AgentEndpoint::modelSource($config),
            'endpoint_from' => AgentEndpoint::baseUrlSource($config),
        ];
        if ($out['endpoint'] !== null) {
            // WHICH key a declared endpoint will be sent, never the key (greenhouse decisions/0589): `declared`
            // (`agent.apiKey`, which wins), `environment` (MILPA_AGENT_API_KEY) or `none`.
            $out['key_from'] = ProviderCredentials::endpointKey($this->house->root())[1] ?? 'none';
        }
        // Said, not implied: a reader who sees no `reached` must know whether «nothing answered» or «nobody asked».
        $out['asked'] = $ask;
        if (!$ask) {
            return $out;
        }

        $reach = AgentEndpoint::providerReach($config);

        return $out + ($reach ?? [
            'reached' => null,
            'models' => [],
            'serves_declared' => null,
            'cannot_say' => $silence($out['endpoint']),
        ]);
    }

    /**
     * One operation's declared contract, in the uniform shape — EVERY key always present.
     *
     * It reads the declaration off the operation and never derives, summarises or invents: one that declares nothing
     * gets empty lists and nulls, which is the honest answer. The operation is resolved by IDENTITY, never spelling
     * ({@see OperationId}), across the app's full catalogue. An unknown name is a verdict, not an exception (H-GATE-1).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function contract(array $input): array
    {
        $name = \is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if ($name === '') {
            return ['ok' => false, 'error' => 'missing `name`: which operation'];
        }
        if (($kernel = $this->house->kernel()) === null) {
            return [
                'ok' => false,
                'name' => $name,
                'error' => 'this app has no kernel, so nobody has assembled a catalogue to read a contract from yet',
            ];
        }

        $wanted = new OperationId($name);
        foreach (Operations::all($kernel, $kernel->root()) as $operation) {
            if ($wanted->is($operation->name)) {
                return self::declared($operation, $kernel);
            }
        }

        return [
            'ok' => false,
            'name' => $name,
            'error' => "unknown operation «{$name}» — no operation in this app's catalogue has that identity",
        ];
    }

    /** @return array<string, mixed> */
    private static function declared(Operation $operation, Kernel $kernel): array
    {
        // The ceiling, never null: an operation that declared nothing answers with every axis at its maximum and
        // `fully_classified: false` saying so (GOV-05).
        $effects = $operation->effectCeiling();
        $built = BuiltCapabilities::of($kernel)->verb($operation->name);

        return [
            'ok' => true,
            'name' => $operation->name,
            'description' => $operation->description,
            'inputs' => $operation->inputSchema,
            'effects' => $effects->toArray(),
            'authority' => $effects->authority->value,
            'mutating' => $operation->mutating,
            'requiresConfirmation' => $operation->requiresConfirmation,
            'namedTarget' => $operation->namedTarget,
            'surfaces' => $operation->surfaces,
            // WHAT IT ASKS OF ITS CALLER, AND WHO DECLARES IT (greenhouse decisions/0590): a person who admits a verb
            // reads its contract here. `declared_by` is the capability built in this house, or null.
            'scopes' => $operation->scopes,
            'permission' => $operation->permission,
            'declared_by' => $built?->capability,
            // Where a call of it keeps its state, when a built capability declares it as work in the domain
            // (decisions/0588).
            'state' => $built?->state(),
            'preconditions' => array_map(static fn (DeclaredCondition $c): array => $c->toArray(), $operation->preconditions),
            'postconditions' => array_map(static fn (DeclaredCondition $c): array => $c->toArray(), $operation->postconditions),
            'artifacts' => $operation->artifacts,
            'observableEvidence' => $operation->observableEvidence,
        ];
    }

    /**
     * The state of the house, said by the house, and the next real steps.
     *
     * Every step names a command THIS app offers today, and the steps change as they are taken.
     *
     * «I COULD NOT READ YOUR VENDOR TREE» IS NOT «YOU HAVE NOTHING», and the two have opposite fixes: an unreadable
     * manifest is refused by name, never read as an empty house (greenhouse decisions/0307).
     *
     * @param string|null                             $vendor   the vendor directory to read, or null for the running app's
     * @param string                                  $manifest the installed-packages manifest that same directory answers from
     * @param \Closure(array<string, mixed>): ?string $sentence what the foundation's own answer says with its verdict
     *
     * @return array<string, mixed>
     */
    public function start(?string $vendor, string $manifest, \Closure $sentence): array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return ['ok' => false, 'error' => 'this app has no kernel, so there is no house to start from yet'];
        }
        if (!is_file($manifest) || !\is_array(json_decode((string) @file_get_contents($manifest), true))) {
            return [
                'ok' => false,
                'error' => 'vendor/composer/installed.json is missing or unreadable, so this app cannot say what is installed — run `composer install`',
            ];
        }

        $root = $kernel->root();
        // THE SAME ANSWER `capabilities` GIVES: two doors reading the state through two sources would disagree.
        $state = Capabilities::answer($vendor);
        $offered = array_column(Operations::all($kernel, $root), 'name', 'name');
        $routes = Routes::table($kernel);
        $foundation = Foundation::answer($root);
        $says = $sentence($foundation);

        return [
            'ok' => true,
            'app' => [
                'name' => $this->appName($root),
                'root' => $root,
                'foundation' => $foundation['verdict'] ?? 'indeterminate',
                // THE VERDICT KEEPS THE SENTENCE ITS AUTHORITY COMPUTED WITH IT, and is ABSENT on a founded house
                // rather than empty: there is nothing left to say then.
                ...($says === null ? [] : ['foundation_says' => $says]),
            ],
            'capabilities' => HouseStart::capabilities($state),
            'routes' => Routes::summary($routes, unique: true),
            'next' => HouseStart::next($state, $offered, $root, ($foundation['verdict'] ?? '') === 'unfounded'),
        ];
    }

    /**
     * The sentence `Foundation::answer()` computed for its verdict, or null when it computed none.
     *
     * One place chooses, because the three payload names are the authority's vocabulary: `teach.how` is the rite an
     * unfounded app is missing, `repair` is what a document that contradicts its contract needs, and `hint` is what an
     * unadjudicable one gets.
     *
     * @param array<string, mixed> $foundation the whole answer, not its verdict
     */
    public static function foundationSentence(array $foundation): ?string
    {
        $teach = \is_array($foundation['teach'] ?? null) ? $foundation['teach'] : [];

        foreach ([$teach['how'] ?? null, $foundation['repair'] ?? null, $foundation['hint'] ?? null] as $candidate) {
            if (\is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The route table, route by route, with who declared each one.
     *
     * @return array<string, mixed>
     */
    public function routes(): array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return ['ok' => false, 'error' => 'this app has no kernel, so there is no route table to list yet'];
        }
        $routes = Routes::table($kernel);

        return ['ok' => true, 'count' => \count($routes), 'routes' => $routes];
    }

    /**
     * The event table, name by name, with who declared each one and what was fired — the same fold `context()` sums up.
     *
     * @return array<string, mixed>
     */
    public function events(): array
    {
        return Events::catalogue($this->house->container);
    }

    /**
     * The house explained structurally, in ONE call — every key always present.
     *
     * Live sessions were measured spending their first five to eight model calls ORIENTING, re-deriving what the house
     * already knows about itself (greenhouse decisions/0183, primitive #1). Each section is its authority's answer:
     * {@see Foundation}, {@see BootedPlugins}, {@see EffectiveStorage} (never a user, a password or a credential in a
     * DSN), the table the kernel's router really holds, {@see Events}, {@see Capabilities}, {@see Operations}. The
     * conventions are the layout the devtools generators write to, cited from their code.
     *
     * @param \Closure(): list<string> $sessionTools the names a session's notebook declares, none when no session is stored
     *
     * @return array<string, mixed>
     */
    public function context(\Closure $sessionTools): array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return [
                'ok' => false,
                'error' => 'this app has no kernel, so there is no booted house to explain yet',
            ];
        }

        $root = $kernel->root();
        $config = $this->house->config();
        $live = $config?->get('live');
        $names = array_map(static fn (Operation $operation): string => $operation->name, Operations::all($kernel, $root));
        $skills = array_map(static fn (Skill $s): string => $s->name, $this->skills->at($root)->all());
        $components = array_map(
            static fn (array $row): string => (string) ($row['name'] ?? ''),
            (new ComponentDeclarations($this->house->container))->catalogue()->components,
        );

        return [
            'ok' => true,
            'app' => [
                'name' => $this->appName($root),
                'root' => $root,
                'foundation' => Foundation::answer($root),
            ],
            'plugins' => BootedPlugins::catalogue($kernel),
            'storage' => EffectiveStorage::of($config?->get('storage')),
            'routes' => Routes::summary(Routes::registered($kernel->router())),
            'surfaces' => Surfaces::declared(ScreenStore::fromConfig(\is_array($live) ? $live : [], $root)),
            'events' => Events::summary($this->house->container),
            'operations' => ['count' => \count($names), 'names' => $names],
            'sessionTools' => $sessionTools(),
            'skills' => ['count' => \count($skills), 'names' => $skills],
            'components' => ['count' => \count($components), 'names' => $components],
            'readings' => $this->readings(),
            'http' => self::http($root),
            'tooling' => [
                'phpstan' => is_file($root . '/phpstan.neon') || is_file($root . '/phpstan.neon.dist'),
                'phpunit' => is_file($root . '/phpunit.xml') || is_file($root . '/phpunit.xml.dist'),
            ],
            'proposals' => (new ProposalStore($root))->summary(),
            'conventions' => [
                'plugins' => 'src/Plugins/<Name>/<Name>.php',
                'entities' => 'src/Plugins/<Name>/Entities',
                'controllers' => 'src/Plugins/<Name>/Controllers',
                'config' => 'config/',
            ],
            'capabilities' => Capabilities::answer(),
        ];
    }

    /** The name this app declares, or its folder's. */
    private function appName(string $root): string
    {
        $declared = $this->house->config()?->get('app.name');

        return \is_string($declared) && $declared !== '' ? $declared : basename($root);
    }

    /** @return list<string> */
    private function readings(): array
    {
        $container = $this->house->container;
        $readings = $container->has(HouseReadings::class) ? $container->get(HouseReadings::class) : null;

        return $readings instanceof HouseReadings ? array_map(static fn (array $r): string => $r['name'], $readings->catalogue()) : [];
    }

    /** @return array{configPresent: bool, middlewareCount: int, exposedCount: int, exposedAll: bool, openapi: bool} */
    private static function http(string $root): array
    {
        $path = $root . '/config/http.php';
        $present = is_file($path);
        $config = null;
        if ($present) {
            $level = ob_get_level();
            ob_start();
            try {
                $config = @include $path;
            } catch (\Throwable) {
                $config = null;
            } finally {
                while (ob_get_level() > $level) {
                    $before = ob_get_level();
                    $status = ob_get_status();
                    if ((($status['flags'] ?? 0) & \PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                        break;
                    }
                    if (!@ob_end_clean() || ob_get_level() >= $before) {
                        break;
                    }
                }
            }
        }
        if (!\is_array($config)) {
            return [
                'configPresent' => $present,
                'middlewareCount' => 0,
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
            ];
        }
        $middlewareCount = \is_array($config['middleware'] ?? null) ? \count($config['middleware']) : 0;
        $parsedExpose = self::parseExpose($config['expose'] ?? []);
        if ($parsedExpose === null) {
            return [
                'configPresent' => true,
                'middlewareCount' => $middlewareCount,
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
            ];
        }
        [$exposedCount, $exposedAll] = $parsedExpose;

        return [
            'configPresent' => true,
            'middlewareCount' => $middlewareCount,
            'exposedCount' => $exposedCount,
            'exposedAll' => $exposedAll,
            'openapi' => self::isValidOpenApiPath($config['openapi'] ?? null),
        ];
    }

    /**
     * Validates `config['expose']` fail-closed against the same contract enforced by
     * {@see \Milpa\AppRuntime\Support\HouseOpenApiSource} and {@see \Milpa\AppRuntime\Operations\HttpExposureOperations}:
     * must be a list of non-empty unpadded strings, with literal `'*'` denoting wildcard exposure.
     *
     * @return array{0: int, 1: bool}|null
     */
    private static function parseExpose(mixed $raw): ?array
    {
        if (!\is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        $exposedAll = false;
        $explicit = [];
        foreach ($raw as $entry) {
            if (!\is_string($entry) || trim($entry) === '' || $entry !== trim($entry)) {
                return null;
            }
            if ($entry === '*') {
                $exposedAll = true;
                continue;
            }
            $explicit[$entry] = true;
        }

        return [\count($explicit), $exposedAll];
    }

    /** Matches {@see \Milpa\AppRuntime\Operations\HttpExposureOperations::normalizeOpenApiPath()} without autoloading it at boot. */
    private static function isValidOpenApiPath(mixed $value): bool
    {
        if (!\is_string($value)) {
            return false;
        }
        $trimmed = trim($value);
        if (
            $trimmed === ''
            || !str_starts_with($trimmed, '/')
            || str_contains($trimmed, '?')
            || str_contains($trimmed, '#')
            || str_contains($trimmed, '{')
            || str_contains($trimmed, '}')
            || str_contains($trimmed, '//')
            || preg_match('~\A/[A-Za-z0-9._/-]*\z~', $trimmed) !== 1
        ) {
            return false;
        }

        return rtrim($trimmed, '/') !== '';
    }
}
