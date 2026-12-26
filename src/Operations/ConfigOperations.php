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

use Milpa\AppRuntime\Config\AgentKeys;
use Milpa\AppRuntime\Config\JudgeCeiling;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\CatalogueBorrower;
use Milpa\AppRuntime\Support\ChildProcess;
use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretDocument;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;

/**
 * Changing this app's agent configuration as a governed act, instead of by editing a PHP file.
 *
 * greenhouse evidence/0144 measured the shape of the problem: `config/app.php` documents four of the
 * seventeen keys the code reads, and two of them are not preferences at all — they are parameters of
 * the gate itself, one of which turns a PASS into a REFUSAL. So whoever edits by hand does not know
 * what they are touching, and the file does not tell them.
 *
 * TWO OPERATIONS AND NOT ONE, because decisions/0027 measured that they carry different ceilings:
 * reading is a read, and writing a criterion of the judge borrows the ceiling of the heaviest thing
 * that criterion can permit. Shipping them as one would have meant a single declared ceiling for two
 * different acts — the defect decisions/0018 named, a field answering how much when the question was
 * of what.
 */
final class ConfigOperations implements CommandProvider, CatalogueBorrower
{
    /**
     * The JSON Schema spelling of «any JSON value»: what `config:set` accepts before a key's own
     * declaration narrows it (greenhouse decisions/0525).
     */
    public const array ANY_JSON_VALUE = ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'];

    /**
     * NO CONSTRUCTOR, and that is the point rather than an omission.
     *
     * `config/operations.php` is a list of class-strings, and the dispatcher builds each provider by
     * handing it the container. A class with no constructor takes that call and ignores it, which is
     * exactly how `CapabilityOperations` and `FoundationOperations` are registrable. A class that
     * declares `__construct(?string $root)` does NOT: it raises a TypeError, and the failure is not a
     * bad ceiling — the whole catalogue stops building, so the app loses every command it has. That
     * is what this class cost the skeleton before it was measured there.
     *
     * The seams live in `para()` instead, where they are named at the call site.
     */
    private ?string $root = null;

    /** @var list<Operation> the catalogue whose ceiling `config:set` borrows */
    private array $operations = [];

    /**
     * The seams, for a caller that has a root and a catalogue to hand — tests, and whoever
     * eventually gives this operation the real one.
     *
     * The defaults are the safe end. With NO catalogue the borrowed ceiling folds over nothing,
     * which GOV-05 makes the maximum of every dimension, so an instance that was told nothing asks
     * for consent rather than skipping it. Failing upwards, again.
     *
     * @param list<Operation> $operations
     */
    public static function para(?string $root = null, array $operations = []): self
    {
        $proveedor = new self();
        $proveedor->root = $root;
        $proveedor->operations = $operations;

        return $proveedor;
    }

    /**
     * The same provider, now holding the catalogue whose ceiling `config:set` borrows.
     *
     * Built from `config/operations.php` this provider receives nothing, because it is built in
     * order to PRODUCE that catalogue. `Operations::withBorrowedCeilings()` asks again once the
     * catalogue is complete, and what it hands over excludes this provider's own operations.
     *
     * @param list<Operation> $catalogue
     */
    public function withCatalogue(array $catalogue): self
    {
        return self::para($this->root, $catalogue);
    }

    /**
     * What `config:set` does on its own, before borrowing anything.
     *
     * It writes one key into a file this app reads at boot: a persistent change to CONFIGURATION,
     * under the authority of whoever runs the app, and undone by writing the previous value back.
     */
    private static function loQueEscribeHace(): EffectProfile
    {
        return new EffectProfile(
            mutation: Mutation::Persistent,
            externality: Externality::None,
            reversibility: Reversibility::Compensatable,
            authority: Authority::WriteAsUser,
            subject: Subject::Configuration,
            rollbackContract: 'write the previous value back through the same operation',
        );
    }

    private function raiz(): string
    {
        return $this->root ?? Capabilities::raizDeLaApp();
    }

    /**
     * The two operations: read the configuration, and write one key through the governed path.
     *
     * Reading is free and writing is not. `config:set` carries a BORROWED ceiling — the heaviest
     * thing the criterion it edits can permit — because whoever edits the judge does not weigh less
     * than what the judge governs. That number is derived from the catalogue rather than written
     * here, so it moves when the catalogue moves instead of going stale in a constant.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return $this->build(self::loQueEscribeHace()->join(JudgeCeiling::prestado($this->operations)));
    }

    /**
     * The same two operations with `config:set` at what writing a key does ALONE — the seed the loan
     * is solved from (greenhouse decisions/0224). `config` is a read either way.
     *
     * @return list<Operation>
     */
    public function operationsAtTheFloor(): array
    {
        return $this->build(self::loQueEscribeHace());
    }

    /** @return list<Operation> */
    private function build(EffectProfile $ceilingOfSet): array
    {
        return [
            new Operation(
                name: 'config',
                description: 'The agent configuration this app runs on, and which keys two files declare at once',
                handler: fn (array $input): array => $this->show(),
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
                effects: EffectProfile::readOnly(),
            ),
            $this->providerDeclaration(),
            $this->configurationWrite($ceilingOfSet),
        ];
    }

    /**
     * The scope protects HTTP access. Confirmation separately requires consent for a credential
     * even when the configuration subject falls below S2 (decision 0267). A declaration only
     * writes locally. The privilege to spend it comes later, and recovery needs a new credential.
     */
    private function providerDeclaration(): Operation
    {
        return new Operation(
            name: 'provider:declare',
            description: 'Declare a provider credential where it can be read and never committed — the value is written, never echoed',
            handler: fn (#[\SensitiveParameter] array $input): array => $this->declareSecret($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'key' => ['type' => 'string', 'description' => 'Dotted path the code already reads — e.g. agent.apiKey'],
                    'value' => ['type' => 'string', 'description' => 'The credential. It is written and never returned, printed or logged'],
                    'file' => ['type' => 'string', 'description' => 'Instead of `value`: the absolute path of a file OUTSIDE this app whose first line is the credential — so it is in no command line, no shell history and nothing a signature covers'],
                    'forget' => ['type' => 'boolean', 'description' => 'Remove the declaration instead of writing one'],
                ],
                'required' => ['key'],
            ],
            mutating: true,
            scopes: ['provider:declare'],
            requiresConfirmation: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::ManualRecovery,
                authority: Authority::Privileged,
                escalatesOn: ['id'],
                subject: Subject::Configuration,
                rollbackContract: 'declare a new credential from the provider; the previous one cannot be read back',
            ),
            preconditions: Conditions::of([
                'key-is-a-path' => '`key` is a dotted path of the configuration, as the code reads it',
                'secrets-file-ignored-by-git' => 'in a git repository, the file it is written to is ignored: otherwise it answers the line to add',
                'one-credential-given' => '`value` or `file` gives the credential, and not both, unless `forget` takes it away',
            ]),
            postconditions: Conditions::of([
                'credential-never-repeated' => 'the answer names the key and never the credential',
            ]),
            observableEvidence: '`holds` lists the keys declared now, and no value',
        );
    }

    /**
     * The borrowed ceiling can only raise the local write floor (decision 0027). Keep the HTTP
     * scope even for a mild catalogue because a setting can redirect the agent (decision 0278).
     * AgentKeys validates each value after the input schema admits all JSON types (evidence 1059).
     */
    private function configurationWrite(EffectProfile $ceilingOfSet): Operation
    {
        return new Operation(
            name: 'config:set',
            description: 'Write one agent configuration key through the governed path, instead of editing config/app.php',
            handler: fn (array $input): array => $this->set($input),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'key' => ['type' => 'string', 'description' => 'Dotted path, as Config::get asks for it — e.g. agent.instructions'],
                    'value' => [
                        'type' => self::ANY_JSON_VALUE,
                        'description' => 'The value to write. Declared agent keys enforce the type shown by `php bin/coa config`.',
                    ],
                ],
                'required' => ['key', 'value'],
            ],
            mutating: true,
            scopes: ['config:write'],
            effects: $ceilingOfSet,
            preconditions: Conditions::of([
                'key-named' => '`key` says which one',
                'key-kept-in-this-file' => 'the key is not one that config/http.php owns',
                'value-fits-the-key' => 'the value is of the type this runtime declares for the key, when it declares it',
            ]),
            postconditions: Conditions::of([
                'value-written-alone' => 'the file holds the value, and every other key in it is as it was',
            ]),
            observableEvidence: '`written_to` names the file that holds the value; `config` reads it',
        );
    }

    /**
     * DECLARE A PROVIDER CREDENTIAL — written where the code reads, never where git looks.
     *
     * A Milpa app had nowhere to put one. Measured on `milpa/framework`: it ships no `.env`, loads
     * no `.env`, and does not ignore one; its two config homes are both committed. So this operation
     * could not exist until {@see SecretOverlay} did, and building it first would have made the house
     * say «declared» about a value that either went to git or that no request could read — both
     * refutation conditions of the pin's own rung (greenhouse decisions/0267).
     *
     * IT REFUSES BEFORE IT LEAKS. If the app's `.gitignore` does not ignore the secrets file, this
     * writes NOTHING and says which line is missing. A credential written into a repository that
     * would commit it is not a mistake to warn about after the fact: the value is already in the
     * working tree by then, and the honest moment to stop is before.
     *
     * AND IT NEVER ECHOES THE VALUE. The result names the path and says it was declared. An
     * operation that returned what it wrote would put a key in a terminal's scrollback, an event
     * ledger and whatever surface projected the result — which is the whole reason
     * {@see SecretOverlay} has no reader that can print one.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function declareSecret(#[\SensitiveParameter] array $input): array
    {
        $key = \is_string($input['key'] ?? null) ? trim($input['key']) : '';
        if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)*\z/', $key) !== 1) {
            return ['ok' => false, 'error' => '`key` must be a dotted configuration path, as Config::get asks for it — e.g. agent.apiKey'];
        }

        $root = $this->raiz();
        $missing = self::gitignoreMissing($root);
        if ($missing !== null) {
            // Refused, and it says the exact line rather than «configure your gitignore».
            return [
                'ok' => false,
                'error' => 'nothing was written: this app would commit its secrets file',
                'add_to_gitignore' => $missing,
            ];
        }

        $forget = ($input['forget'] ?? false) === true;
        $value = $input['value'] ?? null;
        // THE VALUE FROM A FILE (greenhouse decisions/0589): typed as `--value=…` a key is in the shell's history,
        // in the process table and in the arguments a signature covers. A file the caller names is none of those.
        if (!$forget && \is_string($input['file'] ?? null) && $input['file'] !== '') {
            if (\is_string($value) && $value !== '') {
                return ['ok' => false, 'error' => 'nothing was written: give one of `value` or `file`, not both'];
            }
            $value = self::firstLineOf($input['file'], $root);
            if (\is_array($value)) {
                return $value;
            }
        }
        if (!$forget && (!\is_string($value) || $value === '')) {
            return ['ok' => false, 'error' => '`value` (or `file`) is required unless `forget` is true — a credential declared empty is a credential nobody can use'];
        }
        // THE MARK IS NOT A CREDENTIAL. A question about a value the house already holds is redacted, and after the yes the
        // house plays the arguments of the question: it wrote its own mark over the credential.
        if (!$forget && str_contains((string) $value, SecretRedaction::REDACTED)) {
            return ['ok' => false, 'error' => 'nothing was written: the value carries «' . SecretRedaction::REDACTED . '», the mark this house leaves where it takes a secret out. What this house already holds stays as it was; to change it, a person gives the credential in a `file`'];
        }

        try {
            (new SecretDocument($root))->change($key, $forget ? null : (string) $value);
        } catch (\UnexpectedValueException $error) {
            return ['ok' => false, 'error' => 'Nothing was written. ' . $error->getMessage()];
        } catch (\JsonException) {
            return ['ok' => false, 'error' => 'Nothing was written. Check UTF-8 input and JSON limits for .milpa/secrets.json.'];
        } catch (\RuntimeException | \Random\RandomException) {
            return ['ok' => false, 'error' => 'Nothing was written. Check .milpa/secrets.json, directory permissions, locking and disk space.'];
        }

        return [
            'ok' => true,
            'key' => $key,
            'declared' => !$forget,
            'written_to' => ltrim(SecretOverlay::RUTA, '/'),
            'holds' => SecretOverlay::declared($root),
            'note' => $forget
                ? 'the declaration is gone; the provider still knows the credential, so revoke it there too'
                : 'the value was written and is not returned by anything — no surface of this framework can read it back',
        ];
    }

    /**
     * The credential a key file holds — its first line, trimmed — or the refusal that says why it gives none.
     *
     * The file must be one this house can read as a file and that lives OUTSIDE the app: inside, a repository would
     * commit it and every trial would copy it. A link is not followed: what it points at was not what was named.
     *
     * @return string|array{ok: false, error: string}
     */
    private static function firstLineOf(string $file, string $root): string|array
    {
        if (!str_starts_with($file, '/')) {
            return ['ok' => false, 'error' => 'nothing was written: `file` must be an absolute path'];
        }
        if (is_link($file) || !is_file($file) || !is_readable($file)) {
            return ['ok' => false, 'error' => 'nothing was written: `file` is not a file this house can read'];
        }
        $real = (string) realpath($file);
        $house = rtrim((string) (realpath($root) ?: $root), '/') . '/';
        if (str_starts_with($real, $house)) {
            return ['ok' => false, 'error' => 'nothing was written: that file is inside this app — keep a key in a file outside the tree a repository commits and a trial copies'];
        }
        $line = trim(explode("\n", (string) file_get_contents($real), 2)[0]);

        return $line !== '' ? $line : ['ok' => false, 'error' => 'nothing was written: that file holds no value on its first line'];
    }

    /**
     * The `.gitignore` line this app is missing, or `null` when the secrets file is already ignored.
     *
     * Asked of `git` itself rather than by reading the file, because `.gitignore` composes — a global
     * one, a parent directory's, `info/exclude` — and a reader that only parsed the local file would
     * refuse an app that was already safe. Without git available the answer is «missing», which
     * refuses: an app whose ignore rules cannot be verified is not an app to write a key into.
     */
    private static function gitignoreMissing(string $root): ?string
    {
        if (!file_exists($root . '/.git')) {
            // Not a repository: nothing would commit it, so nothing is missing.
            return null;
        }
        // Through ChildProcess, never `2>/dev/null`: inside a rehearsal's trial the redirect fails, git never runs,
        // and an ignored overlay read as «missing» (greenhouse evidence/1060).
        [$status] = ChildProcess::lines(['git', '-C', $root, 'check-ignore', '-q', ltrim(SecretOverlay::RUTA, '/')]);

        return $status === 0 ? null : SecretOverlay::IGNORE_LINE;
    }

    /** @return array<string, mixed> */
    private function show(): array
    {
        $root = $this->raiz();

        try {
            $paths = SecretOverlay::declared($root);
        } catch (\UnexpectedValueException $error) {
            // The public ledger switch remains observable during recovery. Never claim that
            // an unreadable overlay has no credentials.
            return ['ok' => false, ...MachineOverlay::agent($root), 'error' => $error->getMessage()];
        }

        return [
            'ok' => true,
            ...MachineOverlay::agent($root),
            'holds_secrets' => $paths,

            // WHICH KEYS EXIST, because an agent that cannot see the knobs is being asked to know
            // the architecture — the same thing scaffolding exists to remove. greenhouse
            // evidence/0155: the code reads seventeen, the template documents four, and a newborn
            // ships two, none of them the agent's.
            'keys' => AgentKeys::todas(),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function set(array $input): array
    {
        $llave = (string) ($input['key'] ?? '');
        if ($llave === '') {
            return ['ok' => false, 'error' => 'a key is required — the dotted path Config::get asks for'];
        }
        if ($llave === 'http.expose' || $llave === 'http.middleware' || $llave === 'http.openapi') {
            return [
                'ok' => false,
                'error' => "Configuration key '{$llave}' is owned by config/http.php, not .milpa/agent.json (greenhouse evidence/1321).",
                'hint' => match ($llave) {
                    'http.expose' => 'Use `http:expose` (or `http:unexpose`) to expose or remove operations in config/http.php.',
                    'http.openapi' => 'Use `http:openapi` to mount or unmount the OpenAPI HTTP endpoint in config/http.php.',
                    default => 'Declare global PSR-15 middleware directly in config/http.php.',
                },
            ];
        }

        try {
            // AgentKeys is the type authority for both the catalogue and this write. A second map
            // here would let the displayed contract and the persisted value drift independently.
            $value = AgentKeys::coerceDeclaredValue($llave, $input['value'] ?? null);
        } catch (\InvalidArgumentException $error) {
            return ['ok' => false, 'error' => $error->getMessage()];
        }

        $archivo = $this->raiz() . MachineOverlay::RUTA;
        $decoded = is_file($archivo) ? json_decode((string) file_get_contents($archivo)) : null;
        $actual = $decoded instanceof \stdClass ? $decoded : new \stdClass();

        // Decode the document as objects so an untouched `{}` cannot silently become `[]` when a
        // sibling is written. The dotted path changes only its leaf.
        $parts = explode('.', $llave);
        $leaf = (string) array_pop($parts);
        $cursor = $actual;
        foreach ($parts as $part) {
            if (!isset($cursor->{$part}) || !$cursor->{$part} instanceof \stdClass) {
                $cursor->{$part} = new \stdClass();
            }
            $cursor = $cursor->{$part};
        }
        $cursor->{$leaf} = $value;

        try {
            $encoded = json_encode(
                $actual,
                \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
            );
        } catch (\JsonException $error) {
            return [
                'ok' => false,
                'error' => "Configuration key '{$llave}' cannot be written as JSON: {$error->getMessage()}",
            ];
        }

        @mkdir(\dirname($archivo), 0o777, true);
        file_put_contents($archivo, $encoded . "\n");

        $respuesta = [
            'ok' => true,
            'key' => $llave,
            // RELATIVA A LA RAÍZ DE LA APP, y sin la diagonal de adelante.
            //
            // `MachineOverlay::RUTA` es un fragmento que se concatena a la raíz, y anunciarlo tal cual
            // dice `/.milpa/agent.json` — que se lee como absoluta y manda a buscar a la raíz del
            // SISTEMA. Medido en una sesión de chat real: la escritura estuvo bien y la frase mal, que
            // es la peor forma de estar mal porque parece ayuda y cuesta una búsqueda
            // (greenhouse evidence/0199).
            'written_to' => ltrim(MachineOverlay::RUTA, '/'),
            'governs_the_judge' => JudgeCeiling::esCriterioDelJuez($llave),
            'hint' => 'run `php bin/coa config` to see it, and `php bin/coa doctor` if config/app.php declares it too',
        ];

        // AN UNKNOWN KEY IS REPORTED AND STILL WRITTEN, and that is a decision rather than an
        // omission (greenhouse evidence/0155). This runtime speaks only for its own keys: a plugin
        // declares its own and this list cannot know them, so refusing would break a legitimate app
        // in order to punish a typo — and the write is already governed by consent, so what is
        // missing here is not another lock but the caller knowing what exists.
        if (! AgentKeys::conocida($llave)) {
            $respuesta['unknown_key'] = true;
            $respuesta['hint'] = 'this runtime does not declare that key — it was written anyway, '
                . 'since a plugin may. Run `php bin/coa config` for the ones it does declare.';
        }

        return $respuesta;
    }
}
