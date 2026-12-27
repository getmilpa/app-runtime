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

namespace Milpa\AppRuntime\Web;

use Milpa\Live\Expressions\BoundedPredicate;
use Milpa\Live\Expressions\InvalidPredicateException;
use Milpa\Live\Formatting\FormatterId;
use Milpa\Live\Formatting\ValueFormatter;

/**
 * The words a HOUSE added to its visual language (greenhouse decisions/0465, 0651).
 *
 * Milpa brings a base vocabulary (`data-table`, `content`, `metric-card`, `stack`, `badge`, …).
 * A house whose domain thinks in higher-level terms can define named, typed, composable words
 * built from registered primitives AND other house words — with typed defaults/enums, closed
 * value formatters (`{"$bind": "input", "format": "currency"}`), and bounded `visibleWhen`
 * predicates — verified at define time by Tarjan SCC cycle detection and saturating expansion
 * budgets (anti-Billion-Laughs).
 *
 * ── THE RED LINE ────────────────────────────────────────────────────────────────────────────────
 *
 * A word can never carry raw markup. Any key called `html` or ending in `Html`, at any depth, is
 * refused — alongside unknown types, cycles, exponential expansion bombs, unknown formatters,
 * invalid predicates, stray/unused inputs, or names the framework already registers.
 *
 * ── WHERE IT LIVES ──────────────────────────────────────────────────────────────────────────────
 *
 * `config/components.json`, in the versioned tree: rehearsed in a trial and promoted with
 * `milpa:component:define`.
 *
 * @phpstan-type Word array{name: string, summary: string, inputs: array<string, array<string, mixed>>, composition: array<string, mixed>, version: int}
 */
final class ComponentWords
{
    /** Where a house keeps its words. */
    public const PATH = 'config/components.json';

    /** The input types a word may declare — the scalar values a composition can place in a prop. */
    public const INPUT_TYPES = ['string', 'integer', 'number', 'boolean'];

    private const NAME = '/\A[a-z][a-z0-9-]{0,40}\z/';

    private const INPUT = '/\A[a-z][a-zA-Z0-9_]{0,40}\z/';

    public function __construct(private readonly string $path, private readonly string $lockPath)
    {
    }

    /** The store of the house rooted at `$root`. */
    public static function forRoot(string $root): self
    {
        $root = rtrim($root, '/');

        return new self($root . '/' . self::PATH, $root . '/var/components.lock');
    }

    /**
     * Every word, by name.
     *
     * @return array<string, Word>
     */
    public function all(): array
    {
        if (! is_file($this->path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR);

        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * One word, or null when this house does not know it.
     *
     * @return Word|null
     */
    public function word(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * Add a word — or a new version of it — after checking every rule, cycle freedom, and
     * expansion budget; refused by name and path.
     *
     * @param array<string, mixed>                $input      name, summary, inputs, composition
     * @param list<string>                        $primitives the component types this house registers
     * @param array<string, array<string, mixed>> $schemas    each primitive's propsSchema, when known
     *
     * @return array<string, mixed>
     */
    public function define(array $input, array $primitives, array $schemas = [], ?ScreenStore $screens = null): array
    {
        $lock = $this->lock();
        try {
            $all = $this->all();
            try {
                ScreenTree::refuseAWholeSeenBySome($input);
                $word = self::validate($input, $primitives, $schemas, $all);
                ScreenTree::refuseWhatNothingReads($word['composition'], static fn (string $type): array => $schemas[$type] ?? $all[$type]['inputs'] ?? [], 'composition.');
                $candidateAll = $all;
                $candidateAll[$word['name']] = $word + ['version' => (int) ($all[$word['name']]['version'] ?? 0) + 1];
                $metrics = ComponentWordGraph::assertAcyclicAndBounded($candidateAll);
                if (isset($all[$word['name']])) {
                    $dependents = self::computeUsedBy($word['name'], $candidateAll, null)['words'];
                    foreach ($dependents as $parentName) {
                        if (!isset($candidateAll[$parentName])) {
                            continue;
                        }
                        try {
                            self::validate($candidateAll[$parentName], $primitives, $schemas, $candidateAll);
                        } catch (InvalidScreenTree $depError) {
                            throw new InvalidScreenTree(
                                'dependent.' . $parentName . '.' . $depError->path,
                                "redefining «{$word['name']}» breaks dependent word «{$parentName}»: " . $depError->getMessage(),
                            );
                        }
                    }
                }
            } catch (InvalidScreenTree $error) {
                return ['ok' => false, 'error' => 'invalid word', 'path' => $error->path, 'reason' => $error->getMessage()];
            }

            $word['version'] = (int) ($all[$word['name']]['version'] ?? 0) + 1;
            $all[$word['name']] = $word;
            ksort($all);
            $this->write($all);
            $usedBy = self::computeUsedBy($word['name'], $all, $screens);
        } finally {
            fclose($lock);
        }

        return [
            'ok' => true,
            'word' => $word['name'],
            'version' => $word['version'],
            'metrics' => $metrics[$word['name']] ?? ['depth' => 1, 'expandedNodes' => 1],
            'usedBy' => $usedBy,
            'use' => ['operation' => 'screen:declare', 'arguments' => ['name' => '<screen>', 'type' => $word['name'], 'props' => array_fill_keys(array_keys($word['inputs']), '<value>')]],
        ];
    }

    /**
     * Retire a word and report its blast radius (dependent words and screens).
     *
     * Screens already declared with it keep what they compiled to.
     *
     * @return array<string, mixed>
     */
    public function forget(string $name, ?ScreenStore $screens = null): array
    {
        $lock = $this->lock();
        try {
            $all = $this->all();
            if (! isset($all[$name])) {
                return ['ok' => false, 'error' => "this house has no word «{$name}»"];
            }
            $usedBy = self::computeUsedBy($name, $all, $screens);
            unset($all[$name]);
            $this->write($all);
        } finally {
            fclose($lock);
        }

        return ['ok' => true, 'forgotten' => $name, 'usedBy' => $usedBy];
    }

    /**
     * Reports every house word and declared screen that depends directly or transitively on `$name`.
     *
     * @return array{words: list<string>, screens: list<string>}
     */
    public function usedBy(string $name, ?ScreenStore $screens = null): array
    {
        return self::computeUsedBy($name, $this->all(), $screens);
    }

    /**
     * Compile a use of a word into a pure primitive screen tree: resolves typed inputs (applying
     * defaults and validating enums), applies formatted `$bind` values, evaluates `visibleWhen`
     * predicates, and recursively expands nested house words under a live {@see RenderBudget}.
     *
     * @param array<string, mixed> $props
     * @param list<string>         $scopes Principal scopes available to `hasScope` predicates.
     *
     * @return array{type: string, props: array<string, mixed>, word: array{name: string, version: int, inputs: array<string, mixed>}}
     */
    public function compile(string $name, array $props, array $scopes = []): array
    {
        $all = $this->all();
        $budget = new RenderBudget();

        return $this->compileFromGraph($name, $props, $all, $scopes, $budget, 1, 'props');
    }

    /**
     * What discovery shows for each word: its purpose, its inputs, the primitives it transitively
     * composes, direct nested words, and who provides it.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogue(): array
    {
        $all = $this->all();
        $rows = [];
        foreach ($all as $word) {
            $rows[] = [
                'name' => $word['name'],
                'contractVersion' => 'house-' . $word['version'],
                'providedBy' => 'house',
                'summary' => $word['summary'],
                'inputs' => $word['inputs'],
                'composes' => ComponentWordGraph::transitivePrimitives($word['name'], $all),
            ];
        }

        return $rows;
    }

    /**
     * Compile a use of a word as one part of a larger tree: with the words that tree may use, and out of its budget.
     *
     * @internal of {@see ScreenCompilation}, which is where a screen is compiled
     *
     * @param array<string, mixed>                                                                                                                              $props
     * @param array<string, array{name: string, summary: string, inputs: array<string, array<string, mixed>>, composition: array<string, mixed>, version: int}> $all
     * @param list<string>|null                                                                                                                                 $scopes null: every part that some reader could see
     *
     * @return array{type: string, props: array<string, mixed>, word: array{name: string, version: int, inputs: array<string, mixed>}}
     */
    public function compileFromGraph(
        string $name,
        array $props,
        array $all,
        ?array $scopes,
        RenderBudget $budget,
        int $depth,
        string $pathPrefix,
    ): array {
        $word = $all[$name] ?? throw new InvalidScreenTree('type', "this house has no word «{$name}»");
        $budget->enter($depth, $pathPrefix);
        self::refuseMarkup($word['composition'], $pathPrefix === '' ? 'composition' : $pathPrefix);

        $given = self::bindInputs($name, $word['inputs'], $props, $pathPrefix);
        $tree = self::substitute($word['composition'], $given);
        $expanded = $this->expandNode($tree, $all, $given, $scopes, $budget, $depth, $pathPrefix);

        return [
            'type' => (string) $expanded['type'],
            'props' => \is_array($expanded['props'] ?? null) ? $expanded['props'] : [],
            'word' => ['name' => $name, 'version' => (int) $word['version'], 'inputs' => $given],
        ];
    }

    /**
     * @param array<string, mixed>                                                                                                                              $node
     * @param array<string, array{name: string, summary: string, inputs: array<string, array<string, mixed>>, composition: array<string, mixed>, version: int}> $all
     * @param array<string, mixed>                                                                                                                              $given
     * @param list<string>|null                                                                                                                                 $scopes
     *
     * @return array<string, mixed>
     */
    private function expandNode(
        array $node,
        array $all,
        array $given,
        ?array $scopes,
        RenderBudget $budget,
        int $depth,
        string $path,
    ): array {
        unset($node['visibleWhen']);
        $type = (string) ($node['type'] ?? '');
        $props = \is_array($node['props'] ?? null) ? $node['props'] : [];

        if (isset($all[$type])) {
            $compiled = $this->compileFromGraph($type, $props, $all, $scopes, $budget, $depth + 1, $path);

            return ['type' => $compiled['type'], 'props' => $compiled['props']];
        }

        if (\is_array($props['children'] ?? null) && array_is_list($props['children'])) {
            $expandedChildren = [];
            foreach ($props['children'] as $index => $child) {
                if (!\is_array($child)) {
                    continue;
                }
                if (\is_array($child['visibleWhen'] ?? null)) {
                    try {
                        $visible = $scopes === null ? ScreenTree::someReaderSees($child['visibleWhen'], $given) : BoundedPredicate::evaluate($child['visibleWhen'], $given, $scopes);
                    } catch (InvalidPredicateException $error) {
                        throw new InvalidScreenTree($path . '.children.' . $index . '.visibleWhen', $error->getMessage());
                    }
                    if (!$visible) {
                        continue;
                    }
                }
                $budget->enter($depth + 1, $path . '.children.' . $index);
                $expandedChildren[] = $this->expandNode(
                    $child,
                    $all,
                    $given,
                    $scopes,
                    $budget,
                    $depth + 1,
                    $path . '.children.' . $index,
                );
            }
            $props['children'] = $expandedChildren;
        }

        $node['props'] = $props;

        return $node;
    }

    /**
     * @param array<string, array<string, mixed>> $inputSpecs
     * @param array<string, mixed>                $props
     *
     * @return array<string, mixed>
     */
    private static function bindInputs(string $wordName, array $inputSpecs, array $props, string $pathPrefix): array
    {
        $given = [];
        foreach ($inputSpecs as $input => $spec) {
            // An optional input nobody gave is kept as null, and it is still nobody's when the word is compiled again.
            if (($props[$input] ?? null) === null && (! \array_key_exists($input, $props) || ($spec['required'] ?? true) !== true)) {
                if (\array_key_exists('default', $spec)) {
                    $given[$input] = $spec['default'];
                    continue;
                }
                if (($spec['required'] ?? true) === true) {
                    throw new InvalidScreenTree($pathPrefix . '.' . $input, "«{$wordName}» needs «{$input}» ({$spec['type']})");
                }
                $given[$input] = null;
                continue;
            }
            if (! self::isOfType($props[$input], (string) $spec['type'])) {
                throw new InvalidScreenTree($pathPrefix . '.' . $input, "«{$input}» must be {$spec['type']}");
            }
            if (\is_array($spec['enum'] ?? null) && !self::inEnum($props[$input], $spec['enum'])) {
                throw new InvalidScreenTree(
                    $pathPrefix . '.' . $input,
                    "«{$input}» must be one of: " . implode(', ', array_map(static fn (mixed $v): string => (string) $v, $spec['enum'])),
                );
            }
            $given[$input] = $props[$input];
        }
        foreach (array_keys($props) as $extra) {
            if (! \array_key_exists((string) $extra, $inputSpecs)) {
                throw new InvalidScreenTree(
                    $pathPrefix . '.' . $extra,
                    "«{$wordName}» has no input «{$extra}»; its inputs are: " . implode(', ', array_keys($inputSpecs)),
                );
            }
        }

        return $given;
    }

    /**
     * @param array<string, mixed>                $input
     * @param list<string>                        $primitives
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, Word>                 $existingWords
     *
     * @return array{name: string, summary: string, inputs: array<string, array<string, mixed>>, composition: array<string, mixed>}
     */
    private static function validate(array $input, array $primitives, array $schemas = [], array $existingWords = []): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (! preg_match(self::NAME, $name)) {
            throw new InvalidScreenTree('name', 'a word is a-z, 0-9 and dashes, starting with a letter');
        }
        if (\in_array($name, $primitives, true)) {
            throw new InvalidScreenTree('name', "«{$name}» is already a component of this house; a word adds to the language, it does not replace it");
        }
        $summary = trim((string) ($input['summary'] ?? ''));
        if ($summary === '') {
            throw new InvalidScreenTree('summary', 'a word says what it is for — discovery shows this to every later session');
        }

        $inputs = $input['inputs'] ?? null;
        if (! \is_array($inputs) || $inputs === [] || array_is_list($inputs)) {
            throw new InvalidScreenTree('inputs', 'inputs is an object of named inputs: {name: {type, required?, default?, enum?, description?}}');
        }
        $clean = [];
        foreach ($inputs as $inputName => $spec) {
            $inputName = (string) $inputName;
            if (! preg_match(self::INPUT, $inputName)) {
                throw new InvalidScreenTree('inputs.' . $inputName, 'an input name is a letter followed by letters, digits or underscores');
            }
            if (! \is_array($spec) || ! \in_array($spec['type'] ?? null, self::INPUT_TYPES, true)) {
                throw new InvalidScreenTree('inputs.' . $inputName . '.type', 'an input type is one of: ' . implode(', ', self::INPUT_TYPES));
            }
            $type = (string) $spec['type'];
            $entry = [
                'type' => $type,
                'required' => \array_key_exists('required', $spec)
                    ? $spec['required'] !== false
                    : !\array_key_exists('default', $spec),
            ];
            if (\array_key_exists('enum', $spec)) {
                if (!\is_array($spec['enum']) || !array_is_list($spec['enum']) || $spec['enum'] === []) {
                    throw new InvalidScreenTree('inputs.' . $inputName . '.enum', 'enum must be a non-empty list of allowed values');
                }
                foreach ($spec['enum'] as $allowed) {
                    if (!self::isOfType($allowed, $type)) {
                        throw new InvalidScreenTree('inputs.' . $inputName . '.enum', "every enum item must match input type {$type}");
                    }
                }
                $entry['enum'] = $spec['enum'];
            }
            if (\array_key_exists('default', $spec)) {
                if (!self::isOfType($spec['default'], $type)) {
                    throw new InvalidScreenTree('inputs.' . $inputName . '.default', "default value must match input type {$type}");
                }
                if (isset($entry['enum']) && !self::inEnum($spec['default'], $entry['enum'])) {
                    throw new InvalidScreenTree('inputs.' . $inputName . '.default', 'default value must be included in enum');
                }
                $entry['default'] = $spec['default'];
            }
            if (\is_string($spec['description'] ?? null)) {
                $entry['description'] = $spec['description'];
            }
            $clean[$inputName] = $entry;
        }

        $composition = $input['composition'] ?? null;
        if (! \is_array($composition) || ! \is_string($composition['type'] ?? null)) {
            throw new InvalidScreenTree('composition', 'composition is a screen tree: {type, props}');
        }
        self::refuseMarkup($composition, 'composition');

        if (\array_key_exists('visibleWhen', $composition)) {
            throw new InvalidScreenTree('composition.visibleWhen', 'visibleWhen may only be declared on child nodes, never on the root of a word');
        }

        $knownWordNames = array_keys($existingWords);
        $allowedTypes = array_values(array_unique([...$primitives, ...$knownWordNames, $name]));
        foreach (self::types($composition) as $type) {
            if (! \in_array($type, $allowedTypes, true)) {
                throw new InvalidScreenTree('composition', "«{$type}» is not a component this house registers; a word composes only those: " . implode(', ', [...$primitives, ...$knownWordNames]));
            }
        }
        ScreenTree::validate($composition['type'], \is_array($composition['props'] ?? null) ? $composition['props'] : [], $allowedTypes, 'composition.');
        self::validateBindingsAndPredicates($composition, 'composition');
        // An input may fill the name of a source, so what is judged is the tree with its bindings resolved.
        RepeatExpander::refuseWhatIsNeverDone($composition['type'], self::substitute($composition, [])['props'] ?? [], array_values(array_diff([...$knownWordNames, $name], $primitives)), 'composition.');

        // Merge primitive schemas with existing word input schemas so nested word usages are also judged.
        $allSchemas = $schemas;
        foreach ($existingWords as $wordName => $existingWord) {
            $allSchemas[$wordName] ??= $existingWord['inputs'];
        }
        if ($allSchemas !== []) {
            ContractJudge::judge($composition, $allSchemas, ['rows', 'value'], 'composition.props');
        }

        $used = self::references($composition);
        foreach ($used as $reference => $path) {
            if (! \array_key_exists($reference, $clean)) {
                throw new InvalidScreenTree($path, "«\${$reference}» is not an input of this word");
            }
        }
        foreach (array_keys($clean) as $inputName) {
            if (! \array_key_exists($inputName, $used)) {
                throw new InvalidScreenTree('inputs.' . $inputName, "nothing in the composition reads «\${$inputName}»; an input the word ignores is a contract that lies");
            }
        }
        self::refuseWhatTheRootCannotReceive($composition, 'composition', $clean, $allSchemas);
        self::validateNestedWordCalls($composition, $clean, $existingWords, 'composition');

        return ['name' => $name, 'summary' => $summary, 'inputs' => $clean, 'composition' => $composition];
    }

    /**
     * Strictly validates every invocation of a nested house word inside `$node` against that word's
     * closed input schema (required inputs, unknown extra props, scalar types, and literal enum values)
     * so both initial definitions and Day-2 child-word redefinitions fail closed before write.
     *
     * @param array<array-key, mixed>             $node
     * @param array<string, array<string, mixed>> $parentInputs
     * @param array<string, Word>                 $knownWords
     */
    private static function validateNestedWordCalls(array $node, array $parentInputs, array $knownWords, string $path): void
    {
        $type = \is_string($node['type'] ?? null) ? $node['type'] : '';
        $props = \is_array($node['props'] ?? null) ? $node['props'] : [];

        if ($type !== '' && isset($knownWords[$type])) {
            $childInputs = $knownWords[$type]['inputs'];
            foreach ($childInputs as $inputName => $spec) {
                $required = ($spec['required'] ?? true) === true && !\array_key_exists('default', $spec);
                if ($required && !\array_key_exists($inputName, $props)) {
                    throw new InvalidScreenTree(
                        "{$path}.props.{$inputName}",
                        "«{$type}» needs required input «{$inputName}» ({$spec['type']})",
                    );
                }
            }

            foreach ($props as $propName => $value) {
                $propKey = (string) $propName;
                if (!\array_key_exists($propKey, $childInputs)) {
                    throw new InvalidScreenTree(
                        "{$path}.props.{$propKey}",
                        "«{$type}» has no input «{$propKey}»; its inputs are: " . implode(', ', array_keys($childInputs)),
                    );
                }

                $targetSpec = $childInputs[$propKey];
                $targetType = (string) $targetSpec['type'];

                if (\is_string($value) && preg_match('/\A\$([a-zA-Z0-9_]+)\z/', $value, $match) === 1) {
                    $ref = $match[1];
                    if (isset($parentInputs[$ref])) {
                        $sourceType = (string) $parentInputs[$ref]['type'];
                        if (!self::isCompatibleInputType($sourceType, $targetType)) {
                            throw new InvalidScreenTree(
                                "{$path}.props.{$propKey}",
                                "«\${$ref}» is {$sourceType}, but «{$type}» expects «{$propKey}» as {$targetType}",
                            );
                        }
                    }
                    continue;
                }

                if (\is_array($value) && \array_key_exists('$bind', $value) && \is_string($value['$bind'])) {
                    $formatted = \is_string($value['format'] ?? null);
                    $sourceType = $formatted
                        ? 'string'
                        : (isset($parentInputs[$value['$bind']]) ? (string) $parentInputs[$value['$bind']]['type'] : null);
                    if ($sourceType !== null && !self::isCompatibleInputType($sourceType, $targetType)) {
                        throw new InvalidScreenTree(
                            "{$path}.props.{$propKey}",
                            "bound «{$value['$bind']}» resolves to {$sourceType}, but «{$type}» expects «{$propKey}» as {$targetType}",
                        );
                    }
                    continue;
                }

                if (!self::isOfType($value, $targetType)) {
                    throw new InvalidScreenTree(
                        "{$path}.props.{$propKey}",
                        "«{$propKey}» on «{$type}» must be {$targetType}",
                    );
                }
                if (\is_array($targetSpec['enum'] ?? null) && !self::inEnum($value, $targetSpec['enum'])) {
                    throw new InvalidScreenTree(
                        "{$path}.props.{$propKey}",
                        "«{$propKey}» on «{$type}» must be one of: " . implode(', ', array_map(static fn (mixed $v): string => (string) $v, $targetSpec['enum'])),
                    );
                }
            }
        }

        foreach (\is_array($props['children'] ?? null) ? $props['children'] : [] as $index => $child) {
            if (\is_array($child)) {
                self::validateNestedWordCalls($child, $parentInputs, $knownWords, "{$path}.props.children.{$index}");
            }
        }
    }

    private static function isCompatibleInputType(string $sourceType, string $targetType): bool
    {
        if ($sourceType === $targetType) {
            return true;
        }

        return $sourceType === 'integer' && $targetType === 'number';
    }

    /**
     * Validates every structured `{"$bind": ..., "format"?: ..., "options"?: ...}` binding and
     * every child `visibleWhen` predicate inside a composition tree.
     *
     * @param array<array-key, mixed> $node
     */
    private static function validateBindingsAndPredicates(array $node, string $path): void
    {
        if (\array_key_exists('$bind', $node)) {
            $bindTarget = $node['$bind'];
            if (!\is_string($bindTarget) || !preg_match(self::INPUT, $bindTarget)) {
                throw new InvalidScreenTree($path . '.$bind', '$bind must name a declared input identifier');
            }
            $allowedKeys = ['$bind', 'format', 'options'];
            foreach (array_keys($node) as $k) {
                if (!\in_array((string) $k, $allowedKeys, true)) {
                    throw new InvalidScreenTree($path . '.' . $k, "unknown binding property «{$k}»; allowed: \$bind, format, options");
                }
            }
            if (\array_key_exists('format', $node)) {
                if (!\is_string($node['format']) || FormatterId::tryFrom($node['format']) === null) {
                    throw new InvalidScreenTree(
                        $path . '.format',
                        'unknown formatter; allowed formatters: ' . implode(', ', FormatterId::names()),
                    );
                }
            }
            if (\array_key_exists('options', $node) && (!\is_array($node['options']) || ($node['options'] !== [] && array_is_list($node['options'])))) {
                throw new InvalidScreenTree($path . '.options', 'formatter options must be an object');
            }

            return;
        }

        if (\array_key_exists('visibleWhen', $node)) {
            $pred = $node['visibleWhen'];
            if (!\is_array($pred) || array_is_list($pred)) {
                throw new InvalidScreenTree($path . '.visibleWhen', 'visibleWhen must be a bounded predicate object');
            }
            try {
                BoundedPredicate::validate($pred);
            } catch (InvalidPredicateException $error) {
                throw new InvalidScreenTree($path . '.visibleWhen', $error->getMessage());
            }
        }

        foreach ($node as $key => $value) {
            if ($key === 'visibleWhen') {
                continue;
            }
            if (\is_array($value)) {
                self::validateBindingsAndPredicates($value, $path . '.' . $key);
            }
        }
    }

    /**
     * @param array<array-key, mixed>             $node
     * @param array<string, array<string, mixed>> $inputs
     * @param array<string, array<string, mixed>> $schemas
     */
    private static function refuseWhatTheRootCannotReceive(array $node, string $path, array $inputs, array $schemas): void
    {
        $type = (string) ($node['type'] ?? '');
        $props = \is_array($node['props'] ?? null) ? $node['props'] : [];
        foreach ($props as $prop => $value) {
            $inputRef = null;
            if (\is_string($value) && preg_match('/\A\$([a-zA-Z0-9_]+)\z/', $value, $match)) {
                $inputRef = $match[1];
            } elseif (\is_array($value) && \is_string($value['$bind'] ?? null)) {
                $inputRef = $value['$bind'];
            }
            if ($inputRef === null || !isset($inputs[$inputRef])) {
                continue;
            }
            $declared = \is_string($schemas[$type][$prop]['type'] ?? null) ? $schemas[$type][$prop]['type'] : '';
            $kinds = array_values(array_diff(explode('|', $declared), ['null', '']));
            if ($kinds === [] || array_diff($kinds, ['array', 'object']) !== []) {
                continue;
            }
            $way = $prop === 'rows' && $path === 'composition'
                ? "a word's rows arrive where it is used: leave «rows» out of the word and bind it with source in screen:declare"
                : 'put that value in the composition itself';
            throw new InvalidScreenTree(
                "{$path}.props.{$prop}",
                "«\${$inputRef}» is a {$inputs[$inputRef]['type']}, but «{$type}» takes «{$prop}» as {$declared}: an input is one value and can never fill it; {$way}",
            );
        }
        foreach (\is_array($props['children'] ?? null) ? $props['children'] : [] as $index => $child) {
            if (\is_array($child)) {
                self::refuseWhatTheRootCannotReceive($child, "{$path}.props.children.{$index}", $inputs, $schemas);
            }
        }
    }

    /** @param array<array-key, mixed> $node */
    private static function refuseMarkup(array $node, string $path): void
    {
        foreach ($node as $key => $value) {
            $at = $path . '.' . $key;
            if (\is_string($key) && preg_match('/(^html\n?\z|Html\n?\z)/i', $key)) {
                throw new InvalidScreenTree($at, 'a word composes components; it never carries markup');
            }
            if (\is_array($value)) {
                self::refuseMarkup($value, $at);
            }
        }
    }

    /**
     * Every component type a tree names, the root and each descendant.
     *
     * @param array<string, mixed> $tree
     *
     * @return list<string>
     */
    private static function types(array $tree): array
    {
        $types = [(string) ($tree['type'] ?? '')];
        foreach (\is_array($tree['props']['children'] ?? null) ? $tree['props']['children'] : [] as $child) {
            if (\is_array($child)) {
                $types = [...$types, ...self::types($child)];
            }
        }

        return $types;
    }

    /**
     * The inputs a composition reads (via `"$input"`, `{"$bind": "input"}`, or `visibleWhen`
     * `{"var": "input"}` references), each with the first path that reads it.
     *
     * @param array<array-key, mixed> $node
     *
     * @return array<string, string>
     */
    private static function references(array $node, string $path = 'composition'): array
    {
        if (\array_key_exists('$bind', $node) && \is_string($node['$bind'])) {
            return [$node['$bind'] => $path];
        }

        $found = [];
        foreach ($node as $key => $value) {
            $at = $path . '.' . $key;
            if ($key === 'visibleWhen' && \is_array($value)) {
                $found += self::predicateVarReferences($value, $at);
                continue;
            }
            if (\is_string($value) && preg_match('/\A\$([a-zA-Z0-9_]+)\z/', $value, $match)) {
                $found[$match[1]] ??= $at;
            } elseif (\is_array($value)) {
                $found += self::references($value, $at);
            }
        }

        return $found;
    }

    /**
     * @param array<array-key, mixed> $expr
     *
     * @return array<string, string>
     */
    private static function predicateVarReferences(array $expr, string $path): array
    {
        if (\count($expr) === 1 && \array_key_exists('var', $expr) && \is_string($expr['var'])) {
            $root = explode('.', $expr['var'], 2)[0];

            return $root !== '' ? [$root => $path] : [];
        }

        $found = [];
        foreach ($expr as $key => $value) {
            if (\is_array($value)) {
                $found += self::predicateVarReferences($value, $path . '.' . $key);
            }
        }

        return $found;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, mixed>    $given
     *
     * @return array<array-key, mixed>
     */
    private static function substitute(array $node, array $given): array
    {
        foreach ($node as $key => $value) {
            if ($key === 'visibleWhen') {
                continue;
            }
            if (\is_string($value) && preg_match('/\A\$([a-zA-Z0-9_]+)\z/', $value, $match) && \array_key_exists($match[1], $given)) {
                $node[$key] = $given[$match[1]];
            } elseif (\is_array($value) && \array_key_exists('$bind', $value) && \is_string($value['$bind'])) {
                $raw = $given[$value['$bind']] ?? null;
                if (\is_string($value['format'] ?? null)) {
                    $options = \is_array($value['options'] ?? null) ? $value['options'] : [];
                    $node[$key] = ValueFormatter::format($raw, $value['format'], $options);
                } else {
                    $node[$key] = $raw;
                }
            } elseif (\is_array($value)) {
                $node[$key] = self::substitute($value, $given);
            }
        }

        return $node;
    }

    /**
     * @param array<string, array<string, mixed>> $all
     *
     * @return array{words: list<string>, screens: list<string>}
     */
    private static function computeUsedBy(string $name, array $all, ?ScreenStore $screens): array
    {
        $dependentWords = ComponentWordGraph::dependentsOf($name, $all);
        $affectedWords = array_fill_keys([$name, ...$dependentWords], true);
        $dependentScreens = [];

        if ($screens !== null) {
            foreach ($screens->names() as $screen) {
                if (array_intersect_key($affectedWords, array_flip(ScreenCompiler::wordsIn($screens->definition($screen) ?? []))) !== []) {
                    $dependentScreens[] = $screen;
                }
            }
            sort($dependentScreens);
        }

        return [
            'words' => $dependentWords,
            'screens' => $dependentScreens,
        ];
    }

    private static function isOfType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => \is_string($value),
            'integer' => \is_int($value),
            'number' => \is_int($value) || \is_float($value),
            'boolean' => \is_bool($value),
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $allowed
     */
    private static function inEnum(mixed $value, array $allowed): bool
    {
        foreach ($allowed as $candidate) {
            if ((\is_int($value) || \is_float($value)) && (\is_int($candidate) || \is_float($candidate))) {
                if ((float) $value === (float) $candidate) {
                    return true;
                }
                continue;
            }
            if ($value === $candidate) {
                return true;
            }
        }

        return false;
    }

    /** @return resource */
    private function lock()
    {
        if (! is_dir(\dirname($this->lockPath))) {
            mkdir(\dirname($this->lockPath), 0o755, true);
        }
        $lock = fopen($this->lockPath, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock the house words');
        }

        return $lock;
    }

    /** @param array<string, mixed> $words */
    private function write(array $words): void
    {
        @mkdir(\dirname($this->path), 0o755, true);
        $json = json_encode($words, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $temporary = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, $json) !== \strlen($json) || ! rename($temporary, $this->path)) {
            @unlink($temporary);
            throw new \RuntimeException('Cannot write the house words');
        }
    }
}
