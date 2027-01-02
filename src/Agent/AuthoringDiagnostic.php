<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\DevTools\Operations\ImplementationBody;
use Milpa\DevTools\Operations\EditPairs;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\StaticAnalysisFindings;
use Milpa\DevTools\Operations\SyntaxFinding;

/** Bind the landing judge to its proposal, whether preserved outside the target or rolled back. */
final readonly class AuthoringDiagnostic
{
    /** @param array<string, string>      $expected with the digest of the installed file as the one that was judged
     * @param string                                                                      $parsed   the digest a syntax refusal names instead
     * @param array<string, string>|null                                                  $behavior
     * @param array{parser: string, message: string, line: int, fingerprint: string}|null $syntax
     */
    private function __construct(private array $expected, private string $parsed, private ?array $behavior, private ?array $syntax)
    {
    }

    /** Observe the authorized subject before invoking the trial, never infer it from error prose.
     * @param array<string, mixed>       $arguments
     * @param array<string, string>|null $state
     * @param list<string>|null          $writePaths
     * @param bool                       $observeFinish allow consultation only, never grant progress or write authority
     */
    public static function prepare(string $tool, array $arguments, TrialWorkspace $workspace, ?array $state, ?array $writePaths, bool $observeFinish = false): ?self
    {
        return $tool !== 'implement' || ($writePaths === null && (!$observeFinish || ($arguments['mode'] ?? null) !== 'finish'))
            ? null : self::bind($arguments, $workspace, $state, $writePaths);
    }

    /**
     * Observe what a judge is about to say, whoever asked: a call of any authority, and an `edit` of the file as it stands.
     *
     * A finding is news for the progress guard because it binds to the bytes judged and to a tree that did not change,
     * and neither depends on who called (greenhouse evidence/1324). What this answers is never a source to edit from,
     * and grants nothing ({@see FileEffectObserver::FINDING_ONLY}); {@see prepare()} is what binds one.
     *
     * @param array<string, mixed>       $arguments
     * @param array<string, string>|null $state
     * @param list<string>|null          $writePaths null for a caller with no finite write set
     */
    public static function observe(string $tool, array $arguments, TrialWorkspace $workspace, ?array $state, ?array $writePaths): ?self
    {
        $proposal = match ($tool) {
            'implement' => $arguments,
            'edit' => self::edited($arguments, $workspace),
            default => null,
        };
        return $proposal === null ? null : self::bind($proposal, $workspace, $state, $writePaths);
    }

    /** The complete body an edit proposes: its pairs over the bytes the copy holds, by the installed editor's own rule.
     * Whether those bytes are the ones the trial started from is asked by {@see bind()}, of an edit as of a body.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>|null
     */
    private static function edited(array $arguments, TrialWorkspace $workspace): ?array
    {
        ['plugin' => $plugin, 'class' => $class, 'edits' => $edits] = $arguments + ['plugin' => null, 'class' => null, 'edits' => null];
        if (array_key_exists('source', $arguments) || !is_string($plugin) || !is_string($class) || !is_array($edits)
            || !class_exists(EditPairs::class) || !class_exists(ImplementHandler::class)) {
            return null;
        }
        $file = ImplementHandler::scaffold($workspace->copy, $plugin, trim($class));
        $bytes = $file === null || is_link($file) ? false : @file_get_contents($file);
        if ($bytes === false) {
            return null;
        }
        $proposed = EditPairs::apply($bytes, $edits)['content'] ?? null;
        return is_string($proposed) ? ['plugin' => $plugin, 'class' => $class, 'content' => $proposed] : null;
    }

    /** Take the hashes a receipt has to name from the copy itself, before the judge runs.
     * @param array<string, mixed>       $arguments
     * @param array<string, string>|null $state
     * @param list<string>|null          $writePaths
     */
    private static function bind(array $arguments, TrialWorkspace $workspace, ?array $state, ?array $writePaths): ?self
    {
        $plugin = $arguments['plugin'] ?? null;
        $class = $arguments['class'] ?? null;
        $mode = $arguments['mode'] ?? null;
        if ($state === null || !class_exists(ImplementationBody::class) || !is_string($plugin) || !is_string($class)
            || !in_array($mode, [null, 'finish'], true) || !class_exists(ImplementHandler::class)
            || ($writePaths !== null && !in_array('src/Plugins/' . $plugin, $writePaths, true))) {
            return null;
        }
        // The host advertises fully qualified selectors. Observe the exact
        // same scaffold as the producer, including tests and ambiguous names.
        $file = ImplementHandler::scaffold($workspace->copy, $plugin, trim($class));
        $subject = $file === null ? '' : substr($file, strlen($workspace->copy) + 1);
        $tests = 'tests/Plugins/' . $plugin;
        $judge = str_starts_with($subject, 'tests/');
        if (!isset($state[$subject]) || ($judge && $writePaths !== null && !in_array($tests, $writePaths, true))) {
            return null;
        }
        $name = basename($subject, '.php') . 'Test.php';
        $selectors = $judge ? [] : array_values(array_filter(
            array_keys($state),
            static fn (string $path): bool => str_starts_with($path, $tests . '/') && basename($path) === $name
        ));
        $content = $arguments['content'] ?? null;
        if ($mode === 'finish') {
            $part = $subject . '.milpa-part';
            if (($content !== null && $content !== '') || !isset($state[$part]) || is_link($workspace->copy . '/' . $part)) {
                return null;
            }
            $content = @file_get_contents($workspace->copy . '/' . $part);
            if (!is_string($content) || hash('sha256', $content) !== $state[$part]) {
                return null;
            }
        }
        if (!is_string($content) || $content === '') {
            return null;
        }
        try {
            CandidateTreeInspector::regularPath($workspace->copy, $subject);
            CandidateTreeInspector::regularPath($workspace->root, $subject);
        } catch (\RuntimeException) {
            return null;
        }
        if (!is_file($workspace->copy . '/' . $subject) || is_link($workspace->copy . '/' . $subject)
            || hash_file('sha256', $workspace->copy . '/' . $subject) !== $state[$subject]) {
            return null;
        }
        $behavior = null;
        if (count($selectors) === 1) {
            $selector = $selectors[0];
            if (is_file($workspace->copy . '/' . $selector) && !is_link($workspace->copy . '/' . $selector)
                && hash_file('sha256', $workspace->copy . '/' . $selector) === $state[$selector]) {
                $behavior = ['selector' => $selector, 'selector_sha256' => $state[$selector]];
            }
        }
        return new self([
            'subject' => $subject,
            'submitted_sha256' => hash('sha256', $content),
            'judged_sha256' => self::judgedSha256($content, $subject, null),
            'restored_sha256' => $state[$subject],
        ], self::judgedSha256($content, $subject, 'syntax'), $behavior, class_exists(SyntaxFinding::class)
            ? SyntaxFinding::inspect(ImplementationBody::normalize($content, $subject)) : null);
    }

    /**
     * The digest a judge of `$phase` names for this proposal: the parser reads the normalized body, and every later judge
     * the file the landing gate installed, which it closes with a newline after its last brace. One digest per phase: a
     * receipt that names the bytes of the other one is not about this judgment.
     */
    public static function judgedSha256(string $content, string $subject, mixed $phase): string
    {
        $body = ImplementationBody::normalize($content, $subject);
        $closed = $phase !== 'syntax' && !str_ends_with($body, "\n") && preg_match('/\}\s*\z/', $body) === 1;
        return hash('sha256', $closed ? $body . "\n" : $body);
    }

    /** Bind judged bytes, then credit information according to the judge's novelty contract.
     * Runtime errors report a failed scoped execution, not proof that the proposal caused it.
     *
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     * @param array<string, mixed>|null  $output
     *
     * @return list<string>
     */
    public function identities(?array $before, ?array $after, ?array $output, int $exit): array
    {
        $receipt = $output['diagnostic'] ?? null;
        if ($exit !== 1 || $before === null || $before === [] || $before !== $after
            || ($output['ok'] ?? null) !== false || !is_array($receipt)
            || ($receipt['schema'] ?? null) !== 'milpa.authoring-diagnostic/v1'
            || ($receipt['stable_subject'] ?? null) !== true) {
            return [];
        }
        $phase = $receipt['phase'] ?? null;
        $result = $receipt['result'] ?? null;
        // The staged body is bound as the proposal. Transport does not renew it.
        unset($before[$this->expected['subject'] . '.milpa-part']);
        ksort($before);
        if ($phase === 'syntax') {
            if (($receipt['candidate_installed'] ?? null) !== false
                || ($receipt['destination_preserved'] ?? null) !== true
                || array_key_exists('rolled_back', $receipt) || array_key_exists('restored_sha256', $receipt)
                || $this->syntax === null || !is_array($result) || count($result) !== count($this->syntax)
                || !self::agrees($result, $this->syntax)
                || !self::agrees($receipt + ['restored_sha256' => $receipt['preserved_sha256'] ?? null], ['judged_sha256' => $this->parsed] + $this->expected)) {
                return [];
            }
            return [hash('sha256', json_encode([
                'native-syntax-diagnostic/v1', $this->expected['subject'], $this->syntax['fingerprint'], $before,
            ], JSON_THROW_ON_ERROR))];
        }
        if (($receipt['rolled_back'] ?? null) !== true || !self::agrees($receipt, $this->expected)) {
            return [];
        }
        if ($phase === 'static-analysis') {
            return $this->staticIdentities($result, $before);
        }
        if ($phase === 'container') {
            return $this->constructionIdentities($result, $before);
        }
        if ($phase !== 'behavior' || $this->behavior === null || !self::agrees($receipt, $this->behavior)
            || !is_array($result) || !in_array($result['exit'] ?? null, [1, 2], true)) {
            return [];
        }
        foreach (['tests', 'assertions', 'failures', 'errors'] as $count) {
            if (!is_int($result[$count] ?? null) || $result[$count] < 0) {
                return [];
            }
        }
        if ($result['tests'] < 1 || $result['failures'] + $result['errors'] < 1
            || $result['failures'] + $result['errors'] > $result['tests']) {
            return [];
        }
        return [hash('sha256', json_encode([
            'native-authoring-diagnostic/v1', $this->expected['subject'], $this->expected['judged_sha256'],
            $this->behavior['selector'], $before,
        ], JSON_THROW_ON_ERROR))];
    }

    /** Replacing the required fields changes nothing only if all match exactly, regardless of key order.
     * @param array<array-key, mixed> $observed
     * @param array<string, mixed>    $expected
     */
    private static function agrees(array $observed, array $expected): bool
    {
        return array_replace($observed, $expected) === $observed;
    }

    /** What the container said when a route asked for the class: the same answer on the same tree is not news.
     * @param array<string, string> $before
     *
     * @return list<string>
     */
    private function constructionIdentities(mixed $result, array $before): array
    {
        if (!is_array($result) || !is_array($result['routes'] ?? null) || $result['routes'] === []
            || !array_is_list($result['routes']) || !is_string($result['error'] ?? null)
            || !is_array($result['unresolvable'] ?? null)) {
            return [];
        }
        return [hash('sha256', json_encode([
            'native-construction-diagnostic/v1', $this->expected['subject'], $result['routes'], $result['error'],
            $result['unresolvable'], $before,
        ], JSON_THROW_ON_ERROR))];
    }

    /** A different body is not new static information when its rule findings are unchanged.
     * @param array<string, string> $before
     *
     * @return list<string>
     */
    private function staticIdentities(mixed $result, array $before): array
    {
        if (!class_exists(StaticAnalysisFindings::class) || !is_array($result)
            || ($result['exit'] ?? null) !== 1 || !is_int($result['errors'] ?? null)
            || !is_array($result['findings'] ?? null) || $result['errors'] !== count($result['findings'])) {
            return [];
        }
        $fingerprint = StaticAnalysisFindings::fingerprint($result['findings']);
        if ($fingerprint === null || ($result['fingerprint'] ?? null) !== $fingerprint) {
            return [];
        }
        return [hash('sha256', json_encode([
            'native-static-analysis-diagnostic/v1', $this->expected['subject'], $fingerprint, $before,
        ], JSON_THROW_ON_ERROR))];
    }
}
