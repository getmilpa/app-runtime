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

use Milpa\AppRuntime\Support\CapabilityComposerManifest;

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
 */
final class HttpTemplates
{
    /** The front controllers a house serves with. */
    public const array ENTRIES = ['public/index.php', 'public/worker.php'];

    /** The plugin that serves over HTTP the operations a house exposes. */
    public const string OPERATIONS_PLUGIN = 'src/Plugins/OperationsHttpPlugin/OperationsHttpPlugin.php';

    /** The factory the entries use from 0.60.0 on, which up to 0.63 stands on its own. */
    private const string FACTORY = 'src/Http/IncomingRequestFactory.php';

    /** The class of milpa/http that factory extends from 0.64 on. */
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

        $plugin = self::code($root . '/' . self::OPERATIONS_PLUGIN);
        if (str_contains($plugin, ' Operations :: declared ( ') && !self::names($plugin, 'declaredForNames')) {
            $said[] = self::OPERATIONS_PLUGIN . ' builds every operation of the house on each request; since milpa/framework 0.64.0 it '
                . 'builds only the ones this app declares, when they answer what config/http.php exposes. ' . match (true) {
                    self::standing($root, self::OPERATIONS_PLUGIN) !== FrameworkDivergence::UNTOUCHED => 'framework:apply leaves this file as it is, because this house '
                        . 'changed it or has no birth record: read the exposed names through `Operations::declaredForNames()` there',
                    self::shipsTheServerFactory($root) => 'Take it with `php bin/coa framework:apply --sign`; git keeps the file as it was',
                    default => 'Take it after the update: `php bin/coa update`, then `php bin/coa framework:apply --sign`; git keeps the file as it was',
                };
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

    /** Why the entry of the tree at `$root` cannot answer with the packages installed there, or null. */
    private static function mismatch(string $root): ?string
    {
        $http = self::http($root);
        if ($http === null) {
            return null;
        }
        $apply = '`php bin/coa framework:apply --version=' . self::BRIDGE . ' --sign`, `php bin/coa update`';
        foreach (self::ENTRIES as $entry) {
            $code = self::code($root . '/' . $entry);
            if (self::refusesTwoHosts($http) && self::isTheOldTemplate($code)) {
                return "with milpa/http {$http} every route of {$entry} would answer 404. In this order: " . self::RUNTIME_FIRST . ', '
                    . $apply . '. If you edited that file: `php bin/coa doctor`';
            }
            $missing = self::missingFromTheKernel($root, $code);
            if ($missing !== null) {
                return "{$entry} calls AppKernel::{$missing}(), which the installed milpa/app-runtime does not have: every route would fail. "
                    . 'First ' . (self::refusesTwoHosts($http) ? '`php bin/coa update`' : self::RUNTIME_FIRST);
            }
            if (self::names($code, 'IncomingRequestFactory') && !self::shipsTheServerFactory($root)
                && str_contains($code . self::code($root . '/' . self::FACTORY), self::SERVER_FACTORY . ' ')) {
                return "{$entry} needs milpa/http 0.8, and this house has {$http}: every route would fail. In this order: " . $apply;
            }
        }

        return null;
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

    /** The line every release up to 0.59.3 carried: one Nyholm factory as the four, and the Host left as it falls. */
    private static function isTheOldTemplate(string $code): bool
    {
        return preg_match('/ new ServerRequestCreator \( (\$\w+) , \1 , \1 , \1 (?:, )?\) /', $code, $built) === 1
            && str_contains($code, " {$built[1]} = new Psr17Factory ")
            && !self::names($code, 'IncomingRequestFactory')
            && !self::names($code, 'withoutHeader');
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
