/**
 * Browser error capture (part 12 of the pre-launch plan, N1). It catches `error` and `unhandledrejection`, sends at most MAX_PER_PAGE a page and never the same one twice, ignores "Script error.", browser-extension code and ResizeObserver noise,
 * and sends message, stack, page path and browser name to the app's own `/runresq/error`. It never throws into the page and reads no cookie, storage or form.
 */
export const MAX_PER_PAGE = 10;
/** The error names the hub's closed list knows; anything else is sent as `Error`. */
const NAMES = ['Error', 'EvalError', 'RangeError', 'ReferenceError', 'SyntaxError', 'TypeError', 'URIError'] as const;
const IGNORED_MESSAGES: readonly RegExp[] = [/^\s*script error\.?\s*$/i, /ResizeObserver loop/i];
const EXTENSION = /(?:chrome|moz|safari(?:-web)?|ms-browser)-extension:\/\//i;
const BROWSERS: ReadonlyArray<readonly [string, RegExp]> = [
    ['Edge', /\bEdg(?:e|A|iOS)?\//],
    ['Opera', /\bOPR\//],
    ['Chrome', /\b(?:Chrome|CriOS)\//],
    ['Firefox', /\b(?:Firefox|FxiOS)\//],
    ['Safari', /\bSafari\//],
];

export interface BrowserErrorBody {
    message: string;
    name: string;
    stack: string;
    path: string;
    browser: string;
}

export interface Environment {
    url: string;
    userAgent: string;
    path: () => string;
    send: (url: string, body: string) => void;
}

export function browserName(userAgent: string): string {
    return BROWSERS.find(([, pattern]) => pattern.test(userAgent))?.[0] ?? 'Other';
}

/** A thrown value's name, only when it is one of the closed list. */
export function errorName(value: unknown): string {
    const name = value instanceof Error ? value.name : '';

    return (NAMES as readonly string[]).includes(name) ? name : 'Error';
}

/** The decision, with no side effect: null when this error is to be ignored. */
export function describe(name: string, message: string, stack: string, path: string, userAgent: string): BrowserErrorBody | null {
    if (IGNORED_MESSAGES.some((pattern) => pattern.test(message)) || EXTENSION.test(stack) || EXTENSION.test(message)) {
        return null;
    }

    return { message: message.slice(0, 1400), name, stack: stack.slice(0, 4000), path: path.slice(0, 512), browser: browserName(userAgent) };
}

export function createReporter(env: Environment): { error: (event: ErrorEvent) => void; rejection: (event: PromiseRejectionEvent) => void; sent: () => number } {
    const seen = new Set<string>();
    const report = (name: string, message: string, stack: string, file: string): void => {
        try {
            if (seen.size >= MAX_PER_PAGE || EXTENSION.test(file)) {
                return;
            }
            const body = describe(name, message, stack, env.path(), env.userAgent);
            if (body === null) {
                return;
            }
            const key = `${body.name}|${body.message}|${(body.stack.split('\n')[0] ?? '').trim()}`;
            if (seen.has(key)) {
                return;
            }
            seen.add(key);
            env.send(env.url, JSON.stringify(body));
        } catch {
            // Never into the page.
        }
    };

    return {
        error: (event) => report(errorName(event.error), String(event.message ?? ''), event.error instanceof Error ? (event.error.stack ?? '') : '', String(event.filename ?? '')),
        rejection: (event) => {
            const reason: unknown = event.reason;
            report(reason instanceof Error ? errorName(reason) : 'Error', reason instanceof Error ? reason.message : String(reason), reason instanceof Error ? (reason.stack ?? '') : '', '');
        },
        sent: () => seen.size,
    };
}
