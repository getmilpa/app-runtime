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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\Live\Contracts\Tui\TerminalInterface;

/** A terminal where a scripted person types: one entry per poll, and the key that closes the screen when they are done. */
final class TypedTerminal implements TerminalInterface
{
    /** Everything the screen painted. */
    public string $painted = '';

    /** How many times it was asked after the script ended: a screen nothing closes fails instead of hanging the suite. */
    private int $beyond = 0;

    /** @param list<string|\Closure(): void> $typed what is typed at each poll, or what happens elsewhere meanwhile */
    public function __construct(private array $typed = [], private readonly string $last = "\x03")
    {
    }

    public function start(callable $onInput, callable $onResize): void
    {
    }

    public function stop(): void
    {
    }

    public function write(string $data): void
    {
        $this->painted .= $data;
    }

    public function pollInput(): string
    {
        $next = array_shift($this->typed);
        if ($next instanceof \Closure) {
            $next();

            return '';
        }

        if ($next === null && ++$this->beyond > 200) {
            throw new \RuntimeException('nobody types any more, and the screen never closed');
        }

        return $next ?? $this->last;
    }

    public function atEndOfInput(): bool
    {
        return false;
    }

    public function columns(): int
    {
        return 90;
    }

    public function rows(): int
    {
        return 20;
    }

    public function moveBy(int $lines): void
    {
    }

    public function hideCursor(): void
    {
    }

    public function showCursor(): void
    {
    }

    public function clearLine(): void
    {
    }

    public function clearFromCursor(): void
    {
    }

    public function clearScreen(): void
    {
    }

    public function setTitle(string $title): void
    {
    }
}
