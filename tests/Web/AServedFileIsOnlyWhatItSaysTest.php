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

use Milpa\AppRuntime\Web\ComponentFiles;
use Milpa\AppRuntime\Web\Controllers\LiveAssetsController;
use Milpa\AppRuntime\Web\Controllers\PasskeyController;
use Milpa\AppRuntime\Web\Live\GateCeremonyAssets;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\AppRuntime\Web\WebAssets;
use Milpa\Live\Assets\ComponentAssetOrchestrator;
use Milpa\Live\Components\BrandMarkComponent;
use Milpa\Live\Support\DesignTokens;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/** Every door that answers a file by its name: a browser takes the file as the type it says, or does not take it. */
final class AServedFileIsOnlyWhatItSaysTest extends TestCase
{
    public function testAFileIsServedAsItsTypeAndNothingElse(): void
    {
        $mark = (string) array_key_first((new ComponentAssetOrchestrator())->collect([BrandMarkComponent::contract()])->files());
        $live = $this->live();
        $door = self::door();
        $served = [
            'runtime' => $live->local(self::ask('/live/assets/milpa-live.js')),
            'remote runtime' => $live->remote(self::ask('/live/assets/milpa-live-remote.js')),
            'alpine' => $live->alpine(self::ask('/live/assets/alpine.min.js')),
            'design' => $live->design(self::ask('/live/assets/' . DesignTokens::TOKENS)),
            'board' => $live->design(self::ask('/live/assets/' . WebAssets::BOARD)),
            'component' => $live->component(self::ask('/live/components/' . $mark)),
            'theme' => $live->theme(self::ask('/live/assets/theme.css')),
            'tokens of the door' => $door->tokens(self::ask('/webauthn/' . DesignTokens::TOKENS)),
            'ceremony' => $door->ceremonyAsset(self::ask(GateCeremonyAssets::url(GateCeremonyAssets::MODULE))),
            'mark of the door' => $door->ceremonyAsset(self::ask('/webauthn/assets/' . $mark)),
        ];
        foreach ($served as $which => $answer) {
            self::assertSame([200, 'nosniff'], [$answer->getStatusCode(), $answer->getHeaderLine('X-Content-Type-Options')], $which);
            self::assertMatchesRegularExpression('~^(?:text/css|(?:text|application)/javascript)~', $answer->getHeaderLine('Content-Type'), $which);
            self::assertNotSame('', $answer->getHeaderLine('Cache-Control'), $which);
        }
    }

    /** Whoever asked chose the name, so the answer does not say it back. */
    public function testANameNobodyShipsIsNotRepeated(): void
    {
        $live = $this->live();
        $door = self::door();
        $name = 'not-shipped.css';
        $refused = [
            'design' => $live->design(self::ask('/live/assets/' . $name)),
            'component' => $live->component(self::ask('/live/components/' . $name)),
            'component without files' => (new LiveAssetsController())->component(self::ask('/live/components/' . $name)),
            'no theme' => (new LiveAssetsController())->theme(self::ask('/live/assets/' . $name)),
            'tokens of the door' => $door->tokens(self::ask('/webauthn/' . $name)),
            'ceremony' => $door->ceremonyAsset(self::ask('/webauthn/assets/' . $name)),
        ];
        foreach ($refused as $which => $answer) {
            self::assertSame([404, 'nosniff'], [$answer->getStatusCode(), $answer->getHeaderLine('X-Content-Type-Options')], $which);
            self::assertSame('text/plain; charset=utf-8', $answer->getHeaderLine('Content-Type'), $which);
            self::assertStringNotContainsString('not-shipped', (string) $answer->getBody(), $which);
        }
    }

    private function live(): LiveAssetsController
    {
        return new LiveAssetsController(
            ThemeStore::forRoot(sys_get_temp_dir() . '/no-house-' . bin2hex(random_bytes(6))),
            new ComponentFiles(new ComponentAssetOrchestrator(), static fn (): array => [BrandMarkComponent::contract()]),
        );
    }

    /** What serves a file reads nothing of the ceremony, so it needs none of its collaborators. */
    private static function door(): PasskeyController
    {
        return (new \ReflectionClass(PasskeyController::class))->newInstanceWithoutConstructor();
    }

    private static function ask(string $path): ServerRequest
    {
        return new ServerRequest('GET', $path);
    }
}
