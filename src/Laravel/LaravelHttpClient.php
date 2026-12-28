<?php

declare(strict_types=1);

namespace RunResq\Sensor\Laravel;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RunResq\Sensor\Contracts\HttpClient;
use RunResq\Sensor\Transport\Result;

/** The transport's HTTP calls through the host app's own HTTP client. */
final class LaravelHttpClient implements HttpClient
{
    public function request(string $method, string $url, string $token, array $headers, ?array $body, int $connectTimeout, int $timeout): Result
    {
        $pending = Http::withToken($token)->withHeaders($headers)->acceptJson()->asJson()
            ->connectTimeout($connectTimeout)->timeout($timeout)
            ->withoutRedirecting();

        return self::result($method === 'GET' ? $pending->get($url) : $pending->post($url, $body ?? []));
    }

    public function upload(string $url, string $token, array $headers, array $fields, string $filename, string $bytes, int $connectTimeout, int $timeout): Result
    {
        return self::result(Http::withToken($token)->withHeaders($headers)->acceptJson()
            ->connectTimeout($connectTimeout)->timeout($timeout)->withoutRedirecting()
            ->attach('files', $bytes, $filename)
            ->post($url, $fields));
    }

    private static function result(Response $response): Result
    {
        $retryAfter = $response->header('Retry-After');
        $body = $response->json();

        return new Result($response->status(), is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null, is_array($body) ? $body : null);
    }
}
