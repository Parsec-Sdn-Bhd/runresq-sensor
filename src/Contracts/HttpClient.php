<?php

declare(strict_types=1);

namespace RunResq\Sensor\Contracts;

use RunResq\Sensor\Transport\Result;

/**
 * The one HTTP call the transport makes, supplied by the package that is running (the running package's `Platform` class). It may throw: the transport turns that into a Result with status 0. An implementation
 * sends the key as a bearer token, asks for JSON and never follows a redirect (the key goes to the configured host and nowhere else).
 */
interface HttpClient
{
    /**
     * A JSON request; `$body` is not sent with a GET.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $body
     */
    public function request(string $method, string $url, string $token, array $headers, ?array $body, int $connectTimeout, int $timeout): Result;

    /**
     * A `multipart/form-data` POST: `$fields` as text parts and one file as the `files` part.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $fields
     */
    public function upload(string $url, string $token, array $headers, array $fields, string $filename, string $bytes, int $connectTimeout, int $timeout): Result;
}
