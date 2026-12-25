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

namespace Milpa\AppRuntime\Agent;

/** Leave a withheld link in a locked destination for the isolated sweep refusal test. */
function mkdir(string $directory, int $permissions = 0o777, bool $recursive = false): bool
{
    $made = \mkdir($directory, $permissions, $recursive);
    if ($made && str_ends_with($directory, '/var/trials/books-unmade/copy')) {
        $locked = $directory . '/conf2';
        \mkdir($locked);
        symlink('../.env', $locked . '/.env.prod');
        file_put_contents($locked . '/plain.php', "<?php return [];\n");
        chmod($locked, 0o500);
    }

    return $made;
}
