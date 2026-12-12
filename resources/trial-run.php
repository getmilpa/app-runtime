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

/**
 * Run ONE operation in-process from the trial copy this file was placed in.
 *
 * ── WHY THIS DOES NOT ASK FOR CONSENT ───────────────────────────────────────────────────────────
 *
 * A trial runs an operation whose consent is the HOST's business: the host gate already decided the
 * call was confined and fit the trial ceiling (greenhouse decisions/0068). So this process must not
 * re-ask through the CLI's `--sign` gate — it resolves the declared operation through Application
 * and uses OperationRunner, including container-resolved instance handlers. Output is JSON so the host can
 * read what happened; the host, not this process, computes what changed on disk.
 *
 * The CLI spells `plugins:disable`; the atom is named `plugins.disable` (a `_` or `.` in the atom is
 * written `:` in the terminal). Application's lookup uses that terminal spelling, so atom names
 * are normalized before lookup.
 *
 * Usage (copied into the root of a trial copy):  php trial-run.php <operation> '<json input>'
 */
// Relative paths returned by generators belong to the copy, just like absolute app paths.
chdir(__DIR__);
require __DIR__ . '/vendor/autoload.php';

$op = $argv[1] ?? null;
$json = $argv[2] ?? '{}';
if (! \is_string($op) || $op === '') {
    fwrite(\STDERR, "usage: trial-run.php <operation> '<json input>'\n");
    exit(2);
}
$input = json_decode($json, true);
if (! \is_array($input)) {
    fwrite(\STDERR, "input is not a JSON object\n");
    exit(2);
}

$repairOps = ['make', 'implement', 'edit'];
$app = new Milpa\AppRuntime\Console\Application(__DIR__);
try {
    // The terminal's lookup is asked with the terminal's own name for the operation: a copy of that rule here once
    // drifted from it, and an admitted seat was told its verb did not exist (greenhouse evidence/1159).
    $operation = (new ReflectionMethod($app, 'find'))->invoke($app, Milpa\AppRuntime\Console\CommandName::of($op));
    if ($operation === null) {
        echo json_encode(['ok' => false, 'error' => "no operation «{$op}» in this app"], \JSON_UNESCAPED_UNICODE), "\n";
        exit(1);
    }
    $kernel = (new ReflectionMethod($app, 'kernel'))->invoke($app);
    $r = (new Milpa\Console\OperationRunner($kernel->container()))->run($operation, $input, 'trial');
} catch (Throwable $e) {
    // Repair-tool boot resilience (greenhouse evidence/1287): when an in-progress user plugin inside an open
    // composable trial fails to boot (e.g. DeclarationException or syntax error), still let built-in authoring
    // repair operations (`make`, `implement`, `edit`) run against the confined copy without booting user plugins.
    // Non-repair operations (`plugins.register`, `test`, domain verbs) keep failing closed on broken boots.
    if (! \in_array($op, $repairOps, true) || ! is_file(__DIR__ . '/config/operations.php')) {
        echo json_encode(['ok' => false, 'error' => \get_class($e) . ': ' . $e->getMessage()], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), "\n";
        exit(1);
    }
    try {
        /** @var array{container: Milpa\Interfaces\Di\DIContainerInterface, plugins: list<class-string>} $boot */
        $boot = require __DIR__ . '/config/boot.php';
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/config/app.php';
        $config = Milpa\AppRuntime\Config\MachineOverlay::sobre($config, __DIR__);
        $config = Milpa\AppRuntime\Config\SecretOverlay::sobre($config, __DIR__);
        $kernel = Milpa\Runtime\Kernel::boot([
            'root' => __DIR__,
            'plugins' => [],
            'config' => $config,
            'container' => $boot['container'],
            'toolRegistry' => new Milpa\ToolRuntime\ToolRegistry(new Psr\Log\NullLogger()),
        ]);
        $boot['container']->registerService(Milpa\Runtime\Kernel::class, $kernel);
        Milpa\AppRuntime\Agent\PluginAuthoringPolicy::install($kernel->container(), __DIR__);
        $target = Milpa\AppRuntime\Console\CommandName::of($op);
        $operation = null;
        /** @var list<class-string<Milpa\Command\CommandProvider>> $providers */
        $providers = require __DIR__ . '/config/operations.php';
        foreach ($providers as $provider) {
            if (! class_exists($provider)) {
                continue;
            }
            $ref = new ReflectionClass($provider);
            /** @var Milpa\Command\CommandProvider $instance */
            $instance = ($ref->getConstructor()?->getNumberOfParameters() ?? 0) > 0
                ? $ref->newInstance($kernel->container())
                : $ref->newInstance();
            foreach ($instance->operations() as $candidate) {
                if (Milpa\AppRuntime\Console\CommandName::of($candidate->name) === $target) {
                    $operation = $candidate;
                    break 2;
                }
            }
        }
        if ($operation === null) {
            echo json_encode(['ok' => false, 'error' => \get_class($e) . ': ' . $e->getMessage()], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), "\n";
            exit(1);
        }
        $r = (new Milpa\Console\OperationRunner($kernel->container()))->run($operation, $input, 'trial');
    } catch (Throwable $fallbackError) {
        echo json_encode(['ok' => false, 'error' => \get_class($fallbackError) . ': ' . $fallbackError->getMessage()], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), "\n";
        exit(1);
    }
}
if ($r === null) {
    echo json_encode(['ok' => false, 'error' => "no operation «{$op}» in this app"], \JSON_UNESCAPED_UNICODE), "\n";
    exit(1);
}
echo json_encode($r, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), "\n";

// SUCCESS IS «NO ERROR», NOT A LITERAL `ok: true`: operations answer in their own shape — the session
// ops say `ok`, the plugin ops answer `{name, enabled, safety}` with no `ok` at all (greenhouse
// evidence/0272). A runner that demanded `ok: true` would call a successful disable a failure.
$failed = (\array_key_exists('ok', $r) && $r['ok'] !== true) || \array_key_exists('error', $r);
exit($failed ? 1 : 0);
