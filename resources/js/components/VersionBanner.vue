<script setup lang="ts">
import { t } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { RefreshCw } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * The system was updated while this page was open: a strip on top of every page with a button to
 * reload. Never reloads by itself, a form being filled in would be lost.
 */
const props = defineProps<{ loaded: string | null }>();

const EVERY = 5 * 60 * 1000;

const page = usePage<SharedData>();
const outdated = ref(false);
let timer: ReturnType<typeof setInterval> | undefined;
let checkedAt = Date.now();

const check = async () => {
    if (outdated.value || document.hidden || !page.props.auth?.user) return;
    checkedAt = Date.now();
    try {
        const response = await fetch(route('platform.app-version'), { cache: 'no-store', credentials: 'omit' });
        if (!response.ok) return;
        const { version } = (await response.json()) as { version: string | null };
        // null: the new files are being put in place right now.
        if (version && version !== props.loaded) outdated.value = true;
    } catch {
        // Offline or being deployed: the next check tells.
    }
};

// Back to a tab left in the background: at once, not up to five minutes later.
const onVisible = () => {
    if (Date.now() - checkedAt > 60 * 1000) check();
};

onMounted(() => {
    if (!props.loaded) return;
    timer = setInterval(check, EVERY);
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', onVisible);
});

const reload = () => window.location.reload();
</script>

<template>
    <div
        v-if="outdated && page.props.auth?.user"
        role="status"
        class="sticky top-0 z-40 flex flex-wrap items-center justify-center gap-3 bg-gradient-to-r from-violet-600 to-indigo-600 px-4 py-2 text-sm font-medium text-white shadow-md print:hidden"
    >
        <span>{{ t('app_update.message') }}</span>
        <button
            type="button"
            class="inline-flex items-center gap-2 rounded-md bg-white px-3 py-1 text-violet-700 hover:bg-violet-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-violet-600"
            @click="reload"
        >
            <RefreshCw class="size-4" />
            {{ t('app_update.reload') }}
        </button>
    </div>
</template>
