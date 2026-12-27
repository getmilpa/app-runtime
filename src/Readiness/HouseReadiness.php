<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Readiness;

/**
 * The state of every operation of a house, read at one moment — what each surface shows in its own spelling.
 *
 * It keeps names, conditions, reasons and remedies, and nothing of a call: it can be written in a log as it is.
 */
final readonly class HouseReadiness
{
    /** How the line begins that a leg's prompt says of what cannot work here yet. */
    public const NOT_WORKING = 'Announced by this house and not offered now, because something they need is missing: ';

    /** @param array<string, Readiness> $states by the name of the operation */
    public function __construct(private array $states)
    {
    }

    /**
     * The same states under the names a surface uses.
     *
     * Two names can become one there. The one that cannot work never hides the one that can.
     *
     * @param \Closure(string): string $spelling
     */
    public function named(\Closure $spelling): self
    {
        $named = [];
        foreach ($this->states as $name => $readiness) {
            $said = $spelling($name);
            if (!isset($named[$said]) || $readiness->state !== ReadinessState::Inoperative) {
                $named[$said] = $readiness;
            }
        }

        return new self($named);
    }

    /**
     * Only these operations.
     *
     * @param \Closure(string): bool $kept
     */
    public function only(\Closure $kept): self
    {
        return new self(array_filter($this->states, $kept, \ARRAY_FILTER_USE_KEY));
    }

    /** The state of one operation, or null when nobody here declares it. */
    public function of(string $name): ?Readiness
    {
        return $this->states[$name] ?? null;
    }

    /**
     * The names of the operations in that state, in the catalogue's order.
     *
     * @return list<string>
     */
    public function in(ReadinessState $state): array
    {
        return array_keys(array_filter($this->states, static fn (Readiness $readiness): bool => $readiness->state === $state));
    }

    /**
     * What the operations in that state lack, each cause once with every operation that lacks it.
     *
     * @return list<array{condition: string, reason: string, remedy: ?string, operations: list<string>}>
     */
    public function causes(ReadinessState $state): array
    {
        $causes = [];
        foreach ($this->in($state) as $name) {
            foreach ($this->states[$name]->missing as $missing) {
                $key = serialize($missing);
                $causes[$key] ??= $missing + ['operations' => []];
                $causes[$key]['operations'][] = $name;
            }
        }

        return array_values($causes);
    }

    /** What a model is told of the operations it is not offered for this: one line with the remedy, or nothing. */
    public function sentence(): string
    {
        $said = array_map(static fn (array $cause): string => \sprintf(
            '%s (%s: %s%s)',
            implode(', ', $cause['operations']),
            $cause['condition'],
            $cause['reason'],
            $cause['remedy'] === null ? '' : ' — remedy: ' . $cause['remedy'],
        ), $this->causes(ReadinessState::Inoperative));

        return $said === [] ? '' : self::NOT_WORKING . implode('; ', $said)
            . '. If the work needs one of them, say which and propose its remedy: they are offered in a later leg, once it is applied.';
    }

    /**
     * The three lists, by the word of each state: what a document and a log keep.
     *
     * @return array{operativa: list<string>, inoperante: list<array{name: string, missing: list<array{condition: string, reason: string, remedy: ?string}>}>, desconocida: list<array{name: string, missing: list<array{condition: string, reason: string, remedy: ?string}>}>}
     */
    public function toArray(): array
    {
        $rows = fn (ReadinessState $state): array => array_map(
            fn (string $name): array => ['name' => $name, 'missing' => $this->states[$name]->missing],
            $this->in($state),
        );

        return [
            ReadinessState::Operative->value => $this->in(ReadinessState::Operative),
            ReadinessState::Inoperative->value => $rows(ReadinessState::Inoperative),
            ReadinessState::Unknown->value => $rows(ReadinessState::Unknown),
        ];
    }
}
