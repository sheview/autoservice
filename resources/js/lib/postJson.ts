import { t } from '@/lib/i18n';

/** POSTs JSON (or a FormData, for files) and gives back the answer; a refusal throws an Error whose message (Thai) is shown. */
export const postJson = async <T>(url: string, body: unknown): Promise<T> => {
    const token = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1];
    let response: Response;
    try {
        response = await fetch(url, {
            method: 'POST',
            body: body instanceof FormData ? body : JSON.stringify(body),
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
                'X-Requested-With': 'XMLHttpRequest',
                ...(token ? { 'X-XSRF-TOKEN': decodeURIComponent(token) } : {}),
            },
        });
    } catch {
        throw new Error(t('ai.unavailable'));
    }
    const data = await response.json().catch(() => null);
    if (response.ok && data !== null) return data as T;
    // Only messages written for people: a refused text (422) or our own "unavailable" (503).
    if (response.status === 429) throw new Error(t('ai.too_many'));
    if (response.status === 419 || response.status === 401) throw new Error(t('page_expired'));
    throw new Error([422, 503].includes(response.status) && data?.message ? data.message : t('ai.unavailable'));
};
