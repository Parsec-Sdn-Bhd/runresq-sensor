<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use RunResq\Sensor\Widget\RelayController;

/*
 * The widget's relay. No `web` group: no session, no CSRF token and no cookie of any kind (the reporter is anonymous); the host may add middleware (a throttle)
 * through `runresq-sensor.widget.middleware`. The relay is throttled by default per address (`runresq-sensor.widget.throttle`, 60 a minute; the origin guard stays in the controller). The paths are the convention the widget's INTEGRATION_LOG contract proposes (`POST /runresq/report`, `GET /runresq/config`).
 */
// The default holds for a host whose published config predates the key (the package merges its config one level deep, so a published `widget` array replaces ours whole).
$throttle = config('runresq-sensor.widget.throttle', '60,1');
// Only `requests,minutes` is taken (anything else falls back to the default rather than 500 every request), and the bucket is named so the relay shares none with a host route that is also throttle:60,1.
if (is_string($throttle) && $throttle !== '' && preg_match('/^\d+,\d+$/', $throttle) !== 1) {
    $throttle = '60,1';
}

Route::prefix((string) config('runresq-sensor.widget.prefix'))
    ->middleware([...(is_string($throttle) && $throttle !== '' ? ['throttle:'.$throttle.',runresq-widget'] : []), ...(array) config('runresq-sensor.widget.middleware', [])])
    ->group(function (): void {
        Route::post('report', [RelayController::class, 'report'])->name('runresq-sensor.widget.report');
        Route::get('config', [RelayController::class, 'config'])->name('runresq-sensor.widget.config');
        Route::get('runresq-widget.js', [RelayController::class, 'asset'])->name('runresq-sensor.widget.asset');
    });
