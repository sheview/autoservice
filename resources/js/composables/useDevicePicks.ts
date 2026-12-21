import { computed, watch } from 'vue';

// What DeviceSuggestions sends: the company's most used device names/brands (then common ones), and
// brand/model pairs so the model buttons follow the brand picked.
export interface DevicePicks {
    names: string[];
    brands: string[];
    models: { brand: string; model: string }[];
}

// "-" = none yet / not known: always the last button of brand, model and serial.
export const UNKNOWN = '-';

const MAX = 12;

interface DeviceForm {
    device_brand: string;
    device_serial: string;
    device_serial_unknown: boolean;
}

export function useDevicePicks(picks: () => DevicePicks | null, form: DeviceForm) {
    // A "-" serial is "not known": the server stores no serial for it.
    watch(
        () => form.device_serial,
        (serial) => {
            form.device_serial_unknown = (serial ?? '').trim() === UNKNOWN;
        },
    );

    return computed(() => {
        const p = picks();
        const brand = (form.device_brand ?? '').trim().toLowerCase();
        const models = (p?.models ?? []).filter((pair) => brand !== '' && pair.brand.trim().toLowerCase() === brand).map((pair) => pair.model);

        return {
            names: p?.names ?? [],
            brands: [...(p?.brands ?? []).slice(0, MAX - 1), UNKNOWN],
            models: [...models.slice(0, MAX - 1), UNKNOWN],
        };
    });
}
