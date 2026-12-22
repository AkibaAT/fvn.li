import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';

type Listener = (event: CustomEvent) => void;

const listeners = new Map<string, Set<Listener>>();

vi.mock('@inertiajs/svelte', () => ({
    router: {
        on: vi.fn((name: string, callback: Listener) => {
            if (!listeners.has(name)) {
                listeners.set(name, new Set());
            }
            listeners.get(name)!.add(callback);

            return () => {
                listeners.get(name)?.delete(callback);
            };
        }),
    },
}));

import { installOfflineNavigationFallback } from './offline-navigation-fallback';

function emit(name: string, detail: unknown): CustomEvent {
    const event = new CustomEvent(`inertia:${name}`, { cancelable: true, detail });
    for (const listener of listeners.get(name) ?? []) {
        listener(event);
    }

    return event;
}

function makeVisit(overrides: Partial<Record<string, unknown>> = {}) {
    return {
        method: 'get',
        url: new URL('http://localhost:3000/games'),
        prefetch: false,
        async: false,
        only: [],
        except: [],
        ...overrides,
    };
}

describe('installOfflineNavigationFallback', () => {
    let cleanup: (() => void) | null = null;

    beforeEach(() => {
        listeners.clear();
        window.history.replaceState({}, '', '/');
    });

    afterEach(() => {
        cleanup?.();
        cleanup = null;
    });

    test('falls back to full navigation on 502/504 non-Inertia responses for GET page visits', () => {
        const navigate = vi.fn();
        cleanup = installOfflineNavigationFallback(navigate);

        emit('start', { visit: makeVisit({ url: new URL(`${window.location.origin}/games`) }) });
        const event = emit('httpException', {
            response: { status: 502, headers: { 'content-type': 'text/html' }, data: 'Bad Gateway' },
        });

        expect(event.defaultPrevented).toBe(true);
        expect(navigate).toHaveBeenCalledWith(`${window.location.origin}/games`);
    });

    test('ignores non-gateway status codes and valid Inertia responses', () => {
        const navigate = vi.fn();
        cleanup = installOfflineNavigationFallback(navigate);

        emit('start', { visit: makeVisit({ url: new URL(`${window.location.origin}/games`) }) });
        const notFound = emit('httpException', {
            response: { status: 404, headers: { 'content-type': 'text/html' }, data: 'Not Found' },
        });
        const inertiaError = emit('httpException', {
            response: { status: 502, headers: { 'X-Inertia': 'true' }, data: {} },
        });

        expect(notFound.defaultPrevented).toBe(false);
        expect(inertiaError.defaultPrevented).toBe(false);
        expect(navigate).not.toHaveBeenCalled();
    });

    test('ignores POST, partial reload, same-URL, and finished visits', () => {
        const navigate = vi.fn();
        cleanup = installOfflineNavigationFallback(navigate);

        emit('start', { visit: makeVisit({ method: 'post', url: new URL(`${window.location.origin}/games`) }) });
        expect(emit('httpException', { response: { status: 502, headers: {}, data: '' } }).defaultPrevented).toBe(false);

        emit('start', { visit: makeVisit({ only: ['games'], url: new URL(`${window.location.origin}/games`) }) });
        expect(emit('httpException', { response: { status: 502, headers: {}, data: '' } }).defaultPrevented).toBe(false);

        emit('start', { visit: makeVisit({ url: new URL(window.location.href) }) });
        expect(emit('httpException', { response: { status: 502, headers: {}, data: '' } }).defaultPrevented).toBe(false);

        emit('start', { visit: makeVisit({ url: new URL(`${window.location.origin}/games`) }) });
        emit('finish', { visit: makeVisit({ url: new URL(`${window.location.origin}/games`) }) });
        expect(emit('httpException', { response: { status: 502, headers: {}, data: '' } }).defaultPrevented).toBe(false);

        expect(navigate).not.toHaveBeenCalled();
    });

    test('preserves active GET navigation when background prefetch runs', () => {
        const navigate = vi.fn();
        cleanup = installOfflineNavigationFallback(navigate);

        emit('start', { visit: makeVisit({ url: new URL(`${window.location.origin}/games`) }) });
        emit('start', { visit: makeVisit({ prefetch: true, url: new URL(`${window.location.origin}/tags`) }) });
        emit('finish', { visit: makeVisit({ prefetch: true, url: new URL(`${window.location.origin}/tags`) }) });

        const event = emit('httpException', {
            response: { status: 504, headers: { 'content-type': 'text/html' }, data: 'Gateway Timeout' },
        });

        expect(event.defaultPrevented).toBe(true);
        expect(navigate).toHaveBeenCalledWith(`${window.location.origin}/games`);
    });
});
