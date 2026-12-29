<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Config;

use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\AppRuntime\Standing\StandingLedger;
use Milpa\Support\SecretFiles as CoreSecretFiles;

/**
 * THE FILES OF A HOUSE THAT HOLD SECRETS — delegating the canonical rules to
 * {@see \Milpa\Support\SecretFiles} and layering app-runtime's own standing ledger and append-only
 * proposal store on top (greenhouse decisions/0618, 0625, 0650).
 */
final class SecretFiles
{
    /** The envelope and Composer's credentials, matched by the tail of a path. */
    public const PATHS = CoreSecretFiles::PATHS;

    /** Stores keeping a raw bearer credential under `var/` or `storage/`. */
    public const BEARER_CREDENTIAL_STORES = CoreSecretFiles::BEARER_CREDENTIAL_STORES;

    /** Non-bearer authority and session state withheld from copies and confined processes. */
    public const NON_BEARER_STATE = CoreSecretFiles::NON_BEARER_STATE;

    /** Ephemeral signed-authorization directories excluded from copies and freshness checks. */
    public const EPHEMERAL_DIRS = CoreSecretFiles::EPHEMERAL_DIRS;

    /** The panel owns this whole directory, including lock files and pending journal replacements. */
    private const ADMIN_WIRE = 'storage/admin-wire';

    /** Signed-effect audit logs written by host CLI `--sign` acts — never trial inputs or promotable targets. */
    private const AUDIT_DIR = 'storage/audit';

    /** Runtime books and panel state excluded even by copiers that take the exclusion list up front. */
    private const EXTRA_PROTECTED = [
        StandingLedger::PATH,
        StandingLedger::PATH . StandingLedger::HEAD,
        ProposalStore::RELATIVE_PATH,
        self::ADMIN_WIRE,
        self::AUDIT_DIR,
        self::AUDIT_DIR . '/signed-effects.jsonl',
    ];

    /**
     * Whether a path from the root of a house names a file the house keeps a secret in.
     */
    public static function isSecret(string $relative): bool
    {
        return CoreSecretFiles::isSecret($relative);
    }

    /**
     * Whether a path, relative to a house, must be left OUT of any copy of the house.
     */
    public static function withheldFromCopy(string $relative): bool
    {
        return self::isAdminWire($relative) || self::isAuditDir($relative) || self::isRepositoryConfig($relative)
            || CoreSecretFiles::withheldFromCopy($relative, self::EXTRA_PROTECTED);
    }

    /**
     * Whether a path names the configuration of a git repository: its own, a linked worktree's or a submodule's.
     *
     * Git keeps the address of a remote there, and an address can hold a token. It is left OUT of a copy and not only
     * masked in it: a mask stays on a path, and a trial may rename the directory around it and read the file on its
     * next call. A repository without the file still answers, with git's defaults. A branch that happens to be called
     * `config` is a reference, not this.
     */
    public static function isRepositoryConfig(string $relative): bool
    {
        $path = implode('/', array_diff(explode('/', str_replace('\\', '/', $relative)), ['', '.']));

        return preg_match('~\A(?:.*/)?\.git/(?:worktrees/[^/]+/|modules/(?:(?!refs/|logs/)[^/]+/)+)?config(?:\.worktree)?\z~is', $path) === 1;
    }

    /**
     * Whether a path is, or is inside, what git keeps for itself: a `.git`, at any depth, in any case.
     *
     * Not a secret — a copy carries it, and git answers there. It is what no promotion carries into the house and no
     * confined call names as its state: git runs commands its own files name (a hook, `core.fsmonitor`, a `commondir`
     * that points at another configuration), as whoever next runs git there and outside every confinement. A name that
     * only begins like it, such as `.gitignore` or `.github`, is an ordinary file.
     */
    public static function isInsideRepository(string $relative): bool
    {
        return \in_array('.git', explode('/', strtolower(str_replace('\\', '/', $relative))), true);
    }

    /** Match complete house-relative path segments even on a case-insensitive filesystem. */
    public static function isAdminWire(string $relative): bool
    {
        return self::isUnderDirectory($relative, self::ADMIN_WIRE);
    }

    /** Signed-effect audit logs belong to host operations and must never leak into or stale trials. */
    public static function isAuditDir(string $relative): bool
    {
        return self::isUnderDirectory($relative, self::AUDIT_DIR);
    }

    private static function isUnderDirectory(string $relative, string $directory): bool
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $relative)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return str_starts_with(strtolower(implode('/', $segments)) . '/', strtolower($directory) . '/');
    }

    /**
     * Whether `$relative` names one of `$paths` (relative to a house), case-folded and normalized.
     *
     * @param list<string> $paths
     */
    public static function names(array $paths, string $relative): bool
    {
        return CoreSecretFiles::names($paths, $relative);
    }

    /**
     * The paths, relative to a house root, withheld from any copy under `$root`.
     *
     * @return list<string>
     */
    public static function withheldUnder(string $root): array
    {
        return CoreSecretFiles::withheldUnder($root, self::EXTRA_PROTECTED);
    }

    /**
     * The identities of the stores and secrets no copy may carry under another name (greenhouse decisions/0618).
     *
     * @return array<string, true> `device:inode` of each one that exists now
     */
    public static function withheldInodes(string $root): array
    {
        $identities = [];
        foreach (CoreSecretFiles::secretInodes($root, self::EXTRA_PROTECTED) as [$device, $inode]) {
            $identities[$device . ':' . $inode] = true;
        }

        return $identities;
    }

    /**
     * The paths, relative to a house root, of every file under it that holds a secret and exists now.
     *
     * @return list<string>
     */
    public static function under(string $root): array
    {
        return CoreSecretFiles::under($root);
    }

    /**
     * The absolute paths of every file that holds a secret, bearer store, or authority book under `$root`
     * and its trial/exercise/boot-candidate copies.
     *
     * @return list<string>
     */
    public static function existingUnder(string $root): array
    {
        // Core already discovers the signing key as a secret. Mask the replay journal and the
        // signed-effect audit log by their absolute names as well, since a confined process can
        // still see the read-only house (greenhouse decisions/0625).
        return CoreSecretFiles::existingUnder($root, [
            self::ADMIN_WIRE . '/nonces.json',
            self::AUDIT_DIR . '/signed-effects.jsonl',
        ]);
    }

    /**
     * The ids of the trials under a house whose copy still holds a file that keeps a secret.
     *
     * @return list<string>
     */
    public static function trialsHoldingASecret(string $root): array
    {
        return CoreSecretFiles::trialsHoldingASecret($root);
    }
}
