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

namespace Milpa\AppRuntime\Operations\Session;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AffirmativeAnswer;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\InvocationContext;

/**
 * The STRUCTURAL counter: the same call, allowed to be less (greenhouse decisions/0067).
 *
 * `base` is the DECLARED ceiling of the operation, written by the gate in the pause — a fact of the system, never the
 * person's payload — and what they name are the axes to lower. The effective envelope is `meet(base, theirs)`, so it
 * can only lower; and BEFORE anything is appended `effective ≤ base` is checked again on the concrete value. An
 * envelope never widens a plain yes, and one that lowers no axis is said to be one.
 */
final readonly class EnvelopeAnswer
{
    /** Hold who answers and how the session continues. */
    public function __construct(private WhoAnswers $who, private SessionContinuation $continuation)
    {
    }

    /**
     * Grant the operation a question asks for under a tightened envelope — or refuse, having written nothing.
     *
     * @param array<string, mixed> $asked the axes the person lowers, e.g. `['reversibility' => 'compensatable']`
     *
     * @return array<string, mixed>
     */
    public function tighten(SessionStore $store, string $id, AskedQuestion $question, array $asked, ?InvocationContext $caller): array
    {
        if (!$question->asksForLeave()) {
            return ['ok' => false, 'error' => 'un `envelope` sólo aprieta una pregunta de PERMISO; ésta es «' . $question->asked->id . '»'];
        }

        $fact = $question->fact;
        $operation = \is_string($fact['operation'] ?? null) ? $fact['operation'] : '';
        if ($operation === '' || !\is_array($fact['base'] ?? null)) {
            return [
                'ok' => false,
                'error' => 'esta pausa no registró el techo declarado de la operación (`base`), así que no hay contra qué hacer el meet',
                'hint' => 'es una pausa de una compuerta anterior a los sobres: contesta `answer` o `counter`',
            ];
        }

        try {
            $base = EffectProfile::fromArray($fact['base']);
            $wanted = EffectProfile::fromPartial($asked);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $envelope = $base->meet($wanted);
        // THE TRIPWIRE. `meet` is proven as an invariant and is still checked on the concrete value before anything
        // is appended: if somebody turned it into `join`, this throws and nothing is granted.
        if (!$envelope->isNoWiderThan($base)) {
            throw new \LogicException('el sobre resultó más ancho que el techo declarado; nada se otorga');
        }

        $tightened = self::lowered($base, $envelope);
        if ($tightened === []) {
            return ['ok' => false, 'error' => 'this is a plain yes: the envelope lowers no axis below the declared ceiling — answer `answer: yes`'];
        }
        if ($question->digest() !== null && !self::landsWithin($fact['composed'] ?? null, $envelope)) {
            return [
                'ok' => false,
                'error' => 'what this promotion lands is wider than that envelope, so it is not granted: answer yes to these exact changes, or no',
                'composed' => $fact['composed'] ?? null,
            ];
        }

        $who = $this->who->principal($caller);
        $store->answer($id, $question->asked->id, AffirmativeAnswer::YES, $who, WhoAnswers::process($caller));
        // A promotion's yes is admitted by its digest alone (L-D, as in a plain answer); no row grants the operation.
        if ($question->digest() === null) {
            $store->grant($id, $operation, $envelope->toArray(), [
                'base' => $base->toArray(),
                'requested' => $asked,
                'question' => $question->asked->id,
                'arguments_digest' => ConsentBridge::digest(\is_array($fact['arguments'] ?? null) ? $fact['arguments'] : []),
                'by' => $who->toArray(),
            ]);
        }

        return [
            'ok' => true,
            'session' => $id,
            'answered' => $question->asked->id,
            'granted' => $question->coveredByAYes($operation),
            'envelope' => $envelope->toArray(),
            'base' => $base->toArray(),
            'tightened' => $tightened,
            'hint' => $this->continuation->hint($id, $store),
        ];
    }

    /** @return list<string> the axes this envelope lowers below the ceiling */
    private static function lowered(EffectProfile $base, EffectProfile $envelope): array
    {
        return array_values(array_filter(
            ['mutation', 'externality', 'reversibility', 'authority', 'subject'],
            static fn (string $axis): bool => $envelope->{$axis}->weight() < $base->{$axis}->weight(),
        ));
    }

    /**
     * A PROMOTION'S QUESTION NAMES ITS BYTES (greenhouse decisions/0628), so a «yes, but…» is judged against what
     * those bytes compose to: within the envelope it is the yes; wider, or unknown, it is refused.
     */
    private static function landsWithin(mixed $composed, EffectProfile $envelope): bool
    {
        try {
            return \is_array($composed) && EffectProfile::fromArray($composed)->isNoWiderThan($envelope);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
