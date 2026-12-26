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

use Milpa\Agent\Session;
use Milpa\Agent\SessionPolicy;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/**
 * Builds and records the questions a person must answer before a session tool can proceed.
 *
 * @internal
 */
final readonly class SessionGateQuestions
{
    public function __construct(
        private SessionStore $sessions,
        private Session $session,
        private SessionPolicy $policy,
        private ?\DateInterval $permissionWindow = null,
        private ?string $houseRoot = null,
        private ?TrialRouter $trialRouter = null,
    ) {
    }

    /**
     * Apply the host's permission window when the question is raised.
     *
     * @param array<string, mixed> $arguments
     */
    public function permission(string $operation, array $arguments): \Milpa\Agent\PendingQuestion
    {
        return $this->policy->permissionQuestion($operation, $arguments, $this->expiresAt());
    }

    /**
     * Ask about the exact unnamed value and retain the arguments the person is confirming.
     *
     * @param array<string, mixed> $arguments
     */
    public function target(Operation $operacion, array $arguments, string $valor): \Milpa\Agent\PendingQuestion
    {
        $keptArguments = SecretRedaction::inResult($arguments, $this->houseRoot);

        return new \Milpa\Agent\PendingQuestion(
            id: 'intent-' . substr(sha1($operacion->name . '|' . $valor), 0, 12),
            question: "The request does not name «{$valor}». Confirm {$operacion->name} on «{$valor}»?" . $this->whatAYesDoes($keptArguments),
            options: AffirmativeAnswer::OPTIONS,
            why: json_encode(
                ['operation' => $operacion->name, 'arguments' => \is_array($keptArguments) ? $keptArguments : $arguments],
                \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            ) ?: null,
            expiresAt: $this->expiresAt()?->format(\DateTimeInterface::ATOM),
            reason: 'target_not_named',
        );
    }

    /**
     * La misma pregunta, con la operación y los argumentos guardados como dato — y, desde los sobres
     * (decisions/0067), el techo declarado y lo que esta llamada compuso.
     *
     * @param array<string, mixed>       $arguments
     * @param array<string, mixed>|null  $base      el techo DECLARADO de la operación (`EffectProfile::toArray()`)
     * @param array<string, mixed>|null  $composed  lo que ESTA llamada compuso, para apretar desde un hecho visto
     * @param array<string, string>|null $cambios   el diff que una promoción aplicaría (path => added|modified|deleted)
     * @param array<string, mixed>|null  $details   the promotion manifest or the explicit target confirmation
     */
    public function withFact(
        \Milpa\Agent\PendingQuestion $pregunta,
        string $operacion,
        array $arguments,
        ?array $base = null,
        ?array $composed = null,
        ?array $cambios = null,
        ?string $because = null,
        ?array $details = null,
    ): \Milpa\Agent\PendingQuestion {
        $keptArguments = SecretRedaction::inResult($arguments, $this->houseRoot);
        $hecho = ['operation' => $operacion, 'arguments' => \is_array($keptArguments) ? $keptArguments : $arguments];
        // What a promotion lands, beside the arguments like `cambios` (greenhouse decisions/0628): the digest the
        // yes is bound to, each changed file as the person reads it, and what the house recorded of the trial.
        if ($details !== null) {
            $hecho += $details;
        }
        if ($base !== null) {
            $hecho['base'] = $base;
        }
        if ($composed !== null) {
            $hecho['composed'] = $composed;
        }
        // The diff rides ALONGSIDE the arguments, never inside them: the grant reads `arguments`
        // (decisions/0031), so `cambios` is display for the human and cannot pollute what is granted.
        if ($cambios !== null && $cambios !== []) {
            $hecho['cambios'] = $cambios;
        }
        // Why the house asks about work a mode would have carried on with (greenhouse decisions/0588): beside
        // the arguments, for the person, never inside them.
        if ($because !== null) {
            $hecho['because'] = $because;
        }

        return new \Milpa\Agent\PendingQuestion(
            id: $pregunta->id,
            // …AND WHAT A YES DOES (greenhouse decisions/0600): the house runs the call, so the question says so.
            question: $pregunta->question . $this->whatAYesDoes($keptArguments),
            // THIS GATE READS THE ANSWER, SO THIS GATE SAYS WHICH ONES IT OFFERS (greenhouse decisions/0518):
            // a permission question offers `yes`/`no` whatever milpa/agent release drafted it — agent ≤0.51.1
            // still drafts «sí» — so the wire does not depend on the order two packages are released in.
            options: $pregunta->reason === 'permission' ? AffirmativeAnswer::OPTIONS : $pregunta->options,
            why: json_encode($hecho, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: $pregunta->why,
            expiresAt: $pregunta->expiresAt,
            reason: $pregunta->reason,
        );
    }

    /** Apenda la pregunta —la sesión queda esperando— y devuelve lo que se le dice a quien preguntó. */
    public function pause(\Milpa\Agent\PendingQuestion $pregunta): string
    {
        $redactedQuestion = SecretRedaction::inText($pregunta->question, $this->houseRoot);
        $redactedWhy = $pregunta->why !== null
            ? SecretRedaction::inText($pregunta->why, $this->houseRoot)
            : null;
        if ($redactedQuestion !== $pregunta->question || $redactedWhy !== $pregunta->why) {
            $pregunta = new \Milpa\Agent\PendingQuestion(
                id: $pregunta->id,
                question: $redactedQuestion,
                options: $pregunta->options,
                why: $redactedWhy,
                expiresAt: $pregunta->expiresAt,
                reason: $pregunta->reason,
            );
        }

        $this->sessions->ask($this->session->id, $pregunta);

        $linea = $pregunta->question;
        if ($pregunta->why !== null) {
            // LA PROYECCIÓN LEE EL ÁTOMO, no lo escupe. `why` guarda el hecho —operación y
            // argumentos— para que nadie tenga que reconstruirlo del texto; lo que el humano
            // necesita ver es CON QUÉ, no el sobre en el que viaja. Volcar el JSON entero convertía
            // una pregunta legible en un dump, que es la proyección comiéndose al átomo.
            $linea .= "\n  con: " . self::conQué($pregunta->why);
        }
        // AQUÍ NO SE DICE CÓMO CONTESTAR, y antes sí: la línea `contesta con: coa agent:answer …`
        // viajaba dentro del texto de la pausa, así que aparecía TAMBIÉN dentro del TUI — una
        // instrucción de shell en una superficie donde se contesta con Enter, mandando a la gente
        // fuera de la pantalla donde ya le estaban preguntando.
        //
        // La pregunta y sus opciones son del dominio; **cómo se contesta es de cada superficie**. La
        // CLI lo pone en su `hint`, que es el campo que existe para eso; el TUI pinta su widget.
        return $linea;
    }

    /**
     * The diff a promotion would apply, or `null` when this pause is not a promotion.
     *
     * Read live from the trial named in the arguments (greenhouse decisions/0069): the human sees
     * what enters at the moment of authorising it, and the house — not the model — puts it there.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, string>|null
     */
    public function promotionChanges(string $operation, array $arguments): ?array
    {
        if ($operation !== 'sandbox:promote' || $this->trialRouter === null) {
            return null;
        }
        $workspace = $arguments['workspace'] ?? null;
        if (! \is_string($workspace) || $workspace === '') {
            return null;
        }

        $cambios = $this->trialRouter->diffForWorkspace($workspace);

        return $cambios === [] ? null : $cambios;
    }

    /**
     * What a yes does, said in the question itself — where it is true (greenhouse decisions/0600).
     *
     * The house takes up the call a person said yes to ({@see AnsweredCall}): «the agent will run it» stopped being
     * what happens, so the question says who will. It is true of a session a SEAT runs — the one whose next leg the
     * house opens with the call. A session a person drives with their own key is not taken up, and neither is one
     * of a house this gate cannot read: there the question stays as it was. What asks for a signature never passes
     * here: it is not answered, it is signed.
     *
     * Nor is it true of a call the question keeps without a secret it carried ({@see AnsweredCall}): that one says so.
     */
    private function whatAYesDoes(mixed $keptArguments): string
    {
        if (SecretRedaction::marks($keptArguments)) {
            return ' A yes will not run it: its arguments are kept without a secret, and running them would write «' . SecretRedaction::REDACTED . '» in its place.';
        }
        if ($this->houseRoot === null) {
            return '';
        }

        return SeatFrontier::forRoot($this->houseRoot, $this->sessions)->seatOf($this->session->id) === null ? '' : ' If you say yes, the house runs it.';
    }

    /** Cuándo vence la pregunta que se está por hacer, o `null` si el host no puso plazo. */
    private function expiresAt(): ?\DateTimeImmutable
    {
        return $this->permissionWindow === null
            ? null
            : (new \DateTimeImmutable())->add($this->permissionWindow);
    }

    /** Lo que un humano necesita leer de un hecho que trae más de lo que le importa. */
    private static function conQué(?string $why): string
    {
        $hecho = json_decode((string) $why, true);
        if (! \is_array($hecho) || ! \array_key_exists('arguments', $hecho)) {
            return (string) $why;
        }

        return json_encode($hecho['arguments'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)
            ?: (string) $why;
    }
}
