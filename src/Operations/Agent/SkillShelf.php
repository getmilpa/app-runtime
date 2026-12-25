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

use Milpa\AppRuntime\Agent\AgentTable;
use Milpa\AppRuntime\Agent\Skill\Skill;
use Milpa\AppRuntime\Agent\Skill\SkillRegistry;

/**
 * The skills this app carries, and the two doors that hand one over.
 *
 * The invocation flags come from the backend, never computed by a client that must not decide them. Each door honours
 * its own bar: the model's is `disable-model-invocation`, a person's is `user-invocable`. Who is knocking is not an
 * argument — a person's door rides a person's surfaces and never the model's table ({@see AgentTable}).
 */
final readonly class SkillShelf
{
    /** Hold the way to the app; its skills are read again on every call. */
    public function __construct(private HouseAccess $house)
    {
    }

    /**
     * The skills of the house at this root: its own, and those of the packages allowed to carry one (greenhouse
     * decisions/0592), read again each time — a skill the house just landed is there on the next call.
     *
     * A host that registered how its skills are found — a registry, or `fn (string $root): SkillRegistry` — is asked
     * instead.
     */
    public function at(string $root): SkillRegistry
    {
        $own = $this->house->container->has(SkillRegistry::class) ? $this->house->container->get(SkillRegistry::class) : null;
        if ($own instanceof \Closure) {
            $own = $own($root);
        }

        return $own instanceof SkillRegistry ? $own : new SkillRegistry($root);
    }

    /** The registry a spawned role is born from, so it carries its skills' whole bodies. */
    public function forSpawn(): SkillRegistry
    {
        return $this->at($this->house->kernel()?->root() ?? '');
    }

    /**
     * Every skill this app carries, for a surface to show.
     *
     * @return array{ok: bool, skills: list<array<string, mixed>>}
     */
    public function list(): array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return ['ok' => false, 'skills' => []];
        }

        $skills = array_map(static fn (Skill $s): array => [
            'name' => $s->name,
            'description' => $s->description,
            'modelInvocable' => $s->modelInvocable,
            'userInvocable' => $s->userInvocable,
            'bodyChars' => \strlen($s->body),
            // WHERE IT CAME FROM, and what it needs to be advertised (greenhouse decisions/0592).
            'origin' => $s->origin,
            'requires' => $s->requires,
        ], $this->at($kernel->root())->all());

        return ['ok' => true, 'skills' => $skills];
    }

    /**
     * Hand the MODEL a skill's body — a skill barred from the model is refused, or the bar is decorative.
     *
     * @return array{ok: bool, name?: string, body?: string, error?: string}
     */
    public function load(string $name): array
    {
        $skill = $this->named($name);
        if (!$skill instanceof Skill) {
            return $skill;
        }
        if (!$skill->modelInvocable) {
            return ['ok' => false, 'error' => "skill '{$name}' is user-invocable only; ask the human to run it"];
        }

        return self::wrapped($skill);
    }

    /**
     * Hand a PERSON the body of a skill its author left open to them (greenhouse decisions/0202, review) — including
     * one the model is barred from, and never the background knowledge marked `user-invocable: false`.
     *
     * @return array{ok: bool, name?: string, body?: string, error?: string}
     */
    public function invoke(string $name): array
    {
        $skill = $this->named($name);
        if (!$skill instanceof Skill) {
            return $skill;
        }
        if (!$skill->userInvocable) {
            return ['ok' => false, 'error' => "skill '{$name}' is not user-invocable"];
        }

        return self::wrapped($skill);
    }

    /**
     * The skill of that name, or the refusal to hand back — shared by both doors, so «unknown» reads the same.
     *
     * @return Skill|array{ok: false, error: string}
     */
    private function named(string $name): Skill|array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return ['ok' => false, 'error' => 'no kernel: skills are read from the app root'];
        }

        return $this->at($kernel->root())->get($name) ?? ['ok' => false, 'error' => "unknown skill: {$name}"];
    }

    /**
     * The body, named, with the skill's base directory so the agent can reach the scripts/ or references/ it ships.
     *
     * @return array{ok: true, name: string, body: string}
     */
    private static function wrapped(Skill $skill): array
    {
        $resources = $skill->directory !== ''
            ? "<skill_resources>Base directory for this skill: {$skill->directory}</skill_resources>\n"
            : '';
        $wrapped = "<skill_content name=\"{$skill->name}\">\n{$resources}{$skill->body}\n</skill_content>";

        return ['ok' => true, 'name' => $skill->name, 'body' => $wrapped];
    }
}
