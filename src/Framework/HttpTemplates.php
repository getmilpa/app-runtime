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

namespace Milpa\AppRuntime\Framework;

use Composer\Autoload\ClassLoader;
use Milpa\AppRuntime\Support\CapabilityComposerManifest;
use Psr\Http\Server\MiddlewareInterface;

/**
 * The files of the HTTP template a house owns that no longer go with what Composer installs.
 *
 * Composer moves packages. The skeleton's files belong to the house and stay as they were born, so an update can leave
 * two that do not go together (greenhouse decisions/0663, 0672):
 *
 *   · THE ENTRY. Every release up to 0.59.3 built its request with Nyholm's creator alone, which leaves two `Host`
 *     values on it. milpa/http answers 404 to that from 0.7 on. Measured on a 0.58.1 house: `GET /` went from 200 to
 *     404 with `coa update`, which said the house boots, and it does.
 *   · THE PLUGIN THAT SERVES THE OPERATIONS. Before 0.64.0 it asks for the whole catalogue on each request, although
 *     {@see \Milpa\AppRuntime\Support\Operations::declaredForNames()} builds only what the app declared.
 *
 * Only an update that would break an entry THAT ANSWERS is refused, and only over the exact line the template carried.
 * What a house wrote in its place may answer well, so that is a question for whoever reads the warning.
 *
 * The order of the way forward was measured, and no other order works: the template of 0.60.0 needs a newer runtime
 * than the house was born with (503 without it), and the one of 0.64 needs milpa/http 0.8 (a fatal without it).
 *
 * The first step names the whole family and holds one package back, because a list of names is right for one house and
 * wrong for the next. On 0.58.1 `milpa/app-runtime` alone stops at 0.242.2. With milpa/tool-runtime and milpa/console it
 * arrives, unless the house also has milpa/agent or milpa/admin, and on 0.55.3 those three move nothing.
 *
 * What these files cost is asked in two voices that must not be mixed. {@see serviceIssues()} is what leaves the house
 * without service, and CI can stop on it. {@see adoption()} is what the house has and does not use, and it stops nothing.
 *
 * @phpstan-type ServiceIssue array{code: string, severity: 'unavailable', file: string, message: string, action: string}
 * @phpstan-type Adoption     array{capability: string, available: bool, adopted: ?bool, wildcard: bool, file: string, status: 'adopted'|'available_not_adopted'|'forced_wildcard'|'custom'|'unavailable', message: string, action: ?string}
 */
final class HttpTemplates
{
    /** The front controllers a house serves with. */
    public const array ENTRIES = ['public/index.php', 'public/worker.php'];

    /** The plugin that serves over HTTP the operations a house exposes. */
    public const string OPERATIONS_PLUGIN = 'src/Plugins/OperationsHttpPlugin/OperationsHttpPlugin.php';

    /** What a house decides of its HTTP surface: the operations it exposes and the middleware every request goes through. */
    private const string CONFIG = 'config/http.php';

    /** The factory the entries use from 0.60.0 on, which up to 0.63 stands on its own. */
    private const string FACTORY = 'src/Http/IncomingRequestFactory.php';

    /** The class of milpa/http that factory uses from 0.64 on, and that the package ships from 0.8 on. */
    private const string SERVER_FACTORY = 'Milpa\Http\Server\IncomingRequestFactory';

    /** The release whose entry works both before and after milpa/http 0.7. */
    private const string BRIDGE = '0.60.0';

    /** The newest runtime this house can have with the milpa/http its entry still answers with. */
    private const string RUNTIME_FIRST = "`php bin/coa update 'milpa/*' 'milpa/http:<0.7'`";

    /** The class of the runtime the entries call, and its file in a house. */
    private const string KERNEL = 'Milpa\AppRuntime\Support\AppKernel';
    private const string KERNEL_FILE = 'vendor/milpa/app-runtime/src/Support/AppKernel.php';

    /**
     * What to know before the next update, one sentence per cause: the file, what is at stake and how it is taken back.
     *
     * An entry is named only while the installed milpa/http still accepts it. From then on `coa doctor` of
     * milpa/devtools names it, and two voices would give two orders.
     *
     * @return list<string>
     */
    public static function warnings(string $root): array
    {
        $said = [];
        $http = self::http($root);
        if ($http !== null && !self::refusesTwoHosts($http)) {
            $broken = $own = [];
            foreach (self::ENTRIES as $entry) {
                $code = self::code($root . '/' . $entry);
                if (self::isTheOldTemplate($code)) {
                    $broken[self::standing($root, $entry)][] = $entry;
                } elseif (self::names($code, 'ServerRequestCreator') && !self::names($code, 'IncomingRequestFactory')) {
                    $own[] = $entry;
                }
            }
            foreach ($broken as $standing => $entries) {
                $said[] = self::entryWarning($entries, $standing, $http);
            }
            if ($own !== []) {
                $said[] = implode(' and ', $own) . ' builds its request with ServerRequestCreator in a way of its own, and milpa/http '
                    . 'refuses a request with two Host values from 0.7 on. Before `php bin/coa update`, check that a request reaches the '
                    . 'router with one Host; `App\Http\IncomingRequestFactory::creator($psr17)` gives it that (greenhouse decisions/0663)';
            }
        }

        if (self::selects($root) === false) {
            [$message, $action] = self::unselective($root);
            $said[] = $message . '. ' . $action;
        }

        return $said;
    }

    /**
     * Stop a change that would leave a house that answers without answering, asked from inside the copy it is tried on.
     *
     * `coa update` boots the house as Composer would leave it, and that copy already carries THIS runtime. So the
     * refusal also reaches a house whose own runtime is older than this rule. Anywhere else this costs one comparison.
     * A house that is already broken is refused nothing: it needs to install, repair and apply to get out of it.
     *
     * @throws \RuntimeException with the order that works, short enough for the 300 characters a boot reason keeps
     */
    public static function refuseWhatStopsAnswering(string $root): void
    {
        if (preg_match('~\A(.+)/var/boot-candidates/[0-9a-f]+/?\z~', $root, $house) !== 1) {
            return;
        }
        $why = self::mismatch($root);
        if ($why !== null && self::mismatch($house[1]) === null) {
            throw new \RuntimeException($why);
        }
    }

    /**
     * What leaves the house at `$root` without service although its kernel boots, one row for each file to mend.
     *
     * An entry that does not go with the milpa/http installed, or a list of middleware the front controller refuses.
     * The boot of a console runs neither, so it says yes to both. Only what is certain is said: an entry a house
     * adapted may well answer, and a class nobody found may be in a tree whose autoloader is not the one of this process.
     *
     * @return list<ServiceIssue>
     */
    public static function serviceIssues(string $root): array
    {
        $issues = [];
        foreach (self::ENTRIES as $entry) {
            $broken = self::broken($root, $entry);
            if ($broken !== null) {
                $issues[] = ['code' => 'http_entry_mismatch', 'severity' => 'unavailable', 'file' => $entry, 'message' => $broken['message'], 'action' => $broken['action']];
            }
        }
        $refused = self::refusedMiddleware($root);
        if ($refused !== null) {
            $issues[] = [
                'code' => 'http_middleware_invalid',
                'severity' => 'unavailable',
                'file' => self::CONFIG,
                'message' => self::CONFIG . " {$refused}: every request fails",
                'action' => "Write in 'middleware' of " . self::CONFIG . ' a list of ' . MiddlewareInterface::class . ' instances or of names of classes that implement it, or delete the key',
            ];
        }

        return $issues;
    }

    /**
     * Why a worker started on the house at `$root` would not serve, or null: what `public/worker.php` runs, and nothing
     * of `public/index.php`, which no worker runs (greenhouse decisions/0675).
     *
     * Ask it in a process of its own ({@see \Milpa\AppRuntime\Support\BootProbe::whyNotAsWorker()}): one that already
     * loaded a class still finds it after its file is gone.
     */
    public static function workerIssue(string $root): ?string
    {
        foreach (self::serviceIssues($root) as $issue) {
            if ($issue['code'] === 'http_middleware_invalid' || $issue['file'] === 'public/worker.php') {
                return $issue['message'];
            }
        }

        return null;
    }

    /**
     * What the house at `$root` has and whether it uses it. Nothing here is a failure.
     *
     * One row, `selective_http_operations`: since runtime 0.251 a surface can build only the operations it serves
     * ({@see \Milpa\AppRuntime\Support\Operations::declaredForNames()}). To have it is to have the runtime; to use it is
     * the plugin of the house asking for it, and it changes nothing while the house exposes `*`, which asks for all.
     *
     * @return list<Adoption>
     */
    public static function adoption(string $root): array
    {
        // The tree judged may hold another runtime than the one judging. With none installed there, this one runs it.
        $runtime = is_dir($root . '/vendor/milpa/app-runtime') ? $root . '/vendor/milpa/app-runtime' : \dirname(__DIR__, 2);
        $available = str_contains(self::code($runtime . '/src/Support/Operations.php'), ' function declaredForNames (');
        $adopted = self::selects($root);
        $config = self::config($root);
        $exposed = \is_array($config) ? $config['expose'] ?? null : null;
        $wildcard = \is_array($exposed) && \in_array('*', $exposed, true);
        $everything = self::CONFIG . " exposes '*', which builds the whole catalogue on each request";

        [$status, $file, $message, $action] = match (true) {
            !$available => ['unavailable', self::OPERATIONS_PLUGIN, 'the installed milpa/app-runtime cannot build only the operations a surface serves', 'Take one that can: `php bin/coa update`'],
            $adopted === null => ['custom', self::OPERATIONS_PLUGIN, (is_file($root . '/' . self::OPERATIONS_PLUGIN)
                ? self::OPERATIONS_PLUGIN . ' asks for its operations in a way of its own'
                : 'this house has no ' . self::OPERATIONS_PLUGIN) . ($wildcard ? ', and ' . $everything : ''), null],
            $wildcard => ['forced_wildcard', self::CONFIG, $everything, "If this house does not serve all of them, name in 'expose' the ones it does"],
            $adopted => ['adopted', self::OPERATIONS_PLUGIN, self::OPERATIONS_PLUGIN . ' builds only the operations this app declares, when they answer what ' . self::CONFIG . ' exposes', null],
            default => ['available_not_adopted', self::OPERATIONS_PLUGIN, ...self::unselective($root)],
        };

        return [['capability' => 'selective_http_operations', 'available' => $available, 'adopted' => $adopted, 'wildcard' => $wildcard, 'file' => $file, 'status' => $status, 'message' => $message, 'action' => $action]];
    }

    /** Whether the plugin that serves the operations asks only for the ones it needs; null when it is not there or asks in a way of its own. */
    private static function selects(string $root): ?bool
    {
        $plugin = self::code($root . '/' . self::OPERATIONS_PLUGIN);

        return match (true) {
            self::names($plugin, 'declaredForNames') => true,
            str_contains($plugin, ' Operations :: declared ( ') => false,
            default => null,
        };
    }

    /** @return array{string, string} what a plugin that asks for the whole catalogue costs, and how it is mended */
    private static function unselective(string $root): array
    {
        return [
            self::OPERATIONS_PLUGIN . ' builds every operation of the house on each request; since milpa/framework 0.64.0 it '
                . 'builds only the ones this app declares, when they answer what config/http.php exposes',
            match (true) {
                self::standing($root, self::OPERATIONS_PLUGIN) !== FrameworkDivergence::UNTOUCHED => 'framework:apply leaves this file as it is, because this house '
                    . 'changed it or has no birth record: read the exposed names through `Operations::declaredForNames()` there',
                self::shipsTheServerFactory($root) => 'Take it with `php bin/coa framework:apply --sign`; git keeps the file as it was',
                default => 'Take it after the update: `php bin/coa update`, then `php bin/coa framework:apply --sign`; git keeps the file as it was',
            },
        ];
    }

    /** Why the first broken entry of the tree at `$root` would not answer, or null when none is. */
    private static function mismatch(string $root): ?string
    {
        foreach (self::ENTRIES as $entry) {
            $broken = self::broken($root, $entry);
            if ($broken !== null) {
                return $broken['refusal'];
            }
        }

        return null;
    }

    /**
     * Why an entry of the tree at `$root` cannot answer with the packages installed there, or null.
     *
     * It is said twice because it is read in two places: `refusal` to whoever is about to break a house that answers,
     * within the 300 characters a boot reason keeps; `message` and `action` to the owner of one that is broken already.
     *
     * @return array{refusal: string, message: string, action: string}|null
     */
    private static function broken(string $root, string $entry): ?array
    {
        $http = self::http($root);
        $code = $http === null ? '' : self::code($root . '/' . $entry);
        if ($http === null || trim($code) === '') {
            return null;
        }
        $apply = '`php bin/coa framework:apply --version=' . self::BRIDGE . ' --sign`, `php bin/coa update`';
        $refusesTwoHosts = self::refusesTwoHosts($http);
        $ships = self::shipsTheServerFactory($root);
        if ($refusesTwoHosts && self::isTheOldTemplate($code)) {
            return [
                'refusal' => "with milpa/http {$http} every route of {$entry} would answer 404. In this order: " . self::RUNTIME_FIRST . ', '
                    . $apply . '. If you edited that file: `php bin/coa doctor`',
                'message' => "{$entry} builds its request with ServerRequestCreator alone, which leaves two Host values on it, "
                    . "and the installed milpa/http {$http} refuses an ambiguous Host: every route answers 404",
                'action' => self::wayOut($root, $entry, $ships),
            ];
        }
        $missing = self::missingFromTheKernel($root, $code);
        if ($missing !== null) {
            $first = $refusesTwoHosts ? '`php bin/coa update`' : self::RUNTIME_FIRST;

            return [
                'refusal' => "{$entry} calls AppKernel::{$missing}(), which the installed milpa/app-runtime does not have: every route would fail. First {$first}",
                'message' => "{$entry} calls AppKernel::{$missing}(), which the installed milpa/app-runtime does not have: every route fails",
                'action' => "Take a runtime that has it: {$first}",
            ];
        }
        if ($ships) {
            return null;
        }
        if (self::asksForTheServerFactory($code)) {
            return $refusesTwoHosts && self::leavesTwoHosts($code) ? [
                'refusal' => "with milpa/http {$http} every route of {$entry} would answer 404: it refuses the two Host values the entry falls back to, "
                    . 'and does not ship the class the entry asks for. Take milpa/http 0.8 or later',
                'message' => "{$entry} falls back to ServerRequestCreator alone, which leaves two Host values on the request, because milpa/http "
                    . "{$http} does not ship " . self::SERVER_FACTORY . ' yet, and it refuses an ambiguous Host: every route answers 404',
                'action' => 'Take milpa/http 0.8 or later, which ships it: `php bin/coa update`',
            ] : null;
        }
        if (self::names($code, 'IncomingRequestFactory') && str_contains($code . self::code($root . '/' . self::FACTORY), self::SERVER_FACTORY . ' ')) {
            return [
                'refusal' => "{$entry} needs milpa/http 0.8, and this house has {$http}: every route would fail. In this order: " . $apply,
                'message' => "{$entry} needs " . self::SERVER_FACTORY . ", which milpa/http ships from 0.8 on, and this house has {$http}: every route fails",
                'action' => 'In this order: ' . $apply,
            ];
        }

        return null;
    }

    /** How a house whose entry already answers 404 gets out of it. Before milpa/http 0.8 the newest template does not run, so the update goes first. */
    private static function wayOut(string $root, string $entry, bool $ships): string
    {
        $line = '`App\Http\IncomingRequestFactory::creator($psr17)->fromGlobals()`';
        $apply = ($ships ? '' : '`php bin/coa update`, then ') . '`php bin/coa framework:apply --sign`';

        return match (self::standing($root, $entry)) {
            FrameworkDivergence::UNTOUCHED => "Take the current entry point with {$apply}; git keeps the file as it was",
            FrameworkDivergence::CUSTOMIZED => "Take the factory with {$apply}, which leaves {$entry} as this house wrote it, and build the request there with {$line}",
            default => 'This house has no birth record, so framework:apply takes nothing: copy ' . self::FACTORY . ' from milpa/framework '
                . self::BRIDGE . " and build the request with {$line}",
        };
    }

    /**
     * What the front controller refuses of the `middleware` of `config/http.php`, or null when it takes it.
     *
     * The rule is the one of `App\Http\HttpMiddlewareConfig`, which every house is born with: nothing, or a list where
     * each one is a middleware or the name of a class of them.
     */
    private static function refusedMiddleware(string $root): ?string
    {
        $config = self::config($root);
        if ($config instanceof \Throwable) {
            // Who does not load the classes of that house cannot tell a missing one from its own ignorance of it.
            return $config instanceof \ParseError || self::loadsTheClassesOf($root)
                ? 'cannot be read (' . $config::class . ': ' . str_replace($root . '/', '', $config->getMessage()) . ')'
                : null;
        }
        $declared = $config['middleware'] ?? [];
        if (!\is_array($declared)) {
            return "declares 'middleware' as " . get_debug_type($declared) . ' and not as a list';
        }
        foreach ($declared as $place => $entry) {
            $refused = self::refusedEntry($entry, $root);
            if ($refused !== null) {
                return "'middleware'[{$place}] {$refused}";
            }
        }

        return null;
    }

    private static function refusedEntry(mixed $entry, string $root): ?string
    {
        if ($entry instanceof MiddlewareInterface) {
            return null;
        }
        if (!\is_string($entry) || $entry === '') {
            return 'is ' . ($entry === '' ? 'an empty string' : get_debug_type($entry)) . ', and neither a middleware nor the name of one';
        }
        try {
            $loaded = class_exists($entry);
        } catch (\Throwable) {
            $loaded = false; // its file is there and PHP refuses it: the request that asks for it finds the same
        }

        return match (true) {
            $loaded && is_subclass_of($entry, MiddlewareInterface::class) => null,
            $loaded => "names {$entry}, which does not implement " . MiddlewareInterface::class,
            interface_exists($entry, false) || trait_exists($entry, false) => "names {$entry}, which is no class",
            self::loadsTheClassesOf($root) => "names {$entry}, which is no class this house can load",
            default => null,
        };
    }

    /** Whether this process loads classes with the autoloader Composer wrote for the house at `$root`. */
    private static function loadsTheClassesOf(string $root): bool
    {
        $vendor = realpath($root . '/vendor');

        return $vendor !== false && \in_array($vendor, array_map(realpath(...), array_keys(ClassLoader::getRegisteredLoaders())), true);
    }

    /**
     * What `config/http.php` declares, or what it threw. What it prints is not of whoever asks.
     *
     * @return array<mixed>|\Throwable
     */
    private static function config(string $root): array|\Throwable
    {
        $file = $root . '/' . self::CONFIG;
        ob_start();
        try {
            $declared = is_file($file) ? (static fn (): mixed => require $file)() : [];

            return \is_array($declared) ? $declared : [];
        } catch (\Throwable $refused) {
            return $refused;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * The first method of AppKernel an entry calls and the runtime installed in that tree does not have, or null.
     *
     * The boot of a console runs neither entry, so it says yes to one that dies on its first line. The file is read, and
     * the class is not asked: the tree judged may hold another runtime than the one judging. An entry that asks before
     * calling is not judged, nor is a runtime that cannot be read.
     */
    private static function missingFromTheKernel(string $root, string $code): ?string
    {
        $kernel = self::code($root . '/' . self::KERNEL_FILE);
        if (trim($kernel) === '' || !str_contains($code, self::KERNEL . ' ') || self::names($code, 'method_exists') || self::names($code, 'is_callable')) {
            return null;
        }
        preg_match_all('/[ \\\\]AppKernel :: (\w+) \(/', $code, $called);
        foreach ($called[1] as $method) {
            if (stripos($kernel, " function {$method} (") === false) {
                return $method;
            }
        }

        return null;
    }

    /** @param list<string> $entries */
    private static function entryWarning(array $entries, string $standing, string $http): string
    {
        $files = implode(' and ', $entries);
        $apply = '`php bin/coa framework:apply --version=' . self::BRIDGE . ' --sign`';
        $line = '`App\Http\IncomingRequestFactory::creator($psr17)->fromGlobals()`';

        return $files . (\count($entries) > 1 ? ' answer' : ' answers') . " with the installed milpa/http {$http} and would answer 404 on every "
            . 'route from 0.7 on, which refuses the two Host values they leave on a request (greenhouse decisions/0663). ' . match ($standing) {
                FrameworkDivergence::UNTOUCHED => "First {$apply}, then `php bin/coa update`; git keeps the file as it was",
                FrameworkDivergence::CUSTOMIZED => "framework:apply leaves {$files} as this house wrote it, so: {$apply}, which brings the "
                    . "factory; build the request there with {$line}; then `php bin/coa update`",
                default => 'This house has no birth record, so framework:apply takes nothing: copy ' . self::FACTORY . ' from milpa/framework '
                    . self::BRIDGE . ", build the request with {$line}, then `php bin/coa update`",
            };
    }

    /** What the birth record says of a file; an empty string when it says nothing. */
    private static function standing(string $root, string $path): string
    {
        return array_column(FrameworkDivergence::rows($root), 'status', 'path')[$path] ?? '';
    }

    /** The installed version of milpa/http, or null when none can be read. */
    private static function http(string $root): ?string
    {
        $installed = CapabilityComposerManifest::read($root . '/vendor/composer/installed.json');
        foreach (\is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed as $package) {
            if (\is_array($package) && ($package['name'] ?? null) === 'milpa/http') {
                return \is_string($package['version'] ?? null) ? $package['version'] : null;
            }
        }

        return null;
    }

    /** From 0.7 on. A version that is not a number is a branch, and a branch is taken for a current one. */
    private static function refusesTwoHosts(string $version): bool
    {
        return preg_match('/\Av?(\d+\.\d+)/', $version, $line) !== 1 || version_compare($line[1], '0.7', '>=');
    }

    /** Asked of the file and not of the version: 0.7 already refuses two hosts and does not ship the class yet. */
    private static function shipsTheServerFactory(string $root): bool
    {
        return is_file($root . '/vendor/milpa/http/src/Server/IncomingRequestFactory.php');
    }

    /** The line every release up to 0.59.3 carried, in a file that names no factory of its own for the request. */
    private static function isTheOldTemplate(string $code): bool
    {
        return self::leavesTwoHosts($code) && !self::names($code, 'IncomingRequestFactory');
    }

    /** One Nyholm factory as the four of the creator, and the Host left as it falls: nothing takes it off or writes over it. */
    private static function leavesTwoHosts(string $code): bool
    {
        return preg_match('/[ \\\\]ServerRequestCreator \( (\$\w+) , \1 , \1 , \1 (?:, )?\) /', $code, $built) === 1
            && preg_match('/ ' . preg_quote($built[1], '/') . ' = new (?:[\w\\\\]*\\\\)?Psr17Factory /', $code) === 1
            && !self::names($code, 'withoutHeader')
            && !self::names($code, 'withHeader');
    }

    /**
     * Whether an entry asks if the class of milpa/http is there before it uses it, as a house that adapted its own did.
     *
     * THAT class, and not any: every template since 0.60.0 asks `class_exists(BrokenBootAnswer::class)`, and it dies
     * without this one all the same.
     */
    private static function asksForTheServerFactory(string $code): bool
    {
        $class = preg_quote(self::SERVER_FACTORY, '/');
        if (preg_match('/[ \\\\]' . $class . ' (?:as (\w+) )?/', $code, $imported) !== 1) {
            return false;
        }

        return preg_match('/[ \\\\]class_exists \( (?:\'\'|(?:\\\\?' . $class . '|' . ($imported[1] ?? 'IncomingRequestFactory') . ') :: class) [,)] /', $code) === 1;
    }

    private static function names(string $code, string $name): bool
    {
        return preg_match('/[ \\\\]' . $name . ' /', $code) === 1;
    }

    /** The code of a file with one space around each token, without comments or what its strings say. Empty when there is none. */
    private static function code(string $file): string
    {
        $code = ' ';
        foreach (is_file($file) ? \PhpToken::tokenize((string) file_get_contents($file)) : [] as $token) {
            if (!$token->isIgnorable() && !$token->is([T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE])) {
                $code .= ($token->is(T_CONSTANT_ENCAPSED_STRING) ? "''" : $token->text) . ' ';
            }
        }

        return $code;
    }
}
