<?php

declare(strict_types=1);

namespace RunResq\Sensor\Contracts;

/** The request an error was raised in, as the capture reads it. Nothing from it leaves the app unscrubbed. */
interface CapturedRequest
{
    public function method(): string;

    /** The path as asked for, without the query string. */
    public function path(): string;

    /** The matched route's pattern (`orders/{id}`), else the path. */
    public function routeUri(): string;

    /** @return array<string, string> one value per header name */
    public function headers(): array;

    /** @return array<string, mixed> the query and body fields */
    public function input(): array;

    /** PHP's `REQUEST_TIME_FLOAT`, or null when the server gave none. */
    public function startedAt(): mixed;
}
