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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Tests\Support\StrictPolicyHouse;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\Auth\ActorType;
use Milpa\Auth\Contracts\SessionStore;
use Milpa\Auth\SessionRecord;
use Milpa\Live\Support\StrictCspMarkup;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * No page this package serves needs `'unsafe-inline'` or `'unsafe-eval'` (greenhouse decisions/0675): what it runs and
 * what it wears are files, and every one of them is answered by a route its own plugin declares. A `<link>` to a 404 is
 * a page that looks styled in the source and is not.
 */
#[CoversNothing]
final class EveryPageRunsUnderAStrictPolicyTest extends TestCase
{
    private string $root;

    private StrictPolicyHouse $house;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-strict-' . bin2hex(random_bytes(6));
        $this->house = new StrictPolicyHouse($this->root);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{string, list<string>, 2?: int}> path, files it must name, status */
    public static function pages(): iterable
    {
        yield 'a live page, themed' => ['/live/page?component=stack', ['theme.css', 'live-page.css', 'brand-mark.', 'milpa-components.css', 'milpa-live.js']];
        yield 'the review of a proposal' => ['/live/review?revision={draft}', ['screen-review.', 'live-page.css', 'milpa-live.js']];
        yield 'the preview of a proposal' => ['/live/preview?revision={draft}', ['brand-mark.', 'theme.css', 'live-page.css', 'milpa-live.js']];
        yield 'the screen the composition skill teaches' => ['/live/page?component=reading-session', ['reading-session.']];
        yield 'the board' => ['/board?session=s1', ['board.css', 'board.js', 'board-painter.js', 'milpa-tokens.css', 'milpa-components.css']];
        yield 'what the board fetches' => ['/board/data?session=s1', []];
        yield 'sign in' => ['/webauthn/signin', ['gate-ceremony.css', 'gate-ceremony.js', 'brand-mark.']];
        yield 'enroll' => ['/webauthn/enroll', ['gate-ceremony.css', 'gate-ceremony.js', 'brand-mark.']];
        yield 'approve an operation' => ['/webauthn/intent?operation=a.b', ['passkey-intent.css', 'passkey-intent.js']];
        yield 'a passkey without the scope' => ['door:denied', ['passkey-refused.css'], 403];
        yield 'a passkey no longer recognised' => ['door:revoked', ['passkey-refused.css'], 403];
    }

    /** @param list<string> $names */
    #[DataProvider('pages')]
    public function testNothingInlineAndEveryFileItNamesIsServed(string $path, array $names, int $status = 200): void
    {
        if (str_contains($path, '{draft}')) {
            $draft = $this->house->container->get(ScreenDrafts::class)->draft('home', 'stack', StrictPolicyHouse::tree());
            $path = str_replace('{draft}', $draft['id'], $path);
        }
        $response = str_starts_with($path, 'door:') ? $this->refused(substr($path, 5)) : $this->get($path);
        $html = (string) $response->getBody();

        self::assertSame($status, $response->getStatusCode(), $html);
        self::assertSame([], StrictCspMarkup::violations($html));

        $files = self::filesNamedBy($html);
        foreach ($names as $name) {
            self::assertNotSame([], array_filter($files, static fn (string $url): bool => str_contains($url, '/' . $name)), "$name is not linked: " . implode(' ', $files));
        }
        foreach ($files as $url) {
            $file = $this->get($url);
            self::assertSame(200, $file->getStatusCode(), $url);
            self::assertNotSame('', trim((string) $file->getBody()), $url);
            self::assertStringContainsString(
                match (pathinfo((string) parse_url($url, \PHP_URL_PATH), \PATHINFO_EXTENSION)) {
                    'css' => 'text/css',
                    'js' => 'javascript',
                    default => 'image/svg+xml',
                },
                $file->getHeaderLine('Content-Type'),
                $url,
            );
        }
    }

    /** @return iterable<string, array{string, string, string}> page, action, the file its component brings */
    public static function actions(): iterable
    {
        yield 'a live page' => ['/live/page?component=reading-session', 'advance', 'reading-session.'];
        yield 'the review' => ['/live/review', 'read', 'screen-review.'];
        yield 'a preview' => ['/live/preview?revision={draft}', 'advance', 'reading-session.'];
    }

    /** What an action paints runs under the same policy: its answer names files, and carries no styles of its own. */
    #[DataProvider('actions')]
    public function testAnActionAnswersWithFilesToo(string $path, string $action, string $file): void
    {
        $draft = $this->house->container->get(ScreenDrafts::class)->draft('home', 'reading-session', ['title' => 'x', 'locale' => 'en']);
        $html = (string) $this->get(str_replace('{draft}', $draft['id'], $path))->getBody();
        self::assertSame(1, preg_match('#id="milpa-live-boot"[^>]*>(.*?)</script>#s', $html, $boot));
        self::assertSame(1, preg_match('#data-milpa-state="[^"]+"[^>]*>(.*?)</script>#s', substr($html, (int) strpos($html, '</main>')), $state));
        $wire = json_decode($boot[1], true, 512, \JSON_THROW_ON_ERROR);

        $answer = $this->house->answer(new ServerRequest('POST', $wire['endpoint'], ['Content-Type' => 'application/json'], (string) json_encode($wire + ['state' => $state[1], 'action' => $action, 'payload' => []])));
        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $body = json_decode((string) $answer->getBody(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame([], StrictCspMarkup::violations($body['html']));
        $styles = [];
        foreach ($body['assets']['components'] as $component) {
            self::assertSame(['', []], [$component['styles'], $component['scripts']], 'no bytes to write into the page');
            $styles = [...$styles, ...$component['urls']['styles']];
        }
        self::assertStringContainsString('/live/components/' . $file, implode(' ', $styles));
        foreach ($styles as $url) {
            self::assertSame(200, $this->get($url)->getStatusCode(), $url);
        }
    }

    /** The instrument sees what it is here to refuse. */
    public function testTheJudgeRefusesWhatAPolicyBlocks(): void
    {
        self::assertCount(4, StrictCspMarkup::violations(
            '<style>a{}</style><p style="color:red" x-data="milpaComponent({})"></p><script>window.x = 1</script>',
        ));
    }

    private function get(string $target): ResponseInterface
    {
        return $this->house->answer(new ServerRequest('GET', $target));
    }

    private function refused(string $why): ResponseInterface
    {
        if ($why === 'denied') {
            $this->house->enroll('cred-1', ['agent:read']);
        }
        $now = new \DateTimeImmutable();
        $this->house->container->get(SessionStore::class)->write(new SessionRecord('sid-1', 'passkey:cred-1', ActorType::User, $now, $now->modify('+1 hour'), ['agent:read']));

        return $this->house->door((new ServerRequest('GET', '/milpa/admin'))->withHeader('Accept', 'text/html')->withCookieParams([PasskeyPlugin::DEFAULT_COOKIE => 'sid-1']));
    }

    /** @return list<string> */
    private static function filesNamedBy(string $html): array
    {
        preg_match_all('#<(?:link|script|img)\b[^>]*\b(?:href|src)="([^"]+)"#', $html, $found);

        return array_map(static fn (string $url): string => html_entity_decode($url, \ENT_QUOTES), $found[1]);
    }
}
