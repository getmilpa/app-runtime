<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Console;

use Milpa\Command\Consent\OperationId;
use Milpa\Command\Operation;

/**
 * Which operations one `coa mcp` server offers: all of them, the ones of the app's own domain, or the ones named.
 *
 * It is chosen with `--profile=all|domain` and `--only=orders:list,stock:count`, or in `config/mcp.php`
 * (`['profile' => 'domain', 'only' => ['orders:list']]`). With any flag the file is not read: whoever starts this
 * server says the whole choice. With neither, every operation is offered, as always. Both together narrow twice: a
 * name has to be in the profile.
 *
 * A choice that cannot be read is refused, never taken for «all»: a mistyped flag that is ignored looks exactly like
 * one that was obeyed, and offers a model everything somebody meant to leave out.
 */
final readonly class McpSelection
{
    public const ALL = 'all';
    public const DOMAIN = 'domain';

    /** The file an app writes its choice in, relative to its root. */
    public const FILE = 'config/mcp.php';

    /**
     * @param string            $profile {@see ALL} or {@see DOMAIN}
     * @param list<string>|null $only    the names to offer, or null for every one of the profile
     * @param list<string>      $flags   the flags it was chosen with, for the process that boots the kernel
     */
    private function __construct(public string $profile, public ?array $only, public array $flags)
    {
    }

    /**
     * What was chosen, by the flags of the command or by the file of the app.
     *
     * @param list<string> $flags what follows `mcp` in the command
     *
     * @throws \InvalidArgumentException when the choice cannot be read
     */
    public static function of(array $flags, string $root): self
    {
        $flags = array_values(array_filter($flags, static fn (string $flag): bool => $flag !== '--child'));
        if ($flags !== []) {
            $said = self::said($flags);

            return new self(self::profile($said['profile'] ?? self::ALL), isset($said['only']) ? self::names(explode(',', $said['only'])) : null, $flags);
        }
        $file = $root . '/' . self::FILE;
        if (!is_file($file)) {
            return new self(self::ALL, null, []);
        }
        try {
            return self::written(require $file);
        } catch (\InvalidArgumentException $unreadable) {
            throw new \InvalidArgumentException(self::FILE . ': ' . $unreadable->getMessage(), 0, $unreadable);
        }
    }

    /** Whether it leaves anything out. */
    public function narrows(): bool
    {
        return $this->profile !== self::ALL || $this->only !== null;
    }

    /**
     * The operations of the house this choice offers.
     *
     * @param list<Operation>          $operations everything the house declares
     * @param \Closure(): list<string> $domain     the names the app's own providers declare, asked only for that profile
     * @param list<string>             $registered the tools a plugin put in the registry by itself, with no operation
     *                                             behind them: they are the app's, and can be named like any other
     *
     * @return array{0: list<Operation>, 1: list<string>} the operations, and which of the tools registered apart
     *
     * @throws \InvalidArgumentException when a name is of nothing this server could offer
     */
    public function among(array $operations, \Closure $domain, array $registered): array
    {
        $offered = $operations;
        if ($this->profile === self::DOMAIN) {
            $names = $domain();
            $offered = array_values(array_filter($operations, static fn (Operation $operation): bool => \in_array($operation->name, $names, true)));
        }
        if ($this->only === null) {
            return [$offered, $registered];
        }
        $chosen = $tools = [];
        foreach ($this->only as $name) {
            $id = new OperationId($name);
            $isIt = static fn (Operation $operation): bool => $id->is($operation->name);
            $named = array_filter($offered, $isIt);
            $apart = array_values(array_filter($registered, $id->is(...)));
            if ($named === [] && $apart === []) {
                throw new \InvalidArgumentException(array_filter($operations, $isIt) === []
                    ? "`only` names «{$name}», and this app has no operation called that."
                    : "`only` names «{$name}», which is no operation of the profile `{$this->profile}`.");
            }
            if ($apart === [] && array_filter($named, static fn (Operation $operation): bool => $operation->supportsSurface('mcp')) === []) {
                throw new \InvalidArgumentException("`only` names «{$name}», which is not offered over MCP.");
            }
            $chosen += $named;
            $tools = [...$tools, ...$apart];
        }

        return [array_values($chosen), array_values(array_unique($tools))];
    }

    /** What it left in place, for a person: how many of the tools, and by which choice. */
    public function sentence(int $offered, int $of): string
    {
        return \sprintf('%d of %d tools offered (profile %s%s)', $offered, $of, $this->profile, $this->only === null ? '' : ', only ' . implode(', ', $this->only));
    }

    /**
     * The value of each flag.
     *
     * @param list<string> $flags
     *
     * @return array{profile?: string, only?: string}
     */
    private static function said(array $flags): array
    {
        $examples = ['profile' => 'domain', 'only' => 'orders:list,stock:count'];
        $said = [];
        foreach ($flags as $flag) {
            $parts = explode('=', $flag, 2);
            $name = $parts[0];
            $value = $parts[1] ?? null;
            $key = substr($name, 2);
            if (!str_starts_with($name, '--') || !isset($examples[$key])) {
                throw new \InvalidArgumentException("`{$flag}` is no flag of `mcp`: it takes --profile= and --only=.");
            }
            if ($value === null) {
                throw new \InvalidArgumentException("`{$name}` takes its value after an equals sign: {$name}={$examples[$key]}.");
            }
            if (isset($said[$key])) {
                throw new \InvalidArgumentException("`{$name}` was given twice, and only one can be obeyed.");
            }
            $said[$key] = $value;
        }

        return $said;
    }

    /** The choice an app wrote in its file. */
    private static function written(mixed $config): self
    {
        if (!\is_array($config)) {
            throw new \InvalidArgumentException('it has to return an array.');
        }
        foreach (array_keys($config) as $key) {
            if ($key !== 'profile' && $key !== 'only') {
                throw new \InvalidArgumentException("`{$key}` is not read: it takes `profile` and `only`.");
            }
        }
        $profile = $config['profile'] ?? self::ALL;
        $only = $config['only'] ?? null;
        if (!\is_string($profile)) {
            throw new \InvalidArgumentException('`profile` is a text, `all` or `domain`.');
        }
        if ($only !== null && (!\is_array($only) || array_filter($only, \is_string(...)) !== $only)) {
            throw new \InvalidArgumentException('`only` is a list of names of operations.');
        }

        return new self(self::profile($profile), $only === null ? null : self::names(array_values($only)), []);
    }

    private static function profile(string $profile): string
    {
        return \in_array($profile, [self::ALL, self::DOMAIN], true)
            ? $profile
            : throw new \InvalidArgumentException("«{$profile}» is no profile of an MCP server: say `all` or `domain`.");
    }

    /**
     * @param list<string> $names
     *
     * @return non-empty-list<string>
     */
    private static function names(array $names): array
    {
        $names = array_map(trim(...), $names);
        if ($names === [] || $names === ['']) {
            throw new \InvalidArgumentException('`only` names no operation. Leave it out to offer all of them.');
        }
        if (\in_array('', $names, true)) {
            throw new \InvalidArgumentException('`only` has a blank name in it.');
        }

        return $names;
    }
}
