<?php

declare(strict_types=1);

namespace RunResq\Sensor\Browser;

use Illuminate\Support\Facades\Config;
use RunResq\Sensor\Sensor;

/**
 * What the Blade directive `@runresqBrowserErrors($nonce)` prints: the browser script inline, carrying the report address in `data-url`, with the page's CSP nonce when one is given. With the setting off, or the sensor off, or this
 * environment left out of `RUNRESQ_REPORT_ENVIRONMENTS`, it prints nothing at all. Put it before the app's own bundle, so an error in that bundle is caught.
 */
final class Snippet
{
    public static function render(?string $nonce = null): string
    {
        if (! self::on()) {
            return '';
        }
        $path = __DIR__.'/../../resources/dist/runresq-browser.js';
        $code = is_file($path) ? @file_get_contents($path) : false;
        if ($code === false || str_contains($code, '</script')) {
            return '';
        }
        $attributes = ($nonce !== null && preg_match('/^[A-Za-z0-9+\/=_-]{8,128}$/D', $nonce) === 1 ? ' nonce="'.$nonce.'"' : '').' data-url="'.e(self::address()).'"';

        return '<script'.$attributes.'>'.$code.'</script>';
    }

    /** Whether the route and the script exist: the setting is on, the sensor is not switched off and this environment reports. */
    public static function on(): bool
    {
        $environment = (string) (Config::get('runresq-sensor.environment') ?? app()->environment());

        return Config::get('runresq-sensor.enabled', true) && (bool) Config::get('runresq-sensor.browser_errors', false)
            && Sensor::reportsFrom($environment, Config::get('runresq-sensor.report_environments'));
    }

    public static function address(): string
    {
        return '/'.trim((string) Config::get('runresq-sensor.widget.prefix', 'runresq'), '/').'/error';
    }
}
