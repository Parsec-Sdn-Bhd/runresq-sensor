<?php

declare(strict_types=1);

namespace RunResq\Sensor\Capture;

use RunResq\Sensor\Platform;
use RunResq\Sensor\Scrub\Scrubber;
use RunResq\Sensor\Sensor;
use Throwable;

/**
 * An exception and its request, as the unscrubbed raw material of an event: class, message, stack,
 * route, HTTP method, environment, release. Nothing leaves this class unscrubbed: the pipeline passes every free-text
 * field through the scrubber before an event exists.
 */
final class CaptureException
{
    /** A trace deeper than this is not read further: 100 frames locate any bug. */
    public const MAX_FRAMES = 100;

    /**
     * @return array{exception_class: string, message: string, stack_frames: list<array<string, mixed>>, route: ?string,
     *     http_method: ?string, url_path: ?string, headers: array<string, mixed>, input: array<string, mixed>,
     *     environment_name: string, release_version: string, occurred_at: string, sensor_version: string, sensor_event_id: string}
     */
    public function build(Throwable $e, ?object $request, string $environment, ?string $release, string $basePath): array
    {
        $request = Platform::request($request);

        return [
            'exception_class' => self::named($e::class),
            'message' => self::named($e->getMessage()),
            'stack_frames' => $this->frames($e, $basePath),
            'route' => $request === null ? null : '/'.ltrim($request->routeUri(), '/'),
            'http_method' => $request?->method(),
            'url_path' => $request === null ? null : '/'.ltrim($request->path(), '/'),
            'headers' => $request === null ? [] : $request->headers(),
            'input' => $request === null ? [] : $request->input(),
            'environment_name' => $environment,
            'release_version' => $release ?? 'unknown',
            'occurred_at' => Platform::now()->format('Y-m-d\TH:i:s.u\Z'),
            'sensor_version' => Sensor::VERSION,
            'sensor_event_id' => self::eventId(),
        ];
    }

    /**
     * This capture's own id, minted once here and carried unchanged through the scrub, the buffer and every resend, so the hub can absorb a batch it already holds (a retry after a lost 202). A random
     * (version 4) UUID, lowercase and hyphenated; 16 bytes of `random_bytes`, no dependency, and nothing in it comes from the event.
     */
    public static function eventId(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20, 12);
    }

    /** PHP names an anonymous class `class@anonymous`, a NUL, the file's full path, its line and a counter: the hub refuses a NUL, and the path says nothing the frame does not. The name ends at `@anonymous`. */
    private static function named(string $text): string
    {
        return str_contains($text, "@anonymous\0") ? (preg_replace('/@anonymous\x00[^\n\x00]*?(?::\d+\$[0-9a-f]+|\z)/', '@anonymous', $text) ?? $text) : $text;
    }

    /**
     * The throw site first, then the trace; `file` relative to the application root (the ingest contract: the
     * fingerprint must survive a deploy to a new path).
     *
     * @return list<array<string, mixed>>
     */
    private function frames(Throwable $e, string $basePath): array
    {
        $base = rtrim($basePath, '/').'/';
        $relative = fn (?string $file): ?string => $file === null ? null : (str_starts_with($file, $base) ? substr($file, strlen($base)) : $file);
        $frames = [['file' => $relative($e->getFile()), 'line' => $e->getLine()]];
        foreach ($e->getTrace() as $frame) {
            if (count($frames) >= self::MAX_FRAMES) {
                break;
            }
            // Every PHP frame names its function; file, line and class are absent for internal calls and closures.
            $frames[] = array_filter([
                'file' => $relative($frame['file'] ?? null),
                'line' => $frame['line'] ?? null,
                'class' => isset($frame['class']) ? self::named($frame['class']) : null,
                'function' => self::named($frame['function']),
            ], fn (mixed $v): bool => $v !== null);
        }

        return $frames;
    }
}
