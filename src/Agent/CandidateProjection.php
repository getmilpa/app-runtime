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

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Support\AppRoot;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\Interfaces\Di\DIContainerInterface;

/**
 * Resolve a candidate with the same session, root and draft authorities as the invoking app.
 * Keep the two operations' validation and refusal messages distinct. An invalid request must
 * never open the session store, and only an acceptance check can ask for a draft authority.
 *
 * @internal
 */
final class CandidateProjection
{
    /**
     * Read either the current candidate or the evidence for a declared acceptance scope.
     * The session store is resolved after validation, just as it is on the native operations.
     *
     * @param array<string, mixed>      $input
     * @param \Closure(): ?SessionStore $sessions
     *
     * @return array<string, mixed>
     */
    public static function read(array $input, DIContainerInterface $container, \Closure $sessions, bool $evidence): array
    {
        $session = trim(self::field($input, 'session'));
        $workspace = self::field($input, 'workspace');
        if ($session === '' || $workspace === '' || ($evidence && !self::hasScope($input))) {
            return ['ok' => false, 'error' => $evidence
                ? 'Session, candidate workspace, test scope and screen target are required.'
                : 'Both session and workspace are required.'];
        }

        $store = $sessions();
        if ($store === null || $store->load($session) === null) {
            return ['ok' => false, 'error' => 'The requested session does not exist here.'];
        }

        return ['ok' => true, 'session' => $session] + self::project($container, $store, $session, $workspace, $evidence ? $input : null);
    }

    /**
     * Only the session id tolerates whitespace. Keep the workspace exact for native lookup.
     *
     * @param array<string, mixed> $input
     */
    private static function field(array $input, string $key): string
    {
        return \is_string($input[$key] ?? null) ? $input[$key] : '';
    }

    /** @param array<string, mixed> $input */
    private static function hasScope(array $input): bool
    {
        return \is_array($input['test'] ?? null) && \is_array($input['screen'] ?? null);
    }

    /**
     * Read the stream once and let the SDK derive the result. A null scope requests location only.
     *
     * @param array<string, mixed>|null $scope
     *
     * @return array<string, mixed>
     */
    private static function project(DIContainerInterface $container, SessionStore $store, string $session, string $workspace, ?array $scope): array
    {
        if ($scope === null) {
            $root = AppRoot::of($container, 'candidate:state');

            return CandidateState::read($root, $store->stream($session), $workspace);
        }

        $root = AppRoot::of($container, 'acceptance:evidence');
        $drafts = $container->has(ScreenDrafts::class) ? $container->get(ScreenDrafts::class) : null;

        return AcceptanceEvidence::read($root, $store->stream($session), $workspace, $scope['test'], $scope['screen'], $drafts);
    }
}
