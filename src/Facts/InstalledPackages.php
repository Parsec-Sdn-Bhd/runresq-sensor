<?php

declare(strict_types=1);

namespace RunResq\Sensor\Facts;

use Composer\InstalledVersions;
use Throwable;

/**
 * The host's installed Composer packages as `{name, version}`: the package NAME and its pretty version, nothing else. Never an install path, a reference hash or a source URL. The root package is left out; a name or a
 * version that is not the shape of one (a URL, a path, a credential, a long hash) is dropped; at most MAX; sorted by name. A version that is not a release shape (`dev-main`, a branch alias) is sent as the literal `dev`. Read from Composer's runtime data:
 * no file is parsed and no command runs. A package Composer lists as a development requirement only carries `dev: true` (the hub lists it and never alerts on it); every other row is exactly a name and a version.
 */
final class InstalledPackages
{
    public const MAX = 1000;

    /** What a hub older than the raised limit takes: 300 rows of a name and a version only, and no total ({@see self::legacy()}). */
    public const LEGACY_MAX = 300;

    public const NAME = '/^[a-z0-9](?:[_.-]?[a-z0-9]+)*\/[a-z0-9](?:[_.-]?[a-z0-9]+)*$/D';

    /** An npm package name (`express`, `@nestjs/core`; old ones hold capitals). Only the hub reads a Node app's list (step 7 E2). */
    public const NPM_NAME = '/^(@[A-Za-z0-9~-][A-Za-z0-9._~-]*\/)?[A-Za-z0-9~-][A-Za-z0-9._~-]*$/D';

    /** A release: `v12.0.1`, `1.2`, `3.0.0-RC1`, `2.1.0-patch2`. Anything else (a `dev-*` branch, an alias, a hash) is the literal `dev`: a branch name never leaves the host. */
    public const RELEASE = '/^v?\d+(\.\d+){0,3}(-(alpha|beta|rc|p|patch)[.-]?\d*)?$/iD';

    public const DEV = 'dev';

    /** @return list<array{name: string, version: string}> */
    public static function list(): array
    {
        try {
            return self::fromRaw(InstalledVersions::getAllRawData());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<int, mixed>  $datasets  Composer's raw installed data (first = the app's own)
     * @return list<array{name: string, version: string, dev?: true}>
     */
    public static function fromRaw(array $datasets): array
    {
        $first = $datasets[0] ?? null;
        $root = is_array($first) && is_array($first['root'] ?? null) ? ($first['root']['name'] ?? null) : null;
        $out = [];
        foreach ($datasets as $set) {
            foreach (is_array($set['versions'] ?? null) ? $set['versions'] : [] as $name => $info) {
                $version = is_array($info) ? ($info['pretty_version'] ?? null) : null;
                $dev = is_array($info) && ($info['dev_requirement'] ?? false) === true;
                if (! is_string($name) || $name === $root || ! is_string($version) || ! self::fit($name, self::shape($version))) {
                    continue;
                }
                $out[$name] = ['name' => $name, 'version' => self::shape($version)] + ($dev ? ['dev' => true] : []);
            }
        }
        ksort($out);

        return array_slice(array_values($out), 0, self::MAX);
    }

    /**
     * How many packages the list would hold without the cut at MAX, so the page can say it was cut.
     *
     * @param  array<int, mixed>  $datasets
     */
    public static function total(array $datasets): int
    {
        $first = $datasets[0] ?? null;
        $root = is_array($first) && is_array($first['root'] ?? null) ? ($first['root']['name'] ?? null) : null;
        $names = [];
        foreach ($datasets as $set) {
            foreach (is_array($set['versions'] ?? null) ? $set['versions'] : [] as $name => $info) {
                $version = is_array($info) ? ($info['pretty_version'] ?? null) : null;
                $dev = is_array($info) && ($info['dev_requirement'] ?? false) === true;
                if (is_string($name) && $name !== $root && is_string($version) && self::fit($name, self::shape($version))) {
                    $names[$name] = true;
                }
            }
        }

        return count($names);
    }

    public static function totalNow(): int
    {
        try {
            return self::total(InstalledVersions::getAllRawData());
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Exactly the shape an older hub takes: the first 300 rows, a name and a version, nothing else.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{name: string, version: string}>
     */
    public static function legacy(array $rows): array
    {
        return array_map(fn (array $r): array => ['name' => $r['name'], 'version' => $r['version']], array_slice($rows, 0, self::LEGACY_MAX));
    }

    /** A release version as it is, anything else the literal `dev`. */
    public static function shape(string $version): string
    {
        return strlen($version) <= 64 && preg_match(self::RELEASE, $version) === 1 ? $version : self::DEV;
    }

    public static function fit(string $name, string $version, bool $npm = false): bool
    {
        return strlen($name) <= ($npm ? 214 : 100) && preg_match($npm ? self::NPM_NAME : self::NAME, $name) === 1 && ($version === self::DEV || (strlen($version) <= 64 && preg_match(self::RELEASE, $version) === 1));
    }
}
