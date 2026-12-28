<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use RunResq\Sensor\Browser\BrowserErrorController;

/*
 * Browser error capture (part 12): registered by the provider only when `RUNRESQ_BROWSER_ERRORS` is on, so with it off the address is an ordinary 404. No `web` group (no session, no CSRF token, no cookie); the limits (20 a minute per
 * address, 100 a minute for the whole app) are the controller's own and are counted only for a request that passed the origin check, so a refused post never writes to the cache.
 */
Route::prefix((string) config('runresq-sensor.widget.prefix', 'runresq'))
    ->post('error', BrowserErrorController::class)
    ->name('runresq-sensor.browser.error');
