/**
 * Fills a form in with what the system worked out, without touching what the person wrote: a field
 * is replaced only while it still holds its first value or what was filled in before.
 */
export function useFormFill<T extends object>(form: T) {
    const ours = JSON.parse(JSON.stringify(form)) as Record<string, unknown>;
    const fields = form as Record<string, unknown>;
    const same = (a: unknown, b: unknown) => JSON.stringify(a ?? '') === JSON.stringify(b ?? '');

    return (values: Record<string, unknown>) => {
        for (const [key, value] of Object.entries(values)) {
            if (!(key in fields) || value === null || value === undefined || !same(fields[key], ours[key])) continue;
            fields[key] = value;
            ours[key] = JSON.parse(JSON.stringify(value));
        }
    };
}
