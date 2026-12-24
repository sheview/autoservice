import { router, usePage } from '@inertiajs/vue3';

/**
 * Every Inertia request carries the CSRF token of the page itself (X-CSRF-TOKEN, from the shared
 * `csrf_token` prop), which Laravel checks before the XSRF-TOKEN cookie. The cookie alone fails when
 * the browser keeps an old XSRF-TOKEN of the same host next to the current one (e.g. from before the
 * cookies were set for the company subdomains): it may send the old one, and the server answers
 * "the page has expired" although the session is fine.
 *
 * Read from the page at the moment of sending: a new session answered at the same address (changing
 * company on the ticket form) fires no "navigate" event to follow.
 */
export function installCsrfHeader(initialToken: unknown): void {
    router.on('before', (event) => {
        const token = usePage().props?.csrf_token ?? initialToken;
        if (typeof token === 'string' && token !== '' && event.detail.visit.headers) {
            event.detail.visit.headers['X-CSRF-TOKEN'] = token;
        }
    });
}
