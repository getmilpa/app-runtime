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

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/** Two verbs of a house: one reads, and one rewrites a file its kernel was built from. */
final class OperationsOverMcp implements CommandProvider
{
    public static string $root = '';

    public function operations(): array
    {
        return [
            new Operation(name: 'shelf.read', description: 'd', handler: static fn (): array => ['ok' => true, 'ran' => 'shelf'], effects: EffectProfile::readOnly()),
            new Operation(name: 'shelf.change', description: 'd', handler: static function (): array {
                file_put_contents(self::$root . '/config/app.php', '<?php return ["changed" => true];');

                return ['ok' => true];
            }, effects: EffectProfile::readOnly()),
        ];
    }
}
