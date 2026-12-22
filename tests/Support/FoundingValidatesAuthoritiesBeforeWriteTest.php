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

use Milpa\AppRuntime\Support\Foundation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rite refuses an authority form the reader cannot adjudicate, before any write.
 *
 * Measured on v0.248.0: `Foundation::found()` defaulted missing authority keys and then wrote
 * whatever the caller supplied. A localized `product: "humano"` (or a non-string) persisted an
 * unreadable `.milpa/foundation.json`, `verdict()` immediately returned `invalid /
 * foundation_authority_unrecognized`, and every later founding was refused because the file
 * already existed as defective presence. Writer and reader now share one closed vocabulary.
 */
final class FoundingValidatesAuthoritiesBeforeWriteTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-founding-authorities-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    /** @return array<string, mixed> */
    private function rite(array $extra = []): array
    {
        return $extra + ['domain' => 'travel-agency', 'objective' => 'Manage travel requests'];
    }

    private function assertNothingWritten(): void
    {
        self::assertFileDoesNotExist($this->root . '/.milpa/foundation.json');
        self::assertSame([], glob($this->root . '/.milpa/decisions/*') ?: []);
        self::assertSame('unfounded', Foundation::verdict($this->root)['verdict']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unrecognizedAuthorityForms(): iterable
    {
        foreach (['humano', 'agent', 'owner', '', 'HUMAN'] as $form) {
            yield "product is {$form}" => [['product' => $form]];
            yield "destructive_changes is {$form}" => [['destructive_changes' => $form]];
        }
        yield 'extra role billing is bot' => [[
            'product' => 'human',
            'destructive_changes' => 'human',
            'billing' => 'bot',
        ]];
    }

    /**
     * A form outside the closed vocabulary is refused, names `human`, and leaves the house unfounded.
     *
     * @param array<string, mixed> $authorities
     */
    #[DataProvider('unrecognizedAuthorityForms')]
    public function testAnUnrecognizedAuthorityFormWritesNothing(array $authorities): void
    {
        $r = Foundation::found($this->rite(['authorities' => $authorities]), $this->root);

        self::assertFalse($r['ok']);
        self::assertSame('authorities', $r['field']);
        self::assertSame('foundation_authority_unrecognized', $r['reason']);
        self::assertStringContainsString('human', (string) $r['error']);
        self::assertStringContainsString('Nothing was written.', (string) $r['error']);
        $this->assertNothingWritten();
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonStringAuthorityValues(): iterable
    {
        yield 'integer' => [123];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'list' => [['human']];
    }

    /**
     * A non-string authority value is not a form the reader can recognize.
     *
     * @param mixed $value
     */
    #[DataProvider('nonStringAuthorityValues')]
    public function testANonStringAuthorityValueWritesNothing(mixed $value): void
    {
        foreach (['product', 'destructive_changes'] as $role) {
            $r = Foundation::found($this->rite(['authorities' => [$role => $value]]), $this->root);

            self::assertFalse($r['ok'], $role);
            self::assertSame('authorities', $r['field']);
            self::assertSame('foundation_authority_unrecognized', $r['reason']);
            self::assertStringContainsString('human', (string) $r['error']);
            self::assertStringContainsString('Nothing was written.', (string) $r['error']);
        }
        $this->assertNothingWritten();
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonArrayAuthorities(): iterable
    {
        yield 'the word human' => ['human'];
        yield 'an integer' => [42];
        yield 'true' => [true];
    }

    /**
     * `authorities` that is not an object cannot be defaulted into a constitution.
     *
     * @param mixed $authorities
     */
    #[DataProvider('nonArrayAuthorities')]
    public function testNonArrayAuthoritiesWriteNothing(mixed $authorities): void
    {
        $r = Foundation::found($this->rite(['authorities' => $authorities]), $this->root);

        self::assertFalse($r['ok']);
        self::assertSame('authorities', $r['field']);
        self::assertSame('foundation_authority_invalid', $r['reason']);
        self::assertStringContainsString('human', (string) $r['error']);
        self::assertStringContainsString('Nothing was written.', (string) $r['error']);
        $this->assertNothingWritten();
    }

    /** @return iterable<string, array{array<int|string, mixed>}> */
    public static function invalidAuthorityRoles(): iterable
    {
        yield 'numeric role' => [[0 => 'human']];
        yield 'a JSON list of forms' => [['human']];
        yield 'empty role' => [['' => 'human']];
        yield 'blank role' => [['  ' => 'human']];
    }

    /**
     * A role that is not a non-empty string is not a name the constitution can carry.
     *
     * @param array<int|string, mixed> $authorities
     */
    #[DataProvider('invalidAuthorityRoles')]
    public function testAnInvalidAuthorityRoleWritesNothing(array $authorities): void
    {
        $r = Foundation::found($this->rite(['authorities' => $authorities]), $this->root);

        self::assertFalse($r['ok']);
        self::assertSame('authorities', $r['field']);
        self::assertSame('foundation_authority_invalid', $r['reason']);
        self::assertStringContainsString('human', (string) $r['error']);
        self::assertStringContainsString('Nothing was written.', (string) $r['error']);
        $this->assertNothingWritten();
    }

    /** A rehearsal is held to the same rule: dry_run must not approve a document that cannot found. */
    public function testADryRunWithInvalidAuthoritiesWritesNothing(): void
    {
        $r = Foundation::found($this->rite([
            'authorities' => ['product' => 'humano'],
            'dry_run' => true,
        ]), $this->root);

        self::assertFalse($r['ok']);
        self::assertSame('foundation_authority_unrecognized', $r['reason']);
        self::assertArrayNotHasKey('would_write', $r);
        self::assertStringContainsString('Nothing was written.', (string) $r['error']);
        $this->assertNothingWritten();
    }

    /**
     * The R1 bricking scenario: a refused localized form leaves the house unfounded, and the next
     * valid founding succeeds.
     */
    public function testARefusedLocalizedAuthorityDoesNotBrickTheNextFounding(): void
    {
        $refused = Foundation::found($this->rite(['authorities' => ['product' => 'humano']]), $this->root);

        self::assertFalse($refused['ok']);
        $this->assertNothingWritten();

        $founded = Foundation::found($this->rite(['authorities' => ['product' => 'human']]), $this->root);

        self::assertTrue($founded['ok'], json_encode($founded, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('founded', Foundation::verdict($this->root)['verdict']);
        self::assertFileExists($this->root . '/.milpa/foundation.json');
        self::assertNotEmpty(glob($this->root . '/.milpa/decisions/*fundacion*.md') ?: []);
    }

    /** The same recovery holds when a newborn still carries its pristine placeholder. */
    public function testARefusedAuthorityLeavesThePlaceholderIntactForALaterFounding(): void
    {
        mkdir($this->root . '/.milpa');
        $placeholder = json_encode([
            'schema' => 'milpa.foundation/v1',
            'domain' => null,
            'objective' => null,
            'boundaries' => [],
            'authorities' => ['product' => 'human', 'destructive_changes' => 'human'],
            'founded_at' => null,
        ], JSON_THROW_ON_ERROR);
        file_put_contents($this->root . '/.milpa/foundation.json', $placeholder);

        $refused = Foundation::found($this->rite(['authorities' => ['product' => 'humano']]), $this->root);

        self::assertFalse($refused['ok']);
        self::assertSame($placeholder, file_get_contents($this->root . '/.milpa/foundation.json'));
        self::assertSame([], glob($this->root . '/.milpa/decisions/*') ?: []);
        self::assertSame('unfounded', Foundation::verdict($this->root)['verdict']);

        $founded = Foundation::found($this->rite(), $this->root);

        self::assertTrue($founded['ok'], json_encode($founded, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('founded', Foundation::verdict($this->root)['verdict']);
        self::assertNotEmpty(glob($this->root . '/.milpa/decisions/*fundacion*.md') ?: []);
    }

    /** @return iterable<string, array{null|array<string, mixed>}> */
    public static function acceptedAuthorities(): iterable
    {
        yield 'omitted' => [null];
        yield 'empty object' => [[]];
        yield 'product only' => [['product' => 'human']];
        yield 'both required roles' => [['product' => 'human', 'destructive_changes' => 'human']];
        yield 'an extra valid role' => [[
            'product' => 'human',
            'destructive_changes' => 'human',
            'billing' => 'human',
        ]];
    }

    /**
     * Absence, defaults, and every recognized form still found.
     *
     * @param null|array<string, mixed> $authorities
     */
    #[DataProvider('acceptedAuthorities')]
    public function testRecognizedAuthoritiesFoundTheHouse(?array $authorities): void
    {
        $input = $this->rite();
        if (null !== $authorities) {
            $input['authorities'] = $authorities;
        }

        $r = Foundation::found($input, $this->root);

        self::assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('founded', Foundation::verdict($this->root)['verdict']);
        self::assertSame('human', $r['foundation']['authorities']['product']);
        self::assertSame('human', $r['foundation']['authorities']['destructive_changes']);
        self::assertFileExists($this->root . '/.milpa/foundation.json');
        self::assertNotEmpty(glob($this->root . '/.milpa/decisions/*fundacion*.md') ?: []);
    }

    /** `authorities: null` is absence, the same as omitting the key. */
    public function testNullAuthoritiesDefaultToHumanAndFound(): void
    {
        $r = Foundation::found($this->rite(['authorities' => null]), $this->root);

        self::assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('founded', Foundation::verdict($this->root)['verdict']);
        self::assertSame('human', $r['foundation']['authorities']['product']);
        self::assertSame('human', $r['foundation']['authorities']['destructive_changes']);
    }
}
