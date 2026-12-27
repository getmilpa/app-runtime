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

use Milpa\AppRuntime\Support\AnswersAProgram;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\AppRuntime\Web\ServeAddress;
use Milpa\Console\Rendering\JsonCliRenderer;

/**
 * PHP's built-in server over `public/`, with the app's router when it ships one and enough workers that one long
 * request does not hold every other.
 *
 * WORKERS ARE VALIDATED HERE BECAUSE `php -S` DOES NOT REFUSE THEM: given `PHP_CLI_SERVER_WORKERS=1`, `0` or `abc` it
 * prints «number of workers must be larger than 1» and serves ONE request at a time — a knob that vanished looks
 * exactly like one obeyed (greenhouse evidence/1037).
 */
final readonly class HouseServer
{
    /**
     * How many requests the server answers at once when nobody says (greenhouse decisions/0504).
     *
     * The measured arm, not a derivation: with 8 the panel answered in 27 ms through a 47 s resident turn, where the
     * bare server held it the whole turn (evidence/1035, Q2). What runs out is held requests, not CPU, so a count read
     * from the cores would block a two-core VM at its second long request.
     */
    public const WORKERS = 8;

    /** The built-in server's own knob — the variable `php -S` reads to fork its workers. */
    public const WORKERS_ENV = 'PHP_CLI_SERVER_WORKERS';

    /**
     * Hold the way to the app, and how this process becomes the server.
     *
     * @param (\Closure(string, list<string>, array<string, string>): mixed)|null $become `pcntl_exec` when unsaid; it only returns when it failed
     */
    public function __construct(private HouseAccess $house, private ?\Closure $become = null)
    {
    }

    /**
     * Serve, or say why not — or, with `dry_run`, what would run.
     *
     * The server runs IN PLACE of `coa`: the signal that stops `coa` stops the server, where a child left behind by
     * `passthru` outlived SIGTERM holding the port. Nothing returns once it started — the URL is printed before, in
     * prose or, asked with `--json`, in the one line every command answers a program with. That line says `starting`
     * and not that it serves: whoever reads it asks the URL. Its `pid` is this process, which is the one to stop.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function serve(array $input): array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return ['ok' => false, 'error' => 'this app has no kernel, so there is nothing to serve yet'];
        }
        $root = $kernel->root();
        if (!is_dir($root . '/public')) {
            return ['ok' => false, 'error' => 'this app has no public/ directory to serve'];
        }
        $address = ServeAddress::fromInput($input);
        if (\is_string($address)) {
            return ['ok' => false, 'error' => $address];
        }
        if (\array_key_exists('dry_run', $input) && !\is_bool($input['dry_run'])) {
            return ['ok' => false, 'error' => 'dry_run must be true or false'];
        }
        $workers = self::workers($input);
        if (\is_string($workers)) {
            return ['ok' => false, 'error' => $workers];
        }
        $router = is_file($root . '/public/router.php') ? 'public/router.php' : null;
        $command = $address->command($router);
        $inherited = getenv(PasskeyPlugin::SERVED_ORIGINS_ENV);
        $passkeyOrigins = $address->passkeyOrigins($inherited === false ? null : $inherited);
        $shown = ($workers > 1 ? self::WORKERS_ENV . '=' . $workers . ' ' : '')
            . ServeAddress::originAssignment($passkeyOrigins) . implode(' ', $command);
        $url = $address->url();

        $facts = [
            'command' => $shown, 'url' => $url, 'host' => $address->host, 'port' => $address->port,
            'router' => $router, 'workers' => $workers, 'passkey_origins' => $passkeyOrigins,
        ];

        if (($input['dry_run'] ?? false) === true) {
            return ['ok' => true, 'dry_run' => true] + $facts;
        }

        $become = $this->become ?? (\function_exists('pcntl_exec') ? pcntl_exec(...) : null);
        if ($become === null) {
            return ['ok' => false, 'error' => 'this PHP has no pcntl, so coa cannot hand its process to the server; run it by hand', 'command' => $shown, 'url' => $url];
        }
        if (!@chdir($root)) {
            return ['ok' => false, 'error' => 'could not enter ' . $root];
        }
        // An address that is taken is refused here: the server would say so after the URL was announced, and whoever
        // had read it would be asking another program.
        $listens = @stream_socket_server('tcp://' . $address->bind(), $code, $why);
        if ($listens === false) {
            return ['ok' => false, 'error' => 'cannot listen on ' . $address->bind() . ': ' . ($why !== '' ? $why : 'the address was refused') . ' — try another --port or --host'];
        }
        fclose($listens);
        if (AnswersAProgram::asked()) {
            echo (new JsonCliRenderer())->present(['ok' => true, 'state' => 'starting', 'pid' => getmypid()] + $facts)[0] . "\n";
        } else {
            echo 'Serving ' . basename($root) . ' at ' . $url . ($router !== null ? ' (with ' . $router . ')' : '')
                . ($workers > 1 ? ', ' . $workers . ' workers' : ', one request at a time') . "\n";
            echo "Press Ctrl+C to stop.\n";
        }
        fflush(\STDOUT);
        // Only returns when the exec itself failed: from here on, this process IS the server.
        $become(\PHP_BINARY, \array_slice($command, 1), self::environment($workers, $passkeyOrigins));

        return ['ok' => false, 'error' => 'could not start ' . $shown];
    }

    /**
     * The environment the server starts in. An exec REPLACES the environment when it is given one, so the whole
     * inherited one goes along — with the workers variable set, or removed for one request at a time.
     *
     * @return array<string, string>
     */
    private static function environment(int $workers, ?string $passkeyOrigins): array
    {
        $env = getenv();
        unset($env[self::WORKERS_ENV]);
        if ($workers > 1) {
            $env[self::WORKERS_ENV] = (string) $workers;
        }
        if ($passkeyOrigins !== null) {
            $env[PasskeyPlugin::SERVED_ORIGINS_ENV] = $passkeyOrigins;
        }

        return $env;
    }

    /**
     * The worker count to serve with, or the refusal: the input first, then an inherited variable, then the default.
     *
     * The built-in server honours "4\n" as 4, so `\n?\z` keeps what `$` accepted (greenhouse decisions/0624).
     *
     * @param array<string, mixed> $input
     */
    private static function workers(array $input): int|string
    {
        if (\array_key_exists('workers', $input)) {
            $given = $input['workers'];
            if (\is_string($given) && preg_match('/\A-?\d+\n?\z/', $given) === 1) {
                $given = (int) $given;
            }
            if (!\is_int($given) || $given < 1 || $given > 256) {
                return 'workers must be an integer between 1 (one request at a time) and 256';
            }

            return $given;
        }
        $inherited = getenv(self::WORKERS_ENV);
        if ($inherited === false || $inherited === '') {
            return self::WORKERS;
        }
        if (preg_match('/\A\d+\n?\z/', $inherited) !== 1 || (int) $inherited < 2) {
            return self::WORKERS_ENV . '=' . $inherited . ' is set in this environment, and the built-in server would ignore it and serve one request at a time — unset it, or pass workers (1 for one at a time)';
        }

        return (int) $inherited;
    }
}
