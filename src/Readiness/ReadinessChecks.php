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

use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;

/**
 * Who can tell, by the name of a condition, whether it holds in this house now (greenhouse decisions/0674).
 *
 * An operation only NAMES what it needs, in `Operation::$preconditions`: a declaration carries no code. Whoever brings
 * the capability registers here how to tell, in its `boot()` — before any early return, because a capability that did
 * not mount is the one that has something to say:
 *
 *     ReadinessChecks::in($container)->register('mail.queue_open', static fn (): ?array => $queue->open()
 *         ? null
 *         : ['reason' => 'the queue is paused', 'remedy' => 'run `queue:resume`']);
 *
 * A check looks at this process and this disk, never at a network: it runs each time a catalogue is shown and each time
 * a leg starts. Its remedy names a key or a step, never a value. A condition with no check here is one the operation
 * judges by itself on each call — an argument, a grant — and is not a fact about the house.
 */
final class ReadinessChecks
{
    /** @var array<string, \Closure(): mixed> what each one answers is looked at, not believed */
    private array $checks = [];

    /** The checks of the house of `$container`, created and registered there when nobody has yet. */
    public static function in(DIContainerInterface $container): self
    {
        $known = $container->has(self::class) ? $container->get(self::class) : null;
        if ($known instanceof self) {
            return $known;
        }
        $checks = new self();
        $container->registerService(self::class, $checks);

        return $checks;
    }

    /** Whether somebody already said how to tell this one. */
    public function knows(string $condition): bool
    {
        return isset($this->checks[$condition]);
    }

    /**
     * Say how to tell whether a condition holds; a second check under one name is refused.
     *
     * @param \Closure(): (array{reason: string, remedy?: ?string}|null) $check null when it holds, and otherwise why not
     */
    public function register(string $condition, \Closure $check): void
    {
        if ($this->knows($condition)) {
            throw new \InvalidArgumentException("a check of «{$condition}» is already registered");
        }
        $this->checks[$condition] = $check;
    }

    /**
     * The state of these operations now. Each condition is asked once, whoever needs it.
     *
     * @param list<Operation> $operations
     * @param string|null     $root       the house, whose secrets and whose path stay out of what is said
     */
    public function of(array $operations, ?string $root): HouseReadiness
    {
        $asked = [];
        $states = [];
        foreach ($operations as $operation) {
            $state = ReadinessState::Operative;
            $missing = [];
            foreach ($operation->preconditions as $condition) {
                if (!$this->knows($condition->name)) {
                    continue;
                }
                [$found, $lacks] = $asked[$condition->name] ??= $this->ask($condition->name, $root);
                if ($lacks !== null) {
                    $missing[] = $lacks;
                    // What is known to be missing decides, whatever else could not be asked.
                    $state = $state === ReadinessState::Inoperative ? $state : $found;
                }
            }
            $states[$operation->name] = new Readiness($state, $missing);
        }

        return new HouseReadiness($states);
    }

    /**
     * Ask one check. A check that breaks says nothing of the capability, so it is never read as a missing one; and what
     * it threw is not repeated, because a message can carry a value or a path of this machine.
     *
     * @return array{0: ReadinessState, 1: array{condition: string, reason: string, remedy: ?string}|null}
     */
    private function ask(string $condition, ?string $root): array
    {
        try {
            $said = ($this->checks[$condition])();
            if ($said === null) {
                return [ReadinessState::Operative, null];
            }
            $reason = \is_array($said) ? $said['reason'] ?? null : null;
            $remedy = \is_array($said) ? $said['remedy'] ?? null : null;
            if (!\is_string($reason) || trim($reason) === '' || !($remedy === null || \is_string($remedy)) || !mb_check_encoding([$reason, (string) $remedy], 'UTF-8')) {
                throw new \UnexpectedValueException('a check answers null, or a reason and a remedy, in text');
            }

            return [ReadinessState::Inoperative, [
                'condition' => $condition,
                'reason' => self::sayable($reason, $root),
                'remedy' => $remedy === null ? null : self::sayable($remedy, $root),
            ]];
        } catch (\Throwable $broken) {
            return [ReadinessState::Unknown, [
                'condition' => $condition,
                'reason' => 'its check failed (' . get_debug_type($broken) . '), so nobody here can tell',
                'remedy' => null,
            ]];
        }
    }

    /** One line, without a secret of the house and without where on this machine the house lives. */
    private static function sayable(string $text, ?string $root): string
    {
        $said = SecretRedaction::inText(trim((string) preg_replace('/\s+/', ' ', $text)), $root);

        $trimmed = $root === null ? '' : rtrim($root, '/');

        return \strlen($trimmed) < 2 ? $said : str_replace($trimmed, '.', $said);
    }
}
