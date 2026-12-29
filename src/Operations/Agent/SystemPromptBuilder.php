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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\Session;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\ArchitectureSummaryProjector;
use Milpa\AppRuntime\Agent\DeliveryContext;
use Milpa\AppRuntime\Agent\DiagnosticContract;
use Milpa\AppRuntime\Agent\Skill\SkillRegistry;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\Resolver\Report\ResolutionReport;

/**
 * The system prompt of one leg, assembled from what this app is and what this session stands on.
 *
 * The parts are joined by a blank line and an absent one is left out, so no part ever leaves a hole where the model
 * expects content. A tiny app and a complete one are different apps, and neither is described as the other.
 */
final readonly class SystemPromptBuilder
{
    /**
     * @param \Closure(): ?SessionStore     $sessions     the log a leg's own facts are read back from
     * @param \Closure(): ?string           $constitution what the founded house binds everything built in it to
     * @param \Closure(): ?ResolutionReport $architecture the graph of the booted plugins
     * @param \Closure(): list<string>      $provided     the capabilities they declare
     * @param \Closure(): list<string>      $sections     what each of them says about its tools
     */
    public function __construct(
        private HouseAccess $house,
        private LegSettings $settings,
        private SkillShelf $skills,
        private \Closure $sessions,
        private \Closure $constitution,
        private \Closure $architecture,
        private \Closure $provided,
        private \Closure $sections,
    ) {
    }

    /**
     * Assemble the prompt for the tools that really travel in this run.
     *
     * @param list<string> $tools
     * @param Session|null $session the session as captured for this run: its goal and its mode shape the prompt
     *                              (greenhouse decisions/0202)
     */
    public function build(array $tools, ?Session $session): SystemPromptDraft
    {
        $head = [
            'You are the agent of this Milpa app. Use the tools to answer; do not invent results. If '
            . 'a tool answers with `guidance`, that guidance is the real next step: repeat it instead of '
            . 'improvising one.',
            ...($session === null ? [] : [...self::goal($session), ...$this->facts($session)]),
            self::howTheAppIsBuilt($tools),
            ...($this->settings->tellsAboutThePlan($tools) ? [self::planning()] : []),
        ];
        $kernelRoot = $this->house->kernel()?->root();
        $canEnable = \in_array('capabilities_enable', $tools, true);
        $installed = self::installedSections($kernelRoot, $canEnable);
        $constitution = array_filter([($this->constitution)()], \is_string(...));
        $registry = $this->announcedSkills();
        $announced = $registry?->announcement($tools) ?? '';
        $after = [...$this->architectureSummary(), ...$this->ownInstructions()];

        $installedOffset = \strlen(implode("\n\n", $head));
        $installedSpan = $installed === [] ? '' : "\n\n" . implode("\n\n", $installed);
        $before = [...$head, ...$installed, ...$constitution];
        $skillOffset = \strlen(implode("\n\n", $before));
        $skillSpan = $announced === '' ? '' : "\n\n" . $announced;
        $text = implode("\n\n", [...$before, ...($announced === '' ? [] : [$announced]), ...$after]);

        return new SystemPromptDraft(
            $text,
            self::projection($text, [$installedOffset, $installedSpan], [$skillOffset, $skillSpan], $kernelRoot, $canEnable, $registry),
        );
    }

    /**
     * Keep announced skills and live capability-wiring briefings in step with the offer inside one leg.
     *
     * Only the sections emitted here are ours to project: an override that replaced the base prompt keeps its own text,
     * and ordinary steps with unchanged wiring and offer return the base prompt byte-identical (zero KV-cache churn).
     *
     * @param array{0: int, 1: string} $installedSlot byte offset and initial span for installed/unwired briefings
     * @param array{0: int, 1: string} $skillSlot     byte offset and initial span for announced skills
     *
     * @return \Closure(string, list<array<string, mixed>>): string
     */
    private static function projection(
        string $text,
        array $installedSlot,
        array $skillSlot,
        ?string $kernelRoot,
        bool $canEnable,
        ?SkillRegistry $registry,
    ): \Closure {
        $lastStamp = self::wiringStamp($kernelRoot);
        $cachedInstalled = $installedSlot[1];

        return static function (string $system, array $tools) use ($text, $installedSlot, $skillSlot, $kernelRoot, $canEnable, $registry, &$lastStamp, &$cachedInstalled): string {
            if (!str_starts_with($system, $text)) {
                return $system;
            }
            $names = array_values(array_filter(array_column($tools, 'name'), \is_string(...)));
            $stamp = self::wiringStamp($kernelRoot);
            if ($stamp !== $lastStamp) {
                $lastStamp = $stamp;
                $sections = self::installedSections($kernelRoot, $canEnable || \in_array('capabilities_enable', $names, true));
                $cachedInstalled = $sections === [] ? '' : "\n\n" . implode("\n\n", $sections);
            }
            $nowSkill = $registry === null ? $skillSlot[1] : (($now = $registry->announcement($names)) === '' ? '' : "\n\n" . $now);
            if ($nowSkill === $skillSlot[1] && $cachedInstalled === $installedSlot[1]) {
                return $system;
            }
            // Replace the later slot first so its byte offset stays valid when the earlier slot changes length.
            if ($nowSkill !== $skillSlot[1]) {
                $system = substr_replace($system, $nowSkill, $skillSlot[0], \strlen($skillSlot[1]));
            }
            if ($cachedInstalled !== $installedSlot[1]) {
                $system = substr_replace($system, $cachedInstalled, $installedSlot[0], \strlen($installedSlot[1]));
            }

            return $system;
        };
    }

    /**
     * THE STANDING GOAL, and what it buys in the automatic mode (greenhouse decisions/0202).
     *
     * The gate already reads the goal as the standing ask (decisions/0009); said here, the model reads every turn
     * against it. What it does NOT buy is said in the same breath: a signature and a third party stop in every mode.
     *
     * @return list<string>
     */
    private static function goal(Session $session): array
    {
        if ($session->goal === '') {
            return [];
        }
        $goal = "The standing goal of this session, declared by the human: {$session->goal}\n"
            . 'Read every turn against it: what the human asks now and this goal, together, are the standing ask.';
        if ($session->mode === AutonomyMode::Auto) {
            $goal .= "\n\nThe human declared that goal and chose the automatic mode. Do not ask about anything "
                . 'that reaching the goal necessarily entails — act. Ask only about what lies outside the goal. '
                . 'What still stops in every mode: a call that requires a signature, and anything that reaches a '
                . "third party — the house's gate asks for those on its own, and nothing pre-consents them, "
                . 'not this goal and not the mode.';
        }

        return [$goal];
    }

    /**
     * The leg's own durable facts, read again after this invocation's declarations have landed: what it must deliver,
     * and the criterion its diagnosis is judged by.
     *
     * @return list<string>
     */
    private function facts(Session $session): array
    {
        if (($store = ($this->sessions)()) === null) {
            return [];
        }
        $facts = [];
        $delivery = DeliveryContext::section($store->stream($session->id), $session->id);
        if ($delivery !== '') {
            $facts[] = $delivery;
        }
        $diagnostic = DiagnosticContract::read($store->stream($session->id), $session->id);
        if ($diagnostic !== null) {
            $facts[] = 'Declared diagnostic criterion: ' . json_encode($diagnostic['criterion'], \JSON_THROW_ON_ERROR)
                . "\nReturn only the declared JSON projection, using the complete document actually read. This criterion grants no permissions.";
        }

        return $facts;
    }

    /**
     * What an agent needs so it does not invent a plugin where there was a line of configuration.
     *
     * @param list<string> $tools
     */
    private static function howTheAppIsBuilt(array $tools): string
    {
        $built = "How this app is built:\n"
            . "- Everything it can do is a declared operation; the tools you see ARE those operations.\n"
            . "- Plugins are declared in `config/plugins.php`. Scaffolding one registers files without enabling it; add its class to that list so the kernel boots it.\n"
            . "- Store secrets only in `.milpa/secrets.json`, never in code, tests or logs.\n"
            . "  `SecretOverlay` automatically merges them into `Milpa\\Runtime\\Config` for `\$container->get(Config::class)->get('section.key')`,\n"
            . '  and `SecretOverlay::declared($root)` lists only declared paths without exposing values.' . "\n"
            . "- Persistence comes from `config/app.php`, the `storage` block: `driver` is `file`, `sqlite`, `mysql` or `memory`\n"
            . "  (with its `path` or its `dsn`). What `make entity` and `make crud` write already reads that block through\n"
            . "  `Milpa\\Data\\RepositoryFactory`, so switching backend is that one line and nothing more. You do not need a\n"
            . "  persistence plugin, and none exists.\n"
            . "- Doctrine belongs to the legacy convention, not this one. The entities `make` writes implement\n"
            . '  `Milpa\\Data\\EntityInterface`: no ORM attributes, no mapping.';
        // A ROUTE IS CONFIRMED BY ASKING IT (greenhouse decisions/0549): a resident read a controller and wrote
        // «GET /blog → 200» while it answered 500. Said only when the tool travels: a name the model cannot call is a
        // step it cannot take.
        if (\in_array('route_observe', $tools, true)) {
            $built .= "\n- To confirm a route serves, call `route_observe` with its path (e.g. /<path>): the house requests it the way a\n"
                . '  browser does and says the status and, on a server error, its cause. Confirm live behavior with `route_observe` rather than inferring it from source code.';
        }
        // Opaque tokens are explained only where the house can mint them (greenhouse decisions/0551).
        if (Capabilities::installed('identity')) {
            $built .= "\n- A caller authenticates over HTTP with `Authorization: Bearer <token>` (or MILPA_TOKEN in the\n"
                . "  terminal). The token is opaque: 64 hex characters minted by `token:new`, of which the house keeps only the\n"
                . '  hash. It is not a JWT — there are no claims to decode; its actor and scopes live in the house.';
        }

        return $built;
    }

    /** Without it the tools exist and go unused — and a plan is the one thing that survives a compaction to say what is next. */
    private static function planning(): string
    {
        return "When the work takes more than two or three steps:\n"
            . "- Write a plan with `plan` before you start, and add a todo with `todo` for each part.\n"
            . "- Mark a `todo` `done` once you finish each one, not at the end.\n"
            . '- If a session already carries a plan and todos, follow those instead of writing new ones: they are yours, from before.';
    }

    /**
     * What this app has wired, plus any package installed in Composer whose declarations are still
     * pending — never claiming an unwired capability's tools are already in the catalogue.
     *
     * @return list<string>
     */
    private static function installedSections(?string $kernelRoot, bool $canEnable): array
    {
        [, $vendor] = self::wiringRoot($kernelRoot);
        $partition = Capabilities::briefingsByWiring($vendor);
        $sections = [];

        if ($partition['wired'] !== []) {
            $sections[] = "What this app has installed:\n- " . implode("\n- ", $partition['wired']);
        }

        if ($partition['unwired'] !== []) {
            $header = $canEnable
                ? 'Installed in Composer, NOT wired yet (their operations are NOT in your tool catalogue until you call `capabilities_enable` with the package name — wiring runs no Composer):'
                : 'Installed in Composer, NOT wired yet (their operations are not available in this session):';
            $lines = [];
            foreach ($partition['unwired'] as $entry) {
                $parts = ["`{$entry['package']}`"];
                if ($entry['unlocks'] !== []) {
                    $parts[] = 'unlocks: ' . implode(', ', $entry['unlocks']);
                } elseif ($entry['title'] !== '') {
                    $parts[] = $entry['title'];
                }
                $lines[] = implode(' — ', $parts);
            }
            $sections[] = $header . "\n- " . implode("\n- ", $lines);
        }

        return $sections;
    }

    /** @return array{0: string, 1: ?string} */
    private static function wiringRoot(?string $kernelRoot): array
    {
        $vendor = $kernelRoot !== null && is_file($kernelRoot . '/vendor/composer/installed.json')
            ? $kernelRoot . '/vendor'
            : null;

        return [$vendor === null ? Capabilities::raizDeLaApp() : $kernelRoot, $vendor];
    }

    private static function wiringStamp(?string $kernelRoot): string
    {
        [$root, $vendor] = self::wiringRoot($kernelRoot);
        $files = [
            ($vendor ?? $root . '/vendor') . '/composer/installed.json',
            $root . '/config/operations.php',
            $root . '/config/plugins.php',
            $root . '/phpstan.neon',
            $root . '/config/app.php',
        ];

        return ($vendor ?? '') . '|' . implode('|', array_map(
            static fn (string $path): string => is_file($path) ? (string) (@hash_file('xxh128', $path) ?: '') : '',
            $files,
        ));
    }

    /**
     * The skills the model may reach for by judgment, or null when there is none to announce.
     *
     * The offer governs the announcement twice (greenhouse decisions/0592): no instruction to load a skill without the
     * loader, and a skill is named only when the tools it says it needs are offered.
     */
    private function announcedSkills(): ?SkillRegistry
    {
        $kernel = $this->house->kernel();
        $registry = $kernel === null ? null : $this->skills->at($kernel->root());

        return $registry === null || $registry->modelInvocable() === [] ? null : $registry;
    }

    /**
     * The derived architecture, OFF by default: its effect is unmeasured (Q-P17-E). `'pointer'` gives only the line that
     * names the tool, in the SAME slot, so a measured difference is what is said and not where.
     *
     * @return list<string>
     */
    private function architectureSummary(): array
    {
        $projector = new ArchitectureSummaryProjector();
        $summary = match ($this->settings->architectureSummary()) {
            'pointer' => $projector->pointerOnly(),
            'state' => $projector->stateOnly(($this->architecture)(), ($this->provided)()),
            true => $projector->section(($this->architecture)(), ($this->provided)()),
            default => '',
        };

        return $summary === '' ? [] : [$summary];
    }

    /**
     * What this app in particular wants its agent to know, and what each plugin says about its tools. The blanks are
     * dropped HERE too: a host that builds its own list may interleave empty separators as `PluginsManager` does.
     *
     * @return list<string>
     */
    private function ownInstructions(): array
    {
        $said = array_map(trim(...), [$this->settings->instructions(), ...($this->sections)()]);

        return array_values(array_filter($said, static fn (string $section): bool => $section !== ''));
    }
}
