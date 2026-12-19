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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Support\MarketplaceIndexVerifier;
use Milpa\AppRuntime\Support\MarketplaceJcs;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** Independent publisher bytes plus adversarial one-field mutations (decisions 0239 and 0654). */
final class MarketplaceIndexVerifierTest extends TestCase
{
    /** Published by the greenhouse signer with a disposable test key. */
    private const string PUBLIC_KEY = 'uy/T8cnuj0FrwVaMHN9a0UmIqb75MqE+gHHn4GpeXUI=';
    private const string WIRE = <<<'JSON'
        {"schema":"milpahq/index@1","generatedAt":"2026-09-08T00:00:00Z","entries":[{"package":"milpa/data","kind":"capability","capability":{"id":"data"}}],"control":{"0":"zero"},"empty":{},"sort":{"\ue003":"last","\ud83d\udeb2":"middle","\r":"first"},"__proto__":[true,null,42],"signature":{"alg":"ed25519","keyId":"vector-1","value":"qiyGzeT4qo6fatNW6rZknwJMrWD0Qg7S4qTi7trK5umKlFqxxDX5nKl/tUAmI1PJ+bGUJFqxhMGfa7Wy+5w6DQ=="}}
        JSON;

    #[RequiresPhpExtension('sodium')]
    public function testWireObjectsAndTheAuthenticatedHeaderSurvivePresentationChanges(): void
    {
        $document = json_decode(self::WIRE, false, 512, \JSON_THROW_ON_ERROR);
        $pretty = json_encode((object) array_reverse((array) $document), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE);
        foreach ([self::WIRE, $pretty] as $raw) {
            $result = MarketplaceIndexVerifier::verifyRawJson($raw, self::PUBLIC_KEY, 'vector-1');
            self::assertTrue($result['verified']);
            self::assertSame('vector-1', $result['key_id']);
            self::assertSame((array) $document->signature, $result['signature']);
        }
        $this->refused(self::WIRE, 'signature_invalid', self::PUBLIC_KEY, 'another');
        $this->refused(str_replace('vector-1', 'vector-2', self::WIRE));
        $this->refused(str_replace('{}', '[]', self::WIRE));
        $this->refused(str_replace('{"0":"zero"}', '["zero"]', self::WIRE));
        $this->refused(str_replace('milpa/data', 'milpa/date', self::WIRE));
        $this->refused(str_replace('42]', '4.2]', self::WIRE));
        $this->refused(str_replace('42]', '9007199254740992]', self::WIRE));
    }

    #[RequiresPhpExtension('sodium')]
    public function testAHeaderNeedsExactlyThreeFieldsAndCanonicalBase64WithTheRightLengths(): void
    {
        $doc = json_decode(self::WIRE, false, 512, \JSON_THROW_ON_ERROR);
        $signature = (array) $doc->signature;
        $bytes = base64_decode($signature['value'], true);
        $bytes[0] = chr(\ord($bytes[0]) ^ 1);
        foreach ([
            null, '', [], (object) [], $signature + ['ignored' => true],
            $signature + ['publicKey' => self::PUBLIC_KEY],
            ['alg' => 'Ed25519'] + $signature, ['keyId' => "\t\u{FEFF} "] + $signature,
            ['keyId' => false] + $signature, ['value' => 123] + $signature,
            ['value' => base64_encode($bytes)] + $signature,
            ['value' => base64_encode(substr($bytes, 1))] + $signature,
            ['value' => " " . $signature['value']] + $signature,
            ['value' => substr($signature['value'], 0, -1)] + $signature,
            ['value' => substr($signature['value'], 0, -3) . 'R=='] + $signature,
            array_diff_key($signature, ['alg' => 1]),
            array_diff_key($signature, ['keyId' => 1]),
            array_diff_key($signature, ['value' => 1]),
        ] as $bad) {
            $doc->signature = $bad;
            $this->refused(json_encode($doc, \JSON_THROW_ON_ERROR));
        }
        unset($doc->signature);
        $this->refused(json_encode($doc, \JSON_THROW_ON_ERROR));
        foreach (['***', self::PUBLIC_KEY . "\n", substr(self::PUBLIC_KEY, 0, -2) . 'J=', base64_encode('short'), base64_encode(str_repeat('x', 32))] as $key) {
            $this->refused(self::WIRE, 'signature_invalid', $key);
        }
    }

    #[RequiresPhpExtension('sodium')]
    public function testTheDocumentCanNeitherSupplyNorReplaceItsAnchor(): void
    {
        $doc = MarketplaceFixture::document() + ['publicKey' => self::PUBLIC_KEY, 'verified' => true];
        [$raw, $public] = MarketplaceFixture::sign($doc);
        self::assertTrue(MarketplaceIndexVerifier::verifyRawJson($raw, $public)['verified']);
        $this->refused($raw, 'registry_key_missing', '');
        $this->refused($raw, 'signature_invalid', self::PUBLIC_KEY);
    }

    #[RequiresPhpExtension('sodium')]
    public function testMalformedOrWrongSchemaIsDistinctFromASignatureMismatch(): void
    {
        foreach (['null', '[]', '{}', '{', '<html>OK</html>', "\xff"] as $raw) {
            $this->refused($raw, 'not_an_index');
        }
        foreach ([
            ['schema' => 'milpahq/index@2'], ['entries' => (object) []], ['entries' => [null]],
            ['entries' => [['package' => '../unsafe']]], ['entries' => [['package' => 'acme/test --flag']]],
            ['entries' => [['package' => 'example/tool; echo']]], ['entries' => [['package' => 4]]],
            ['cannotSay' => ['text']], ['invisible' => null], ['generatedAt' => '2026-02-29T00:00:00Z'],
            ['generatedAt' => '2026-01-01T24:00:00Z'], ['generatedAt' => null],
        ] as $changes) {
            [$raw, $key] = MarketplaceFixture::sign($changes + MarketplaceFixture::document());
            $this->refused($raw, 'not_an_index', $key);
        }
    }

    public function testCanonicalEscapesOrderingAndExactIntegerRange(): void
    {
        self::assertSame('"\u0000\b\t\n\u000b\f\r\u001f\"/\\\\"', MarketplaceJcs::encode("\0\x08\t\n\v\f\r\x1f\"/\\"));
        self::assertSame('{"0":"zero"}', MarketplaceJcs::encode((object) ['0' => 'zero']));
        self::assertSame('[null,true,false,{},[],-9007199254740991,9007199254740991]', MarketplaceJcs::encode([null,true,false,(object) [],[],-9007199254740991,9007199254740991]));
        self::assertSame("{\"a\":0,\"\u{d7ff}\":1,\"🚲\":2,\"\u{e000}\":3}", MarketplaceJcs::encode(["\u{e000}" => 3, '🚲' => 2, "\u{d7ff}" => 1, 'a' => 0]));
        foreach (["\xff", ["\xff" => true], 1.25, 9007199254740992, -9007199254740992, new \DateTimeImmutable()] as $bad) {
            try {
                MarketplaceJcs::encode($bad);
                self::fail('Unsupported JCS input reached the wire.');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testUnavailableSodiumFailsClosedBeforeUsingAnyExtensionConstant(): void
    {
        $file = (new \ReflectionClass(MarketplaceIndexVerifier::class))->getFileName();
        $program = 'if (extension_loaded("sodium")) {exit(77);} require ' . var_export($file, true)
            . '; echo json_encode(' . MarketplaceIndexVerifier::class . '::verifyRawJson("{}", "key"));';
        $process = proc_open([\PHP_BINARY, '-n', '-r', $program], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        if ($status === 77) {
            self::markTestSkipped('The local PHP binary links sodium statically.');
        }
        self::assertSame(0, $status);
        self::assertSame(['verified' => false, 'reason' => 'sodium_unavailable'], json_decode($output, true));
    }

    private function refused(string $raw, string $reason = 'signature_invalid', string $key = self::PUBLIC_KEY, ?string $expected = null): void
    {
        self::assertSame(['verified' => false, 'reason' => $reason], MarketplaceIndexVerifier::verifyRawJson($raw, $key, $expected));
    }
}
