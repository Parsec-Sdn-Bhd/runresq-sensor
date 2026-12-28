// @vitest-environment node
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { build } from 'vite';
import { describe, expect, it } from 'vitest';

const DIST = `${process.cwd()}/packages/sensor/resources/dist/runresq-browser.js`;
const committed = (): string => readFileSync(DIST, 'utf8');

async function rebuilt(): Promise<string> {
    const out = await build({ configFile: `${process.cwd()}/vite.browser.config.ts`, logLevel: 'silent', build: { write: false } });
    const outputs = Array.isArray(out) ? out : [out];
    const chunks = outputs.flatMap((o) => ('output' in o ? o.output : [])).filter((c) => c.type === 'chunk');
    expect(chunks).toHaveLength(1);

    return (chunks[0] as unknown as { code: string }).code;
}

describe('the committed browser script (packages/sensor/resources/dist/runresq-browser.js)', () => {
    it('is small: under 2 KB gzipped', () => {
        const gz = gzipSync(committed()).length;

        expect(gz).toBeLessThan(2 * 1024);
        expect(gz).toBeGreaterThan(200);
    });

    it('is what the sources build to, byte for byte, and the build is deterministic (a stale dist is red)', async () => {
        const first = await rebuilt();
        const second = await rebuilt();

        expect(second).toBe(first);
        expect(committed()).toBe(first);
    }, 60_000);

    it('reaches only the app: no absolute address, hub, key, storage, cookie or dynamic code, and one request', () => {
        const code = committed();

        expect(code).not.toMatch(/https?:\/\//);
        expect(code).not.toMatch(/\/ingest\/|rsk_|Authorization|Bearer|api_key/i);
        expect(code).not.toMatch(/localStorage|sessionStorage|document\.cookie|indexedDB/);
        expect(code).not.toMatch(/\beval\s*\(|new Function|XMLHttpRequest|sendBeacon|WebSocket/);
        expect(code.match(/fetch\(/g)).toHaveLength(1);
        expect(code).toContain('data-url');
    });

    it('is one IIFE with no global and no closing script tag (it is printed inline)', () => {
        const code = committed();

        expect(code.trimStart().startsWith('(function')).toBe(true);
        expect(code).not.toMatch(/<\/script/i);
    });
});
