<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/**
 * What a confined test was judged on. An observer reports the files one run consulted, which must
 * include its requested path. Without an observer, the host uses every file of the copy it can hash:
 * more than the test read, so a file it never read can earn one more run, and never fewer.
 */
final readonly class TestInputWitness extends TrialInputWitness
{
    /**
     * Bind one run to the exact files of the open copy that its call names.
     *
     * Null leaves the failure counted with no known input, as if nothing had been observed: when the
     * call does not name this copy, since the next one may run in another; when either snapshot could
     * not be read; and when the run changed the copy, since it would look new after every failure.
     *
     * @param array<string, mixed>       $arguments the call as the caller made it, workspace included
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     */
    public static function finish(TrialWorkspace $ws, array $arguments, ?array $before, ?array $after): ?self
    {
        $files = self::files($before);
        if (($arguments['workspace'] ?? null) !== $ws->id || $files === [] || $files !== self::files($after)) {
            return null;
        }

        return new self(
            new TrialInputAttempt(bin2hex(random_bytes(16)), $ws->root, $ws->copy, 'test', $arguments),
            'known',
            array_map(static fn (string $sha): array => ['facets' => ['content'], 'before' => ['kind' => 'file', 'sha256' => $sha]], $files),
            static function () use ($ws, $files): ?bool {
                $current = self::files(FileEffectObserver::trialSnapshot($ws));

                return $current === [] ? null : $current === $files;
            },
        );
    }

    /**
     * An unfinished draft sits beside its class and is never loaded, so staging one repairs nothing yet.
     *
     * @param array<string, string>|null $snapshot
     *
     * @return array<string, string> empty when nothing was read
     */
    private static function files(?array $snapshot): array
    {
        return array_filter($snapshot ?? [], static fn (string $path): bool => !str_ends_with($path, '.milpa-part'), \ARRAY_FILTER_USE_KEY);
    }

    /** Retain the published test-only contract. */
    protected static function supports(TrialInputAttempt $attempt): bool
    {
        return $attempt->operation === 'test';
    }

    /** @param array<array-key, mixed> $inputs */
    protected static function covers(TrialInputAttempt $attempt, array $inputs): bool
    {
        $test = $attempt->arguments['path'] ?? null;

        return is_string($test) && isset($inputs[$test]);
    }
}
