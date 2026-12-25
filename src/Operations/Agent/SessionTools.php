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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\OfferedTools;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;

/**
 * The tools that exist ONLY inside a session — its notebook and its delegation — enumerated in one place.
 *
 * They are closures bound to one session, so a catalogue read without one never saw them and reported six too few
 * without saying so (greenhouse evidence/0186). They are named, and never offered as if the app had them without one.
 */
final readonly class SessionTools
{
    /** A synthetic id is enough to ENUMERATE: neither names nor schemas depend on which session it is. */
    public const ENUMERATING = '·enumerando·';

    /** Hold what a notebook and a delegation are built from. */
    public function __construct(
        private HouseAccess $house,
        private SessionNotebooks $notebooks,
        private ToolTable $table,
        private LegSettings $settings,
        private RoleShelf $roles,
        private SkillShelf $skills,
    ) {
    }

    /**
     * The operations a session adds to the table. Their SHAPE is what is asked for: the delegation's runner throws if
     * anybody calls it, because one that returned something plausible would be worse than one that is missing.
     *
     * @return list<Operation>
     */
    public function operations(SessionStore $store, string $sessionId): array
    {
        $id = $sessionId !== '' ? $sessionId : self::ENUMERATING;
        $notebook = $this->notebooks->of($store, $id, $this->table->lastingCalls())->operations();
        if (!class_exists(SubAgentSpawner::class)) {
            return $notebook;
        }

        $spawner = new SubAgentSpawner(
            $store,
            $id,
            static function (): array {
                throw new \LogicException('este spawner se armó para enumerar el catálogo, no para correr un hijo');
            },
            $this->settings->treeBudget(LegSettings::DEFAULT_STEPS),
            prologue: fn (): ?string => $this->settings->foundationArrow()?->teaching(),
            roles: $this->roles->registry(),
            skills: $this->skills->forSpawn(),
        );

        return [...$notebook, $spawner->operation(), $spawner->resumeOperation(), $spawner->messageOperation(), $spawner->rolesOperation()];
    }

    /**
     * The notebook's names alone, for the house to explain itself.
     *
     * @return list<string>
     */
    public function notebookNames(?SessionStore $store): array
    {
        return $store === null ? [] : array_map(
            static fn (Operation $operation): string => $operation->name,
            $this->notebooks->of($store, self::ENUMERATING)->operations(),
        );
    }

    /**
     * The names a session of this app is offered, as the catalogue spells them — or null when no kernel assembled one.
     * An operator's flag is judged against what `agent:catalogue` shows (greenhouse decisions/0550).
     */
    public function offered(?SessionStore $store): ?OfferedTools
    {
        if (($kernel = $this->house->kernel()) === null) {
            return null;
        }

        return new OfferedTools(array_map(
            static fn (Operation $op): string => McpProjector::toolName($op->name),
            [...Operations::all($kernel, $kernel->root()), ...($store === null ? [] : $this->operations($store, ''))],
        ));
    }
}
