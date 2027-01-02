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
use Milpa\Agent\WorkSnapshot;
use Milpa\AppRuntime\Agent\OpenTrials;
use Milpa\AppRuntime\Agent\SessionIdentity;
use Milpa\AppRuntime\Entity\EntityContract;
use Milpa\AppRuntime\Entity\EntityName;
use Milpa\AppRuntime\Entity\EntityNameIsAmbiguous;
use Milpa\AppRuntime\Policy\PolicyProvider;

/**
 * The facts a surface asks of a session or of the house's own classes, derived when they are asked and never stored.
 */
final readonly class SessionFacts
{
    /**
     * @param \Closure(): ?SessionStore                                                $sessionStore where this app keeps its sessions
     * @param \Closure(string): array{0: PolicyProvider|null, 1: SessionIdentity|null} $identity     the policy and the admission of the house at a root
     * @param (\Closure(): SessionClosure)|null                                        $closure      the verdict a leg would record now; null says nothing of it
     */
    public function __construct(private HouseAccess $house, private \Closure $sessionStore, private \Closure $identity, private ?\Closure $closure = null)
    {
    }

    /**
     * The session's work state, derived once from its own stream (D-06, greenhouse decisions/0187) — and, beside it, the
     * verdict its leg would record if it ended now, with what each objective lacks (greenhouse evidence/1324).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function workSnapshot(array $input): array
    {
        $session = self::sessionIn($input);
        if ($session === '') {
            return ['ok' => false, 'error' => 'which session? `session` is required — agent:sessions lists them'];
        }

        $store = ($this->sessionStore)();
        $loaded = $store?->load($session);
        if ($store === null || $loaded === null) {
            return ['ok' => false, 'error' => 'the session «' . $session . '» does not exist here'];
        }
        $said = WorkSnapshot::fromEvents($session, $store->stream($session))->toArray();
        $openTrials = OpenTrials::forSession($store, $session, $this->house->kernel()?->root() ?? $this->house->root());
        // Ahead of the lists, with `closure` last so bulky `closure.objectives` never crowd out compact snapshot fields under bounded windows.
        $out = $openTrials === [] ? $said : \array_slice($said, 0, 3) + ['open_trials' => $openTrials] + $said;
        if ($this->closure !== null) {
            $out['closure'] = ($this->closure)()->standing($store, $loaded);
        }

        return $out;
    }

    /**
     * The semantics of a generated entity, proven by execution (D-04, greenhouse decisions/0187).
     *
     * The name is the one every door reads (decisions/0472): a short name taught elsewhere is not refused here.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function entityContract(array $input): array
    {
        $class = \is_string($input['class'] ?? null) ? trim($input['class']) : '';
        if ($class === '') {
            return ['ok' => false, 'error' => 'which entity? `class` is required — its short name, e.g. <Entity>'];
        }

        try {
            $class = EntityName::resolve($class);
        } catch (EntityNameIsAmbiguous $ambiguous) {
            return ['ok' => false, 'error' => $ambiguous->getMessage()];
        }

        return EntityContract::of($class)?->toArray() ?? [
            'ok' => false,
            'error' => 'cannot vouch for «' . $class . '»: it is not loadable here, or has no instance property to probe — the house does not guess a semantics it did not prove. '
                . 'If it was created in an unpromoted trial workspace, check `sandbox:list` and inspect `var/trials/<workspace>/copy/...` with `source:read` or `source:page`.',
        ];
    }

    /**
     * Who the house recognizes as this session's verified owner, re-verified live at the moment asked.
     *
     * The read half of identity (greenhouse decisions/0117): enrollment and ownership WRITE facts; this READS the
     * admission. The verdict is produced here, each call, by re-verifying the stored assertion — never read from a
     * stored flag (evidence/0254) — so a surface never proclaims a grade the house did not produce.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, session?: string, verified?: bool, owner?: string|null, scopes?: list<string>, note?: string, error?: string}
     */
    public function ownerOf(array $input): array
    {
        $id = self::sessionIn($input);
        if ($id === '') {
            return ['ok' => false, 'error' => 'which session? `session` is required — agent:sessions lists them'];
        }
        $session = ($this->sessionStore)()?->load($id);
        if ($session === null) {
            return ['ok' => false, 'error' => 'the session «' . $id . '» does not exist here'];
        }

        $kernel = $this->house->kernel();
        $assertion = $session->ownershipAssertion();
        $identity = $kernel === null ? null : ($this->identity)($kernel->root())[1];
        if ($assertion === null || $identity === null) {
            return self::unrecognized($id, 'the system user — no verified owner is recognized for this session');
        }
        $facts = $identity->admit($assertion, $id);
        if ($facts === null) {
            return self::unrecognized($id, 'an ownership assertion exists but no principal is admitted — unrecognized, revoked, or the binding failed live');
        }

        return [
            'ok' => true, 'session' => $id,
            'verified' => $facts->verified, 'owner' => $facts->principal, 'scopes' => $facts->scopes,
        ];
    }

    /** @return array{ok: true, session: string, verified: false, owner: null, scopes: list<string>, note: string} */
    private static function unrecognized(string $session, string $note): array
    {
        return ['ok' => true, 'session' => $session, 'verified' => false, 'owner' => null, 'scopes' => [], 'note' => $note];
    }

    /** @param array<string, mixed> $input */
    private static function sessionIn(array $input): string
    {
        return \is_string($input['session'] ?? null) ? trim($input['session']) : '';
    }
}
