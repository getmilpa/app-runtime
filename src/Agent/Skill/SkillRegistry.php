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

namespace Milpa\AppRuntime\Agent\Skill;

use Milpa\Console\McpProjector;

/**
 * The skills a house has: its own `skills/<name>/SKILL.md` folders — the agentskills.io format — and those of the
 * packages allowed to carry one (greenhouse decisions/0592).
 *
 * SKILLS TRAVEL WITH THE PACKAGE THAT OWNS THEIR TOOLS. A house born from `composer create-project` carried none:
 * the ones a resident knew were copied into an image by a Dockerfile (greenhouse evidence/1127 §6). A package now
 * ships them under `resources/skills/<name>/SKILL.md`, so they arrive and are updated the way its tools are.
 *
 * WHO MAY CONTRIBUTE ONE IS A CLOSED LIST ({@see PACKAGES}). A skill is text an agent follows: read from «any
 * installed package», every `composer require` would be a door to the system prompt. Adding a package is changing
 * that list — a diff someone reads. A third-party package has nowhere to say it carries one.
 *
 * THE HOUSE'S OWN WINS when it repeats a name, whole: the two are never merged. And every skill says where it came
 * from ({@see Skill::$origin}).
 *
 * A SKILL IS ADVERTISED ONLY WHERE ITS TOOLS ARE ({@see advertisedFor()}): it names them in its header
 * (`requires: make, implement`), and a session that is not offered them does not read about it. Loading it by name
 * still works — what is filtered is the advertisement.
 *
 * The parser mirrors {@see \Milpa\AppRuntime\Agent\Role\RoleRegistry::parse()}: frontmatter between
 * `---` fences, then the markdown body. A file that does not parse, or declares no description, is
 * SKIPPED rather than throwing — a stray `.md` should not stop an app from booting, and a skill with
 * no description could never be triggered.
 */
final class SkillRegistry
{
    /** The packages allowed to carry skills. Closed: a package that is not here contributes none. */
    public const PACKAGES = ['milpa/app-runtime', 'milpa/devtools'];

    /** The origin of a skill the house itself keeps under `skills/`. */
    public const HOUSE = 'house';

    /** @var array<string, Skill> */
    private array $skills = [];

    /**
     * @param (\Closure(string): ?string)|null $installed where an allowed package is installed, or null when it
     *                                                    is not — a test's seam; by default Composer is asked
     */
    public function __construct(string $root, ?\Closure $installed = null)
    {
        $useCustomLookup = $installed !== null;
        $installed ??= self::installPath(...);
        $packages = self::PACKAGES;
        if (!$useCustomLookup) {
            foreach (self::installedMilpaCapabilities($root) as $package) {
                if (!\in_array($package, $packages, true)) {
                    $packages[] = $package;
                }
            }
        }
        $this->loadPackages($root, $packages, $installed);
    }

    /**
     * Discovers effective skills for a house root using `$vendorDir` (and its `composer/installed.json`)
     * under the exact same package-type filter and house-last precedence rules as {@see self::__construct()}.
     *
     * @internal
     */
    public static function forVendor(string $root, string $vendorDir): self
    {
        $vendor = rtrim($vendorDir, '/\\');
        $packages = self::PACKAGES;
        foreach (self::installedCapabilitiesFromJson($vendor . '/composer/installed.json') as $package) {
            if (!\in_array($package, $packages, true)) {
                $packages[] = $package;
            }
        }
        $paths = self::vendorPackagePaths($root, $vendor);
        $lookup = static function (string $package) use ($vendor, $paths): ?string {
            if (isset($paths[$package])) {
                return $paths[$package];
            }
            $default = $vendor . '/' . $package;

            return $vendor !== '' && is_dir($default) ? $default : null;
        };

        $registry = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $registry->loadPackages($root, $packages, $lookup);

        return $registry;
    }

    /**
     * @param list<string>              $packages
     * @param \Closure(string): ?string $installed
     */
    private function loadPackages(string $root, array $packages, \Closure $installed): void
    {
        $this->skills = [];
        foreach ($packages as $package) {
            $path = $installed($package);
            if (\is_string($path) && $path !== '') {
                $base = rtrim($path, '/\\');
                $this->read($base . '/resources/skills', $package);
                $this->read($base . '/skills', $package);
            }
        }
        // The house last: a name it repeats replaces the package's, whole.
        $this->read(rtrim($root, '/\\') . '/skills', self::HOUSE);
        ksort($this->skills);
    }

    /**
     * Every skill this app carries.
     *
     * @return list<Skill>
     */
    public function all(): array
    {
        return array_values($this->skills);
    }

    /**
     * The skills the agent is allowed to reach for on its own.
     *
     * @return list<Skill>
     */
    public function modelInvocable(): array
    {
        return array_values(array_filter($this->skills, static fn (Skill $s): bool => $s->modelInvocable));
    }

    /**
     * The skills to advertise to a session that is offered these tools: the ones the model may reach for, whose
     * required tools are ALL on the offer.
     *
     * @param list<string> $offer the names of the tools the session is offered, as an agent sees them
     *
     * @return list<Skill>
     */
    public function advertisedFor(array $offer): array
    {
        return array_values(array_filter(
            $this->skills,
            static fn (Skill $s): bool => $s->modelInvocable && array_diff($s->requires, $offer) === [],
        ));
    }

    /**
     * What the system prompt says of these skills to a session that is offered these tools — or `''` when it has no
     * way to load one, or none to reach for.
     *
     * @param list<string> $offer the names of the tools the session is offered, as an agent sees them
     */
    public function announcement(array $offer): string
    {
        $skills = \in_array('skill_load', $offer, true) ? $this->advertisedFor($offer) : [];
        if ($skills === []) {
            return '';
        }

        return '<system-reminder> A skill is a reusable set of task-specific instructions. '
            . "The following skills are available in this session:\n<available_skills>\n"
            . implode("\n", array_map(static fn (Skill $s): string => "- {$s->name}: {$s->description}", $skills))
            . "\n</available_skills>\n"
            . 'When a skill matches the task, call `skill_load` with its name, read its instructions, '
            . 'and follow them before you act. </system-reminder>';
    }

    /** One skill by name, or null if this app declares no such skill. */
    public function get(string $name): ?Skill
    {
        return $this->skills[$name] ?? null;
    }

    /** Parse one SKILL.md into a Skill, or null if it does not parse or declares no description. */
    public static function parse(string $content, string $fallbackName, string $directory = '', string $origin = self::HOUSE): ?Skill
    {
        if (preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', trim($content), $m) !== 1) {
            return null;
        }
        $front = [];
        foreach (explode("\n", $m[1]) as $line) {
            // Keys may carry hyphens (`disable-model-invocation`), unlike RoleRegistry's `[a-z_]`.
            if (preg_match('/\A\s*([a-z0-9_-]+)\s*:\s*(.*)\z/i', $line, $pair) !== 1) {
                continue;
            }
            $front[strtolower($pair[1])] = trim($pair[2]);
        }
        $description = trim($front['description'] ?? '');
        if ($description === '') {
            return null;
        }
        $isTrue = static fn (?string $v): bool => \in_array(strtolower(trim((string) $v)), ['true', '1', 'yes'], true);

        return new Skill(
            name: $front['name'] ?? $fallbackName,
            description: $description,
            body: trim($m[2]),
            modelInvocable: !$isTrue($front['disable-model-invocation'] ?? null),
            userInvocable: !\array_key_exists('user-invocable', $front) || $isTrue($front['user-invocable']),
            directory: $directory,
            origin: $origin,
            requires: self::tools($front['requires'] ?? ''),
        );
    }

    /**
     * The tools a `requires:` header names, each as an agent sees it: `screen:declare` is offered as `screen_declare`.
     *
     * @return list<string>
     */
    private static function tools(string $header): array
    {
        $tools = [];
        foreach (explode(',', $header) as $tool) {
            if (trim($tool) !== '') {
                $tools[] = McpProjector::toolName(trim($tool));
            }
        }

        return $tools;
    }

    /** Read every skill folder under a directory, each as this origin's; a later origin replaces a name. */
    private function read(string $directory, string $origin): void
    {
        foreach (glob($directory . '/*/SKILL.md') ?: [] as $file) {
            $skill = self::parse((string) @file_get_contents($file), basename(\dirname($file)), \dirname($file), $origin);
            if ($skill !== null) {
                $this->skills[$skill->name] = $skill;
            }
        }
    }

    /**
     * Installed first-party `milpa/*` packages declaring `type: milpa-capability` (read from
     * `$root/vendor/composer/installed.json` and Composer's runtime metadata). Third-party packages
     * outside `milpa/` remain excluded so arbitrary dependencies cannot inject instructions into the
     * system prompt (greenhouse decisions/0592, 0650).
     *
     * @return list<string>
     */
    private static function installedMilpaCapabilities(string $root): array
    {
        $found = array_fill_keys(
            self::installedCapabilitiesFromJson(rtrim($root, '/\\') . '/vendor/composer/installed.json'),
            true,
        );

        try {
            if (class_exists(\Composer\InstalledVersions::class)) {
                foreach (\Composer\InstalledVersions::getInstalledPackagesByType('milpa-capability') as $name) {
                    if (str_starts_with($name, 'milpa/')) {
                        $found[$name] = true;
                    }
                }
            }
        } catch (\Throwable) {
            // Runtime metadata unavailable outside Composer bootstrap.
        }

        $names = array_keys($found);
        sort($names);

        return $names;
    }

    /**
     * Reads first-party `milpa/*` packages declaring `type: milpa-capability` from a Composer `installed.json`.
     *
     * @return list<string>
     */
    private static function installedCapabilitiesFromJson(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $json = json_decode((string) @file_get_contents($file), true);
        $packages = \is_array($json) ? (\is_array($json['packages'] ?? null) ? $json['packages'] : $json) : [];
        $found = [];
        foreach ($packages as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            $type = $entry['type'] ?? null;
            if (\is_string($name) && str_starts_with($name, 'milpa/') && $type === 'milpa-capability') {
                $found[$name] = true;
            }
        }

        $names = array_keys($found);
        sort($names);

        return $names;
    }

    /**
     * Reads Composer `install-path` overrides from `$vendor/composer/installed.json`, keeping
     * only real directories inside the house root or vendor directory.
     *
     * @return array<string, string>
     */
    private static function vendorPackagePaths(string $root, string $vendor): array
    {
        $file = $vendor . '/composer/installed.json';
        if ($vendor === '' || !is_file($file)) {
            return [];
        }
        $json = json_decode((string) @file_get_contents($file), true);
        $entries = \is_array($json) ? (\is_array($json['packages'] ?? null) ? $json['packages'] : $json) : [];
        $composerDir = $vendor . '/composer';
        $realVendor = realpath($vendor);
        $realRoot = $root !== '' ? realpath($root) : false;
        $paths = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            $installPath = $entry['install-path'] ?? null;
            if (!\is_string($name) || !\is_string($installPath) || $installPath === '' || str_contains($installPath, "\0")) {
                continue;
            }
            $resolved = realpath($composerDir . '/' . $installPath);
            if ($resolved === false || !is_dir($resolved)) {
                continue;
            }
            $inVendor = $realVendor !== false && ($resolved === $realVendor || str_starts_with($resolved, $realVendor . '/'));
            $inRoot = $realRoot !== false && ($resolved === $realRoot || str_starts_with($resolved, $realRoot . '/'));
            if ($inVendor || $inRoot) {
                $paths[$name] = $resolved;
            }
        }

        return $paths;
    }

    /**
     * Where an allowed package is installed in this process — this package itself, or what Composer says — or null.
     */
    private static function installPath(string $package): ?string
    {
        if ($package === 'milpa/app-runtime') {
            return \dirname(__DIR__, 3);
        }
        try {
            $path = \Composer\InstalledVersions::isInstalled($package) ? \Composer\InstalledVersions::getInstallPath($package) : null;
        } catch (\Throwable) {
            return null;
        }

        return \is_string($path) && is_dir($path) ? $path : null;
    }
}
