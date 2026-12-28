<?php

declare(strict_types=1);

namespace RunResq\Sensor;

use DateTimeInterface;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RunResq\Sensor\Contracts\CapturedRequest;
use RunResq\Sensor\Contracts\HttpClient;
use RunResq\Sensor\Facts\LargestTables;
use RunResq\Sensor\Laravel\LaravelHttpClient;
use RunResq\Sensor\Laravel\LaravelRequest;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Everything the shared code needs from the framework it runs in, in one place: this is the Laravel package's. `runresq/sensor-php` carries the same code with its own copy of this class (and of
 * {@see Sensor}), so no shared file names a framework class. `scripts/release/sensor-php-build.sh` refuses a shared file that does.
 */
final class Platform
{
    public static function http(): HttpClient
    {
        return new LaravelHttpClient;
    }

    public static function request(?object $request): ?CapturedRequest
    {
        return $request instanceof Request ? new LaravelRequest($request) : ($request instanceof CapturedRequest ? $request : null);
    }

    /** The status the app answers an error with. */
    public static function statusOf(Throwable $e): int
    {
        return $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
    }

    public static function now(): DateTimeInterface
    {
        return Carbon::now('UTC');
    }

    public static function uuid7(): string
    {
        return (string) Str::uuid7();
    }

    public static function critical(string $message): void
    {
        Log::critical($message);
    }

    public static function warning(string $message): void
    {
        Log::warning($message);
    }

    public static function frameworkVersion(): string
    {
        return Application::VERSION;
    }

    /** What the store alarm tells the reader to run. */
    public static function doctorHint(): string
    {
        return ' Run `php artisan runresq-sensor:doctor`.';
    }

    public static function databaseDriver(): ?string
    {
        return LargestTables::driver();
    }
}
