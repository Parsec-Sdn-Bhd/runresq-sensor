<?php

declare(strict_types=1);

namespace RunResq\Sensor\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use RunResq\Sensor\Contracts\CapturedRequest;

/** A Laravel request as the capture reads it. */
final class LaravelRequest implements CapturedRequest
{
    public function __construct(private readonly Request $request) {}

    public function method(): string
    {
        return $this->request->method();
    }

    public function path(): string
    {
        return $this->request->path();
    }

    public function routeUri(): string
    {
        /** @var Route|null $route the framework types it non-null, but an unmatched request has none */
        $route = $this->request->route();

        return $route === null ? $this->request->path() : $route->uri();
    }

    public function headers(): array
    {
        return array_map(fn (array $v): string => implode(', ', $v), $this->request->headers->all());
    }

    public function input(): array
    {
        return $this->request->all();
    }

    public function startedAt(): mixed
    {
        return $this->request->server('REQUEST_TIME_FLOAT');
    }
}
