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

use Milpa\EventStore\Event;

/**
 * The judge's LAST word on a test reference: the last recorded `test` call that DECLARES it and that ran.
 *
 * A todo is not done against a red judge (greenhouse decisions/0509 §4). The claim door used to accept the
 * last GREEN run declaring a reference even when a red one came after it, and the closure never asked again.
 * Both now read the same fact: of the `test` calls that declare the reference (exact equality on a recorded
 * argument, never free text), the last one that is a verdict at all —
 *
 * - GREEN: the call succeeded (`ok: true`), the rule the claim door always used;
 * - RED: the call failed AND its result says the suite ran with failures or errors — in the house
 *   (`ran`, `failures`, `errors`) or in a trial (`summary.counts`). A call that never ran — refused, malformed,
 *   a path the tool would not take — is not a judge and says nothing.
 */
final class LastTestRun
{
    /** The recorded arguments a test run declares its identity in — the family the projections document. */
    private const DECLARING = ['filter', 'path', 'name', 'class', 'artifact', 'target', 'file'];

    /**
     * The last test run declaring `$reference`, green or red, or `null` when no run declares it.
     *
     * @param iterable<Event> $stream the session's own stream, in order
     *
     * @return array{seq: int, green: bool}|null
     */
    public static function of(iterable $stream, string $reference): ?array
    {
        $last = null;
        foreach ($stream as $event) {
            if ($event->type !== 'session.tool_called' || ($event->payload['tool'] ?? null) !== 'test') {
                continue;
            }
            $arguments = \is_array($event->payload['arguments'] ?? null) ? $event->payload['arguments'] : [];
            if (!\in_array($reference, array_intersect_key($arguments, array_flip(self::DECLARING)), true)) {
                continue;
            }
            if (($event->payload['ok'] ?? null) === true) {
                $last = ['seq' => $event->seq, 'green' => true];
            } elseif (self::ranRed($event->payload['result'] ?? null)) {
                $last = ['seq' => $event->seq, 'green' => false];
            }
        }

        return $last;
    }

    /**
     * Returns the house-relative test path executed by the last green `test` call declaring `$reference`,
     * `''` when that run executed the full suite with no path selector, or `null` when no `TestHandler`
     * command receipt is recorded in `$stream`.
     *
     * @param iterable<Event> $stream the session's own stream, in order
     */
    public static function resolvedPath(iterable $stream, string $reference): ?string
    {
        $resolved = null;
        foreach ($stream as $event) {
            if ($event->type !== 'session.tool_called'
                || ($event->payload['tool'] ?? null) !== 'test'
                || ($event->payload['ok'] ?? null) !== true) {
                continue;
            }
            $arguments = \is_array($event->payload['arguments'] ?? null) ? $event->payload['arguments'] : [];
            if (!\in_array($reference, array_intersect_key($arguments, array_flip(self::DECLARING)), true)) {
                continue;
            }
            $decoded = \is_string($event->payload['result'] ?? null) ? json_decode($event->payload['result'], true) : $event->payload['result'] ?? null;
            if (!\is_array($decoded)) {
                continue;
            }
            $command = \is_string($decoded['command'] ?? null)
                ? $decoded['command']
                : (\is_string($decoded['output']['command'] ?? null) ? $decoded['output']['command'] : null);
            if ($command !== null) {
                $resolved = self::relativePathFromCommand($command, $arguments);
            }
        }

        return $resolved;
    }

    /**
     * Extracts the house-relative path from a `PhpUnitRun` command line, preserving spaces in roots and subdirectories.
     *
     * @param array<string, mixed> $arguments
     */
    private static function relativePathFromCommand(string $command, array $arguments): ?string
    {
        $marker = '/vendor/bin/phpunit --colors=never --do-not-cache-result --fail-on-empty-test-suite --cache-directory ';
        $pos = strpos($command, $marker);
        if ($pos === false) {
            return null;
        }
        $before = substr($command, 0, $pos);
        $after = substr($command, $pos + \strlen($marker));
        if (preg_match('~milpa-phpunit-cache-[0-9a-f]{12}(.*)\z~', $after, $match) !== 1) {
            return null;
        }
        $rest = $match[1];
        $filter = \is_string($arguments['filter'] ?? null) ? trim($arguments['filter']) : '';
        if ($filter !== '' && str_starts_with($rest, ' --filter ' . $filter)) {
            $rest = substr($rest, \strlen(' --filter ' . $filter));
        }
        if ($rest === '') {
            return '';
        }
        if (!str_starts_with($rest, ' ')) {
            return null;
        }
        $absolute = substr($rest, 1);
        $offset = 0;
        while (($space = strpos($before, ' ', $offset)) !== false) {
            $root = substr($before, $space + 1);
            if ($absolute === $root) {
                return '';
            }
            if (str_starts_with($absolute, $root . '/')) {
                return substr($absolute, \strlen($root) + 1);
            }
            $offset = $space + 1;
        }

        return null;
    }

    /** Whether a failed test call's result says the suite RAN and found failures or errors. */
    private static function ranRed(mixed $result): bool
    {
        $decoded = \is_string($result) ? json_decode($result, true) : $result;
        if (! \is_array($decoded)) {
            return false;
        }
        $counts = \is_array($decoded['summary']['counts'] ?? null) ? $decoded['summary']['counts']
            : (\is_array($decoded['output'] ?? null) ? $decoded['output'] : $decoded);

        return ($counts['ran'] ?? null) === true
            && ((\is_int($counts['failures'] ?? null) && $counts['failures'] > 0)
                || (\is_int($counts['errors'] ?? null) && $counts['errors'] > 0));
    }
}
