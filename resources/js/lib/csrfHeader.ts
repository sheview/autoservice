import { router } from '@inertiajs/vue3';

/**
 * Every Inertia request carries the CSRF token of the page itself (X-CSRF-TOKEN, from the shared
 * `csrf_token` prop), which Laravel checks before the XSRF-TOKEN cookie. The cookie alone fails when
 * the browser keeps an old XSRF-TOKEN of the same host next to the current one (e.g. from before the
 * cookies were set for the company subdomains): it may send the old one, and the server answers
 * "the page has expired" although the session is fine.
 */
export function installCsrfHeader(initialToken: unknown): void {
    let token = typeof initialToken === 'string' ? initialToken : '';

    router.on('navigate', (event) => {
        const next = event.detail.page.props.csrf_token;
        if (typeof next === 'string' && next !== '') {
            token = next;
        }
    });

    router.on('before', (event) => {
        if (token !== '' && event.detail.visit.headers) {
            event.detail.visit.headers['X-CSRF-TOKEN'] = token;
        }
    });
}
