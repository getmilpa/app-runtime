<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Config;

use Milpa\Console\McpProjector;
use Milpa\EventStore\Event;

/**
 * The arguments that ARE a credential, before the house keeps it anywhere.
 *
 * {@see SecretRedaction} matches the values the house holds, so it learns a credential when it is written — and the
 * house writes the call down before that: the refused one, the one that waits for its confirmation, the summary of the
 * question. Measured on the published runtime, a credential a model proposed for `provider:declare` stayed in all three.
 *
 * This names the operations of THIS package whose handler takes one (`#[\SensitiveParameter]`), and a test holds the
 * list against the catalogue. It does not stand in for the match by value and does not see an operation of another
 * package: saying it in the declaration itself would change the contract of an operation.
 *
 * @internal
 */
final class SecretArguments
{
    /** @var array<string, list<string>> operation => the arguments of it that are a credential */
    public const array TAKEN = ['provider:declare' => ['value']];

    /**
     * The credentials a call was handed, as text. Earlier sessions could ask a person about a malformed
     * declaration before validating its shape. Its nested values must stay out of a new request or summary too.
     *
     * @param string               $name      the operation, or the tool it is offered as
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    public static function of(string $name, array $arguments): array
    {
        $given = array_intersect_key($arguments, array_flip(self::taken($name)));
        $values = [];
        array_walk_recursive($given, static function (mixed $value) use (&$values): void {
            if (\is_scalar($value)) {
                $values[] = (string) $value;
            }
        });

        return $values;
    }

    /**
     * The arguments of a call with whatever stands in the place of a credential masked.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public static function masked(string $name, array $arguments): array
    {
        return array_replace($arguments, array_fill_keys(
            array_intersect(self::taken($name), array_keys($arguments)),
            SecretRedaction::REDACTED,
        ));
    }

    /**
     * A question written before the file-only contract can still hold a credential, even after a refusal.
     *
     * @param iterable<Event> $stream
     *
     * @return list<string>
     */
    public static function proposedIn(iterable $stream): array
    {
        $proposed = [];
        foreach ($stream as $event) {
            $why = $event->type === 'session.question_asked' ? $event->payload['why'] ?? null : null;
            $asked = \is_string($why) ? json_decode($why, true) : null;
            if (\is_array($asked) && \is_string($asked['operation'] ?? null) && \is_array($asked['arguments'] ?? null)) {
                array_push($proposed, ...self::of($asked['operation'], $asked['arguments']));
            }
        }

        return array_values(array_unique($proposed));
    }

    /** @return list<string> */
    private static function taken(string $name): array
    {
        foreach (self::TAKEN as $operation => $arguments) {
            if ($name === $operation || $name === McpProjector::toolName($operation)) {
                return $arguments;
            }
        }

        return [];
    }
}
