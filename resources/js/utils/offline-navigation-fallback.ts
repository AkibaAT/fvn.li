import { router } from '@inertiajs/svelte';

const ORIGIN_UNAVAILABLE_STATUSES = new Set([502, 504, 520, 521, 522, 523, 524]);

function isOriginUnavailable(status: number, headers?: Record<string, string>): boolean {
    if (!ORIGIN_UNAVAILABLE_STATUSES.has(status)) {
        return false;
    }

    if (!headers) {
        return true;
    }

    return !Object.keys(headers).some((key) => key.toLowerCase() === 'x-inertia');
}

/**
 * When origin is down behind Cloudflare, Inertia XHR visits (`X-Inertia: true`)
 * bypass the HTML edge cache and receive a 502/504 HTML response. Fall back to a
 * full browser navigation for GET page visits so Cloudflare can serve a cached
 * HTML page or Always Online snapshot instead of showing an Inertia error modal.
 */
export function installOfflineNavigationFallback(navigate: (url: string) => void = (url) => window.location.assign(url)): () => void {
    let activeGetVisitUrl: string | null = null;

    const removeStart = router.on('start', (event) => {
        const visit = event.detail.visit;

        if (visit.prefetch || visit.async) {
            return;
        }

        const isFullGetNavigation = visit.method === 'get' && visit.only.length === 0 && visit.except.length === 0;
        activeGetVisitUrl = isFullGetNavigation ? visit.url.href : null;
    });

    const removeHttpException = router.on('httpException', (event) => {
        const targetUrl = activeGetVisitUrl;
        if (!targetUrl) {
            return;
        }

        const { status, headers } = event.detail.response;
        if (!isOriginUnavailable(status, headers)) {
            return;
        }

        if (targetUrl === window.location.href) {
            return;
        }

        try {
            if (new URL(targetUrl).origin !== window.location.origin) {
                return;
            }
        } catch {
            return;
        }

        activeGetVisitUrl = null;
        event.preventDefault();
        navigate(targetUrl);
    });

    const removeFinish = router.on('finish', (event) => {
        const visit = event.detail.visit;
        if (!visit.prefetch && !visit.async) {
            activeGetVisitUrl = null;
        }
    });

    return () => {
        removeStart();
        removeHttpException();
        removeFinish();
    };
}
