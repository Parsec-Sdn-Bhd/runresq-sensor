import { describe, expect, it, vi } from 'vitest';
import { MAX_PER_PAGE, browserName, createReporter, errorName, type Environment } from '../browser/core';

const CHROME = 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

function make(over: Partial<Environment> = {}) {
    const send = vi.fn<(url: string, body: string) => void>();
    const reporter = createReporter({ url: '/runresq/error', userAgent: CHROME, path: () => '/orders/42', send, ...over });

    return { reporter, send };
}

const fail = (error: Error, filename = 'https://shop.test/assets/app-DhX3_a-1.js'): ErrorEvent => ({ error, message: error.message, filename }) as ErrorEvent;
const bodies = (send: ReturnType<typeof make>['send']) => send.mock.calls.map(([, body]) => JSON.parse(body) as Record<string, string>);

describe('browser error capture', () => {
    it('sends message, stack, page path, browser name and the error name, and nothing else', () => {
        const { reporter, send } = make();
        reporter.error(fail(new TypeError('x is undefined')));

        expect(send).toHaveBeenCalledTimes(1);
        expect(send.mock.calls[0]?.[0]).toBe('/runresq/error');
        const body = bodies(send)[0] ?? {};
        expect(Object.keys(body).sort()).toEqual(['browser', 'message', 'name', 'path', 'stack']);
        expect(body).toMatchObject({ message: 'x is undefined', name: 'TypeError', path: '/orders/42', browser: 'Chrome' });
        expect(body.stack).toContain('x is undefined');
    });

    it('never sends the same error twice', () => {
        const { reporter, send } = make();
        const error = new Error('same');
        reporter.error(fail(error));
        reporter.error(fail(error));
        reporter.rejection({ reason: error } as PromiseRejectionEvent);

        expect(send).toHaveBeenCalledTimes(1);
    });

    it(`sends at most ${MAX_PER_PAGE} different errors a page`, () => {
        const { reporter, send } = make();
        for (let i = 0; i < 25; i++) {
            reporter.error(fail(new Error(`boom ${i}`)));
        }

        expect(send).toHaveBeenCalledTimes(MAX_PER_PAGE);
        expect(reporter.sent()).toBe(MAX_PER_PAGE);
    });

    it('ignores "Script error.", ResizeObserver noise and browser extensions', () => {
        const { reporter, send } = make();
        reporter.error({ error: null, message: 'Script error.', filename: '' } as ErrorEvent);
        reporter.error(fail(new Error('ResizeObserver loop completed with undelivered notifications.')));
        reporter.error(fail(new Error('ResizeObserver loop limit exceeded')));
        reporter.error(fail(new Error('boom'), 'chrome-extension://abcdef/content.js'));
        const inExtension = new Error('boom');
        inExtension.stack = 'Error: boom\n    at x (moz-extension://1234/inject.js:1:2)';
        reporter.error(fail(inExtension));

        expect(send).not.toHaveBeenCalled();
    });

    it('sends an unhandled rejection, whatever was rejected, under the closed list of names', () => {
        const { reporter, send } = make();
        reporter.rejection({ reason: new RangeError('too big') } as PromiseRejectionEvent);
        reporter.rejection({ reason: 'plain string' } as PromiseRejectionEvent);
        class Custom extends Error {
            override name = 'MyAppError';
        }
        reporter.rejection({ reason: new Custom('custom') } as PromiseRejectionEvent);

        expect(bodies(send).map((b) => [b.name, b.message])).toEqual([['RangeError', 'too big'], ['Error', 'plain string'], ['Error', 'custom']]);
        expect(errorName(new Custom('x'))).toBe('Error');
    });

    it('never throws into the page, even when the send does', () => {
        const { reporter } = make({
            send: () => {
                throw new Error('network');
            },
        });

        expect(() => reporter.error(fail(new Error('boom')))).not.toThrow();
        expect(() => reporter.rejection({ reason: undefined } as PromiseRejectionEvent)).not.toThrow();
    });

    it('bounds what it sends and names the browser', () => {
        const { reporter, send } = make({ path: () => `/${'a'.repeat(900)}` });
        const long = new Error('m'.repeat(5000));
        long.stack = `Error\n${'at x (app.js:1:1)\n'.repeat(1000)}`;
        reporter.error(fail(long));

        const body = bodies(send)[0] ?? {};
        expect(body.message).toHaveLength(1400);
        expect(body.stack?.length).toBeLessThanOrEqual(4000);
        expect(body.path).toHaveLength(512);
        expect(JSON.stringify(body).length).toBeLessThan(8192);
        expect(browserName('Mozilla/5.0 Firefox/127.0')).toBe('Firefox');
        expect(browserName('Mozilla/5.0 Chrome/126 Safari/537 Edg/126')).toBe('Edge');
        expect(browserName('curl/8')).toBe('Other');
    });
});
