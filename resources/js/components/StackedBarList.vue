<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

export interface StackedBarSeries {
    key: string;
    label: string;
    color: string;
}

export interface StackedBarRow {
    key: string;
    label: string;
    values: Record<string, number>;
    href?: string;
}

/**
 * Horizontal bars, one per row, split into the series that make up its total; the longest row
 * fills the width. Legend above, the parts in each bar's tooltip, the total at the end.
 */
const props = defineProps<{ series: StackedBarSeries[]; rows: StackedBarRow[] }>();

const totalOf = (row: StackedBarRow) => props.series.reduce((sum, s) => sum + (row.values[s.key] ?? 0), 0);
const largest = computed(() => Math.max(1, ...props.rows.map(totalOf)));
const tip = (row: StackedBarRow) =>
    props.series
        .filter((s) => row.values[s.key])
        .map((s) => `${s.label} ${row.values[s.key]}`)
        .join(' · ');
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
            <span v-for="s in series" :key="s.key" class="inline-flex items-center gap-1.5">
                <span class="size-2.5 rounded-sm" :style="{ background: s.color }" aria-hidden="true" />
                {{ s.label }}
            </span>
        </div>
        <ul class="space-y-2.5">
            <li v-for="row in rows" :key="row.key">
                <component
                    :is="row.href ? Link : 'div'"
                    :href="row.href"
                    class="group flex items-center gap-3 text-sm"
                    :title="`${row.label}: ${tip(row)}`"
                >
                    <span class="w-40 shrink-0 truncate" :class="{ 'group-hover:underline': row.href }">{{ row.label }}</span>
                    <span class="flex h-5 min-w-0 flex-1">
                        <span class="flex h-full gap-0.5 overflow-hidden rounded" :style="{ width: `${(totalOf(row) / largest) * 100}%` }">
                            <template v-for="s in series" :key="s.key">
                                <span v-if="row.values[s.key]" class="h-full" :style="{ flex: `${row.values[s.key]} 1 0`, background: s.color }" />
                            </template>
                        </span>
                    </span>
                    <span class="w-8 shrink-0 text-right font-semibold tabular-nums">{{ totalOf(row) }}</span>
                </component>
            </li>
        </ul>
    </div>
</template>
