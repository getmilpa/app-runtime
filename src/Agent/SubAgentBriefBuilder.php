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

namespace Milpa\AppRuntime\Agent;

use Milpa\AppRuntime\Agent\Artifact\ArtifactContract;
use Milpa\AppRuntime\Agent\Artifact\ArtifactRegistry;
use Milpa\AppRuntime\Agent\Role\AgentRole;
use Milpa\AppRuntime\Agent\Role\RoleRegistry;
use Milpa\AppRuntime\Agent\Skill\SkillRegistry;

/**
 * Resolves a delegated sub-agent's role, preloaded skills, artifact contract, numbered duties,
 * denied tools, and prerequisite ordering before {@see SubAgentSpawner} opens the child session.
 *
 * @internal
 */
final class SubAgentBriefBuilder
{
    /**
     * Composes the delegated brief and constraints or returns a named error before any child session starts.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: false, error: string}|array{ok: true, brief: string, deny: list<string>, first: list<string>, contract: ?ArtifactContract}
     */
    public static function compose(
        string $brief,
        array $input,
        RoleRegistry $roles,
        SkillRegistry $skills,
        ArtifactRegistry $artifacts,
    ): array {
        $role = self::resolveRole($input, $roles);
        if (\is_string($role)) {
            return ['ok' => false, 'error' => $role];
        }
        $brief = self::applyRole($brief, $input, $role, $skills);
        $brief = self::appendDuties($brief, self::nonEmptyStrings($input['must'] ?? null));

        $contract = self::resolveArtifact($input, $artifacts);
        if (\is_string($contract)) {
            return ['ok' => false, 'error' => $contract];
        }
        $brief = self::appendClosingSections($brief, $contract, $input);

        [$deny, $first] = self::mergeConstraints($role, $input);

        return ['ok' => true, 'brief' => $brief, 'deny' => $deny, 'first' => $first, 'contract' => $contract];
    }

    /**
     * Why a delegation cannot start for a role or an artifact this app does not declare, or null when it names none.
     *
     * It is read before a person is asked (greenhouse decisions/0571), so it speaks for both judges that come after the
     * yes: the registry, which admits only the names the contract lists, and {@see self::compose()}.
     *
     * @param array<string, mixed> $input
     */
    public static function undeclaredName(array $input, RoleRegistry $roles, ArtifactRegistry $artifacts): ?string
    {
        foreach (['role' => ['role', $roles->names()], 'produces' => ['artifact', $artifacts->kinds()]] as $field => [$kind, $declared]) {
            if (!\array_key_exists($field, $input)) {
                continue;
            }
            $named = $input[$field];
            // With nothing to list, the contract cannot refuse a blank, and a blank is an omission.
            $admitted = $declared === [] ? \is_string($named) && trim($named) === '' : \in_array($named, $declared, true);
            if (!$admitted) {
                return self::unknown($kind, \is_string($named) ? $named : get_debug_type($named), $declared)
                    . ($declared === [] ? '. Omit' : '. Name one of those or omit') . " `{$field}`.";
            }
        }

        return null;
    }

    /**
     * @param list<string> $declared
     */
    private static function unknown(string $kind, string $named, array $declared): string
    {
        return sprintf('unknown %s «%s» — this app declares: %s', $kind, $named, $declared === [] ? '(none)' : implode(', ', $declared));
    }

    /**
     * Appends the catalogue-withdrawal notice and prepends the run-first requirement to a child brief.
     *
     * @param list<string>          $denied
     * @param list<string>          $runFirst
     * @param array<string, string> $parentActs what is withdrawn because the parent does it, each with the reason to give
     */
    public static function frameConstraints(string $brief, array $denied, array $runFirst, array $parentActs = []): string
    {
        if ($denied !== []) {
            $brief .= "\n\nEstas herramientas no están en tu catálogo para este encargo: "
                . implode(', ', $denied) . '. No las busques.';
        }
        foreach ($parentActs as $tool => $why) {
            $brief .= "\n«{$tool}»: {$why}.";
        }
        if ($runFirst !== []) {
            $brief = 'Antes que cualquier otra cosa corre: ' . implode(', ', $runFirst)
                . ". Hasta entonces tus demás llamadas no proceden.\n\n" . $brief;
        }

        return $brief;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function resolveRole(array $input, RoleRegistry $roles): AgentRole|string|null
    {
        $requested = \is_string($input['role'] ?? null) ? trim($input['role']) : '';
        if ($requested === '') {
            return null;
        }
        if (!$roles->has($requested)) {
            return self::unknown('role', $requested, $roles->names());
        }

        return $roles->get($requested);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function applyRole(string $brief, array &$input, ?AgentRole $role, SkillRegistry $skills): string
    {
        if ($role === null) {
            return $brief;
        }
        $preloaded = '';
        foreach ($role->skills as $skillName) {
            $skill = $skills->get($skillName);
            if ($skill !== null) {
                $preloaded .= "<skill_content name=\"{$skill->name}\">\n{$skill->body}\n</skill_content>\n\n";
            }
        }
        if ($role->produces !== null && (!\is_string($input['produces'] ?? null) || trim((string) $input['produces']) === '')) {
            $input['produces'] = $role->produces;
        }

        return $preloaded . $role->prompt . "\n\n" . $brief;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function resolveArtifact(array $input, ArtifactRegistry $artifacts): ArtifactContract|string|null
    {
        $requested = \is_string($input['produces'] ?? null) ? trim($input['produces']) : '';
        if ($requested === '') {
            return null;
        }
        if (!$artifacts->has($requested)) {
            return self::unknown('artifact', $requested, $artifacts->kinds());
        }

        return $artifacts->get($requested);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function appendClosingSections(string $brief, ?ArtifactContract $contract, array $input): string
    {
        if ($contract !== null) {
            $brief .= "\n\n" . $contract->briefing();
        }
        $stopRule = \is_string($input['done_when'] ?? null) ? trim($input['done_when']) : '';
        if ($stopRule !== '') {
            $brief .= "\n\nTerminas cuando: {$stopRule}\nEn cuanto se cumpla, entrega tu reporte y no sigas.";
        }

        return $brief;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function mergeConstraints(?AgentRole $role, array $input): array
    {
        $deny = self::nonEmptyStrings($input['deny'] ?? null);
        $first = self::nonEmptyStrings($input['first'] ?? null);
        if ($role === null) {
            return [$deny, $first];
        }
        $combined = $role->combinedWith($deny, $first);

        return [$combined['deny'], $combined['first']];
    }

    /**
     * @param list<string> $duties
     */
    private static function appendDuties(string $brief, array $duties): string
    {
        if ($duties === []) {
            return $brief;
        }
        $numbered = '';
        foreach ($duties as $index => $duty) {
            $numbered .= "\n" . ($index + 1) . '. ' . $duty;
        }

        return $brief . "\n\nObligaciones de este encargo, que se cumplen siempre:{$numbered}";
    }

    /**
     * @return list<string>
     */
    private static function nonEmptyStrings(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $item) {
            if (\is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }
}
