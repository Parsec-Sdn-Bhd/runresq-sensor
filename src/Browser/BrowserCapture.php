<?php

declare(strict_types=1);

namespace RunResq\Sensor\Browser;

use Closure;
use RunResq\Sensor\Buffer\RingBuffer;
use RunResq\Sensor\Contracts\Counter;
use RunResq\Sensor\Scrub\Scrubber;
use RunResq\Sensor\Wire\EventEncoder;
use Throwable;

/**
 * A browser's error, sanitised ({@see BrowserEvent}), scrubbed like any event, and put in its OWN small buffer (200 events, {@see self::MAX_EVENTS}), which the flush drains after the server errors. It never touches the server errors' buffer,
 * so a flood of browser errors cannot push a real error out; and it never touches `captured_events`, the source of `errors.per_minute`, so a stranger cannot raise an error-rate alert. It has counters of its own. It never raises into the app.
 */
final class BrowserCapture
{
    public const MAX_EVENTS = 200;

    public const CAPTURED = 'captured_browser_events';

    public const DROPPED = 'dropped_browser_events';

    /**
     * @param  Closure(string): ?string  $pattern  the app's route pattern for a path
     * @param  Closure(): void  $afterPush  asks for a flush once the response is sent (the sink's way); a no-op where the SAPI does not detach
     */
    public function __construct(
        private readonly RingBuffer $buffer,
        private readonly Scrubber $scrubber,
        private readonly EventEncoder $encoder,
        private readonly Counter $counter,
        private readonly string $environment,
        private readonly ?string $release,
        private readonly bool $reports,
        private readonly Closure $pattern,
        private readonly Closure $afterPush,
    ) {}

    /** @param  array<string, string>  $input  a body that passed {@see BrowserEvent::valid()} */
    public function accept(array $input): void
    {
        // An environment left out of RUNRESQ_REPORT_ENVIRONMENTS sends no error event: nothing is captured, buffered or counted.
        if (! $this->reports) {
            return;
        }
        try {
            $raw = BrowserEvent::build($input, $this->environment, $this->release, $this->pattern);
            if ($raw === null) {
                return;
            }
            $event = $raw;
            $event['message'] = BrowserEvent::noQuery($this->scrubber->scrubText((string) $input['message'], BrowserEvent::MESSAGE_KEPT));
            $event['stack_frames'] = $this->scrubber->scrubStructural($raw['stack_frames']);
            $event['route'] = is_string($raw['route']) ? $this->scrubber->scrubStructural($raw['route']) : null;
            if (! $this->buffer->push($this->encoder->event($event))) {
                $this->count(self::DROPPED);

                return;
            }
            $this->count(self::CAPTURED);
            ($this->afterPush)();
        } catch (Throwable) {
            $this->count(self::DROPPED);
        }
    }

    private function count(string $name): void
    {
        try {
            $this->counter->increment($name);
        } catch (Throwable) {
            // The counter must not become the outage either.
        }
    }
}
