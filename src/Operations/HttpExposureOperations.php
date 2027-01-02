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

use Milpa\AppRuntime\Support\AppRoot;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Support\HttpConfigReader;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Console\Consent;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\OpenApi\Http\OpenApiController;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * Governed writer for the `expose` list in `config/http.php` (greenhouse evidence/1321).
 *
 * `config/http.php` stays the single versioned, diff-readable opt-in for serving operations over HTTP
 * and synthesizing OpenAPI paths. These operations give CLI, MCP, and trial-confined agents a governed,
 * consent-demanding door into that list with the same safety checks `OperationsHttpPlugin` enforces at
 * boot — refusing unknown operations, non-HTTP operations, wildcards, and unprotected guarded operations
 * before any byte of `config/http.php` is rewritten.
 */
final readonly class HttpExposureOperations implements CommandProvider
{
    /** Relative path of the single versioned HTTP exposure declaration. */
    public const CONFIG_PATH = 'config/http.php';

    /** Dedicated narrow scope required to expose/unexpose operations or promote `config/http.php` from a trial. */
    public const SCOPE = 'http:write';

    public function __construct(
        private DIContainerInterface $container,
        private ?string $root = null,
    ) {
    }

    /**
     * Returns the governed HTTP exposure operations (`http:expose`, `http:unexpose`, `http:openapi`).
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new DryRunOperation(
                name: 'http:expose',
                description: 'Expose one (`operation`) or more (`operations`) declared HTTP-capable operations atomically in config/http.php so OperationsHttpPlugin serves them and openapi:export includes them. Refuses wildcards, duplicates, unknown or non-HTTP operations, and guarded operations without an OperationHttpPolicy before writing a single byte.',
                handler: fn (array $input): array => self::perform($input, $this->expose(...)),
                inputSchema: self::operationSchema(),
                mutating: true,
                scopes: [self::SCOPE],
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Guaranteed,
                    authority: Authority::Privileged,
                    subject: Subject::Executable,
                    rollbackContract: 'http:unexpose',
                ),
                surfaces: ['cli', 'mcp'],
                preconditions: Conditions::of([
                    'operation-declared' => '`operation` or every entry in `operations` names an operation this house declares: another name, a blank one, duplicates or `*` are refused',
                    'serves-http' => 'every named operation declares the `http` surface',
                    'somebody-judges-it' => 'every operation that asks for a scope, a permission or consent finds a policy registered that judges it over HTTP',
                    'config-recognised' => 'config/http.php has a shape this can edit without guessing',
                ]),
                postconditions: Conditions::of([
                    'operation-exposed' => 'config/http.php lists each named operation once, and the rest of the file is as it was',
                ]),
                observableEvidence: 'the whole list under `exposed`, as config/http.php holds it from now on',
                namedTarget: 'operation',
            ),
            new DryRunOperation(
                name: 'http:unexpose',
                description: 'Remove one (`operation`) or more (`operations`) operations atomically from the expose list in config/http.php so they are no longer served over HTTP.',
                handler: fn (array $input): array => self::perform($input, $this->unexpose(...)),
                inputSchema: self::operationSchema(),
                mutating: true,
                scopes: [self::SCOPE],
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Guaranteed,
                    authority: Authority::Privileged,
                    subject: Subject::Executable,
                    rollbackContract: 'http:expose',
                ),
                surfaces: ['cli', 'mcp'],
                preconditions: Conditions::of([
                    'operation-named' => '`operation` or `operations` says which operation(s) to remove',
                    'config-recognised' => 'config/http.php has a shape this can edit without guessing',
                ]),
                postconditions: Conditions::of([
                    'operation-not-exposed' => 'config/http.php no longer lists any of the named operations, and the rest of the file is as it was',
                ]),
                observableEvidence: 'the whole list under `exposed`, as config/http.php holds it from now on',
                namedTarget: 'operation',
            ),
            new DryRunOperation(
                name: 'http:openapi',
                description: 'Mount or unmount the live OpenAPI 3.1 HTTP specification endpoint (default GET /openapi.json) in config/http.php so OperationsHttpPlugin serves it. Requires milpa/openapi when enabling; off by default.',
                handler: fn (array $input): array => self::perform($input, $this->configureOpenApi(...)),
                inputSchema: self::openApiSchema(),
                mutating: true,
                scopes: [self::SCOPE],
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Guaranteed,
                    authority: Authority::Privileged,
                    subject: Subject::Executable,
                    rollbackContract: 'http:openapi',
                ),
                surfaces: ['cli', 'mcp'],
                preconditions: Conditions::of([
                    'path-is-literal' => '`path` is one fixed GET path: parameters, a query or the root are refused',
                    'config-recognised' => 'config/http.php has a shape this can edit without guessing',
                ]),
                postconditions: Conditions::of([
                    'document-as-asked' => 'config/http.php holds the path asked for, or `false` when it was unmounted, and the rest of the file is as it was',
                ]),
                observableEvidence: '`openapi` answers the path mounted, or `false`, as config/http.php holds it from now on',
            ),
        ];
    }

    /**
     * Make the change, or with `dry_run` only say it. A `dry_run` that is neither yes nor no is refused: read as «no», it
     * would make the change that somebody asked only to see.
     *
     * @param array<string, mixed>                                       $input
     * @param \Closure(array<string, mixed>, bool): array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private static function perform(array $input, \Closure $change): array
    {
        $preview = \array_key_exists('dry_run', $input) ? $input['dry_run'] : false;
        if (!\is_bool($preview)) {
            return ['ok' => false, 'error' => 'dry_run must be true or false'];
        }
        $answer = $change($input, $preview);

        return $preview && $answer['ok'] === true ? ['ok' => true, 'dry_run' => true] + $answer : $answer;
    }

    /** @return array<string, mixed> */
    private static function dryRunField(): array
    {
        return [
            'type' => 'boolean',
            'default' => false,
            'description' => 'Say which lines of config/http.php would change and whether the house would boot with them, and write nothing',
        ];
    }

    /** @return array<string, mixed> */
    private static function openApiSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'enabled' => [
                    'type' => 'boolean',
                    'default' => true,
                    'description' => 'Mount the OpenAPI HTTP endpoint when true, or unmount it when false (default: true).',
                ],
                'path' => [
                    'type' => 'string',
                    'default' => '/openapi.json',
                    'minLength' => 2,
                    'description' => 'Literal GET path where the OpenAPI 3.1 JSON document is served (default: /openapi.json).',
                ],
                'dry_run' => self::dryRunField(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function operationSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'operation' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'Exact name of a single declared HTTP-capable operation (e.g. "<domain>:<action>"). Wildcards ("*") are refused. Mutually exclusive with `operations`.',
                ],
                'operations' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                    ],
                    'description' => 'Batch of exact declared HTTP-capable operation names to apply atomically in one write. Mutually exclusive with `operation`.',
                ],
                'dry_run' => self::dryRunField(),
            ],
        ];
    }

    /**
     * Parses and validates mutually exclusive `operation` (single) or `operations` (batch) targets.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: true, batch: bool, targets: non-empty-list<string>}|array{ok: false, error: string}
     */
    private static function parseTargets(array $input): array
    {
        $hasSingle = \array_key_exists('operation', $input);
        $hasBatch = \array_key_exists('operations', $input);

        if ($hasSingle && $hasBatch) {
            return ['ok' => false, 'error' => 'Pass either `operation` or `operations`, not both.'];
        }
        if (!$hasSingle && !$hasBatch) {
            return ['ok' => false, 'error' => 'An operation name is required: pass either `operation` or `operations`.'];
        }

        if ($hasSingle) {
            $name = \is_string($input['operation']) ? trim($input['operation']) : '';
            if ($name === '') {
                return ['ok' => false, 'error' => 'An operation name is required.'];
            }

            return ['ok' => true, 'batch' => false, 'targets' => [$name]];
        }

        $rawList = $input['operations'];
        if (!\is_array($rawList) || !array_is_list($rawList) || $rawList === []) {
            return ['ok' => false, 'error' => "'operations' must be a non-empty list of operation names."];
        }

        $targets = [];
        $seen = [];
        foreach ($rawList as $raw) {
            if (!\is_string($raw) || trim($raw) === '') {
                return ['ok' => false, 'error' => "'operations' must contain only non-empty operation name strings."];
            }
            $trimmed = trim($raw);
            if (isset($seen[$trimmed])) {
                return ['ok' => false, 'error' => "Duplicate operation «{$trimmed}» in 'operations'."];
            }
            $seen[$trimmed] = true;
            $targets[] = $trimmed;
        }

        return ['ok' => true, 'batch' => true, 'targets' => $targets];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function expose(array $input, bool $preview): array
    {
        $parsed = self::parseTargets($input);
        if (!$parsed['ok']) {
            return $parsed;
        }
        $targets = $parsed['targets'];
        $batch = $parsed['batch'];

        foreach ($targets as $name) {
            if ($name === '*') {
                return [
                    'ok' => false,
                    'error' => 'Wildcard "*" cannot be added through http:expose: name each operation explicitly or edit config/http.php by hand.',
                ];
            }
        }

        $root = $this->resolveRoot();
        $loaded = $this->loadHttpConfig($root);
        if ($loaded['error'] !== null) {
            return ['ok' => false, 'error' => $loaded['error']];
        }

        [$validationError, $declaredPlugins] = $this->validateExposableTargets($root, $targets);
        if ($validationError !== null) {
            return $validationError;
        }

        // Compute warnings before persistence from booted kernel plugins or the already-loaded plugin list,
        // avoiding a duplicate `require config/plugins.php` and preventing any post-write crash.
        $warnings = $preview
            ? []
            : HttpConfigReader::exposeWarnings($root, $loaded['middleware'], $this->container, $declaredPlugins);

        $current = $loaded['expose'];
        $added = array_values(array_filter(
            $targets,
            static fn (string $name): bool => !\in_array($name, $current, true),
        ));
        $result = $added === []
            ? self::unchanged($batch, $targets, $current, 'already_exposed')
            : $this->persist($root, $loaded['file'], $loaded['source'], [...$current, ...$added], $targets, $added, $batch, exposed: true, openApiMounted: $loaded['openapi'] !== false, preview: $preview);

        return !$preview && ($result['ok'] ?? false) === true
            ? HttpConfigReader::appendWarnings($result, $warnings)
            : $result;
    }

    /**
     * Validates every target in `$targets` before any byte of `config/http.php` is touched (atomic, fail-closed).
     *
     * @param non-empty-list<string> $targets
     *
     * @return array{0: array<string, mixed>|null, 1: list<string>}
     */
    private function validateExposableTargets(string $root, array $targets): array
    {
        [$declared, $declaredPlugins] = $this->declaredOperations($root);
        foreach ($targets as $name) {
            $operation = $declared[$name] ?? null;
            if (!$operation instanceof Operation) {
                $httpCandidates = array_values(array_map(
                    static fn (Operation $op): string => $op->name,
                    array_filter($declared, static fn (Operation $op): bool => $op->supportsSurface('http')),
                ));
                sort($httpCandidates);

                return [[
                    'ok' => false,
                    'error' => "Operation «{$name}» is not declared by this house's plugins or operations.",
                    'available_http_operations' => $httpCandidates,
                ], $declaredPlugins];
            }

            if (!$operation->supportsSurface('http')) {
                return [[
                    'ok' => false,
                    'error' => "Operation «{$name}» does not declare the 'http' surface and cannot be exposed in config/http.php.",
                ], $declaredPlugins];
            }

            $guardError = $this->guardRefusal($operation);
            if ($guardError !== null) {
                return [['ok' => false, 'error' => $guardError], $declaredPlugins];
            }
        }

        return [null, $declaredPlugins];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function unexpose(array $input, bool $preview): array
    {
        $parsed = self::parseTargets($input);
        if (!$parsed['ok']) {
            return $parsed;
        }
        $targets = $parsed['targets'];
        $batch = $parsed['batch'];

        $root = $this->resolveRoot();
        $loaded = $this->loadHttpConfig($root);
        if ($loaded['error'] !== null) {
            return ['ok' => false, 'error' => $loaded['error']];
        }

        $current = $loaded['expose'];
        $removed = array_values(array_filter(
            $targets,
            static fn (string $name): bool => \in_array($name, $current, true),
        ));
        if ($removed === []) {
            return self::unchanged($batch, $targets, $current, 'already_absent');
        }

        $updated = array_values(array_filter(
            $current,
            static fn (string $entry): bool => !\in_array($entry, $removed, true),
        ));

        return $this->persist($root, $loaded['file'], $loaded['source'], $updated, $targets, $removed, $batch, exposed: false, openApiMounted: $loaded['openapi'] !== false, preview: $preview);
    }

    /**
     * @param non-empty-list<string> $targets
     * @param list<string>           $current
     *
     * @return array<string, mixed>
     */
    private static function unchanged(bool $batch, array $targets, array $current, string $flag): array
    {
        return [
            'ok' => true,
            ...($batch ? ['operations' => $targets] : ['operation' => $targets[0]]),
            'declared_in' => self::CONFIG_PATH,
            $flag => true,
            'exposed' => $current,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function configureOpenApi(array $input, bool $preview): array
    {
        $enabled = \array_key_exists('enabled', $input) ? $input['enabled'] : true;
        if (!\is_bool($enabled)) {
            return ['ok' => false, 'error' => "'enabled' must be a boolean."];
        }

        $root = $this->resolveRoot();
        $loaded = $this->loadHttpConfig($root);
        if ($loaded['error'] !== null) {
            return ['ok' => false, 'error' => $loaded['error']];
        }

        $target = false;
        if ($enabled) {
            if (!interface_exists(OpenApiSourceInterface::class)) {
                return [
                    'ok' => false,
                    'error' => 'milpa/openapi is not installed in this house. Enable it first (`capabilities:enable milpa/openapi --sign`) before mounting an OpenAPI HTTP endpoint.',
                ];
            }
            if (!class_exists(OpenApiController::class)) {
                return [
                    'ok' => false,
                    'error' => 'Upgrade milpa/openapi to >=0.3.0 (provides Milpa\\OpenApi\\Http\\OpenApiController) before mounting an OpenAPI HTTP endpoint.',
                ];
            }

            $rawPath = \array_key_exists('path', $input) ? $input['path'] : '/openapi.json';
            if (!\is_string($rawPath)) {
                return ['ok' => false, 'error' => "'path' must be a literal GET path string of the form /<path>."];
            }
            $normalized = self::normalizeOpenApiPath($rawPath);
            if ($normalized === null) {
                return [
                    'ok' => false,
                    'error' => "OpenAPI HTTP path «{$rawPath}» must be a literal GET path starting with \"/\" (no root \"/\", parameters, query, fragment, empty segments, or spaces; form: /<path>).",
                ];
            }
            $target = $normalized;
        }

        if ($loaded['openapi'] === $target) {
            return [
                'ok' => true,
                'openapi' => $target,
                'declared_in' => 'config/http.php',
                $enabled ? 'already_mounted' : 'already_disabled' => true,
            ];
        }

        $rewritten = self::rewriteOpenApiSetting($loaded['source'], $target);
        if ($rewritten === null) {
            return [
                'ok' => false,
                'error' => 'The shape of config/http.php is not one http:openapi recognises, so it was not edited blind.',
            ];
        }

        $writeResult = $this->writeConfigFile($root, $loaded['file'], $rewritten, recovery: !$enabled, previewOf: $preview ? $loaded['source'] : null);
        if (!$writeResult['ok']) {
            return $writeResult;
        }
        if ($preview) {
            return ['ok' => true, 'would_mount' => $target, ...$writeResult['said']];
        }

        return [
            'ok' => true,
            'openapi' => $target,
            'declared_in' => 'config/http.php',
            ...$writeResult['said'],
            'hint' => \is_string($target)
                ? "Active on the next boot/request — GET {$target} serves the live OpenAPI 3.1 document from config/http.php."
                : 'Unmounted from config/http.php — OpenAPI HTTP endpoint inactive on the next boot/request.',
        ];
    }

    /**
     * Validates and normalizes a literal GET path for mounting the OpenAPI document, returning null if invalid.
     */
    public static function normalizeOpenApiPath(string $path): ?string
    {
        return HttpConfigReader::normalizeOpenApiPath($path);
    }

    private function resolveRoot(): string
    {
        return rtrim($this->root ?? AppRoot::of($this->container, self::class), '/');
    }

    /**
     * @return array{file: string, source: string, expose: list<string>, middleware: mixed, openapi: string|false, error: ?string}
     */
    private function loadHttpConfig(string $root): array
    {
        $file = $root . '/config/http.php';
        if (!is_file($file)) {
            return ['file' => $file, 'source' => '', 'expose' => [], 'middleware' => [], 'openapi' => false, 'error' => 'config/http.php does not exist in this house.'];
        }

        $source = file_get_contents($file);
        if ($source === false || trim($source) === '') {
            return ['file' => $file, 'source' => '', 'expose' => [], 'middleware' => [], 'openapi' => false, 'error' => 'Could not read config/http.php.'];
        }

        $config = require $file;
        if (!\is_array($config)) {
            return ['file' => $file, 'source' => $source, 'expose' => [], 'middleware' => [], 'openapi' => false, 'error' => 'config/http.php must return an array.'];
        }

        $expose = $config['expose'] ?? [];
        if (!\is_array($expose) || !array_is_list($expose) || array_filter($expose, 'is_string') !== $expose) {
            return ['file' => $file, 'source' => $source, 'expose' => [], 'middleware' => [], 'openapi' => false, 'error' => "config/http.php 'expose' must be a list of operation names."];
        }

        $rawOpenApi = $config['openapi'] ?? false;
        if ($rawOpenApi === false) {
            $openapi = false;
        } elseif (\is_string($rawOpenApi) && trim($rawOpenApi) !== '') {
            $openapi = self::normalizeOpenApiPath($rawOpenApi) ?? false;
        } else {
            return ['file' => $file, 'source' => $source, 'expose' => $expose, 'middleware' => [], 'openapi' => false, 'error' => "config/http.php 'openapi' must be false or a literal GET path string."];
        }

        return ['file' => $file, 'source' => $source, 'expose' => $expose, 'middleware' => $config['middleware'] ?? [], 'openapi' => $openapi, 'error' => null];
    }

    /**
     * Mirrors `OperationsHttpPlugin::exposed()`: inspects operations declared by `config/plugins.php`
     * and `config/operations.php` so every admitted name resolves identically at boot.
     *
     * @return array{0: array<string, Operation>, 1: list<string>}
     */
    private function declaredOperations(string $root): array
    {
        $pluginsFile = $root . '/config/plugins.php';
        $declaredPlugins = is_file($pluginsFile) ? require $pluginsFile : [];
        if (!\is_array($declaredPlugins)) {
            $declaredPlugins = [];
        }

        /** @var list<class-string> $classes */
        $classes = array_values(array_filter($declaredPlugins, 'is_string'));

        $byName = [];
        foreach (Operations::declared($this->container, $classes, $root) as $operation) {
            $byName[$operation->name] = $operation;
        }

        return [$byName, $classes];
    }

    /**
     * Mirrors `OperationsHttpPlugin::assertGuarded()` so `http:expose` refuses unjudgable or
     * unprotected guarded operations before writing a single byte to `config/http.php`.
     */
    private function guardRefusal(Operation $operation): ?string
    {
        if ($operation->scopes === [] && $operation->permission === null && Consent::demanded($operation)) {
            return "Operation «{$operation->name}» demands consent but declares neither scopes nor permission, "
                . 'so no ' . OperationHttpPolicy::class . ' can judge it. Declare a scope on the operation before exposing it over HTTP.';
        }

        $hasPolicy = $this->container->has(OperationHttpPolicy::class)
            && $this->container->get(OperationHttpPolicy::class) instanceof OperationHttpPolicy;

        if (!$hasPolicy && ($operation->scopes !== [] || $operation->permission !== null || Consent::demanded($operation))) {
            return "Operation «{$operation->name}» requires identity or consent, but this house registers no "
                . OperationHttpPolicy::class . '. Register one (e.g. milpa/auth AuthOperationHttpPolicy) before exposing it over HTTP.';
        }

        return null;
    }

    /**
     * @param list<string>           $updated
     * @param non-empty-list<string> $targets
     * @param list<string>           $delta
     *
     * @return array<string, mixed>
     */
    private function persist(
        string $root,
        string $file,
        string $source,
        array $updated,
        array $targets,
        array $delta,
        bool $batch,
        bool $exposed,
        bool $openApiMounted,
        bool $preview,
    ): array {
        $addByHand = $batch ? implode(', ', $targets) : $targets[0];
        $rewritten = self::rewriteExposeList($source, $updated);
        if ($rewritten === null) {
            return [
                'ok' => false,
                'error' => 'The shape of config/http.php is not one http:expose recognises, so it was not edited blind.',
                'add_by_hand' => $addByHand,
            ];
        }

        $writeResult = $this->writeConfigFile($root, $file, $rewritten, recovery: !$exposed, addByHand: $addByHand, previewOf: $preview ? $source : null);
        if (!$writeResult['ok']) {
            return $writeResult;
        }
        $subject = $batch ? ['operations' => $targets] : ['operation' => $targets[0]];
        if ($preview) {
            return ['ok' => true, ...$subject, 'would_expose' => $updated, ...$writeResult['said']];
        }

        $hint = $exposed
            ? (!$openApiMounted && interface_exists(OpenApiSourceInterface::class)
                ? 'Active on the next boot/request — run `routes:list` or `openapi:export`, or publish GET /openapi.json with `http:openapi`.'
                : 'Active on the next boot/request — run `routes:list` or `openapi:export` to inspect the exposed HTTP surface.')
            : 'Removed from config/http.php — inactive on the next boot/request.';

        return [
            'ok' => true,
            ...$subject,
            ...($batch ? [($exposed ? 'added' : 'removed') => $delta] : []),
            'exposed' => $updated,
            'declared_in' => 'config/http.php',
            ...$writeResult['said'],
            'hint' => $hint,
        ];
    }

    /**
     * Writes the file only if a copy of the house boots with it. A witness that the host registered decides;
     * otherwise {@see HouseBootWitness} does. `$recovery` is for closing the HTTP surface: a house that is
     * already broken may still do that, but it may not open more of it.
     *
     * With `$previewOf`, the text the file holds now, the same witness is asked and nothing is written ({@see HttpConfigPreview}).
     *
     * @return array{ok: true, said: array<string, mixed>}|array{ok: false, error: string, add_by_hand?: string}
     */
    private function writeConfigFile(string $root, string $file, string $rewritten, bool $recovery, ?string $addByHand = null, ?string $previewOf = null): array
    {
        $written = false;
        $write = static function () use ($file, $rewritten, &$written): void {
            $written = file_put_contents($file, $rewritten) !== false;
            if ($written && \function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
        };

        $witness = $this->container->has(BootWitnessInterface::class)
            ? $this->container->get(BootWitnessInterface::class)
            : null;
        if (!$witness instanceof BootWitnessInterface) {
            $witness = new HouseBootWitness($root);
        }
        $boot = $previewOf === null
            ? $witness->writeIfItBoots([self::CONFIG_PATH => $rewritten], $write, $recovery)
            : HttpConfigPreview::ask($witness, [self::CONFIG_PATH => $rewritten], $recovery);
        if ($recovery) {
            // The witness compares the routes before and after. Here the change itself removes some,
            // so the difference says nothing about a secret.
            unset($boot['said']['mounted_less_without_their_secret']);
        }

        if ($boot['refused'] !== null) {
            return ['ok' => false, 'error' => $boot['refused']] + $boot['said'];
        }
        if ($previewOf !== null) {
            return ['ok' => true, 'said' => ['would_write' => [self::CONFIG_PATH => HttpConfigPreview::difference($previewOf, $rewritten)]] + $boot['said']
                + ['hint' => 'Nothing was written. The same call without `dry_run`, signed, writes it.']];
        }
        if (!$written) {
            $error = ['ok' => false, 'error' => 'Could not write config/http.php.'];
            if ($addByHand !== null) {
                $error['add_by_hand'] = $addByHand;
            }

            return $error;
        }

        return ['ok' => true, 'said' => $boot['said']];
    }

    /**
     * Lexes `config/http.php` and updates or inserts ONLY the top-level `'openapi' => <string|false>`
     * entry, preserving comments, docblocks, `'expose'`, and `'middleware'` byte-for-byte.
     * Returns null on any unrecognised or ambiguous file shape (fail-closed).
     */
    public static function rewriteOpenApiSetting(string $source, string|false $target): ?string
    {
        return HttpConfigRewriter::rewriteOpenApiSetting($source, $target);
    }

    /**
     * Lexes `config/http.php` and replaces ONLY the top-level `'expose' => [...]` array literal,
     * preserving comments, docblocks, and `'middleware' => [...]` byte-for-byte. Returns null on
     * any unrecognised or ambiguous file shape (fail-closed).
     *
     * @param list<string> $updated
     */
    public static function rewriteExposeList(string $source, array $updated): ?string
    {
        return HttpConfigRewriter::rewriteExposeList($source, $updated);
    }
}
