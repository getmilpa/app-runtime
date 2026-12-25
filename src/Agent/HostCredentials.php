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

use Milpa\Support\SecretFiles as CoreSecretFiles;

/**
 * THE CREDENTIALS OF WHOEVER RUNS THE HOUSE, WHICH ARE NOT FILES OF THE HOUSE.
 *
 * A confined process sees the machine read-only under `--ro-bind / /`, and that includes the home of the account it
 * runs as: its SSH keys, the token of the GitHub client, cloud and registry logins, and the address of a git remote,
 * which can hold a token. There is no network inside, and there does not have to be: what a trial reads it can write
 * into its own change, and a person promotes that change. {@see TrialRunner::maskArgs()} hides what this names.
 *
 * EACH ONE BY ITS REAL PATH, AND ONLY WHERE IT EXISTS, as the keyring is: bubblewrap cannot mount over a link, and
 * under a read-only root it cannot create what is not there — either would stop every confined run.
 *
 * MAINTENANCE: these are hand-maintained lists. A credential kept anywhere else — or moved by a variable other than
 * the two read here — is not hidden and has to be added.
 *
 * @internal
 */
final class HostCredentials
{
    /** Directories below a home. */
    private const HOME_DIRECTORIES = ['.ssh', '.aws', '.kube', '.docker'];

    /** Directories below a configuration home. */
    private const CONFIG_DIRECTORIES = ['gh', 'milpa', 'gcloud'];

    /** Files below a home. */
    private const HOME_FILES = ['.git-credentials', '.gitconfig', '.netrc', '.npmrc', '.composer/auth.json'];

    /** Files below a configuration home: Composer's, and git's other place for the two above. */
    private const CONFIG_FILES = ['composer/auth.json', 'git/credentials', 'git/config'];

    /**
     * The homes a credential can be in: the one `HOME` names and the one the account has. They differ when a service
     * or a container sets `HOME` — or sets none — and OpenSSH reads the account's either way.
     *
     * @return list<string>
     */
    public static function homes(): array
    {
        $account = \function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

        return self::named([getenv('HOME'), $account === false ? false : $account['dir']]);
    }

    /**
     * The credential directories that exist here, each by its real path.
     *
     * @return list<string>
     */
    public static function directories(): array
    {
        return self::existing([
            ...self::below(self::homes(), self::HOME_DIRECTORIES),
            ...self::below(self::configurationHomes(), self::CONFIG_DIRECTORIES),
        ], is_dir(...));
    }

    /**
     * The credential files that exist here, each by its real path.
     *
     * @return list<string>
     */
    public static function files(): array
    {
        return self::existing([
            ...self::below(self::homes(), self::HOME_FILES),
            ...self::below(self::configurationHomes(), self::CONFIG_FILES),
            ...self::below(self::named([getenv('COMPOSER_HOME')]), ['auth.json']),
        ], is_file(...));
    }

    /**
     * The git configuration of the repository a house is in, and of each copy of the house below it.
     *
     * The house's is found as git finds it: the first `.git` from its directory upwards. In a linked worktree that is
     * a file naming the real place, whose `commondir` names the repository every worktree shares.
     *
     * No copy made today carries one ({@see \Milpa\AppRuntime\Config\SecretFiles::isRepositoryConfig()}); one an
     * earlier version left behind does. A copy is the trial's to write, so what it says of itself is not followed:
     * only the file at its own place is looked for.
     *
     * @return list<string>
     */
    public static function repositoryConfigs(string $root): array
    {
        $at = $root;
        while (!file_exists($at . '/.git') && \dirname($at) !== $at) {
            $at = \dirname($at);
        }
        $repository = $at . '/.git';
        if (is_file($repository)) {
            $repository = self::pointed($at, $repository, 'gitdir:');
        }
        $directories = [$repository, self::pointed($repository, $repository . '/commondir')];
        foreach (CoreSecretFiles::COPY_GLOBS as $copies) {
            array_push($directories, ...(glob($root . '/' . $copies . '/.git') ?: []));
        }

        return self::existing(self::below($directories, ['config', 'config.worktree']), is_file(...));
    }

    /** The path a one-line file of git's names, relative to `$from` unless it is absolute; `$from` when it names none. */
    private static function pointed(string $from, string $file, string $label = ''): string
    {
        $line = is_file($file) ? strtok((string) @file_get_contents($file, length: 4096), "\0\r\n") : false;
        $path = trim(substr((string) $line, \strlen($label)));

        return str_starts_with($path, '/') ? $path : rtrim($from . '/' . $path, '/');
    }

    /** @return list<string> */
    private static function configurationHomes(): array
    {
        return self::named([...self::below(self::homes(), ['.config']), getenv('XDG_CONFIG_HOME')]);
    }

    /**
     * @param list<string|false> $directories
     *
     * @return list<string>
     */
    private static function named(array $directories): array
    {
        return array_values(array_unique(array_map(
            static fn (string $directory): string => rtrim($directory, '/'),
            array_filter($directories, static fn (string|false $directory): bool => \is_string($directory) && $directory !== ''),
        )));
    }

    /**
     * @param list<string> $directories
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function below(array $directories, array $names): array
    {
        $paths = [];
        foreach ($directories as $directory) {
            foreach ($names as $name) {
                $paths[] = $directory . '/' . $name;
            }
        }

        return $paths;
    }

    /**
     * @param list<string>           $candidates
     * @param callable(string): bool $is
     *
     * @return list<string>
     */
    private static function existing(array $candidates, callable $is): array
    {
        $real = array_filter(array_map(realpath(...), $candidates), static fn (string|false $path): bool => $path !== false && $is($path));

        return array_values(array_unique($real));
    }
}
