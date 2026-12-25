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
use Milpa\AiGateway\OptionTable;
use Milpa\AppRuntime\Agent\LegWindow;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\ToolRuntime\Gate\ToolCallGate;

/**
 * One leg while it is being prepared, run and reported: what its entry admitted, and what each phase adds to it.
 *
 * It lives for one leg and is handed from phase to phase; nothing else holds it. A store implies a session — an empty
 * id is given a name at the entry — so «is there a session» is asked of {@see self::$store} alone.
 */
final class Leg
{
    /** @var array<int, array{role: string, content: string}> what the model is told was already said */
    public array $history = [];

    /** @var list<array{role: string, content: string, class: string}>|null the same window, as the session composed it */
    public ?array $declaredWindow = null;

    /** Whether the window was compacted before this leg asked. */
    public bool $compacted = false;

    /** @var list<array<string, mixed>> what the session had decided when the leg was seated */
    public array $decisions = [];

    /** @var list<Operation> the tools that exist only inside this session */
    public array $sessionTools = [];

    /** The session's own gate: it judges AND records, and can ask what an answer put in prose. */
    public ?SessionToolGate $sessionGate = null;

    /** Who judges each call — the session's gate, or a second reader around it. */
    public ?ToolCallGate $gate = null;

    /** Where a withdrawn tool leaves the catalogue. */
    public ?OptionTable $table = null;

    /** What the request was read as ({@see RequestClassifier}). */
    public string $classifier = 'off';

    /** The steps taken so far. */
    public int $taken = 0;

    /** What the model answered. */
    public string $answer = '';

    /**
     * @param array<string, mixed>                                             $input  what the caller asked for, as it arrived
     * @param InvocationContext|null                                           $caller who called the turn
     * @param string                                                           $prompt what the model is asked, which later phases frame
     * @param array{declared: string, before: string, effective: string}|null  $memory the memory this leg declared
     * @param LegWindow|null                                                   $window its share of the context window, when one is known
     * @param int                                                              $steps  its step ceiling
     * @param list<array{operation: string, arguments: array<string, string>}> $grants the consent seeded at launch
     */
    public function __construct(
        public readonly array $input,
        public readonly ?InvocationContext $caller,
        public string $prompt,
        public readonly ?array $memory,
        public readonly ModelCredential $credential,
        public readonly ?LegWindow $window,
        public int $steps,
        public readonly array $grants,
        public readonly ?SessionStore $store,
        public readonly string $session,
        public readonly LegDeclarations $declared,
    ) {
    }
}
