import { createReporter } from './core';

// The inline script the Blade directive prints carries the report address in `data-url`; without one nothing is installed.
const script = document.currentScript;
const url = script?.getAttribute('data-url') ?? '';
if (url.startsWith('/')) {
    const reporter = createReporter({
        url,
        userAgent: navigator.userAgent,
        path: () => window.location.pathname,
        send: (address, body) => {
            void fetch(address, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true, credentials: 'omit' }).catch(() => undefined);
        },
    });
    window.addEventListener('error', reporter.error);
    window.addEventListener('unhandledrejection', reporter.rejection);
}
