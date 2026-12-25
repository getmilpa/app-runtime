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

use Milpa\Agent\Session;
use Milpa\AppRuntime\Agent\SessionGrants;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * What the leg in progress carries for the collaborators that cannot receive it as an argument.
 *
 * `ask()` is protected and overridden by hosts, so nothing new may travel in its signature: growing it once broke every
 * override with a fatal. What the calls below it need — who called, what the session consented to, whose window is on
 * the wire — travels here, and the operation keeps it for the time of the leg.
 */
final readonly class LegScope
{
    /**
     * @param InvocationContext|null                                         $caller         who called the turn, and so who the tools it runs are executed by
     * @param ToolContext|null                                               $authority      the authority handed over with the turn; never rebuilt from attribution
     * @param string|null                                                    $session        the session whose consent governs this leg's calls
     * @param list<array<string, mixed>>                                     $decisions      what that session already decided
     * @param list<Operation>                                                $catalogue      the declared operations an intent claim is judged by; empty derives nothing
     * @param bool                                                           $readOnly       whether the request was classified as a read
     * @param string|null                                                    $intakeSession  the session whose stream records what the model is handed
     * @param list<array{role: string, content: string, class: string}>|null $declaredWindow the window that session composed
     * @param Session|null                                                   $promptSession  the session whose goal and mode the system prompt speaks for
     */
    public function __construct(
        public ?InvocationContext $caller = null,
        public ?ToolContext $authority = null,
        public ?string $session = null,
        public array $decisions = [],
        public array $catalogue = [],
        public bool $readOnly = false,
        public ?string $intakeSession = null,
        public ?array $declaredWindow = null,
        public ?Session $promptSession = null,
    ) {
    }

    /** The same scope, called by somebody else. */
    public function calledBy(?InvocationContext $caller, ?ToolContext $authority): self
    {
        return new self($caller, $authority, $this->session, $this->decisions, $this->catalogue, $this->readOnly, $this->intakeSession, $this->declaredWindow, $this->promptSession);
    }

    /**
     * The same scope, governed by one session's consent.
     *
     * @param list<array<string, mixed>> $decisions
     * @param list<Operation>            $catalogue
     */
    public function governedBy(?string $session, array $decisions, array $catalogue): self
    {
        return new self($this->caller, $this->authority, $session, $decisions, $catalogue, $this->readOnly, $this->intakeSession, $this->declaredWindow, $this->promptSession);
    }

    /**
     * The same scope, with one session's window and voice on the wire — the parent's, or a sub-agent's for its turn.
     *
     * @param list<array{role: string, content: string, class: string}>|null $declaredWindow
     */
    public function speakingFor(?string $intakeSession, ?array $declaredWindow, ?Session $promptSession): self
    {
        return new self($this->caller, $this->authority, $this->session, $this->decisions, $this->catalogue, $this->readOnly, $intakeSession, $declaredWindow, $promptSession);
    }

    /** The same scope, offered only what reads — or everything. */
    public function readingOnly(bool $readOnly): self
    {
        return new self($this->caller, $this->authority, $this->session, $this->decisions, $this->catalogue, $readOnly, $this->intakeSession, $this->declaredWindow, $this->promptSession);
    }

    /**
     * The same scope over a catalogue that grew while the leg ran.
     *
     * @param list<Operation> $catalogue
     */
    public function over(array $catalogue): self
    {
        return $this->governedBy($this->session, $this->decisions, $catalogue);
    }

    /**
     * The consent this session already collected — derived from its decisions by {@see SessionGrants}, the one derivation
     * every door shares (greenhouse evidence/0561).
     *
     * @return list<ConsentGrant>
     */
    public function grants(): array
    {
        return SessionGrants::of($this->decisions, $this->session, new \DateTimeImmutable(), $this->catalogue, $this->promptSession);
    }
}
