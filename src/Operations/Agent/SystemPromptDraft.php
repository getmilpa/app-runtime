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

/**
 * A system prompt, and how its announced skills and live capability-wiring briefings follow an offer that changes while the leg runs.
 */
final readonly class SystemPromptDraft
{
    /** @param (\Closure(string, list<array<string, mixed>>): string)|null $skills projects announced skills and capability-wiring briefings onto the tools now offered; null when an override replaced the base prompt */
    public function __construct(public string $text, public ?\Closure $skills)
    {
    }
}
