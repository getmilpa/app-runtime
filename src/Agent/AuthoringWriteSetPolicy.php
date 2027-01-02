<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityKey;
use Milpa\AppRuntime\Operations\HttpExposureOperations;
use Milpa\AppRuntime\Web\ComponentWordOperations;
use Milpa\AppRuntime\Web\ComponentWords;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\ThemeOperations;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Console\Http\OperationRefusedException;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Write-set confinement, trial export checks, and plugin building-permit enforcement
 * for {@see PluginAuthoringPolicy}.
 */
final class AuthoringWriteSetPolicy
{
    /** The scope `screen:declare` requires — the only authority that may promote the declared screens. */
    private const SCREEN_SCOPE = 'milpa:component:data-table:*';

    public function __construct(
        private readonly string $root,
    ) {
    }

    /**
     * Resolve the exact write set; null preserves the explicitly unrestricted local mode.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<string>|null
     */
    public function writePaths(ToolContext $context, string $name, array $arguments): ?array
    {
        if ($context->hasScope('*') && !($name === 'edit' && array_key_exists('source', $arguments))) {
            return null;
        }
        $plugin = $arguments['plugin'] ?? null;
        if ($name === 'test') {
            [$plugin] = $this->resolveScopedTestTarget($arguments, $context);
        }
        if ($name === 'edit' && isset($arguments['mode'])) {
            throw new OperationRefusedException('Scoped authoring currently requires a complete implementation in one call.');
        }
        // implement's parts live beside the scaffold inside this same write set. Each part still
        // runs in a confined trial and requires an authorized promotion; only finish publishes PHP
        // after the existing verifier accepts the assembled source (greenhouse decisions/0332).
        $plugin = $this->requirePlugin($context, $plugin);
        $requestedWorkspace = $arguments['workspace'] ?? null;
        if (\is_string($requestedWorkspace) && preg_match(TrialRouter::WORKSPACE_PATTERN, $requestedWorkspace) === 1) {
            $open = TrialWorkspace::open($this->root, $requestedWorkspace);
            $bound = $open === null ? null : TrialRouter::boundPlugin($open);
            if ($bound !== null && $bound !== $plugin) {
                throw new OperationRefusedException("Trial workspace «{$requestedWorkspace}» is bound to plugin «{$bound}» and cannot be reused for plugin «{$plugin}».");
            }
        }
        $paths = ['src/Plugins/' . $plugin, 'tests/Plugins/' . $plugin];
        foreach ($paths as $path) {
            CandidateTreeInspector::regularPath($this->root, $path);
        }

        return $paths;
    }

    /**
     * Resolve attributable plugin paths for an unrestricted complete inline `implement` call,
     * or null when the call cannot be bound cleanly to one canonical link-free plugin tree.
     *
     * @param array<string, mixed> $executionInput
     *
     * @return list<string>|null
     */
    public function inlineDiagnosticPaths(ToolContext $context, string $executionName, array $executionInput, TrialWorkspace $workspace): ?array
    {
        if (!$context->hasScope('*') || $executionName !== 'implement' || isset($executionInput['mode'])) {
            return null;
        }
        $plugin = $executionInput['plugin'] ?? null;
        if (!\is_string($plugin) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $plugin) !== 1) {
            return null;
        }
        $bound = TrialRouter::boundPlugin($workspace);
        if ($bound !== null && $bound !== $plugin) {
            return null;
        }
        try {
            $this->requirePlugin($context, $plugin);
            $paths = ['src/Plugins/' . $plugin, 'tests/Plugins/' . $plugin];
            foreach ($paths as $path) {
                CandidateTreeInspector::regularPath($this->root, $path);
                CandidateTreeInspector::regularPath($workspace->copy, $path);
            }

            return $paths;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolve the target plugin and confined `tests/Plugins/<Plugin>` path for a scoped `test` call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{0: string, 1: string}
     */
    public function resolveScopedTestTarget(array $arguments, ?ToolContext $context = null): array
    {
        $path = $arguments['path'] ?? null;
        if ($path !== null && $path !== '') {
            if (!\is_string($path) || !preg_match('~^tests/Plugins/([A-Za-z_][A-Za-z0-9_]*)(?:/|$)~D', $path, $match)) {
                throw new OperationRefusedException('Scoped test requires a path under tests/Plugins/<Plugin>.');
            }
            $explicitPlugin = $arguments['plugin'] ?? null;
            if (\is_string($explicitPlugin) && trim($explicitPlugin) !== '' && trim($explicitPlugin) !== $match[1]) {
                throw new OperationRefusedException('Scoped test path and plugin disagree.');
            }
            CandidateTreeInspector::regularPath($this->root, $path);

            return [$match[1], $path];
        }

        $plugin = null;
        $candidate = $arguments['plugin'] ?? null;
        if (\is_string($candidate) && trim($candidate) !== '') {
            $trimmed = trim($candidate);
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $trimmed) !== 1) {
                throw new OperationRefusedException('Scoped test requires a path under tests/Plugins/<Plugin>.');
            }
            $plugin = $trimmed;
        } elseif (\is_string($arguments['workspace'] ?? null) && preg_match(TrialRouter::WORKSPACE_PATTERN, $arguments['workspace']) === 1) {
            $open = TrialWorkspace::open($this->root, $arguments['workspace']);
            $plugin = $open === null ? null : TrialRouter::boundPlugin($open);
        } elseif ($context !== null && !$context->hasScope('*')
            && \is_string($arguments['filter'] ?? null) && trim($arguments['filter']) !== '') {
            $granted = $this->uniqueGrantedPlugin($context);
            if ($granted !== null && is_dir($this->root . '/tests/Plugins/' . $granted)) {
                $plugin = $granted;
            }
        }

        if ($plugin === null) {
            throw new OperationRefusedException('Scoped test requires a path under tests/Plugins/<Plugin>.');
        }

        $resolved = 'tests/Plugins/' . $plugin;
        CandidateTreeInspector::regularPath($this->root, $resolved);

        return [$plugin, $resolved];
    }

    /**
     * Inspect every path before a handler may write the first one.
     *
     * @param array<string, mixed> $arguments
     */
    public function checkExport(ToolContext $context, string $name, array $arguments): void
    {
        $id = $arguments['workspace'] ?? null;
        if (!\is_string($id) || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)) {
            throw new OperationRefusedException('A workspace must name one trial directory.');
        }
        $workspace = TrialWorkspace::open($this->root, $id);
        if ($name === 'sandbox_promote' && $workspace !== null) {
            $this->authorizePaths($context, array_keys($workspace->diff()), $workspace->copy);

            return;
        }
        // A repeated promotion and its inverse require the same write set (0586).
        // Both consult only a confined host receipt, never a link in the trial directory.
        $paths = TrialWorkspace::promotedPaths($this->root, $id);
        if ($paths === null) {
            throw new OperationRefusedException($name === 'sandbox_promote' ? "No trial '{$id}' to inspect." : 'No recorded promotion to undo.');
        }
        $this->authorizePaths($context, $paths, $this->root . '/var/trials/' . $id . '/pre');
    }

    /**
     * Reject the entire export when any source or destination is outside the current write set.
     *
     * @param list<string> $paths
     */
    public function authorizePaths(ToolContext $context, array $paths, string $source): void
    {
        $protected = null;
        foreach ($paths as $path) {
            CandidateTreeInspector::regularPath($this->root, $path);
            CandidateTreeInspector::regularPath($source, $path);
            if ($context->hasScope('*')) {
                continue;
            }
            $protected ??= self::protectedPaths();
            if (isset($protected[$path])) {
                [$scope, $label] = $protected[$path];
                if (!$context->hasScope($scope)) {
                    throw new MissingPermission($scope, "Missing required permission '{$scope}' for {$label}.");
                }

                continue;
            }
            if (!preg_match('~^(?:src|tests)/Plugins/([A-Za-z_][A-Za-z0-9_]*)/~D', $path, $match)) {
                throw new OperationRefusedException("Export '{$path}' is outside a plugin write set.");
            }
            $this->requirePlugin($context, $match[1]);
        }
    }

    /**
     * Single-file house paths outside plugin trees, resolved lazily so instantiating this policy at boot
     * does not autoload optional web and HTTP exposure classes on unrelated requests.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function protectedPaths(): array
    {
        return [
            'config/plugins.php' => ['plugins.config:write', 'plugin configuration'],
            'storage/plugins.json' => ['plugins:write', 'the plugin registry'],
            'milpa.lock' => ['plugins:write', 'the plugin lock'],
            ScreenStore::DEFAULT_PATH => [self::SCREEN_SCOPE, 'declared screens'],
            ComponentWords::PATH => [ComponentWordOperations::SCOPE, "the house's words"],
            ThemeStore::PATH => [ThemeOperations::SCOPE, "the house's visual theme"],
            ThemeStore::PREVIOUS_PATH => [ThemeOperations::SCOPE, "the house's visual theme"],
            HttpExposureOperations::CONFIG_PATH => [HttpExposureOperations::SCOPE, 'HTTP operation exposure'],
        ];
    }

    /**
     * Authorize discarding a trial workspace against the plugin bound in its host record.
     *
     * @param array<string, mixed> $arguments
     */
    public function checkDiscard(ToolContext $context, array $arguments): void
    {
        $record = json_decode((string) @file_get_contents($this->workspace($arguments)->baseDirectory() . '/authoring.json'), true);
        $this->requirePlugin($context, \is_array($record) ? ($record['plugin'] ?? null) : null);
    }

    /**
     * Open the trial workspace named in `$arguments`, failing closed when missing or invalid.
     *
     * @param array<string, mixed> $arguments
     */
    public function workspace(array $arguments): TrialWorkspace
    {
        $id = $arguments['workspace'] ?? null;
        if (!\is_string($id) || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)) {
            throw new OperationRefusedException('A workspace must name one trial directory.');
        }
        $workspace = TrialWorkspace::open($this->root, $id);
        if ($workspace === null) {
            throw new OperationRefusedException("No trial '{$id}' to inspect.");
        }

        return $workspace;
    }

    /** Require a canonical resource and the exact Permission-compatible scope for it. */
    public function requirePlugin(ToolContext $context, mixed $plugin): string
    {
        if (!\is_string($plugin) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $plugin)) {
            throw new OperationRefusedException('Scoped authoring requires one canonical plugin name.');
        }
        $permission = 'plugins.' . $plugin . ':write';
        // THE BUILDING PERMIT OF A SEAT IS WHAT THE LEDGER SAYS NOW (greenhouse decisions/0590, rule 10).
        $closed = $this->closedFor($context, $permission);
        if (!$context->hasScope($permission) || $closed !== null) {
            $message = "Missing required permission '{$permission}' for plugin '{$plugin}'.";
            if ($closed !== null) {
                $message .= \sprintf(
                    ' Its building permit was closed when «%s» was admitted — by %s, %s: a capability is in works or admitted, never both.'
                    . ' A person reopens the works by granting it again over the existing plugin; while it stands, no seat uses the verbs of «%1$s».',
                    $plugin,
                    $closed['closed_by'],
                    $closed['at'],
                );
            }
            $matching = [];
            foreach (array_filter($context->scopes, 'is_string') as $scope) {
                if (preg_match('/^plugins\.([A-Za-z_][A-Za-z0-9_]*):write$/D', $scope, $parts) !== 1) {
                    continue;
                }
                if ($parts[1] !== $plugin && strcasecmp($parts[1], $plugin) === 0) {
                    $matching[$scope] = true;
                }
            }
            if (\count($matching) === 1) {
                $scope = array_key_first($matching);
                $message .= " Plugin identifiers and grants are case-sensitive. The current grant is '{$scope}'."
                    . ' Verify the installed plugin identifier before requesting a different permission.';
            }
            if (!$this->pluginExists($plugin)) {
                $message .= " No plugin '{$plugin}' exists in this house yet. A new plugin takes exactly the name the task gives it.";
            }
            throw new MissingPermission($permission, $message, $plugin);
        }

        return $plugin;
    }

    /** Whether the house already has this plugin: its source directory, the one its write scope would open. */
    public function pluginExists(string $plugin): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $plugin) === 1 && is_dir($this->root . '/src/Plugins/' . $plugin);
    }

    /**
     * The sole plugin this caller holds a scoped write grant for, or `null` when zero or multiple
     * plugins are granted (fail-closed — never guess between two plugins).
     */
    private function uniqueGrantedPlugin(ToolContext $context): ?string
    {
        $plugins = [];
        foreach ($context->scopes as $scope) {
            if (preg_match('/^plugins\.([A-Za-z_][A-Za-z0-9_]*):write$/D', $scope, $match) === 1) {
                $plugins[$match[1]] = true;
            }
        }

        return \count($plugins) === 1 ? array_key_first($plugins) : null;
    }

    /**
     * The closure that took this permit from the caller's seat and that no grant has undone — or null.
     *
     * @return array{permit: string, capability: string, closed_by: string, at: string, admitted: array{seat: string, scope: string}}|null
     */
    private function closedFor(ToolContext $context, string $permission): ?array
    {
        $principal = $context->principal;
        if (!\is_string($principal) || !str_starts_with($principal, 'key:')) {
            return null;
        }
        $seat = substr($principal, 4);
        $ledger = new FileEnrollmentStore($this->root . '/storage/identity/enrollments.json');
        try {
            $scopes = IdentityKey::isFingerprint($seat) ? $ledger->scopesFor($seat) : null;
            if ($scopes === null || \in_array($permission, $scopes, true)) {
                return null;
            }
            $last = null;
            foreach ($ledger->closuresFor($seat) as $closure) {
                if ($closure['permit'] === $permission) {
                    $last = $closure;
                }
            }

            return $last;
        } catch (\Throwable) {
            return null; // a ledger that cannot be read closes nothing: the context's own word is still asked
        }
    }
}
