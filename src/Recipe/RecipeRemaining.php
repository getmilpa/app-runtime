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

namespace Milpa\AppRuntime\Recipe;

use Milpa\Command\Consent\OperationId;

/**
 * What a finished recipe leaves for a person, without what the recipe did itself.
 *
 * `make` writes a plugin and asks a person to register it. A recipe that goes on to register it would otherwise end by
 * asking for a step that is done. Only those two sentences are read, whole and with the exact name of the plugin; every
 * other word of a step stays as the step wrote it.
 *
 * @internal
 */
final class RecipeRemaining
{
    /**
     * The short name of the plugin this step registered, or null when it registered none.
     *
     * @param array<string, mixed> $arguments
     */
    public static function registeredBy(string $operation, array $arguments, mixed $result): ?string
    {
        $name = $arguments['name'] ?? null;

        return \is_string($name) && \is_array($result) && ($result['ok'] ?? null) === true
            && (new OperationId($operation))->is('plugins.register')
            ? substr('\\' . $name, (int) strrpos('\\' . $name, '\\') + 1) : null;
    }

    /**
     * What is left once these plugins are registered. An entry with nothing else to say goes.
     *
     * @param list<array{operation: string, guidance: string}> $remaining
     * @param list<string>                                     $registeredPlugins short names
     *
     * @return list<array{operation: string, guidance: string}>
     */
    public static function filterRegistered(array $remaining, array $registeredPlugins): array
    {
        $asked = implode('|', array_map(static fn (string $plugin): string => preg_quote(
            "New plugin — register it so the kernel boots it: run `plugins.register` with name={$plugin} (it lists {$plugin}::class in config/plugins.php).",
            '~',
        ) . '|' . preg_quote(
            "plugin not yet listed in config/plugins.php — register it with `plugins.register` name={$plugin} (make leaves this activation to you)",
            '~',
        ), $registeredPlugins));
        $left = [];
        foreach ($remaining as $said) {
            $done = $asked === '' ? 0 : preg_match("~{$asked}~", $said['guidance']);
            if ($done === 1) {
                $said['guidance'] = trim((string) preg_replace([
                    // A header goes with the sentences when they were all it had: a blank line or the end follows them.
                    "~^[^\\n]*:\\n(?:(?:{$asked})[ \\t]*)+(?:\\n\\s*\\n|\\s*\\z)~m",
                    "~^(?:(?:{$asked})\\s*)+~m",
                    "~[ \\t]*(?:{$asked})~",
                ], '', $said['guidance']));
            }
            if ($said['guidance'] !== '') {
                $left[] = $said;
            }
        }

        return $left;
    }
}
