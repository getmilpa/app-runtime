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
     * Returns the two governed HTTP exposure operations (`http:expose`, `http:unexpose`).
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'http:expose',
                description: 'Expose one declared HTTP-capable operation in config/http.php so OperationsHttpPlugin serves it and openapi:export includes it. Refuses wildcards, unknown or non-HTTP operations, and guarded operations without an OperationHttpPolicy.',
                handler: fn (array $input): array => $this->expose($input),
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
                namedTarget: 'operation',
            ),
            new Operation(
                name: 'http:unexpose',
                description: 'Remove an operation from the expose list in config/http.php so it is no longer served over HTTP.',
                handler: fn (array $input): array => $this->unexpose($input),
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
                namedTarget: 'operation',
            ),
        ];
    }

    /** @return array<string, mixed> */
    private static function operationSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['operation'],
            'properties' => [
                'operation' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'Exact name of a declared HTTP-capable operation (e.g. "<domain>:<action>"). Wildcards ("*") are refused.',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function expose(array $input): array
    {
        $name = \is_string($input['operation'] ?? null) ? trim($input['operation']) : '';
        if ($name === '') {
            return ['ok' => false, 'error' => 'An operation name is required.'];
        }
        if ($name === '*') {
            return [
                'ok' => false,
                'error' => 'Wildcard "*" cannot be added through http:expose: name each operation explicitly or edit config/http.php by hand.',
            ];
        }

        $root = $this->resolveRoot();
        $loaded = $this->loadHttpConfig($root);
        if ($loaded['error'] !== null) {
            return ['ok' => false, 'error' => $loaded['error']];
        }

        $declared = $this->declaredOperations($root);
        $operation = $declared[$name] ?? null;
        if (!$operation instanceof Operation) {
            $httpCandidates = array_values(array_map(
                static fn (Operation $op): string => $op->name,
                array_filter($declared, static fn (Operation $op): bool => $op->supportsSurface('http')),
            ));
            sort($httpCandidates);

            return [
                'ok' => false,
                'error' => "Operation «{$name}» is not declared by this house's plugins or operations.",
                'available_http_operations' => $httpCandidates,
            ];
        }

        if (!$operation->supportsSurface('http')) {
            return [
                'ok' => false,
                'error' => "Operation «{$name}» does not declare the 'http' surface and cannot be exposed in config/http.php.",
            ];
        }

        $guardError = $this->guardRefusal($operation);
        if ($guardError !== null) {
            return ['ok' => false, 'error' => $guardError];
        }

        $current = $loaded['expose'];
        if (\in_array($name, $current, true)) {
            return [
                'ok' => true,
                'operation' => $name,
                'declared_in' => 'config/http.php',
                'already_exposed' => true,
                'exposed' => $current,
            ];
        }

        $updated = [...$current, $name];

        return $this->persist($root, $loaded['file'], $loaded['source'], $updated, $name, exposed: true);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function unexpose(array $input): array
    {
        $name = \is_string($input['operation'] ?? null) ? trim($input['operation']) : '';
        if ($name === '') {
            return ['ok' => false, 'error' => 'An operation name is required.'];
        }

        $root = $this->resolveRoot();
        $loaded = $this->loadHttpConfig($root);
        if ($loaded['error'] !== null) {
            return ['ok' => false, 'error' => $loaded['error']];
        }

        $current = $loaded['expose'];
        if (!\in_array($name, $current, true)) {
            return [
                'ok' => true,
                'operation' => $name,
                'declared_in' => 'config/http.php',
                'already_absent' => true,
                'exposed' => $current,
            ];
        }

        $updated = array_values(array_filter(
            $current,
            static fn (string $entry): bool => $entry !== $name,
        ));

        return $this->persist($root, $loaded['file'], $loaded['source'], $updated, $name, exposed: false);
    }

    private function resolveRoot(): string
    {
        return rtrim($this->root ?? AppRoot::of($this->container, self::class), '/');
    }

    /**
     * @return array{file: string, source: string, expose: list<string>, error: ?string}
     */
    private function loadHttpConfig(string $root): array
    {
        $file = $root . '/config/http.php';
        if (!is_file($file)) {
            return ['file' => $file, 'source' => '', 'expose' => [], 'error' => 'config/http.php does not exist in this house.'];
        }

        $source = file_get_contents($file);
        if ($source === false || trim($source) === '') {
            return ['file' => $file, 'source' => '', 'expose' => [], 'error' => 'Could not read config/http.php.'];
        }

        $config = require $file;
        if (!\is_array($config)) {
            return ['file' => $file, 'source' => $source, 'expose' => [], 'error' => 'config/http.php must return an array.'];
        }

        $expose = $config['expose'] ?? [];
        if (!\is_array($expose) || !array_is_list($expose) || array_filter($expose, 'is_string') !== $expose) {
            return ['file' => $file, 'source' => $source, 'expose' => [], 'error' => "config/http.php 'expose' must be a list of operation names."];
        }

        return ['file' => $file, 'source' => $source, 'expose' => $expose, 'error' => null];
    }

    /**
     * Mirrors `OperationsHttpPlugin::exposed()`: inspects operations declared by `config/plugins.php`
     * and `config/operations.php` so every admitted name resolves identically at boot.
     *
     * @return array<string, Operation>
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

        return $byName;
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
     * @param list<string> $updated
     *
     * @return array<string, mixed>
     */
    private function persist(
        string $root,
        string $file,
        string $source,
        array $updated,
        string $operation,
        bool $exposed,
    ): array {
        $rewritten = self::rewriteExposeList($source, $updated);
        if ($rewritten === null) {
            return [
                'ok' => false,
                'error' => 'The shape of config/http.php is not one http:expose recognises, so it was not edited blind.',
                'add_by_hand' => $operation,
            ];
        }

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
        $boot = $witness instanceof BootWitnessInterface
            ? $witness->writeIfItBoots([self::CONFIG_PATH => $rewritten], $write, recovery: false)
            : null;

        if ($boot === null) {
            $write();
            $boot = ['refused' => null, 'said' => []];
        }

        if ($boot['refused'] !== null) {
            return ['ok' => false, 'error' => $boot['refused'], ...$boot['said']];
        }
        if (!$written) {
            return ['ok' => false, 'error' => 'Could not write config/http.php.', 'add_by_hand' => $operation];
        }

        return [
            'ok' => true,
            'operation' => $operation,
            'exposed' => $updated,
            'declared_in' => 'config/http.php',
            ...$boot['said'],
            'hint' => $exposed
                ? 'Active on the next boot/request — run `routes:list` or `openapi:export` to inspect the exposed HTTP surface.'
                : 'Removed from config/http.php — inactive on the next boot/request.',
        ];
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
        $tokens = token_get_all($source);
        $count = \count($tokens);
        $offsets = [];
        $cursor = 0;
        for ($i = 0; $i < $count; ++$i) {
            $offsets[$i] = $cursor;
            $text = \is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            $cursor += \strlen($text);
        }

        $returnIndex = null;
        for ($i = 0; $i < $count; ++$i) {
            if (\is_array($tokens[$i]) && $tokens[$i][0] === \T_RETURN) {
                $returnIndex = $i;
                break;
            }
        }
        if ($returnIndex === null) {
            return null;
        }

        $rootOpen = self::nextSignificant($tokens, $returnIndex + 1);
        if ($rootOpen === null || $tokens[$rootOpen] !== '[') {
            return null;
        }

        $matches = [];
        $depth = 0;
        for ($i = $rootOpen; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if ($tok === '[' || $tok === '(') {
                ++$depth;
                continue;
            }
            if ($tok === ']' || $tok === ')') {
                --$depth;
                if ($depth === 0) {
                    break;
                }
                continue;
            }

            if ($depth !== 1 || !\is_array($tok) || $tok[0] !== \T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            $key = self::unquoteString($tok[1]);
            if ($key !== 'expose') {
                continue;
            }

            $arrow = self::nextSignificant($tokens, $i + 1);
            if ($arrow === null || !\is_array($tokens[$arrow]) || $tokens[$arrow][0] !== \T_DOUBLE_ARROW) {
                continue;
            }

            $listOpen = self::nextSignificant($tokens, $arrow + 1);
            if ($listOpen === null || $tokens[$listOpen] !== '[') {
                return null;
            }

            $listClose = self::matchingBracket($tokens, $listOpen);
            if ($listClose === null) {
                return null;
            }

            $matches[] = [$offsets[$listOpen], $offsets[$listClose] + 1];
        }

        if (\count($matches) !== 1) {
            return null;
        }

        [$start, $end] = $matches[0];
        $formatted = $updated === []
            ? '[]'
            : "[\n" . implode("\n", array_map(
                static fn (string $entry): string => '        ' . var_export($entry, true) . ',',
                $updated,
            )) . "\n    ]";

        return substr($source, 0, $start) . $formatted . substr($source, $end);
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private static function nextSignificant(array $tokens, int $from): ?int
    {
        $count = \count($tokens);
        for ($i = $from; $i < $count; ++$i) {
            if (\is_array($tokens[$i]) && \in_array($tokens[$i][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private static function matchingBracket(array $tokens, int $openIndex): ?int
    {
        $depth = 0;
        $count = \count($tokens);
        for ($i = $openIndex; $i < $count; ++$i) {
            if ($tokens[$i] === '[') {
                ++$depth;
            } elseif ($tokens[$i] === ']') {
                --$depth;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private static function unquoteString(string $literal): ?string
    {
        if (\strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        if (($quote !== "'" && $quote !== '"') || $literal[\strlen($literal) - 1] !== $quote) {
            return null;
        }

        return substr($literal, 1, -1);
    }
}
