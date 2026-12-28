<?php

declare(strict_types=1);

namespace RunResq\Sensor\Browser;

use Closure;
use Illuminate\Support\Carbon;
use RunResq\Sensor\Capture\CaptureException;
use RunResq\Sensor\Sensor;

/**
 * What a browser said, as the raw material of an event (part 12 of the pre-launch plan, N1). Anyone on the internet can post to the app's address, so NOTHING a browser sends is trusted:
 *
 * - The shape is closed ({@see self::valid()}): `message`, `name`, `stack`, `path`, `browser`, each a bounded string, and nothing else.
 * - The class is `Browser\<name>` from a closed list, else `Browser\Error`: PHP also has a `TypeError`, so without this a forged error could join, and reopen, a server ticket.
 * - Frames: only `.js .mjs .ts .vue .jsx .tsx`; the site address and the build hash are stripped (`app-DhX3_a-1.js` is `app.js`); a function name is display text.
 * - Privacy: the page is the matching route's pattern, not the path (`/reset-password/{token}`); with no match, a long or numeric segment is replaced. Query strings and fragments of every address in the message and the stack are removed.
 * - The environment, release and time are the sensor's, never the browser's.
 *
 * Free text still goes through the scrubber afterwards ({@see BrowserCapture}).
 */
final class BrowserEvent
{
    public const MAX_BODY = 10240;

    public const NAMES = ['Error', 'EvalError', 'RangeError', 'ReferenceError', 'SyntaxError', 'TypeError', 'URIError'];

    public const MAX_FRAMES = 50;

    /** Of the up to 1400 characters the page sends: cut here, after the personal data is gone, and not in the page. */
    public const MESSAGE_KEPT = 1000;

    /** field => its longest value */
    private const FIELDS = ['message' => 4200, 'name' => 40, 'stack' => 8000, 'path' => 512, 'browser' => 40];

    private const SOURCE = '/\.(?:m?js|tsx?|jsx|vue)$/i';

    private const EXTENSION = '#(?:chrome|moz|safari(?:-web)?|ms-browser)-extension://#i';

    /** A browser event whose message is one of these is noise, and a stranger's too: never an event. */
    private const NOISE = ['/^\s*script error\.?\s*$/i', '/ResizeObserver loop/i'];

    /** The set of browsers the script names; anything else is `Other`. */
    private const BROWSERS = ['Chrome', 'Firefox', 'Safari', 'Edge', 'Opera', 'Other'];

    /** @param  mixed  $input  a decoded JSON body */
    public static function valid(mixed $input): bool
    {
        if (! is_array($input) || array_is_list($input) && $input !== [] || array_diff(array_keys($input), array_keys(self::FIELDS)) !== []) {
            return false;
        }
        foreach (self::FIELDS as $field => $max) {
            if (array_key_exists($field, $input) && (! is_string($input[$field]) || strlen($input[$field]) > $max || str_contains($input[$field], "\0"))) {
                return false;
            }
        }

        return is_string($input['message'] ?? null) && $input['message'] !== '';
    }

    /**
     * @param  array<string, string>  $input  a body that passed {@see self::valid()}
     * @param  Closure(string): ?string  $pattern  the app's route pattern for a path (null: none matches)
     * @return array<string, mixed>|null the raw event, or null when it is to be ignored
     */
    public static function build(array $input, string $environment, ?string $release, Closure $pattern): ?array
    {
        $message = $input['message'];
        $stack = $input['stack'] ?? '';
        foreach (self::NOISE as $noise) {
            if (preg_match($noise, $message) === 1) {
                return null;
            }
        }
        if (preg_match(self::EXTENSION, $message.' '.$stack) === 1) {
            return null;
        }
        $name = $input['name'] ?? 'Error';

        return [
            'exception_class' => 'Browser\\'.(in_array($name, self::NAMES, true) ? $name : 'Error'),
            'message' => self::noQuery($message),
            'stack_frames' => self::frames($stack),
            'route' => self::route($input['path'] ?? '', $pattern),
            'http_method' => null,
            'url_path' => null,
            'headers' => [],
            'input' => [],
            'environment_name' => $environment,
            'release_version' => $release ?? 'unknown',
            'occurred_at' => Carbon::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'sensor_version' => Sensor::VERSION,
            'sensor_event_id' => CaptureException::eventId(),
            'browser_error' => true,
            'browser' => in_array($input['browser'] ?? 'Other', self::BROWSERS, true) ? $input['browser'] : 'Other',
        ];
    }

    /** Every address's query string and fragment removed, in a message or a stack. */
    public static function noQuery(string $text): string
    {
        $text = preg_replace('~(\b(?:https?|wss?|ftp)://[^\s?#)"\'<>]*)[?#][^\s)"\'<>]*~i', '$1', $text) ?? '';

        return preg_replace('~((?<![\w.:])/[^\s?#)"\'<>]*)[?#][^\s)"\'<>]*~', '$1', $text) ?? '';
    }

    /**
     * Frames from a Chrome (`at fn (url:line:col)`) or a Firefox and Safari (`fn@url:line:col`) stack: source files only, no site address, no build hash, no query.
     *
     * @return list<array{file: string, line: int, function?: string}>
     */
    public static function frames(string $stack): array
    {
        $frames = [];
        foreach (preg_split('/\R/', $stack) ?: [] as $line) {
            if (count($frames) >= self::MAX_FRAMES) {
                break;
            }
            if (preg_match('/^\s*at\s+(?:(?<fn>.*?)\s+\()?(?<url>[^()\s]+?):(?<line>\d+):\d+\)?\s*$/', $line, $m) !== 1 && preg_match('/^\s*(?<fn>[^@\s]*)@(?<url>\S+?):(?<line>\d+):\d+\s*$/', $line, $m) !== 1) {
                continue;
            }
            $file = self::file($m['url']);
            if ($file === null) {
                continue;
            }
            $function = trim($m['fn']);
            $frames[] = ['file' => $file, 'line' => (int) $m['line']] + ($function !== '' ? ['function' => substr(self::noQuery($function), 0, 120)] : []);
        }

        return $frames;
    }

    /** `https://shop.test/assets/app-DhX3_a-1.js?v=2` becomes `assets/app.js`; null when it is not a source file. */
    public static function file(string $url): ?string
    {
        $path = preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//[^/]*~i', '', $url) ?? '';
        $path = preg_replace('~[?#].*$~', '', $path) ?? '';
        $path = ltrim($path, '/');
        if ($path === '' || preg_match(self::SOURCE, $path) !== 1 || preg_match('~^[a-z][a-z0-9+.-]*:~i', $path) === 1) {
            return null;
        }

        // A build hash: eight characters of the bundler's alphabet that hold a digit or a capital, joined to the name by `-` or `.` just before the extension.
        return preg_replace('/[-.](?=[A-Za-z0-9_-]{0,7}[0-9A-Z])[A-Za-z0-9_-]{8}(?=\.[a-z]+$)/', '', $path);
    }

    /**
     * The route's pattern for the page, `/reset-password/{token}`; with no match the path with its long or numeric segments replaced. Never the path itself when a segment may be a secret.
     *
     * @param  Closure(string): ?string  $pattern
     */
    public static function route(string $path, Closure $pattern): ?string
    {
        $path = preg_replace('~[?#].*$~', '', $path) ?? '';
        if ($path === '' || $path[0] !== '/') {
            return null;
        }
        $matched = $pattern($path);
        if (is_string($matched) && $matched !== '') {
            return '/'.ltrim($matched, '/');
        }
        // No route matched: every segment becomes `{x}`, so a stranger can write no words into a title the client reads.
        $segments = array_map(fn (string $segment): string => $segment === '' ? '' : '{x}', explode('/', $path));

        return substr(implode('/', $segments), 0, 255);
    }
}
