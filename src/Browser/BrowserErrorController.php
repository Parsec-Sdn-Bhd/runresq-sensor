<?php

declare(strict_types=1);

namespace RunResq\Sensor\Browser;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use RunResq\Sensor\Widget\OriginGuard;
use Throwable;

/**
 * `POST /runresq/error`: a page's own script reports an error to the app that served it. Anyone on the internet can post here, so the route answers only a same-origin browser ({@see OriginGuard}), only JSON of at most 8 KB in the closed shape
 * ({@see BrowserEvent::valid()}), and is throttled per address and for the whole app (the provider's `runresq-browser` limiter). Every answer is empty with `no-store` and no cookie or CORS header: `204` for an accepted or an ignored error,
 * so a stranger learns nothing about what was kept. The route exists only when `RUNRESQ_BROWSER_ERRORS` is on.
 */
final class BrowserErrorController
{
    public function __construct(private readonly BrowserCapture $capture) {}

    public function __invoke(Request $request): Response
    {
        try {
            if (! OriginGuard::allows($request)) {
                return $this->empty(403);
            }
            if (! $this->withinLimits($request)) {
                return new Response('', 429, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'Retry-After' => '60']);
            }
            if (! str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'application/json')) {
                return $this->empty(415);
            }
            $length = $request->headers->get('Content-Length');
            $raw = is_numeric($length) && (int) $length > BrowserEvent::MAX_BODY ? null : $request->getContent();
            if ($raw === null || strlen($raw) > BrowserEvent::MAX_BODY) {
                return $this->empty(413);
            }
            try {
                $input = json_decode($raw, true, 3, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return $this->empty(400);
            }
            if (! BrowserEvent::valid($input)) {
                return $this->empty(422);
            }
            /** @var array<string, string> $input */
            $this->capture->accept($input);

            return $this->empty(204);
        } catch (Throwable) {
            return $this->empty(204); // nothing about an internal failure is told to a stranger
        }
    }

    /** Counted AFTER the origin check (a refused stranger writes nothing to the cache): 20 a minute from one address and 100 a minute for the whole app. */
    private function withinLimits(Request $request): bool
    {
        foreach (['runresq-browser:ip:'.$request->ip() => 20, 'runresq-browser:app' => 100] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return false;
            }
        }
        foreach (array_keys(['runresq-browser:ip:'.$request->ip() => 20, 'runresq-browser:app' => 100]) as $key) {
            RateLimiter::hit($key, 60);
        }

        return true;
    }

    private function empty(int $status): Response
    {
        return new Response('', $status, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
