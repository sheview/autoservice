<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

export interface DonutSegment {
    key: string;
    label: string;
    value: number;
    color: string;
    href?: string;
}

/**
 * Donut of the parts of one total, plain CSS (conic-gradient): the total in the middle and a
 * legend beside it with each part's count and share; a legend row is a link when it has an href.
 */
const props = defineProps<{ segments: DonutSegment[]; unit: string; label: string }>();

const total = computed(() => props.segments.reduce((sum, s) => sum + s.value, 0));

// Each part an arc, with a thin gap after it so neighbours stay apart.
const background = computed(() => {
    if (total.value === 0) {
        return 'hsl(var(--muted))';
    }
    let from = 0;
    const stops: string[] = [];
    for (const s of props.segments.filter((s) => s.value > 0)) {
        const to = from + (s.value / total.value) * 100;
        const gap = Math.min(0.6, (to - from) / 3);
        stops.push(`${s.color} ${from}% ${to - gap}%`, `transparent ${to - gap}% ${to}%`);
        from = to;
    }
    return `conic-gradient(${stops.join(', ')})`;
});

const share = (value: number) => (total.value ? `${Math.round((value / total.value) * 100)}%` : '–');
</script>

<template>
    <div class="flex flex-wrap items-center gap-6">
        <div
            role="img"
            :aria-label="`${label}: ${segments.map((s) => `${s.label} ${s.value}`).join(', ')}`"
            class="relative size-40 shrink-0 rounded-full"
            :style="{ background }"
        >
            <div class="absolute inset-[22%] flex flex-col items-center justify-center rounded-full bg-card">
                <span class="text-3xl font-bold tabular-nums leading-none">{{ total.toLocaleString() }}</span>
                <span class="text-xs text-muted-foreground">{{ unit }}</span>
            </div>
        </div>
        <ul class="min-w-48 flex-1 space-y-0.5 text-sm">
            <li v-for="s in segments" :key="s.key">
                <component
                    :is="s.href ? Link : 'div'"
                    :href="s.href"
                    class="flex items-center gap-2.5 rounded-md px-2 py-1.5"
                    :class="{ 'hover:bg-muted': s.href }"
                >
                    <span class="size-2.5 shrink-0 rounded-sm" :style="{ background: s.color }" aria-hidden="true" />
                    <span class="flex-1">{{ s.label }}</span>
                    <span class="font-semibold tabular-nums">{{ s.value.toLocaleString() }}</span>
                    <span class="w-10 text-right tabular-nums text-muted-foreground">{{ share(s.value) }}</span>
                </component>
            </li>
        </ul>
    </div>
</template>
