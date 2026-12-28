<?php

declare(strict_types=1);

namespace RunResq\Sensor\Release;

/**
 * The commit the app runs. `RUNRESQ_RELEASE_COMMIT` wins when it is a full commit id; otherwise the commit is read from the app's own `.git` with file reads only: never the `git` program, never a parent folder. Handled:
 * `.git` as a folder or as a file (`gitdir: ...`, a worktree), a detached HEAD, a loose ref, `commondir` and `packed-refs`. The `gitdir:` and `commondir` paths may point outside the app: that is allowed, and
 * every read is silenced so an `open_basedir` restriction costs nothing but the answer. Only a regular file is read (a pipe or a device never is, so nothing blocks), every file is size-capped, `packed-refs` is read line by line (memory
 * stays small), a ref with `..` is refused, and only 40 lowercase hex is accepted. The READ ({@see remember()}) happens when the sensor starts and from the scheduled flush, and what it found is kept in a small file; the error and metric paths only use
 * that kept value ({@see known()}), so the app's own `.git` is never read while an error is being handled.
 */
final class CommitReader
{
    private const SHA = '/^[0-9a-f]{40}$/D';

    private const SMALL_FILE = 4096;

    private const PACKED_REFS = 4 * 1024 * 1024;

    /** @var array<string, array{commit: string|null, source: string|null, git: string|null, setting: string|null}> */
    private static array $cache = [];

    /** @return array{commit: string|null, source: 'setting'|'git'|null, git: string|null, setting: string|null} the setting when valid, else the git commit; `git` and `setting` are what each said (null = nothing usable) */
    public static function resolve(mixed $setting, string $basePath): array
    {
        $configured = is_string($setting) && preg_match(self::SHA, $setting) === 1 ? $setting : null;
        $key = $basePath."\0".(is_string($setting) ? $setting : '');

        return self::$cache[$key] ??= self::build($configured, $basePath);
    }

    /**
     * The file this release on this server keeps its commit in: named by a hash of the server (RUNRESQ_INSTANCE, else the host name) and the app's REAL base path (symlinks resolved, so a `current` link
     * and the release folder behind it agree). A new release folder, or another server on the same storage, therefore reads and writes its own file and never the neighbour's.
     */
    public static function memoryPath(string $dir, string $server, string $basePath): string
    {
        $real = @realpath($basePath);

        return rtrim($dir, '/').'/release-commit-'.substr(sha1($server."\0".($real === false ? $basePath : $real)), 0, 16).'.json';
    }

    /** What the sensor tells the hub: the setting when it is a full id, else the value {@see remember()} kept. Reads no `.git`. */
    public static function known(mixed $setting, string $memoryPath): ?string
    {
        if (is_string($setting) && preg_match(self::SHA, $setting) === 1) {
            return $setting;
        }
        $kept = @is_file($memoryPath) ? self::small($memoryPath) : null;
        $doc = $kept === null ? null : json_decode($kept, true);

        return is_array($doc) && is_string($doc['commit'] ?? null) && preg_match(self::SHA, $doc['commit']) === 1 ? $doc['commit'] : null;
    }

    /** Reads the app's `.git` (once per process) and keeps the answer, only when it changed. A valid setting makes it a no-op: `.git` is not read at all. Never throws. */
    public static function remember(mixed $setting, string $basePath, string $memoryPath): void
    {
        try {
            if (is_string($setting) && preg_match(self::SHA, $setting) === 1) {
                return;
            }
            $commit = self::resolve(null, $basePath)['commit'];
            if (self::known(null, $memoryPath) === $commit && @is_file($memoryPath)) {
                return;
            }
            $dir = dirname($memoryPath);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                return;
            }
            $tmp = $memoryPath.'.'.bin2hex(random_bytes(4)).'.tmp';
            if (@file_put_contents($tmp, (string) json_encode(['commit' => $commit])) !== false) {
                @rename($tmp, $memoryPath);
            }
            @unlink($tmp);
            self::tidy($dir, $memoryPath);
        } catch (\Throwable) {
            // Never into the host.
        }
    }

    /** Keeps the folder bounded: of the `release-commit-*.json` files there, only those not written for 30 days go, never this one and never anything else. */
    private static function tidy(string $dir, string $keep): void
    {
        foreach (glob($dir.'/release-commit-*.json') ?: [] as $file) {
            $age = @filemtime($file);
            if ($file !== $keep && $age !== false && time() - $age > 30 * 86400) {
                @unlink($file);
            }
        }
    }

    /** For a test: the next call reads again. */
    public static function forget(): void
    {
        self::$cache = [];
    }

    /** @return array{commit: string|null, source: 'setting'|'git'|null, git: string|null, setting: string|null} */
    private static function build(?string $configured, string $basePath): array
    {
        $git = self::fromGit($basePath);

        return ['commit' => $configured ?? $git, 'source' => $configured !== null ? 'setting' : ($git !== null ? 'git' : null), 'git' => $git, 'setting' => $configured];
    }

    public static function fromGit(string $basePath): ?string
    {
        try {
            $gitDir = self::gitDir(rtrim($basePath, '/').'/.git', rtrim($basePath, '/'));
            if ($gitDir === null) {
                return null;
            }
            $head = self::small($gitDir.'/HEAD');
            if ($head === null) {
                return null;
            }
            if (preg_match(self::SHA, $head) === 1) {
                return $head; // detached
            }
            if (preg_match('#^ref: (\S+)$#D', $head, $m) !== 1 || ! self::refOk($m[1])) {
                return null;
            }
            $ref = $m[1];
            $common = self::commonDir($gitDir);
            foreach (array_unique([$gitDir, $common]) as $dir) {
                $loose = self::small($dir.'/'.$ref);
                if ($loose !== null && preg_match(self::SHA, $loose) === 1) {
                    return $loose;
                }
            }
            foreach (array_unique([$common, $gitDir]) as $dir) {
                $packed = self::packed($dir.'/packed-refs', $ref);
                if ($packed !== null) {
                    return $packed;
                }
            }
        } catch (\Throwable) {
            // Never into the host.
        }

        return null;
    }

    /** `.git` is a folder, or a file naming the folder (a worktree or a submodule); the named folder may be outside the app. */
    private static function gitDir(string $dotGit, string $base): ?string
    {
        if (@is_dir($dotGit)) {
            return $dotGit;
        }
        $line = @is_file($dotGit) ? self::small($dotGit) : null;
        if ($line === null || preg_match('#^gitdir: (.+)$#D', $line, $m) !== 1 || str_contains($m[1], "\0")) {
            return null;
        }
        $dir = self::absolute($m[1], $base);

        return @is_dir($dir) ? $dir : null;
    }

    /** A worktree's `commondir` names the folder that holds the refs and `packed-refs`. */
    private static function commonDir(string $gitDir): string
    {
        $line = @is_file($gitDir.'/commondir') ? self::small($gitDir.'/commondir') : null;
        if ($line === null || $line === '' || str_contains($line, "\0")) {
            return $gitDir;
        }
        $dir = self::absolute($line, $gitDir);

        return @is_dir($dir) ? $dir : $gitDir;
    }

    private static function absolute(string $path, string $from): string
    {
        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 ? $path : $from.'/'.$path;
    }

    /** A ref the app's own HEAD may name: under `refs/`, the documented characters, no `..`, no empty part. */
    private static function refOk(string $ref): bool
    {
        return str_starts_with($ref, 'refs/') && ! str_contains($ref, '..') && ! str_contains($ref, '//') && ! str_ends_with($ref, '/') && strlen($ref) <= 255 && preg_match('#^[A-Za-z0-9._/@+-]+$#D', $ref) === 1;
    }

    /** The first line of a small file, trimmed; null when it is missing, unreadable or larger than the cap. */
    private static function small(string $path): ?string
    {
        if (! @is_file($path)) {
            return null; // a pipe, a device or a socket would block or never end
        }
        $size = @filesize($path);
        if ($size === false || $size > self::SMALL_FILE) {
            return null;
        }
        $text = @file_get_contents($path, false, null, 0, self::SMALL_FILE);

        return is_string($text) ? trim(explode("\n", $text, 2)[0]) : null;
    }

    private static function packed(string $path, string $ref): ?string
    {
        if (! @is_file($path)) {
            return null;
        }
        $size = @filesize($path);
        if ($size === false || $size > self::PACKED_REFS) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $read = 0;
            while ($read < self::PACKED_REFS && ($line = fgets($handle, 512)) !== false) { // a line at a time: memory stays at one line however large the file is
                $read += strlen($line);
                $line = rtrim($line, "\r\n");
                if ($line !== '' && $line[0] !== '#' && $line[0] !== '^' && strlen($line) === 41 + strlen($ref) && substr($line, 40) === ' '.$ref && preg_match(self::SHA, substr($line, 0, 40)) === 1) {
                    return substr($line, 0, 40);
                }
            }
        } finally {
            fclose($handle);
        }

        return null;
    }
}
