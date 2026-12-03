<script setup lang="ts">
import { t } from '@/lib/i18n';
import { computed } from 'vue';

/**
 * Counts per day as a calendar: one row per week (Monday first), each day shaded by its count
 * against the busiest day. "from" is a Monday; the days after the last count are left blank.
 */
const props = defineProps<{ from: string; counts: number[] }>();

// Light to dark; the text colour of each keeps 4.5:1.
const SHADES = [
    'bg-muted text-muted-foreground',
    'bg-violet-200 text-violet-950 dark:bg-violet-950 dark:text-violet-100',
    'bg-violet-400 text-violet-950 dark:bg-violet-800 dark:text-white',
    'bg-violet-600 text-white dark:bg-violet-600',
    'bg-violet-800 text-white dark:bg-violet-400 dark:text-violet-950',
];

const WEEKDAYS = Array.from({ length: 7 }, (_, i) => new Date(2024, 0, 1 + i).toLocaleDateString('th-TH', { weekday: 'narrow' }));

const days = computed(() => {
    const [year, month, day] = props.from.split('-').map(Number);
    const largest = Math.max(1, ...props.counts);
    const length = Math.ceil(props.counts.length / 7) * 7;

    return Array.from({ length }, (_, i) => {
        const date = new Date(year, month - 1, day + i);
        const count = props.counts[i];
        if (count === undefined) {
            return { key: i, day: null, tip: '', shade: '' };
        }
        const level = count === 0 ? 0 : Math.min(4, Math.ceil((count / largest) * 4));
        const label = date.toLocaleDateString('th-TH', { day: 'numeric', month: 'short' });
        return { key: i, day: date.getDate(), tip: t('dashboard.daily_tip', { date: label, count }), shade: SHADES[level] };
    });
});
</script>

<template>
    <div class="space-y-2">
        <div class="grid grid-cols-7 gap-1.5 text-center text-xs text-muted-foreground" aria-hidden="true">
            <span v-for="name in WEEKDAYS" :key="name">{{ name }}</span>
        </div>
        <div class="grid grid-cols-7 gap-1.5">
            <span
                v-for="d in days"
                :key="d.key"
                class="flex aspect-[4/3] items-start rounded-md px-1.5 py-1 text-xs tabular-nums"
                :class="d.day === null ? 'border border-dashed' : d.shade"
                :title="d.tip"
                :aria-label="d.tip || undefined"
            >
                {{ d.day ?? '' }}
            </span>
        </div>
        <div class="flex items-center justify-end gap-1 text-xs text-muted-foreground">
            {{ t('dashboard.less') }}
            <span v-for="shade in SHADES" :key="shade" class="size-3 rounded-sm" :class="shade" aria-hidden="true" />
            {{ t('dashboard.more') }}
        </div>
    </div>
</template>
