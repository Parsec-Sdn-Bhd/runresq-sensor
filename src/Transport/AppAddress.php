<?php

declare(strict_types=1);

namespace RunResq\Sensor\Transport;

/**
 * The address this application says it lives at (`config('app.url')`), reduced to what the hub may be told: a public web ORIGIN (`https://host` or `https://host:port`). A development address
 * (localhost, a private or reserved IP, a single-label host, `.test`/`.local` and the like), anything with a user name, and anything that is not http(s) is `null`, and then nothing is sent: the hub
 * only offers this to the operator as an uptime-check suggestion, so a dev URL must never reach it. The hub checks again; it does not trust this.
 */
final class AppAddress
{
    private const LOCAL_SUFFIXES = ['.localhost', '.local', '.test', '.internal', '.example', '.invalid', '.lan', '.home.arpa'];

    public static function from(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || strlen($value) > 255 || preg_match('/[^\x21-\x7E]/', $value) === 1) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower(rtrim($parts['host'], '.'));
        $port = $parts['port'] ?? null;
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || ! self::publicHost($host)) {
            return null;
        }
        $origin = $scheme.'://'.$host.($port === null || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':'.$port);

        return strlen($origin) <= 255 ? $origin : null;
    }

    private static function publicHost(string $host): bool
    {
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        if (! str_contains($host, '.') || preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host) !== 1) {
            return false;
        }
        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return true;
    }
}
