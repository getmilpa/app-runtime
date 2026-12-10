<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\RemoteOperationSigner;
use Milpa\Console\SigningFailure;
use PHPUnit\Framework\TestCase;

/**
 * THE HOUSE SIGNS THROUGH THE HOST (greenhouse decisions/0611, decided by Rod 2026-10-10, option (b)).
 *
 * A contained house holds no private key: this signer hands the operation to the host over the socket and returns the
 * payload and signature the host made; the house then verifies. This tests the house side's half of the socket
 * contract (v1) — what it sends, what it accepts, and that every «nothing was signed» names its own reason, so a
 * keyless-by-design house never sends a person hunting for a key. The host's approval and the end-to-end verification
 * are measured under xvfb in the Desktop PR; the structural round-trip is pinned in {@see TheRemoteSignersCanonicalSurvivesANonPhpEncoderTest}.
 */
final class RemoteOperationSignerTest extends TestCase
{
    /** A transport that answers with one JSON line (the host replied). */
    private function answering(string $line): callable
    {
        return static fn (string $request): array => ['outcome' => 'answered', 'line' => $line];
    }

    public function testItReturnsThePayloadAndSignatureTheHostMade(): void
    {
        $signer = new RemoteOperationSigner('/unused.sock', $this->answering((string) json_encode([
            'version' => 1, 'ok' => true, 'payload' => 'CANONICAL-BYTES', 'signature' => "-----BEGIN PGP SIGNATURE-----\n...",
        ])));

        $signed = $signer->sign('capabilities:enable', ['capability' => 'milpa/admin'], 'labhouse', 1_760_000_000);

        self::assertSame(['CANONICAL-BYTES', "-----BEGIN PGP SIGNATURE-----\n..."], $signed);
        self::assertNull($signer->whyNotSigned(), 'a call that signed has nothing to explain');
    }

    public function testItSendsVersionOperationArgumentsAndHostButNoTimestamp(): void
    {
        $seen = null;
        $signer = new RemoteOperationSigner('/unused.sock', function (string $request) use (&$seen): array {
            $seen = json_decode($request, true);

            return ['outcome' => 'answered', 'line' => (string) json_encode(['version' => 1, 'ok' => true, 'payload' => 'P', 'signature' => 'S'])];
        });

        $signer->sign('plugins:register', ['plugin' => 'Notes'], 'labhouse', 1_760_000_000);

        self::assertSame(1, $seen['version'] ?? null, 'the request carries the protocol version so the host and the house can move apart');
        self::assertSame('plugins:register', $seen['operation'] ?? null);
        self::assertSame(['plugin' => 'Notes'], $seen['arguments'] ?? null, 'the exact arguments — what is signed is what is shown (0611 (b))');
        self::assertSame('labhouse', $seen['host'] ?? null);
        self::assertArrayNotHasKey('now', $seen, 'the house sends NO timestamp: the host stamps issuedAt with its own clock (0611)');
    }

    public function testThePersonDecliningIsNullAndCarriesTheHostsReason(): void
    {
        // A refusal carries a payload and signature ON PURPOSE: `ok:false` alone must refuse, so the house never signs
        // over a «no» a host dressed up with leftover bytes.
        $signer = new RemoteOperationSigner('/unused.sock', $this->answering((string) json_encode([
            'version' => 1, 'ok' => false, 'why' => 'the operator pressed Deny', 'payload' => 'P', 'signature' => 'S',
        ])));

        self::assertNull($signer->sign('capabilities:enable', ['capability' => 'milpa/admin'], 'h', 1));
        $why = $signer->whyNotSigned();
        self::assertSame(SigningFailure::NOT_GIVEN, $why?->kind);
        self::assertStringContainsString('the operator pressed Deny', $why?->reason ?? '', 'the host\'s own reason reaches the person');
    }

    public function testAnUnreachableHostIsNullAndTellsThePersonTheHostNotAKey(): void
    {
        $signer = new RemoteOperationSigner('/run/milpa-sign.sock', static fn (string $r): array => ['outcome' => 'unreachable', 'line' => null]);

        self::assertNull($signer->sign('capabilities:enable', [], 'h', 1));
        $why = $signer->whyNotSigned();
        self::assertStringContainsString('did not answer on its socket', $why?->reason ?? '');
        self::assertStringContainsString('/run/milpa-sign.sock', $why?->reason ?? '', 'it names the socket, not a missing key');
        self::assertStringContainsString('Desktop is running', implode(' ', $why?->remedy ?? []), 'the remedy is to start the host, never to make a key');
    }

    public function testATimeoutIsNullAndSaysNoOneApproved(): void
    {
        $signer = new RemoteOperationSigner('/unused.sock', static fn (string $r): array => ['outcome' => 'timeout', 'line' => null], 90);

        self::assertNull($signer->sign('capabilities:enable', [], 'h', 1));
        $why = $signer->whyNotSigned();
        self::assertSame(SigningFailure::NOT_GIVEN, $why?->kind);
        self::assertStringContainsString('90s', $why?->reason ?? '', 'it names the window that closed');
        self::assertStringContainsString('approve', implode(' ', $why?->remedy ?? []));
    }

    public function testAProtocolMismatchIsRefused(): void
    {
        $signer = new RemoteOperationSigner('/unused.sock', $this->answering((string) json_encode([
            'version' => 2, 'ok' => true, 'payload' => 'P', 'signature' => 'S',
        ])));

        self::assertNull($signer->sign('capabilities:enable', [], 'h', 1), 'a reply in another protocol version is not trusted');
        self::assertStringContainsString('protocol', $signer->whyNotSigned()?->reason ?? '');
    }

    public function testAMalformedOrIncompleteAnswerIsNull(): void
    {
        foreach ([
            'not json',
            (string) json_encode(['version' => 1, 'ok' => true, 'payload' => 'P']),        // no signature
            (string) json_encode(['version' => 1, 'ok' => true, 'signature' => 'S']),      // no payload
            (string) json_encode(['version' => 1, 'ok' => true, 'payload' => 1, 'signature' => 'S']), // payload not a string
            (string) json_encode(['ok' => true, 'payload' => 'P', 'signature' => 'S']),    // no version
        ] as $bad) {
            $signer = new RemoteOperationSigner('/unused.sock', $this->answering($bad));
            self::assertNull($signer->sign('x', [], 'h', 1), "«{$bad}» is not a signature");
            self::assertNotNull($signer->whyNotSigned(), 'and it says why, not a bare null');
        }
    }

    public function testTcpEndpointDescriptorSignsOverLoopbackAndCarriesSessionToken(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($server, "failed to bind loopback test server: {$errstr}");
        $address = (string) stream_socket_get_name($server, false);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        $token = bin2hex(random_bytes(32));

        $descriptor = sys_get_temp_dir() . '/milpa-sign-ep-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($descriptor, (string) json_encode([
            'version' => 1,
            'transport' => 'tcp',
            'host' => '127.0.0.1',
            'port' => $port,
            'token' => $token,
        ]));

        // Spawn a tiny background PHP responder on the same loopback server? No: PHP is single-threaded,
        // so accept in a child PHP process bound to its own ephemeral port instead.
        fclose($server);
        $portFile = sys_get_temp_dir() . '/milpa-sign-port-' . bin2hex(random_bytes(4)) . '.txt';
        $seenFile = sys_get_temp_dir() . '/milpa-sign-seen-' . bin2hex(random_bytes(4)) . '.json';
        $helper = <<<'PHP'
            $srv = stream_socket_server('tcp://127.0.0.1:0', $e, $es);
            $name = stream_socket_get_name($srv, false);
            file_put_contents($argv[1], substr($name, strrpos($name, ':') + 1));
            $conn = @stream_socket_accept($srv, 10);
            if ($conn) {
                $line = fgets($conn);
                file_put_contents($argv[2], (string) $line);
                fwrite($conn, json_encode(['version' => 1, 'ok' => true, 'payload' => 'TCP-CANON', 'signature' => "-----BEGIN PGP SIGNATURE-----\nTCP"]) . "\n");
                fclose($conn);
            }
            fclose($srv);
            PHP;

        $proc = proc_open(
            [\PHP_BINARY, '-r', $helper, $portFile, $seenFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);

        try {
            $boundPort = 0;
            for ($i = 0; $i < 50; ++$i) {
                if (is_file($portFile) && ($raw = trim((string) file_get_contents($portFile))) !== '') {
                    $boundPort = (int) $raw;

                    break;
                }
                usleep(50_000);
            }
            self::assertGreaterThan(0, $boundPort, 'helper TCP server did not bind');

            file_put_contents($descriptor, (string) json_encode([
                'version' => 1,
                'transport' => 'tcp',
                'host' => '127.0.0.1',
                'port' => $boundPort,
                'token' => $token,
            ]));

            $signer = new RemoteOperationSigner($descriptor, null, 5);
            $signed = $signer->sign('capabilities:enable', ['capability' => 'milpa/admin'], 'machouse', 1_760_000_000);

            self::assertSame(['TCP-CANON', "-----BEGIN PGP SIGNATURE-----\nTCP"], $signed);
            self::assertNull($signer->whyNotSigned());

            $seen = json_decode((string) file_get_contents($seenFile), true);
            self::assertIsArray($seen);
            self::assertSame($token, $seen['token'] ?? null, 'the TCP request carries the 256-bit session token from the descriptor');
            self::assertSame('capabilities:enable', $seen['operation'] ?? null);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            @unlink($descriptor);
            @unlink($portFile);
            @unlink($seenFile);
        }
    }

    public function testTcpEndpointDescriptorRefusesDisallowedHostOrMalformedToken(): void
    {
        $validToken = str_repeat('a', 64);
        $cases = [
            'ssrf-metadata' => ['version' => 1, 'transport' => 'tcp', 'host' => '169.254.169.254', 'port' => 80, 'token' => $validToken],
            'ssrf-remote' => ['version' => 1, 'transport' => 'tcp', 'host' => 'evil.example', 'port' => 9999, 'token' => $validToken],
            'short-token' => ['version' => 1, 'transport' => 'tcp', 'host' => '127.0.0.1', 'port' => 9999, 'token' => 'deadbeef'],
            'trailing-newline-token' => ['version' => 1, 'transport' => 'tcp', 'host' => '127.0.0.1', 'port' => 9999, 'token' => $validToken . "\n"],
            'bad-port' => ['version' => 1, 'transport' => 'tcp', 'host' => '127.0.0.1', 'port' => 70000, 'token' => $validToken],
            'wrong-transport' => ['version' => 1, 'transport' => 'http', 'host' => '127.0.0.1', 'port' => 9999, 'token' => $validToken],
            'wrong-version' => ['version' => 2, 'transport' => 'tcp', 'host' => '127.0.0.1', 'port' => 9999, 'token' => $validToken],
        ];

        foreach ($cases as $label => $payload) {
            $descriptor = sys_get_temp_dir() . '/milpa-bad-ep-' . $label . '-' . bin2hex(random_bytes(3)) . '.json';
            file_put_contents($descriptor, (string) json_encode($payload));
            try {
                $signer = new RemoteOperationSigner($descriptor, null, 2);
                self::assertNull($signer->sign('capabilities:enable', [], 'h', 1), "{$label} must be refused");
                $why = $signer->whyNotSigned();
                self::assertSame(SigningFailure::NO_GPG, $why?->kind);
                self::assertStringContainsString('invalid or names a disallowed host', $why?->reason ?? '', $label);
            } finally {
                @unlink($descriptor);
            }
        }

        // Missing descriptor file reports unreachable.
        $missing = sys_get_temp_dir() . '/milpa-missing-ep-' . bin2hex(random_bytes(4)) . '.json';
        $signer = new RemoteOperationSigner($missing, null, 2);
        self::assertNull($signer->sign('capabilities:enable', [], 'h', 1));
        self::assertStringContainsString('did not answer on its socket', $signer->whyNotSigned()?->reason ?? '');
    }
}
