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

namespace Milpa\AppRuntime\Web;

use Milpa\Support\ShellArgument;

/**
 * The address PHP binds and the URL a browser opens can have different hosts.
 *
 * @internal
 */
final readonly class ServeAddress
{
    private function __construct(public string $host, public int $port)
    {
    }

    /**
     * Parse a server address or return the refusal. Only omitted inputs get defaults, except a blank host.
     *
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $input): self|string
    {
        if (\array_key_exists('host', $input) && !\is_string($input['host'])) {
            return 'the host must be a string: an address or a name';
        }
        $host = trim($input['host'] ?? '');
        if ($host === '') {
            $host = '127.0.0.1';
        }
        // Both PHP's server and a URL need brackets around an IPv6 literal.
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        if (!self::validHost($host)) {
            return 'the host must be an address (IPv6 in brackets, e.g. [::1]) or a name, not «' . $host . '»';
        }

        $port = \array_key_exists('port', $input) ? $input['port'] : 8000;
        // The built-in server honours "4\n" as 4 (greenhouse decisions/0624).
        if (\is_string($port) && preg_match('/\A-?\d+\n?\z/', $port) === 1) {
            $port = (int) $port;
        }
        if (!\is_int($port)) {
            return 'the port must be an integer between 1 and 65535';
        }
        if ($port < 1 || $port > 65535) {
            return 'the port must be between 1 and 65535';
        }

        return new self($host, $port);
    }

    private static function validHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false;
        }

        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]{0,63}\z/', $host) === 1;
    }

    /** What the server is told to listen on. */
    public function bind(): string
    {
        return $this->host . ':' . $this->port;
    }

    /**
     * Build the server argument vector, including the router only when the house supplies one.
     *
     * @return list<string>
     */
    public function command(?string $router): array
    {
        // THE HOUSE CHANGES UNDER ITS SERVER, so the server looks at every request (greenhouse decisions/0506).
        // `php -S` is a web SAPI to OPcache (`opcache.enable`, not `enable_cli`), which revalidates a file at
        // most every `revalidate_freq` seconds — 2 by default: after a promotion written by another process
        // (the resident's `coa`), the server answered with the OLD code for ~2.35 s (evidence/1038, o4). At 0
        // it stats each file per request instead; a file younger than `file_update_protection` (2 s) is never
        // cached at all, so a same-second rewrite is not kept either.
        $command = [\PHP_BINARY, '-d', 'opcache.revalidate_freq=0', '-S', $this->bind(), '-t', 'public'];
        if ($router !== null) {
            $command[] = $router;
        }

        return $command;
    }

    /** Open local binds at the relying-party host declared by the identity capability. */
    public function url(): string
    {
        $host = $this->isLocal() ? 'localhost' : $this->host;

        return 'http://' . $host . ':' . $this->port . '/';
    }

    /** Keep the serving process's exact origin order and append only the local URL we advertise. */
    public function passkeyOrigins(?string $inherited): ?string
    {
        if (!$this->isLocal()) {
            return $inherited;
        }

        // Same separators as PasskeyPlugin::servedOrigins(). Validation remains with the relying party.
        $origins = preg_split('/[\s,]+/', $inherited ?? '', -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $origins[] = rtrim($this->url(), '/');

        return implode(',', array_unique($origins));
    }

    /** Render one pasteable assignment, quoting inherited values that contain shell syntax. */
    public static function originAssignment(?string $origins): string
    {
        if ($origins === null) {
            return '';
        }
        $value = preg_match('~\A[A-Za-z0-9.,:/_-]+\z~', $origins) ? $origins : ShellArgument::quote($origins);

        return PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $value . ' ';
    }

    private function isLocal(): bool
    {
        return \in_array(strtolower($this->host), ['0.0.0.0', '127.0.0.1', '[::1]', '[::]', 'localhost'], true);
    }
}
